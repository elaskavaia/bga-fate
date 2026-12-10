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

use Bga\Games\Fate\Material;
use Bga\Games\Fate\OpCommon\Operation;

/**
 * Share Gold free action: give gold to an adjacent hero, or drop it in an area.
 *
 * From RULES.md: "You may give or receive gold (yellow) from any adjacent hero."
 * BGA: only the active player gives (no mid-turn control switch), the receiver always
 * accepts. Dropped gold is picked up later by Op_encounter when a hero steps in.
 *
 * Data Fields:
 * - target: receiving hero id, or the area to drop in; absent on the first step
 *
 * Behaviour:
 * - Step 1: pick an adjacent hero (Grimheim-aware), or an area to drop in - own area or an adjacent one,
 *   not impassable, not in Grimheim. Re-queues itself with the target.
 * - Step 2: pick the amount 1..N; a hero receives it, an area gets it dropped.
 * - No gold: not applicable, so Op_turn does not offer it.
 *
 * Entry point: the gold icon on the player panel (Op_turn tokenIdUi), no action bar button.
 */
class Op_shareGold extends Operation {
    private function getTarget(): ?string {
        return $this->getDataField("target");
    }

    private function isHero(string $target): bool {
        return str_starts_with($target, "hero_");
    }

    private function getHeroId(): string {
        return $this->game->getHeroTokenId($this->getOwner());
    }

    private function getGoldTokens(): array {
        return array_keys($this->game->tokens->getTokensOfTypeInLocation("crystal_yellow", "tableau_{$this->getOwner()}"));
    }

    function getPrompt() {
        $target = $this->getTarget();
        if (!$target) {
            return clienttranslate("Select a hero to give gold to, or an area to drop it in");
        }
        if ($this->isHero($target)) {
            return clienttranslate('Select how much gold to give to ${char_name}');
        }
        return clienttranslate('Select how much gold to drop in ${place_name}');
    }

    function getExtraArgs() {
        $target = $this->getTarget();
        if (!$target) {
            return [];
        }
        return $this->isHero($target) ? ["char_name" => $target] : ["place_name" => $target];
    }

    function canSkip() {
        return true;
    }

    function getSkipName() {
        return clienttranslate("Cancel");
    }

    function showTurnButton(): bool {
        return false;
    }

    function getTurnTokenIdUi(): ?string {
        return "minicomposite_gold_{$this->getOwner()}";
    }

    function getPossibleMoves() {
        $gold = count($this->getGoldTokens());
        if ($gold == 0) {
            return ["q" => Material::ERR_NOT_APPLICABLE, "err" => clienttranslate("You have no gold")];
        }
        if ($this->getTarget()) {
            $targets = [];
            for ($i = 1; $i <= $gold; $i++) {
                $targets[(string) $i] = ["q" => Material::RET_OK];
            }
            return $targets;
        }
        $hexMap = $this->game->hexMap;
        $hero = $this->game->getHero($this->getOwner());
        $heroHex = $hero->getHex();
        $targets = [];
        foreach ([$heroHex, ...$hexMap->getHeroAdjacentHexes($heroHex)] as $hex) {
            $receiver = $hexMap->getCharacterOnHex($hex, "hero", $this->getHeroId());
            if ($receiver) {
                $targets[$receiver] = ["q" => Material::RET_OK];
            } elseif (!$hexMap->isInGrimheim($hex) && !$hexMap->isImpassable($hex, $hero)) {
                $targets[$hex] = ["q" => Material::RET_OK];
            }
        }
        return $targets;
    }

    function getUiArgs() {
        return $this->getTarget() ? parent::getUiArgs() : ["buttons" => false];
    }

    function resolve(): void {
        $arg = $this->getCheckedArg();
        $target = $this->getTarget();
        if (!$target) {
            $this->queue("shareGold", $this->getOwner(), ["target" => $arg]);
            return;
        }
        $count = (int) $arg;
        $tokens = array_slice($this->getGoldTokens(), 0, $count);
        $args = ["char_name" => $this->getHeroId(), "count" => $count, "token_name" => "crystal_yellow"];
        if ($this->isHero($target)) {
            $this->dbSetTokensLocation(
                $tokens,
                "tableau_" . $this->game->getHeroOwner($target),
                0,
                clienttranslate('${char_name} gives ${count} ${token_name} to ${char_name2}'),
                $args + ["char_name2" => $target]
            );
        } else {
            $this->dbSetTokensLocation($tokens, $target, 0, clienttranslate('${char_name} drops ${count} ${token_name} in ${place_name}'), $args);
        }
    }
}
