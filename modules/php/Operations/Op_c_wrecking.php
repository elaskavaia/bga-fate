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

namespace Bga\Games\Fate\Operations;

use Bga\Games\Fate\OpCommon\Operation;

/**
 * c_wrecking: Wrecking Ball push phase. Op_move has already dealt the 1 damage to the
 * occupant and stepped Boldur into its hex (transient multi-occupancy); this op asks where
 * the surviving character goes and moves it there. A character killed or knocked out by
 * that damage is gone already, so the push is skipped. The move loop itself continues in
 * Op_move, which is queued right after this op.
 *
 * Used by:
 *   - card_ability_4_7 Wrecking Ball I
 *   - card_ability_4_8 Wrecking Ball II (also passive +1 move)
 *
 * Designer rule clarifications (DESIGN.md §"Wrecking Ball"):
 *   - May push the displaced character into the hex Boldur just came from
 *     (swap places — the "pendulum").
 *   - "Character" includes both monsters and heroes.
 *   - Cannot push a character out of Grimheim (Grimheim isn't an "occupied area");
 *     Grimheim hexes are never offered as Wrecking Ball targets.
 *   - May push a character into Grimheim (BGA #257127, FORUM "Wrecking Balling Heroes Into
 *     and Out Of Grimheim"): a hero goes home, a monster enters Grimheim (town pieces).
 *
 * Data:
 * - displaced: token id of the character to push (required).
 */
class Op_c_wrecking extends Operation {
    private function getDisplaced(): string {
        return (string) $this->getDataField("displaced", "");
    }

    function getPrompt() {
        return clienttranslate('Wrecking Ball: Choose where to push ${char_name}');
    }

    function getExtraArgs() {
        return ["char_name" => $this->getDisplaced()];
    }

    function getPossibleMoves() {
        $displaced = $this->getDisplaced();
        if ($displaced === "") {
            return []; // bare instantiation (op smoke test); real queueing always sets displaced
        }
        $hero = $this->game->getHero($this->getOwner());
        $boldurHex = $hero->getHex();
        $this->game->systemAssert("ERR:c_wrecking:noHeroHex:" . $this->getOwner(), $boldurHex !== null);
        $displacedChar = $this->game->getCharacter($displaced);
        if ($displacedChar->getHex() !== $boldurHex) {
            return []; // killed or knocked out by the damage
        }

        $targets = [];
        foreach ($this->game->hexMap->getAdjacentHexes($boldurHex) as $hex) {
            // Grimheim holds any number of characters, so its hexes are never blocked.
            if ($this->game->hexMap->isInGrimheim($hex) || $this->game->hexMap->canStopOn($hex, $displacedChar)) {
                $targets[] = $hex;
            }
        }
        return $targets;
    }

    function canSkip() {
        return $this->noValidTargets();
    }

    function resolve(): void {
        $displaced = $this->getDisplaced();
        $this->game->systemAssert("ERR:c_wrecking:noDisplaced", $displaced !== "");
        $pushHex = $this->getCheckedArg();
        $character = $this->game->getCharacter($displaced);
        $args = ["char_name" => $this->game->getHeroTokenId($this->getOwner()), "char_name2" => $displaced];

        if (!$this->game->hexMap->isInGrimheim($pushHex)) {
            $this->pushCharacter($character, $pushHex, clienttranslate('${char_name} pushes ${char_name2} with Wrecking Ball'), $args);
            return;
        }
        $message = clienttranslate('${char_name} pushes ${char_name2} into Grimheim with Wrecking Ball');
        if ($character->isHero()) {
            $this->pushCharacter($character, $character->getRulesFor("location"), $message, $args);
            return;
        }
        $this->notifyMessage($message, $args);
        $this->game->effect_monsterEntersGrimheim($displaced);
        if ($this->game->isWellDestroyed()) {
            $this->game->handleEndOfGame();
        }
    }

    public function getUiArgs() {
        return ["buttons" => false];
    }
}
