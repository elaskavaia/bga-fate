<?php

declare(strict_types=1);

use Bga\Games\Fate\Game;
use Bga\Games\Fate\OpCommon\OpMachine;
use Bga\Games\Fate\StateConstants;
use Bga\Games\Fate\Stubs\MachineInMem;
use Bga\Games\Fate\Stubs\MultiUndoInMem;
use Bga\Games\Fate\Stubs\TokensInMem;

/**
 * Game-specific wrapper for Fate harness.
 * Extends Game with in-memory DB stubs, debug setup functions,
 * and the harness contract (getGameName, saveDbState, loadDbState, getAllDatas).
 */
class GameWrapper extends Game implements HarnessGameInterface {
    var $xtable;
    public MultiUndoInMem $undoStore;

    /** When set, getHeroOrder() returns this fixed list instead of shuffling. */
    private ?array $heroOrder = null;

    function __construct() {
        parent::__construct();
        $this->xtable = [];
        $this->machine = new OpMachine(new MachineInMem($this, $this->xtable));
        $this->tokens = new TokensInMem($this);
        $this->undoStore = new MultiUndoInMem($this);
        $this->dbMultiUndo = $this->undoStore;
    }

    /**
     * BGA flushes notifications at the end of every request, which assigns the move its id and
     * then runs the deferred undo savepoint (Base::sendNotifications -> doUndoSavePoint).
     */
    function sendNotifications() {
        $this->undoStore->advanceMove();
        parent::sendNotifications();
    }

    function _getAvailColors() {
        return $this->getAvailColors();
    }

    public array $randQueue = [];

    function bgaRand(int $min, int $max): int {
        if ($this->randQueue) {
            return array_shift($this->randQueue);
        }
        return $min;
    }

    /** Keeps the original order; does not consume randQueue so seeded dice stay intact */
    function bgaShuffle(array $arr): array {
        return array_values($arr);
    }

    function setPlayerColor(int $playerId, string $color): void {
        $players = $this->loadPlayersBasicInfos();
        if (isset($players[$playerId])) {
            $players[$playerId]["player_color"] = $color;
            $this->_setPlayerBasicInfo($players);
        }
    }

    function setPlayersNumber(int $num) {
        $colors = array_slice($this->getAvailColors(), 0, $num);
        $this->_setPlayerBasicInfoFromColors($colors);
    }

    public function setHeroOrder(array $order): void {
        $this->heroOrder = $order;
    }

    protected function getHeroOrder(): array {
        return $this->heroOrder ?? parent::getHeroOrder();
    }

    // ── Debug functions ──────────────────────────────────────────────────────

    /** Set a player preference (e.g. 102 = confirm end of movement) for the rest of the run. */
    public function debug_setPreference(int $code, int $value): void {
        $this->userPreferences->_set((int) $this->getCurrentPlayerId(), $code, $value);
    }

    /** Reset and set up a 1-player game with hero 1 (Bjorn). */
    public function debug_setupGame_h1(): void {
        $this->setupGameWithHero(1);
    }

    /** Reset and set up a 1-player game with hero 2 (Alva). */
    public function debug_setupGame_h2(): void {
        $this->setupGameWithHero(2);
    }

    /** Reset and set up a 1-player game with hero 4 (Boldur). */
    public function debug_setupGame_h4(): void {
        $this->setupGameWithHero(4);
    }

    /** Reset and set up a 1-player game with hero 1 on the long (16-step) time track. */
    public function debug_setupGame_h1_long(): void {
        $this->setGameStateValue("var_long_track", 1);
        $this->setupGameWithHero(1);
    }

    /** Reset and set up a 3-player game with the Hero Draft option: first player picks. */
    public function debug_setupGame_draft3(): void {
        $this->setPlayersNumber(3);
        $this->setGameStateValue("var_hero_draft", 1);
        $this->tokens->deleteAll();
        $this->machine->db->loadRows([]);
        $this->setupGameTables();
        $this->sendReloadAllNotification();
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    /** Solo Alva, give Flexibility I 2 mana, place hero on plains so the OR has multiple viable branches. */
    public function debug_Flexibility_I(): void {
        $this->setupGameWithHero(2);
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $cardId = "card_ability_2_13";
        $heroId = $this->getHeroTokenId($color);
        $this->tokens->dbSetTokenLocation($cardId, "tableau_$color", 0);
        $this->effect_moveCrystals($heroId, "green", 2, $cardId, ["message" => ""]);
        $this->tokens->dbSetTokenLocation($heroId, "hex_9_9");
    }

    /**
     * Solo Alva, seed Belt of Youth on top of equip deck with 5 red crystals
     * (in-flight quest progress that demote will sweep), then push Op_demote.
     * Surfaces both deck-tops as clickable targets for end-of-turn step 5.
     */
    public function debug_Op_demote(): void {
        $this->setupGameWithHero(2);
        $color = $this->getPlayerColorById((int) $this->getCurrentPlayerId());
        $heroId = $this->getHeroTokenId($color);
        $belt = "card_equip_2_22";
        // Force Belt of Youth onto the very top of Alva's equip deck.
        $this->tokens->moveToken($belt, "deck_equip_$color", 9999);
        // Park 5 red crystals on it as if it'd been ticking quest progress.
        $this->effect_moveCrystals($heroId, "red", 5, $belt, ["message" => ""]);
        $this->machine->push("demote", $color);
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    private function setupGameWithHero(int $heroNum): void {
        $this->setPlayersNumber(1);
        $rest = array_values(array_diff([1, 2, 3, 4], [$heroNum]));
        $this->heroOrder = array_merge([$heroNum], $rest);
        $this->tokens->deleteAll();
        $this->machine->db->loadRows([]);
        $this->setupGameTables();
        $this->heroOrder = null;
        $this->notify->all("message", "setup h$heroNum done", []);
        $this->sendReloadAllNotification();
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
        $this->machine->dispatchAll();
        $this->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
    }

    public function getAllDatas(): array {
        return parent::getAllDatas();
    }

    // ── Harness contract ─────────────────────────────────────────────────────

    public function getGameName(): string {
        return "Fate";
    }

    public function saveDbState(): array {
        return [
            "tokens" => $this->tokens->toJson(),
            "machine" => $this->machine->db->toJson(),
        ];
    }

    public function loadDbState(array $db, bool $reset = true): void {
        if ($reset) {
            $this->tokens->deleteAll();
            $this->machine->db->loadRows([]);
        }
        $this->tokens->fromJson($db["tokens"] ?? []);
        $this->machine->db->fromJson($db["machine"] ?? []);
    }
}
