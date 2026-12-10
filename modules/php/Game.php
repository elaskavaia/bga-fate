<?php
/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * Fate implementation : © Alena Laskavaia <laskava@gmail.com> - aka Victoria_La
 *
 * This code has been produced on the BGA studio platform for use on http://boardgamearena.com.
 * See http://en.boardgamearena.com/#!doc/Studio for more information.
 * -----
 *
 */

declare(strict_types=1);

namespace Bga\Games\Fate;

use Bga\GameFramework\NotificationMessage;
use Bga\GameFramework\UserException;
use Bga\Games\Fate\Common\HexMap;
use Bga\Games\Fate\Db\DbMultiUndo;
use Bga\Games\Fate\Db\DbTokens;
use Bga\Games\Fate\Model\Card;
use Bga\Games\Fate\OpCommon\OpMachine;
use Bga\Games\Fate\Model\Character;
use Bga\Games\Fate\Model\GoldVein;
use Bga\Games\Fate\Model\Hero;
use Bga\Games\Fate\Model\Monster;
use Bga\Games\Fate\OpCommon\Operation;
use Bga\Games\Fate\States\GameDispatch;

class Game extends Base {
    const GAME_STAGE = "game_stage";
    /** Sanity bound on a single crystal gain - the supply mints on demand, so nothing else caps it. */
    const MAX_CRYSTALS_PER_MOVE = 50;

    public static Game $instance;
    public OpMachine $machine;
    public Material $material;
    public DbTokens $tokens;
    public HexMap $hexMap;
    public DbMultiUndo $dbMultiUndo;
    protected array $undoSavepointMeta = [];
    /** Last target picked by Operation::action_whatever, read by the fuzz test log */
    public mixed $zombieTarget = null;

    function __construct() {
        Game::$instance = $this;
        parent::__construct();
        self::initGameStateLabels([
            "var_solo_hero" => 100,
            "var_long_track" => 101,
            "var_monster_die" => 102,
            "var_hero_draft" => 103,
        ]);

        $this->material = new Material();
        $this->machine = new OpMachine();
        $this->tokens = $this->createDbTokens();
        $this->hexMap = new HexMap($this);
        $this->dbMultiUndo = new DbMultiUndo($this);

        $this->registerNotifyDecorators();
    }

    /** Factory for the tokens store. Overridden by GameUT to swap in an in-memory implementation. */
    protected function createDbTokens(): DbTokens {
        return $this->configureTokenAutoreshuffle(new DbTokens($this));
    }

    /** Wire up DbTokens auto-reshuffle for event decks. */
    protected function configureTokenAutoreshuffle(DbTokens $tokens): DbTokens {
        $tokens->autoreshuffle = true;
        foreach ($this->getAvailColors() as $color) {
            $tokens->autoreshuffle_custom["deck_event_{$color}"] = "discard_{$color}";
        }
        return $tokens;
    }

    public function registerNotifyDecorators(): void {
        parent::registerNotifyDecorators();
        $this->notify->addDecorator(function (string $message, array $args) {
            if (str_contains($message, '${reason}') && !isset($args["reason"])) {
                $args["reason"] = "";
            }
            return $args;
        });
        $this->notify->alwaysMergePrivate();
    }

    /*
        setupGameTables:
        
        init all game tables (players and stats init in base class)
        called from setupNewGame
    */
    function setupGameTables() {
        $draft = $this->isHeroDraft();
        // Random heroes: reassign colors before creating tokens. Draft: colors are assigned on each pick.
        $heroNos = $draft ? [] : $this->getHeroOrder();
        $playerIds = array_keys($this->loadPlayersBasicInfos());
        foreach (array_slice($heroNos, 0, count($playerIds)) as $i => $heroNo) {
            $this->setPlayerColor((int) $playerIds[$i], $this->getHeroColor($heroNo));
        }
        $this->reloadPlayerColors();

        $this->tokens->createAllTokens($draft ? [] : null);

        //         Main Board Setup

        $this->game->tokens->dbSetTokenLocation(
            "rune_stone",
            $this->getTimeTrackId(),
            1,
            clienttranslate('Rune Stone advances to step ${new_state} of ${max}'),
            [
                "max" => $this->getTimeTrackLength(),
            ]
        );

        // Shuffle monster card decks
        $this->tokens->shuffle("deck_monster_yellow");
        $this->tokens->shuffle("deck_monster_red");

        // Remove excess town pieces based on player count (1p=4, 2p=6, 3p=8, 4p=10)
        $players = $this->loadPlayersBasicInfos();
        $pnum = count($players);
        $townPieceCount = 2 * $pnum + 2; // 1p=4, 2p=6, 3p=8, 4p=10
        for ($i = $townPieceCount; $i <= 9; $i++) {
            $this->tokens->moveToken("house_$i", "limbo");
        }

        foreach (array_slice($heroNos, 0, $pnum) as $heroNo) {
            $this->setupHero($this->getHeroColor($heroNo), $heroNo);
        }

        // Encounter bonuses: 3 crystals per location for heroes to pick up on entry
        $this->tokens->pickTokensForLocation(3, "supply_crystal_red", "hex_5_7"); // Troll Caves
        $this->tokens->pickTokensForLocation(3, "supply_crystal_green", "hex_17_5"); // Nailfare
        $this->tokens->pickTokensForLocation(3, "supply_crystal_yellow", "hex_5_17"); // Wyrm Lair

        if ($draft) {
            $this->machine->queue("heroDraft", $this->getPlayerColorById($this->getFirstPlayer()));
            return GameDispatch::class;
        }
        $this->startFirstTurn();
        return GameDispatch::class;
    }

    function getHeroColor(int $heroNo): string {
        return $this->getAvailColors()[$heroNo - 1];
    }

    /** Hero cards, trackers and starting resources for a player whose color is already the hero's color. */
    function setupHero(string $color, int $heroNo) {
        $this->tokens->pickTokensForLocation(2, "supply_crystal_yellow", "tableau_{$color}");
        $hero = new Hero($this, "hero_$heroNo", $color);
        $hero->createHeroCards();
        $hero->createHeroTrackers();

        // Move starting cards to tableau
        $this->tokens->moveToken("card_hero_{$heroNo}_1", "tableau_{$color}");
        $this->tokens->moveToken("card_ability_{$heroNo}_3", "tableau_{$color}");
        $this->tokens->moveToken("card_equip_{$heroNo}_15", "tableau_{$color}");
        // Add 1 mana to starting ability card
        $this->tokens->pickTokensForLocation(1, "supply_crystal_green", "card_ability_{$heroNo}_3");
        // Place upgrade cost marker on tableau with starting cost of 5
        $this->tokens->moveToken("marker_{$color}_3", "tableau_{$color}", 5);
        // Action markers start in the empty slots, same as after Op_turnEnd
        $this->tokens->moveToken("marker_{$color}_1", "aslot_{$color}_empty_1");
        $this->tokens->moveToken("marker_{$color}_2", "aslot_{$color}_empty_2");
        // Shuffle decks
        $this->tokens->shuffle("deck_ability_{$color}");
        $this->tokens->shuffle("deck_equip_{$color}");
        $this->tokens->shuffle("deck_event_{$color}");
        // Draw 1 event card to hand
        $this->tokens->pickTokensForLocation(1, "deck_event_{$color}", "hand_{$color}");
        // Hero already at starting hex from material, no move needed

        // Create attribute trackers for this hero and set initial values

        $hero->recalcTrackers();
    }

    function startFirstTurn() {
        $usedHeroes = array_map(fn($color) => $this->getHeroTokenId($color), $this->getPlayerColors());
        for ($i = 1; $i <= 4; $i++) {
            if (!in_array("hero_$i", $usedHeroes)) {
                $this->tokens->moveToken("hero_$i", "limbo");
            }
        }

        $startingPlayer = $this->getFirstPlayer();
        $color = $this->getPlayerColorById($startingPlayer);
        $this->machine->queue("reinforcement", $color);
        $this->machine->queue("turnStart", $color);
        // Immediate write: the deferred flush never runs in the setup request, leaving solo
        // turn 1 with no savepoint at all (BGA #238872). Replay from here is deterministic.
        $this->customUndoSavepoint($startingPlayer, 1, immediate: true);
    }

    protected function getHeroOrder() {
        $heroNos = $this->bgaShuffle(range(1, 4));
        if ($this->getPlayersNumber() === 1) {
            $chosen = (int) $this->getGameStateValue("var_solo_hero");
            if ($chosen >= 1 && $chosen <= 4) {
                $heroNos = array_values(array_diff($heroNos, [$chosen]));
                array_unshift($heroNos, $chosen);
            }
        }
        return $heroNos;
    }

    public function getDefaultStatValue(string $key, string $type): ?int {
        if (str_starts_with($key, "game_")) {
            return 0;
        } elseif ($key === "turns_number") {
            return 0;
        }
        return null;
    }

    function switchActivePlayer(int $playerId, bool $moreTime = true) {
        if ($playerId <= 2) {
            return;
        }

        if (!$this->gamestate->isPlayerActive($playerId)) {
            if ($this->gamestate->isMultiactiveState()) {
                $this->gamestate->setPlayersMultiactive([$playerId], "notpossible", false);
            } else {
                $this->gamestate->changeActivePlayer($playerId);
            }
            if ($moreTime) {
                $this->giveExtraTime($playerId);
            }
        }
    }

    /*
        getAllDatas: 
        
        Gather all informations about current game situation (visible by the current player).
        
        The method is called each time the game interface is displayed to a player, ie:
        _ when the game starts
        _ when a player refreshes the game page (F5)
    */
    public function getAllDatas(): array {
        $result = [];
        $result = parent::getAllDatas();

        $result = array_merge($result, $this->tokens->getAllDatas());

        // Add heroNo to each player
        foreach ($result["players"] as $player_id => &$pdata) {
            $pdata["heroNo"] = $this->getHeroNumber($pdata["color"], false);
        }
        unset($pdata);

        // Hero attribute trackers (tracker_strength_{color}, etc.) are sent automatically via tokens->getAllDatas()

        $result["counters"]["counter_house_0"] = ["value" => $this->getHousesRemainingCount()];

        // a full time track only wins once the final monster turn has resolved
        $result["gameEnded"] = $isGameEnded = $this->isWellDestroyed() || ($this->isEndOfGame() && !$this->machine->getTopOperations(null));
        if ($isGameEnded) {
            $result["endBanner"] = ["message" => $this->getEndBannerMessage(), "isWellDestroyed" => $this->isWellDestroyed()];
        }

        return $result;
    }

    /*
        getGameProgression:
        
        Compute and return the current game progression.
        The number returned must be an integer beween 0 (=the game just started) and
        100 (= the game is finished or almost finished).
    
        This method is called each time we are in a game state with the "updateGameProgression" property set to true 
        (see states.inc.php)
    */
    function getGameProgression() {
        $currentStep = $this->tokens->getTokenState("rune_stone");
        $maxSteps = $this->getTimeTrackLength();
        return min(100, (int) round(($currentStep / $maxSteps) * 100));
    }

    function isEndOfGame() {
        $currentStep = $this->tokens->getTokenState("rune_stone");
        $maxSteps = $this->getTimeTrackLength();

        if ($currentStep >= $maxSteps) {
            return true;
        }
        // Loss condition: Freyja's Well destroyed
        if ($this->isWellDestroyed()) {
            return true;
        }
        return false;
    }

    function isHeroesWin() {
        return !$this->isWellDestroyed();
    }

    function getHousesRemainingCount(): int {
        return count($this->tokens->getTokensOfTypeInLocation("house", "hex%"));
    }

    function isWellDestroyed() {
        // Heroes win if at least Freyja's Well remains in Grimheim
        $wellLoc = $this->tokens->getTokenLocation("house_0");
        return $wellLoc !== "hex_9_9";
    }

    /** Can run twice in one game (knockout destroying the Well, then end of monster turn), so only set stats here. */
    function handleEndOfGame(): void {
        $this->tableStats->set("game_heroes_won", (int) $this->isHeroesWin());
        $this->tableStats->set("game_rune_stone_position", (int) $this->tokens->getTokenState("rune_stone"));
        $this->tableStats->set("game_houses_remaining", $this->getHousesRemainingCount());
        $msg = $this->getEndBannerMessage();
        if ($this->isHeroesWin()) {
            $this->notify->all("message", $msg, []);
            // Award each player 1 point so the win is recorded by the BGA framework
            foreach ($this->loadPlayersBasicInfos() as $playerId => $player) {
                $this->playerScore->set((int) $playerId, 1);
            }
        } else {
            $this->notify->all("message", $msg, []);
        }
        $this->notify->all("endBanner", "", ["message" => $msg, "isWellDestroyed" => $this->isWellDestroyed()]);
    }

    function getEndBannerMessage(): string {
        return $this->isHeroesWin()
            ? clienttranslate("The time track has reached the end. Freyja returns! Heroes win!")
            : clienttranslate("The Heroes have failed. The Monsters win!");
    }

    /** Colors with no player row (monsters, orphan heroes in unit tests) are ignored. */
    function incPlayerStat(string $color, string $stat, int $inc = 1, bool $updateTableStat = false): void {
        $playerId = $this->custom_getPlayerIdByColor($color);
        if ($inc === 0 || $playerId === 0) {
            return;
        }
        $this->playerStats->inc($stat, $inc, $playerId, $updateTableStat);
    }

    function getUserPreference(int $player_id, int $code): int {
        return (int) $this->userPreferences->get($player_id, $code);
    }

    //////////////////////////////////////////////////////////////////////////////
    //////////// Utility functions
    ////////////

    /**
     * Sweep all crystals parented to a card back to supply (red/yellow/green).
     * Used when a card leaves play
     */
    function effect_clearCrystals(string $cardId, string $charId): void {
        foreach (["red", "yellow", "green"] as $color) {
            $count = count($this->tokens->getTokensOfTypeInLocation("crystal_$color", $cardId));
            if ($count > 0) {
                $this->effect_moveCrystals($charId, $color, -$count, $cardId, ["message" => ""]);
            }
        }
    }

    /**
     * The crystal supplies never run out. The 50 of each colour in the box are a component
     * count, not a game limit, so mint the shortfall rather than silently placing fewer
     * crystals than the caller asked for (BGA #237220).
     */
    private function replenishCrystalSupply(string $type, int $needed): void {
        $this->systemAssert("ERR:moveCrystals:absurdAmount:$type:$needed", $needed <= self::MAX_CRYSTALS_PER_MOVE);
        $supply = "supply_crystal_$type";
        $missing = $needed - count($this->tokens->getTokensOfTypeInLocation("crystal_$type", $supply));
        for ($i = 0; $i < $missing; $i++) {
            $this->tokens->createTokenAutoInc("crystal_$type", $supply, 0, 1);
        }
    }

    function effect_moveCrystals(string $charId, string $type, int $inc, string $location, array $options = []) {
        if ($inc == 0) {
            return;
        }
        $message = array_get($options, "message", clienttranslate('${char_name} gains ${count} ${token_name}'));
        unset($options["message"]);
        $options["char_name"] = $charId;

        $supply = "supply_crystal_$type";

        if ($inc > 0) {
            $this->replenishCrystalSupply($type, $inc);
            $tokens = $this->tokens->pickTokensForLocation($inc, $supply, $location);
            $this->tokens->dbSetTokensLocation($tokens, $location, 0, $message, $options);
        } else {
            $needed = abs($inc);
            $tokens = $this->tokens->getTokensOfTypeInLocation("crystal_$type", $location);
            if (count($tokens) < $needed) {
                throw new UserException(
                    new NotificationMessage(clienttranslate('Insufficient resources to pay: ${res_name}'), [
                        "res_name" => $this->getTokenName("crystal_$type"),
                    ])
                );
            }
            // trim $tokens to $needed
            $tokens = array_slice($tokens, 0, $needed);
            $this->tokens->dbSetTokensLocation($tokens, $supply, 0, $message, $options);
        }
    }

    function evaluateTerm($x, $owner, $context = null, ?array $options = null) {
        if ($x === "true") {
            return 1;
        }
        if (str_starts_with($x, "count")) {
            return parent::evaluateTerm($x, $owner, $context, $options);
        }
        if ($context === null) {
            return 0;
        }
        if ($x === "legend") {
            // monster_legend_1
            return (int) (getPart($context, 1) == "legend");
        } elseif ($x === "not_legend") {
            return (int) (getPart($context, 1) != "legend");
        } elseif ($x !== "" && $this->getRulesFor($context, "faction", "") === $x) {
            return 1;
        } elseif (str_starts_with($context, "monster_") && getPart($context, 1) === $x) {
            return 1;
        } elseif ($x === "adj") {
            $heroId = $this->getHeroTokenId($owner);
            $heroHex = $this->hexMap->getCharacterHex($heroId);
            $contextHex = $this->tokens->getTokenLocation($context);
            return (int) ($heroHex !== null && $contextHex !== null && $this->hexMap->getMoveDistance($heroHex, $contextHex) === 1);
        } elseif ($x === "range") {
            $heroId = $this->getHeroTokenId($owner);
            $heroHex = $this->hexMap->getCharacterHex($heroId);
            $contextHex = $this->tokens->getTokenLocation($context);
            if ($heroHex === null || $contextHex === null) {
                return 0;
            }
            return $this->hexMap->getHexDistance($heroHex, $contextHex);
        } elseif ($x === "healthRem") {
            return $this->getCharacter($context)->getRemainingHealth();
        } elseif ($x === "closerToGrimheim") {
            $heroId = $this->getHeroTokenId($owner);
            $heroHex = $this->hexMap->getCharacterHex($heroId);
            $contextHex = $this->tokens->getTokenLocation($context);
            $distMap = $this->hexMap->getDistanceMapToGrimheim();
            $heroDist = $distMap[$heroHex] ?? PHP_INT_MAX;
            $monsterDist = $distMap[$contextHex] ?? PHP_INT_MAX;
            return (int) ($monsterDist < $heroDist);
        } elseif ($x === "is_instigator") {
            // Used by Retaliation to narrow dealDamage targets to the monster that just attacked.
            // Op_monsterAttack stores the attacker's token id as marker_instigator's location.
            $instigatorId = $this->tokens->getTokenLocation("marker_instigator");
            return (int) ($instigatorId !== "" && $context === $instigatorId);
        } elseif ($x === "rank") {
            // Legends carry no printed rank; treat them as rank 4 so rank-bounded
            // effects (e.g. Suppressive Fire I "rank<=2") never include them.
            if (getPart($context, 1) === "legend") {
                return 4;
            }
            return (int) $this->getRulesFor($context, "rank", 0);
        }

        //id|name|count|type|create|location|tc|faction|rank|strength|health|xp|move|armor

        return $this->getRulesFor($context, $x, 0);
    }

    /**
     * Roll attack dice onto display_battle. Does NOT count hits — that's done later by countHits.
     * Cleans up leftover dice, announces the attack, picks dice from supply and rolls them.
     */
    function effect_rollAttackDice(string $attackerId, string $defenderHex, int $strength, bool $add = false): void {
        $this->notifyMessage(clienttranslate('${char_name} attacks ${token_name} with strength ${strength}'), [
            "char_name" => $attackerId,
            "token_name" => $this->game->hexMap->getCharacterOnHex($defenderHex, null, $attackerId),
            "strength" => $strength,
        ]);

        if (!$add) {
            // Clean up any leftover dice on display from a previous attack
            $leftover = $this->tokens->getTokensOfTypeInLocation("die_attack", "display_battle");
            if (count($leftover) > 0) {
                $leftoverKeys = array_map(fn($d) => $d["key"], $leftover);
                $this->tokens->dbSetTokensLocation($leftoverKeys, "supply_die_attack", 6, "");
            }
        }

        // Roll attack dice — pick from supply, then notify each with its roll result
        $diceTokens = $this->tokens->pickTokensForLocation($strength, "supply_die_attack", "display_battle");
        $this->effect_doRollAttackDice($attackerId, $diceTokens, $defenderHex);
    }

    function effect_doRollAttackDice(string $attackerId, array $diceTokens, ?string $defenderHex = null): void {
        if (empty($diceTokens)) {
            $this->notifyMessage(clienttranslate('${char_name} has no dice to roll'), [
                "char_name" => $attackerId,
            ]);
            return;
        }
        $sides = [];
        foreach ($diceTokens as $die) {
            $dieId = $die["key"];
            $roll = $this->bgaRand(1, 6);
            $this->tokens->dbSetTokenLocation($dieId, "display_battle", $roll, "");
            $sides[] = "[DIE_ATT_$roll]";
        }

        $dmg = $this->game->countHits($attackerId, $defenderHex);

        $this->notifyMessage(clienttranslate('${char_name} rolls ${sides} (${dmg} [DAMAGE])'), [
            "char_name" => $attackerId,
            "sides" => implode(" ", $sides),
            "dmg" => $dmg,
        ]);
        // information revealed: barrier so the roll cannot be rewound, anchored after it
        $this->customUndoSavepoint((int) $this->getActivePlayerId(), 1, "roll");
    }

    function effect_addAttackDiceDamage(string $attackerId, int $strength): void {
        $this->notifyMessage(clienttranslate('${char_name} adds ${strength} damage'), [
            "char_name" => $attackerId,
            "strength" => $strength,
        ]);

        $diceTokens = $this->tokens->pickTokensForLocation($strength, "supply_die_attack", "display_battle");
        foreach ($diceTokens as $die) {
            $dieId = $die["key"];
            $this->tokens->dbSetTokenLocation($dieId, "display_battle", 6 /* damage */, "");
        }
    }

    /**
     * Resolve dice on display_battle: count hits (applying cover, armor, rune rules) and return hit count.
     * Dice remain on display_battle so the player can see them.
     * @return int number of hits
     */
    function countHits(string $attackerId, ?string $defenderHex = null): int {
        $attacker = $this->getCharacter($attackerId);
        $hits = 0;
        $diceOnDisplay = $this->tokens->getTokensOfTypeInLocation("die_attack", "display_battle");
        foreach ($diceOnDisplay as $die) {
            $roll = (int) $die["state"];
            $rule = $this->material->getRulesFor("side_die_attack_$roll", "rule", "miss");
            $hits += $attacker->countHit($rule, $defenderHex);
        }
        return $hits;
    }

    /** Count monsters on hexes adjacent to the active hero. Used by evaluateExpression("countAdjMonsters"). */
    function countAdjMonsters($owner = null, $context = null, $options = null): int {
        return count($this->getAdjacentMonsters($owner));
    }

    private function getAdjacentMonsters(?string $owner): array {
        $heroHex = $this->getHero($owner)->getHex();
        // RULES.md Grimheim: heroes in town cannot interact with characters outside it.
        if ($heroHex === null || $this->hexMap->isInGrimheim($heroHex)) {
            return [];
        }
        $hexes = $this->hexMap->getAdjacentHexes($heroHex);
        return array_filter(array_map(fn($hex) => $this->hexMap->isOccupiedByCharacterType($hex, "monster"), $hexes));
    }

    /** Count mountain-terrain hexes adjacent to the active hero, including the hero's own hex (RULES.md Adjacency). Used by evaluateExpression("countAdjMountains"). */
    function countAdjMountains(?string $owner = null, $context = null, $options = null): int {
        $heroHex = $this->getHero($owner)->getHex();
        if ($heroHex === null) {
            return 0;
        }
        // RULES.md Grimheim: heroes in town cannot interact with terrain outside it.
        if ($this->hexMap->isInGrimheim($heroHex)) {
            return 0;
        }
        $count = 0;
        // RULES.md Adjacency: own area's terrain counts as adjacent too (BGA #238473)
        if ($this->hexMap->getHexTerrain($heroHex) === "mountain") {
            $count++;
        }
        foreach ($this->hexMap->getAdjacentHexes($heroHex) as $hex) {
            if ($this->hexMap->getHexTerrain($hex) === "mountain") {
                $count++;
            }
        }
        return $count;
    }

    /** Count legend monsters on hexes adjacent to the active hero. Used by evaluateExpression("countAdjLegends"). */
    function countAdjLegends(?string $owner = null, $context = null, $options = null): int {
        return count(array_filter($this->getAdjacentMonsters($owner), fn($monsterId) => getPart($monsterId, 1) === "legend"));
    }

    /** Total dice on display_battle (regardless of face). Used by evaluateExpression("countDice"). */
    function countDice($owner = null, $context = null, $options = null): int {
        return count($this->tokens->getTokensOfTypeInLocation("die_attack", "display_battle"));
    }

    /**
     * Rune count minus the high-water mark already serviced this attack. Lets ongoing
     * rune-triggered effects (Windbite) re-fire on Trigger::Roll without counter()
     * double-counting old runes. HWM is stored as the state of marker_runes (parked in
     * limbo so it has no visual presence) and reset at end of attack.
     */
    function countNewRunes($owner = null, $context = null, $options = null): int {
        $serviced = (int) $this->tokens->getTokenState("marker_runes");
        return max(0, $this->countRunes($owner) - $serviced);
    }

    /** Count dice on display_battle showing a rune (side 3). Used by evaluateExpression("countRunes"). */
    function countRunes($owner = null, $context = null, $options = null): int {
        $count = 0;
        $diceOnDisplay = $this->tokens->getTokensOfTypeInLocation("die_attack", "display_battle");
        foreach ($diceOnDisplay as $die) {
            $roll = (int) $die["state"];
            $rule = $this->material->getRulesFor("side_die_attack_$roll", "rule", "miss");
            if ($rule === "rune") {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Total XP yielded by a just-killed monster: base reward + bonus yellow crystals
     * parked on it (Prey etc.).
     *
     * Prefers the explicit $context monster. A multi-kill (Sweeping Strike sweep, Nailed
     * Together pierce) advances marker_attack to the next target before the earlier kill is
     * finalized, so the attack hex identifies the wrong monster. The attack hex stays the
     * fallback for bareword use in expressions, where Op_counter passes the source CARD id
     * as context - hence the monster_ prefix test rather than a null check.
     */
    function countMonsterXp($owner = null, $context = null, $options = null): int {
        $monsterId = is_string($context) && str_starts_with($context, "monster_") ? $context : null;
        if ($monsterId === null) {
            $hex = $this->getAttackHex();
            $monsterId = $hex === null ? null : $this->hexMap->getCharacterOnHex($hex);
        }
        if ($monsterId === null || !str_starts_with($monsterId, "monster_")) {
            return 0;
        }
        $base = (int) $this->getRulesFor($monsterId, "xp", 0);
        $bonus = count($this->tokens->getTokensOfTypeInLocation("crystal_yellow", $monsterId));
        return $base + $bonus;
    }

    /** Count red crystals on the deck-top equip card (quest progress). Used by evaluateExpression("countTracker"). */
    function countTracker($owner = null, $context = null, $options = null): int {
        if ($owner === null) {
            return 0;
        }
        $top = $this->tokens->getTokenOnTop("deck_equip_$owner");
        if ($top === null) {
            return 0;
        }
        return count($this->tokens->getTokensOfTypeInLocation("crystal_red", $top["key"]));
    }

    /**
     * Destroy N town pieces (houses). Freyja's Well (house_0) is always destroyed last.
     * @param string $charId token causing the destruction (for log messages and animation)
     * @param string $message log message per house destroyed (use ${token_name} for causeTokenId)
     */
    /**
     * Monster reaches Grimheim: destroy town pieces (3 for legends, 1 otherwise) and
     * return the monster to the supply. Centralised here so monster-move, monster-die
     * maneuver, and any future Grimheim-entry path share one rule.
     */
    function effect_monsterEntersGrimheim(string $monsterId): void {
        $isLegend = str_contains($monsterId, "legend");
        $destroyCount = $isLegend ? 3 : 1;
        $this->tableStats->inc("game_monsters_reached_grimheim", 1);
        $this->effect_destroyHouses($destroyCount, $monsterId);
        // Crystals are parented to the monster token, so they would ride into the supply and
        // come back on the next spawn - the kill path sweeps them in Monster::finalizeDamage.
        $this->effect_clearCrystals($monsterId, $monsterId);
        $this->getMonster($monsterId)->moveTo("supply_monster", clienttranslate('${token_name} goes home happy'));
    }

    function effect_destroyHouses(int $count, string $charId, string $message = ""): void {
        if ($message === "") {
            $message = clienttranslate('${char_name} destroys ${token_name}');
        }
        $houses = $this->tokens->getTokensOfTypeInLocation("house", "hex%");
        // Skip animation move if char is already in Grimheim (e.g. knocked out hero)
        $charInGrimheim = $this->hexMap->isInGrimheim($this->tokens->getTokenLocation($charId));

        for ($i = 0; $i < $count; $i++) {
            $targetHouseRec = array_shift($houses);
            if ($targetHouseRec === null) {
                break;
            }
            // Freyja's Well is destroyed last — push it back if others remain
            if ($targetHouseRec["key"] === "house_0" && count($houses) > 0) {
                $houses[$targetHouseRec["key"]] = $targetHouseRec;
                $i--;
                continue;
            }
            if (!$charInGrimheim) {
                $this->tokens->dbSetTokenLocation($charId, $targetHouseRec["location"], null, "");
            }
            $this->tokens->dbSetTokenLocation($targetHouseRec["key"], "limbo", 0, $message, [
                "char_name" => $charId,
            ]);
        }
        $this->notifyHousesCounter();
    }

    function notifyHousesCounter(): void {
        $this->tokens->notifyCounterDirect("counter_house_0", $this->getHousesRemainingCount(), "");
    }

    function getVariantSoloBoard() {
        return (int) $this->getGameStateValue("variant_solo_board");
    }

    function isLongTimeTrack(): bool {
        return (int) $this->getGameStateValue("var_long_track") === 1;
    }

    function isMonsterDieOn(): bool {
        return (int) $this->getGameStateValue("var_monster_die") === 1;
    }

    function isHeroDraft(): bool {
        return !$this->isSolo() && (int) $this->getGameStateValue("var_hero_draft") === 1;
    }

    /**
     * Returns the rolled side rule of the monster die for the current monster turn,
     * or null if no die is currently parked on display_monsterturn.
     * One of: maneuver_1, maneuver_2, attack, push, charge, ambush.
     */
    function getMonsterDieSide(): ?string {
        $info = $this->tokens->getTokenInfo("die_monster");
        if (($info["location"] ?? null) !== "display_monsterturn") {
            return null;
        }
        $side = $info["state"];
        return $this->material->getRulesFor("side_die_monster_$side", "rule", null);
    }

    function getTimeTrackId(): string {
        return $this->isLongTimeTrack() ? "timetrack_2" : "timetrack_1";
    }

    function getTimeTrackLength(): int {
        return $this->isLongTimeTrack() ? Material::TIME_TRACK_LONG_LENGTH : Material::TIME_TRACK_SHORT_LENGTH;
    }

    /**
     * Returns the hero number (1-4) for a player color.
     * Looks up which card_hero_N_M is on the player's tableau.
     * Not $required: 0 when the player has no hero yet (hero draft).
     */
    function getHeroNumber(string $owner, bool $required = true): int {
        $heroCardKey = $this->game->tokens->getTokensOfTypeInLocationSingleKey("card_hero", "tableau_$owner");
        if (!$heroCardKey && !$required) {
            return 0;
        }
        $this->systemAssert("No hero card found", $heroCardKey);
        return (int) getPart($heroCardKey, 2); // card_hero_<heroNo>_<num>
    }

    /**
     * Returns the hero miniature token id for a player color, e.g. "hero_1".
     */
    function getHeroTokenId(string $owner): string {
        return "hero_" . $this->getHeroNumber($owner);
    }

    /**
     * Returns the owner (player color) for a hero token id, e.g. "hero_1" → "6cd0f6".
     */
    function getHeroOwner(string $heroId): string {
        foreach ($this->getPlayerColors() as $color) {
            if ($this->getHeroTokenId($color) === $heroId) {
                return $color;
            }
        }
        // Orphan hero (no card on any tableau) — used by unit tests that place a raw hero token.
        // Production setup always pairs hero tokens with a tableau card.
        return "";
    }

    /** Factory: create a Hero model for a player color. */
    function getHero(string $owner): Hero {
        return new Hero($this, $this->getHeroTokenId($owner));
    }

    /** Return the hex targeted by the current attack, or null if no attack in progress. */
    function getAttackHex(): ?string {
        $loc = $this->tokens->getTokenLocation("marker_attack");
        return $loc !== null && $loc !== "limbo" ? $loc : null;
    }

    /**
     * True while the owner's attack action is unresolved. Free-action damage (Sure Shot, a
     * card roll's free endOfAttack) is not an attack action (RULES.md, Free actions).
     */
    function isInAttackAction(string $owner): bool {
        return $this->machine->findOperation($owner, "endOfAttack", fn($op) => !$op->getDataField("free")) !== null;
    }

    /** Factory: create a Hero model from a hero token id. */
    function getHeroById(string $heroId): Hero {
        return new Hero($this, $heroId);
    }

    /** Factory: create a Monster model from a monster token id. */
    function getMonster(string $monsterId): Monster {
        if (str_starts_with($monsterId, "monster_goldvein")) {
            return new GoldVein($this, $monsterId);
        }
        return new Monster($this, $monsterId);
    }

    /** Factory: create a Character model (Hero or Monster) from any character token id. */
    function getCharacter(string $characterId): Character {
        if (str_starts_with($characterId, "hero")) {
            return $this->getHeroById($characterId);
        }
        return $this->getMonster($characterId);
    }

    function getRulesFor($token_id, $field = "r", $default = "") {
        return $this->material->getRulesFor($token_id, $field, $default);
    }
    function getRulesForAndAssert($token_id, $field = "r", $default = "") {
        $r = $this->material->getRulesFor($token_id, $field, $default);
        $this->systemAssert("Expected non empty rule for for $token_id:$field", $r);
        return $r;
    }
    function getTokenName($token_id, $default = "") {
        if (!$default) {
            $default = "$token_id ?";
        }

        $name = $this->material->getRulesFor($token_id, "name", $default);

        return $name;
    }

    /**
     * Instantiate a custom card class for cards declaring on=custom in Material.
     * The class name is derived from the card type and the Material `name` field
     * (alphanumeric only, PascalCase).
     *
     * Example: card_equip_1_20 "Black Arrows" → Bga\Games\Fate\Cards\CardEquip_BlackArrows
     *
     * @param string $cardId Token id (e.g. "card_equip_1_20")
     * @param Operation $op Calling operation (provides owner and queue context)
     */
    function instantiateCard(string|array $cardOrId, Operation $op): Card {
        if (is_array($cardOrId)) {
            $cardId = $cardOrId["key"];
        } else {
            $cardId = $cardOrId;
        }
        // card_<type>_..., e.g. card_equip_1_20 → "equip"
        $type = getPart($cardId, 1);
        $name = (string) $this->material->getRulesFor($cardId, "name", "");
        $sanitized = preg_replace("/[^A-Za-z0-9]/", "", $name);
        $this->systemAssert("ERR:instantiateCard:emptyName:$cardId", $sanitized !== "" && $sanitized !== null);

        // Try bespoke class first; fall back to per-supertype generic in Model/.
        $bespoke = "Bga\\Games\\Fate\\Cards\\Card" . ucfirst($type) . "_" . $sanitized;
        if (class_exists($bespoke)) {
            return new $bespoke($this, $cardOrId, $op);
        }
        $generic = "Bga\\Games\\Fate\\Model\\CardGeneric";
        $this->systemAssert("ERR:instantiateCard:noGeneric:$generic", class_exists($generic));
        return new $generic($this, $cardOrId, $op);
    }

    /**
     * Queue the next player's turn, or monster turn if all players have gone.
     * After monster turn, the first player starts the next round.
     *
     * Round structure: Player 1 turn → Player 2 turn → ... → Monster turn → repeat
     */
    function queueNextTurnOrEnd(int $playerId): void {
        // Game already ended
        if ($this->isEndOfGame()) {
            return;
        }

        $nextPlayerId = $this->getNextReadyPlayerId($playerId);
        $firstPlayerId = $this->getFirstPlayer();

        if ($nextPlayerId === $firstPlayerId) {
            // All players have taken their turn — queue monster turn
            // turnMonster will queue the next round's first player turn (or end the game)
            $this->machine->queue("turnMonster", $this->getAutomaColor());
        } else {
            // More players still need to take their turn this round
            $this->machine->queue("turnStart", $this->custom_getPlayerColorById($nextPlayerId));
        }
    }

    public function customUndoSavepoint(int $player_id, int $barrier = 0, string $label = "undo", bool $immediate = false): void {
        //$this->debugLog("customUndoSavepoint $player_id bar= $barrier");
        if ($this->isSolo()) {
            $player_id = $this->getFirstPlayer();
        }
        $this->undoSavepointMeta = [
            "barrier" => $barrier,
            "label" => $label,
            "player_id" => $player_id,
        ];
        if ($immediate) {
            $this->doCustomUndoSavePoint();
        } else {
            $this->undoSavepoint();
        }
    }

    function doCustomUndoSavePoint() {
        if ($this->isMultiActive()) {
            return;
        }
        if (empty($this->undoSavepointMeta)) {
            return;
        }
        $meta = $this->undoSavepointMeta;
        $player_id = (int) ($meta["player_id"] ?? 0);
        unset($meta["player_id"]);
        $this->undoSavepointMeta = [];
        $this->dbMultiUndo->doSaveUndoSnapshot($meta, $player_id, false);
    }

    function debug_q() {
        $this->handleEndOfGame();
    }
    function debug_op(string $type) {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $this->machine->push($type, $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_draw(string $card) {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $this->tokens->dbSetTokenLocation($card, "hand_{$color}");
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_move(string $token, string $location) {
        $this->tokens->dbSetTokenLocation($token, $location, 0, "");
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    /** Place a row of monsters with varied HP / damage so the HP ring renders for visual check. */
    function debug_showHpRing() {
        $samples = [
            ["hex_6_5", "monster_imp_1", 0],
            ["hex_7_5", "monster_goblin_1", 1],
            ["hex_8_5", "monster_skeleton_1", 1],
            ["hex_9_5", "monster_brute_1", 2],
            ["hex_10_5", "monster_jotunn_1", 3],
            ["hex_11_5", "monster_draugr_1", 4],
            ["hex_12_5", "monster_troll_1", 0],
            ["hex_13_5", "monster_legend_1_1", 5],
        ];
        foreach ($samples as [$hex, $monster, $dmg]) {
            $this->tokens->dbSetTokenLocation($monster, $hex, 0, "");
            if ($dmg > 0) {
                $this->effect_moveCrystals($monster, "red", $dmg, $monster, ["message" => ""]);
            }
        }
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_Op_killMonster() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $heroId = $this->getHeroTokenId($color);
        $heroHex = $this->hexMap->getCharacterHex($heroId);
        $adjHexes = $this->hexMap->getAdjacentHexes($heroHex);
        // Place a goblin (rank 1) and a brute (rank 2) adjacent to hero
        $placed = 0;
        $monsters = ["monster_goblin_1", "monster_brute_1"];
        foreach ($adjHexes as $hex) {
            if ($placed >= 2) {
                break;
            }
            if (!$this->hexMap->isOccupied($hex)) {
                $this->tokens->dbSetTokenLocation($monsters[$placed], $hex, 0, "");
                $placed++;
            }
        }

        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_Op_shareGold() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $hero = $this->getHero($color);
        $allCaves = $this->hexMap->getHexesInLocation("TrollCaves");
        $caves = array_values(array_filter($allCaves, fn($hex) => $this->tokens->getTokensOfTypeInLocation("crystal_red", $hex)))[0] ?? $allCaves[0];
        foreach ($this->hexMap->getAdjacentHexes($caves) as $hex) {
            if (!$this->hexMap->isImpassable($hex, $hero) && !$this->hexMap->isOccupied($hex)) {
                $hero->moveTo($hex, "");
                break;
            }
        }
        $this->tokens->pickTokensForLocation(2, "supply_crystal_yellow", $caves);
        $this->machine->push("shareGold", $color, ["target" => $caves]);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_Op_c_sureshotII() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $heroId = $this->getHeroTokenId($color);
        $cardId = "card_ability_1_4";
        // Ensure Sure Shot II is on tableau with 4 mana
        $this->tokens->dbSetTokenLocation($cardId, "tableau_$color", 0);
        $this->effect_moveCrystals($heroId, "green", 4, $cardId);
        // Place monsters in range
        $heroHex = $this->hexMap->getCharacterHex($heroId);
        $adjHexes = $this->hexMap->getAdjacentHexes($heroHex);
        $monsters = ["monster_goblin_1", "monster_brute_1"];
        $placed = 0;
        foreach ($adjHexes as $hex) {
            if ($placed >= 2) {
                break;
            }
            if (!$this->hexMap->isOccupied($hex)) {
                $this->tokens->dbSetTokenLocation($monsters[$placed], $hex, 0, "");
                $placed++;
            }
        }

        $this->machine->push("c_sureshotII", $color, ["card" => $cardId]);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    /**
     * Reaper Swing harness setup. Places primary monster + two secondaries adjacent to the hero,
     * rolls 4 dice (all hits) onto display_battle, sets marker_attack on primary, queues a
     * pending Op_resolveHits, then pushes Op_c_reaper. This mimics the mid-attack state
     * where Op_roll has fired the TActionAttack trigger and is about to resolveHits.
     */
    function debug_Op_c_reaper() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $heroId = $this->getHeroTokenId($color);

        // Park hero outside Grimheim so the attack setup makes sense.
        $heroHex = "hex_7_9";
        $this->tokens->dbSetTokenLocation($heroId, $heroHex, 0, "");

        // Primary defender adjacent to hero, plus two candidate secondaries adjacent
        // to hero so the player gets a real choice (single-target auto-resolves).
        $primaryHex = "hex_7_8";
        $this->tokens->dbSetTokenLocation("monster_brute_1", $primaryHex, 0, "");
        $this->tokens->dbSetTokenLocation("monster_brute_2", "hex_7_10", 0, "");
        $this->tokens->dbSetTokenLocation("monster_goblin_1", "hex_8_8", 0, "");

        // Place 4 hit-side dice on display_battle so resolveHits has a 4-hit budget.
        // Side 5 = hit; placing directly avoids depending on the harness's randQueue.
        $diceTokens = $this->tokens->pickTokensForLocation(4, "supply_die_attack", "display_battle");
        foreach ($diceTokens as $die) {
            $this->tokens->dbSetTokenLocation($die["key"], "display_battle", 5, "");
        }

        // Mark the active attack on the primary hex (what Op_actionAttack would have done).
        $this->tokens->dbSetTokenLocation("marker_attack", $primaryHex, 0, "");

        // Debug setups bypass the normal occupancy invalidation that Op_roll triggers.
        $this->hexMap->invalidateOccupancy();

        // Queue the pending resolveHits that c_reaper will mutate (what Op_roll would queue).
        $this->machine->push("resolveHits", $color, [
            "attacker" => $heroId,
            "target" => $primaryHex,
        ]);

        $this->machine->push("c_reaper", $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    /**
     * Orebiter harness setup. Places Orebiter on Boldur's tableau and parks the hero
     * on a forest hex adjacent to a mountain so the regular Attack action surfaces both
     * monster targets and the Orebiter card option.
     *
     * Also places Rapid Strike I + 3 mana so the user can launch a free attack via the
     * card to verify the orebiter branch fires regardless of how Op_actionAttack was
     * launched. Does NOT push any op — user drives the flow.
     */
    function debug_Op_c_orebiter() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $heroId = $this->getHeroTokenId($color);

        // Park Boldur on a forest hex with an adjacent mountain.
        // hex_5_8 (forest) is adjacent to hex_5_7 (mountain).
        $this->tokens->dbSetTokenLocation($heroId, "hex_5_8", 0, "");

        // Orebiter onto tableau.
        $this->tokens->dbSetTokenLocation("card_equip_4_19", "tableau_$color", 0, "");

        // Rapid Strike I in tableau + 3 mana for an alternate launch path.
        $rapid = "card_ability_4_3";
        $this->tokens->dbSetTokenLocation($rapid, "tableau_$color", 0, "");
        $this->effect_moveCrystals($heroId, "green", 3, $rapid);

        $this->hexMap->invalidateOccupancy();
    }

    function debug_Op_gainMana() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $this->machine->push("2gainMana", $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    /** BGA #235445: gainMana prompt with an equip card (Alva's Bracers, holding 1 mana) among the targets. */
    function debug_Op_gainMana235445() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $heroId = $this->getHeroTokenId($color);
        $cardId = "card_equip_2_23";
        $this->tokens->dbSetTokenLocation($cardId, "tableau_$color", 0);
        $this->effect_moveCrystals($heroId, "green", 1, $cardId, ["message" => ""]);
        $this->machine->push("?gainMana", $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_Op_gainXp() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $this->machine->push("2gainXp", $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_Op_upgrade(): void {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        // Give player 10 XP so they can afford the upgrade (cost starts at 5)
        $heroId = $this->getHeroTokenId($color);
        $this->effect_moveCrystals($heroId, "yellow", 10, "tableau_{$color}", ["message" => ""]);
        $this->machine->push("upgrade", $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_equip(string $cardId = ""): void {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $data = $cardId !== "" ? ["target" => $cardId] : [];
        $this->machine->push("gainEquip", $color, $data);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_game_variant(string $type = "var_solo_hero", int $value = 1) {
        $this->setGameStateValue($type, $value);
    }
    // /**
    //  * Example of debug function.
    //  * Here, jump to a state you want to test (by default, jump to next player state)
    //  * You can trigger it on Studio using the Debug button on the right of the top bar.
    //  */
    // public function debug_goToState(int $state = 3) {
    //     $this->gamestate->jumpToState($state);
    // }

    /**
     * Another example of debug function, to easily test the zombie code.
     */
    // public function debug_playAutomatically(int $moves = 1) {
    //     $count = 0;
    //     while (intval($this->gamestate->getCurrentMainStateId()) < 99 && $count < $moves) {
    //         $count++;
    //         foreach ($this->gamestate->getActivePlayerList() as $playerId) {
    //             $playerId = (int) $playerId;
    //             $this->gamestate->runStateClassZombie($this->gamestate->getCurrentState($playerId), $playerId);
    //         }
    //     }
    // }
    // public function debug_playAutomatically1() {
    //     return $this->debug_playAutomatically(1);
    // }

    function debug_maxRes() {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());

        // $this->machine->push("5food", $color);
        // $this->machine->push("5coin", $color);

        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    /** Built-in BGA notif name: client refetches gamedatas and rebuilds the UI; handler reads bgaPlayerScores. */
    function sendReloadAllNotification() {
        $this->notify->all("undoRestorePoint", "", ["bgaPlayerScores" => $this->playerScore->getAll()]);
    }

    function debug_setupGameTables() {
        $this->DbQuery("DELETE FROM token");
        $this->DbQuery("DELETE FROM machine");
        $this->DbQuery("DELETE FROM multiundo");
        $this->DbQuery("DELETE FROM `stats`");
        $this->DbQuery("DELETE FROM `gamelog`");
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
        $this->setupGameTables();
        //$newGameDatas = $this->getAllTableDatas(); // this is framework function
        //$this->notify->player($this->getActivePlayerId(), "resetInterfaceWithAllDatas", "", $newGameDatas); // this is notification to reset all data
        $this->notify->all("message", "debug setup is done", []);
        $this->sendReloadAllNotification();
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_reinforcement(string $cardId = "card_monster_1") {
        // Run reinforcement with a specific monster card (e.g. "card_monster_1" = Queen of the Dead yellow)
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $this->machine->push("reinforcement", $color, ["card" => $cardId]);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_dumpMachineDb() {
        $t = $this->machine->gettablearr();
        $this->debugLog("all stack " . ($t[0]["type"] ?? "halt"), $t);
        return $t;
    }
    function debugConsole($info, $args = []) {
        $this->notify->all("log", $info, $args);
        $this->warn($info);
    }
    function debugLog($info, $args = []) {
        $this->notify->all("log", "", ["log" => $info, "args" => $args]);
        //$this->warn($info . ": " . toJson($args));
    }

    function debug_dice() {
        // Place 6 attack dice with different sides for visual testing
        for ($i = 11; $i <= 16; $i++) {
            $this->tokens->dbSetTokenLocation("die_attack_$i", "display_monsterturn", $i - 10);
        }
        // Place monster die with side 4 (push)
        $this->tokens->dbSetTokenLocation("die_monster", "display_monsterturn", 4);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    function debug_eval(string $x) {
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $v = $this->evaluateExpression($x, $color);
        $this->notify->all("log", "result: $v");
    }
}
