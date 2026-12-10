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

use function Bga\Games\Fate\getPart;

/**
 * heroDraft: the owner picks one of the heroes nobody has picked yet (option "Hero Draft").
 * RULES.md: "Each player chooses one of the hero decks with its accompanying miniature".
 *
 * Behaviour:
 * - Targets are the hero miniatures in Grimheim that no player owns yet.
 * - The picker takes the hero's color; an undrafted player holding that color gets the picker's
 *   old color (undrafted players own no color tokens, so the swap is safe).
 * - Then sets up the hero and queues the next undrafted player in turn order, or starts turn 1.
 * - Not undoable; clients reload because player colors changed.
 *
 * Used by: Game::setupGameTables.
 */
class Op_heroDraft extends Operation {
    function getPrompt() {
        return clienttranslate("Choose a hero");
    }

    function getDescription() {
        return clienttranslate('${actplayer} drafts a hero');
    }

    function getUiArgs() {
        return ["undo" => false];
    }

    function getPossibleMoves() {
        $picked = array_map(fn($color) => $this->game->getHeroNumber($color, false), $this->game->getPlayerColors());
        $targets = [];
        for ($heroNo = 1; $heroNo <= 4; $heroNo++) {
            if (!in_array($heroNo, $picked)) {
                $targets[] = "hero_$heroNo";
            }
        }
        return $targets;
    }

    function resolve(): void {
        $heroId = $this->getCheckedArg();
        $heroNo = (int) getPart($heroId, 1);
        $playerId = $this->getPlayerId();
        $heroColor = $this->game->getHeroColor($heroNo);
        $holderId = $this->game->custom_getPlayerIdByColor($heroColor);
        if ($holderId && $holderId != $playerId) {
            $this->game->systemAssert("ERR:heroDraft:holderDrafted:$holderId", !$this->game->getHeroNumber($heroColor, false));
            $this->game->setPlayerColor($holderId, $this->getOwner());
        }
        $this->game->setPlayerColor($playerId, $heroColor);
        $this->game->reloadPlayerColors();

        $this->game->tokens->createColorTokens($heroColor);
        $this->game->setupHero($heroColor, $heroNo);
        // owner color now belongs to another player (or nobody), so name the picker explicitly
        $this->game->notifyMessage(clienttranslate('${player_name} picks ${token_name}'), ["token_name" => $heroId], $playerId);

        $next = $this->getNextUndraftedColor();
        if ($next) {
            $this->queue("heroDraft", $next, ["reason" => ""]);
        } else {
            $this->game->startFirstTurn();
        }
        $this->game->sendReloadAllNotification();
    }

    private function getNextUndraftedColor(): ?string {
        foreach ($this->game->getPlayerColorsInOrder() as $color) {
            if (!$this->game->getHeroNumber($color, false)) {
                return $color;
            }
        }
        return null;
    }
}
