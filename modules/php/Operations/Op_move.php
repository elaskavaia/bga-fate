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
use Bga\Games\Fate\Model\Trigger;
use Bga\Games\Fate\OpCommon\CountableOperation;

/**
 * Move hero up to X areas (the count). One operation, two interaction styles:
 *
 * - One-click: pick a destination, the shortest path is walked and the move ends.
 *   The last step is final (logs the arrival and fires the closing trigger).
 * - Step mode: the op re-queues itself after each click with the reduced count
 *   (data "moved" counts steps taken), offering every hex reachable within the
 *   remaining count, Wrecking Ball targets, and an "End Move" sentinel once at
 *   least one area was moved. All hops are non-final Op_step (TStep + encounter);
 *   the closing ActionMove/Move trigger fires once, from this op, on "End Move",
 *   count exhaustion, or entering Grimheim. See DESIGN.md "Step-by-step Move".
 *
 * Step mode is on when routing matters (hasStepIncentive: MA_PREF_CONFIRM_MOVE
 * preference, Wrecking Ball on the tableau, a quest_on=TStep quest, or a tableau
 * card reacting per step). A filtered move steps only with Wrecking Ball (Boldur's
 * Seek Shelter, BGA #235051): any hex may be crossed or pushed into on the way, but
 * a step is offered only if the filter can still be reached, and "End Move" only
 * on a filter hex.
 *
 * "Move X" is always "up to X" per DESIGN.md #11 (designer-confirmed). All
 * reachable distances 1..count are offered; the player picks how far to go.
 * mcount governs skippability only: mcount=0 (e.g. "[0,2]move") means the whole
 * move can be declined before the first step; mcount>0 means at least one area
 * must be moved (in step mode "End Move" is gated on moved >= 1 for the same
 * reason). Exception: a filtered move with no destination is void even when
 * optional, so its card may not be played.
 *
 * Params:
 * - param(0):
 *   - "locationOnly" — destinations restricted to hexes belonging to any named
 *     location (DarkForest, Grimheim, TempleRuins, …).
 *   - "<name>" — destinations restricted to hexes whose terrain or named
 *     location equals <name>, e.g. "forest" for Treetreader's move(forest).
 *
 * Data:
 * - moved: steps taken so far in the step loop.
 * - target: preset destination (Op_actionMove pass-through or scripted move).
 * - reason: propagated so the closing trigger is ActionMove (vs Move).
 *
 * Used by: actionMove ([1,N]move), Agility (2move), Maneuver (1move),
 * Fleetfoot (1move), Quick Reflexes (1move), Seek Shelter ([0,2]move(locationOnly)),
 * Treetreader (move(forest)).
 */
class Op_move extends CountableOperation {
    // Custom quests whose triggerQuest reacts to TStep but have no declarative quest_on=TStep
    // to read (their step logic lives in a bespoke override). Add new ones here.
    private const STEP_QUEST_CARDS = ["card_equip_4_16"]; // Shield - "enter Ogre Valley" branch

    private function getMoved(): int {
        return (int) $this->getDataField("moved", 0);
    }

    function getPrompt() {
        if ($this->isStepMode()) {
            if (!$this->matchesFilter($this->game->getHero($this->getOwner())->getHex())) {
                return clienttranslate('Choose next step (${count} left)');
            }
            return clienttranslate('Choose next step or end the move (${count} left)');
        }
        return clienttranslate("Choose where to move");
    }

    function getPossibleMoves(): array {
        $target = $this->getDataField("target", "");
        if ($target) {
            return [$target];
        }
        $hero = $this->game->getHero($this->getOwner());
        $remaining = (int) $this->getCount();
        $stepMode = $this->isStepMode();

        $targets = [];
        if ($remaining > 0) {
            $heroHex = $hero->getHex();
            $costs = $this->game->hexMap->getReachableHexes($heroHex, $remaining, $hero);
            if ($stepMode && $hero->getWreckingCard() !== null) {
                $costs += $this->getWreckingTargets($heroHex, $remaining);
                unset($costs[$heroHex]); // occupied by the hero himself, reachable via a 1-step approach
            }
            $targets = array_keys(
                array_filter(
                    $costs,
                    fn($cost, $hex) => $stepMode ? $this->canEndInFilter($hex, $remaining - $cost) : $this->matchesFilter($hex),
                    ARRAY_FILTER_USE_BOTH
                )
            );
        }
        // Offer the early-stop only after at least one step (keeps the "move at least 1 area" minimum),
        // and only where the filter allows the move to end - unless the hero is stuck.
        if ($stepMode && $this->getMoved() >= 1 && ($this->matchesFilter($hero->getHex()) || !$targets)) {
            $targets["endOfMove"] = ["q" => 0, "name" => clienttranslate("End Move")];
        }
        return $targets;
    }

    /** A card with no legal effect may not be played, so skippability does not save a filtered move (BGA #254830). */
    function isVoid(): bool {
        return ($this->getParam(0, "") !== "" && $this->noValidTargets()) || parent::isVoid();
    }

    function resolve(): void {
        $hero = $this->game->getHero($this->getOwner());
        $arg = $this->getDataField("target", "") ?: $this->getCheckedArg();

        if ($arg === "endOfMove") {
            $this->queueFinalTrigger();
            return;
        }

        if (!$this->isStepMode()) {
            // One-click: walk the whole path now; the final step logs the arrival
            // and fires the closing trigger (Op_step reads the reason).
            if ($this->game->hexMap->isInGrimheim($arg)) {
                $arg = $hero->getRulesFor("location", $arg);
            }
            $from = $hero->getHex();
            $path = $this->game->hexMap->getPath($from, $arg, $hero);
            // A move that queues no steps would spend the action for nothing (BGA #235653).
            $this->game->systemAssert("ERR:move:emptyPath:$from:$arg", count($path) > 0);
            foreach ($path as $hex) {
                $this->queue("step", null, [
                    "hex" => $hex,
                    "final" => $hex === $arg,
                    "reason" => $this->getReason(),
                ]);
            }
            return;
        }

        // Wrecking Ball move into an occupied hex: walk adjacent if needed (auto-route), step in
        // (transient multi-occupancy), deal 1 damage, then c_wrecking pushes a surviving occupant,
        // and the loop continues with the remaining count.
        $occupant = $hero->getWreckingCard() !== null ? $this->game->hexMap->getCharacterOnHex($arg) : null;
        if ($occupant !== null) {
            $stepsUsed = 1;
            $from = $hero->getHex();
            if ($this->game->hexMap->getMoveDistance($from, $arg) > 1) {
                $approach = $this->findWreckingApproach($arg);
                $path = $this->game->hexMap->getPath($from, $approach, $hero);
                foreach ($path as $hex) {
                    $this->queueStep($hex);
                }
                $stepsUsed += count($path);
            }
            $this->queueStep($arg);
            // Damage before the push: a kill or knock-out frees the area and skips it.
            // Dealt while sharing the hex, so adjacency-only defenders (Queen I) are hit.
            if ($this->game->getCharacter($occupant)->isHero()) {
                $this->queueTrigger(Trigger::ResolveHits, $this->game->getHeroOwner($occupant), ["target" => $occupant]);
            }
            $this->queue("dealDamage", null, [
                "attacker" => $hero->getId(),
                "target" => $arg,
                "count" => 1,
            ]);
            $this->queue("c_wrecking", null, ["displaced" => $occupant]);
            $this->queueRemainingMove($stepsUsed);
            return;
        }

        // Entering Grimheim sends the hero home and ends the move.
        $enteringGrimheim = $this->game->hexMap->isInGrimheim($arg);
        $target = $enteringGrimheim ? $hero->getRulesFor("location", $arg) : $arg;

        $path = $this->game->hexMap->getPath($hero->getHex(), $target, $hero);
        foreach ($path as $hex) {
            $this->queueStep($hex);
        }

        $remaining = (int) $this->getCount() - count($path);
        if ($enteringGrimheim || $remaining <= 0) {
            $this->queueFinalTrigger();
            return;
        }
        $this->queueRemainingMove(count($path));
    }

    /** Intermediate hop; the closing trigger fires once, from this op. */
    private function queueStep(string $hex): void {
        $this->queue("step", null, [
            "hex" => $hex,
            "final" => false,
            "reason" => $this->getReason(),
        ]);
    }

    private function queueRemainingMove(int $stepsUsed): void {
        $this->queue("move", null, [
            "count" => (int) $this->getCount() - $stepsUsed,
            "moved" => $this->getMoved() + $stepsUsed,
            "reason" => $this->getReason(),
            "params" => $this->getParams(),
        ]);
    }

    /**
     * Step mode: routing matters. A filtered move steps only for Wrecking Ball (BGA #235051, designer:
     * "always active"); the filter then limits where the move may end, not the hexes on the way.
     * Sticky once the loop started: an incentive can disappear mid-move (a TStep quest completes and
     * leaves the deck top), and dropping to one-click there would strand the player with no "End Move".
     */
    protected function isStepMode(): bool {
        if ($this->getParam(0, "") !== "" && $this->game->getHero($this->getOwner())->getWreckingCard() === null) {
            return false;
        }
        return $this->getMoved() >= 1 || $this->hasStepIncentive();
    }

    private function matchesFilter(string $hex): bool {
        $filter = $this->getParam(0, "");
        $hexMap = $this->game->hexMap;
        return match ($filter) {
            "" => true,
            "locationOnly" => $hexMap->getHexNamedLocation($hex) !== "",
            default => $hexMap->getHexTerrain($hex) === $filter || $hexMap->getHexNamedLocation($hex) === $filter,
        };
    }

    /** True if a move standing on $hex with $steps left can still end on a hex matching the filter. */
    private function canEndInFilter(string $hex, int $steps): bool {
        if ($this->matchesFilter($hex)) {
            return true;
        }
        if ($steps <= 0) {
            return false;
        }
        $hero = $this->game->getHero($this->getOwner());
        $next = $this->game->hexMap->getReachableHexes($hex, $steps, $hero) + $this->getWreckingTargets($hex, $steps);
        foreach (array_keys($next) as $nextHex) {
            if ($this->matchesFilter($nextHex)) {
                return true;
            }
        }
        return false;
    }

    /**
     * True when a deliberate route matters this move: the player asked for step mode via the
     * MA_PREF_CONFIRM_MOVE preference, Wrecking Ball is on the tableau (moving into occupied
     * hexes is offered per step), the active quest fires per step, or a tableau card reacts
     * on each step. See DESIGN.md "Step-by-step Move".
     */
    private function hasStepIncentive(): bool {
        $owner = $this->getOwner();
        $hero = $this->game->getHero($owner);
        if ($this->game->getUserPreference($this->getPlayerId(), Material::MA_PREF_CONFIRM_MOVE) == 1) {
            return true;
        }
        if ($hero->getWreckingCard() !== null) {
            return true;
        }
        // Active quest (top of the equipment deck) that advances per step: declarative
        // quest_on=TStep, or a hardcoded custom quest whose step logic is in a bespoke override.
        $top = $this->game->tokens->getTokenOnTop("deck_equip_$owner");
        if ($top !== null) {
            $questOn = (string) $this->game->material->getRulesFor($top["key"], "quest_on", "");
            if ($questOn === Trigger::Step->value || in_array($top["key"], self::STEP_QUEST_CARDS, true)) {
                return true;
            }
        }
        // Tableau card that reacts to each step: a bespoke onStep hook (Treetreader II) or a
        // declarative on=TStep. NOT canTriggerEffectOn(Step) -- that is lenient for on=custom
        // cards (Wrecking Ball, Bloodline Crystal) and would false-positive on them.
        foreach ($hero->getTableauCards() as $card) {
            if (method_exists($this->game->instantiateCard($card, $this), "onStep")) {
                return true;
            }
            if ($this->game->material->getRulesFor($card["key"], "on", "") === Trigger::Step->value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Wrecking Ball targets: occupied hexes the hero can reach and move into within $remaining -
     * adjacent to $fromHex, or to any hex reachable with remaining-1 steps (the move-in
     * itself costs 1). Grimheim is excluded: it is not an "occupied area" (designer ruling),
     * and a hex inside it cannot serve as an approach either (entering ends the move).
     * From inside Grimheim (one area) the first step out may wreck any area adjacent to it (BGA #257127).
     * @return array<string, int> hex => steps used to move in (sources come in BFS order, so the first is the cheapest)
     */
    private function getWreckingTargets(string $fromHex, int $remaining): array {
        $hero = $this->game->getHero($this->getOwner());
        $hexMap = $this->game->hexMap;
        $sources = $hexMap->isInGrimheim($fromHex) ? array_fill_keys($hexMap->getHexesInGrimheim(), 0) : [$fromHex => 0];
        if ($remaining > 1) {
            $sources += $hexMap->getReachableHexes($fromHex, $remaining - 1, $hero);
        }
        $targets = [];
        foreach ($sources as $from => $dist) {
            if ($dist > 0 && $hexMap->isInGrimheim($from)) {
                continue;
            }
            foreach ($hexMap->getAdjacentHexes($from) as $hex) {
                if (isset($targets[$hex])) {
                    continue;
                }
                if ($hexMap->isInGrimheim($hex) || $hexMap->isImpassable($hex, $hero)) {
                    continue;
                }
                if ($hexMap->getCharacterOnHex($hex) !== null) {
                    $targets[$hex] = $dist + 1;
                }
            }
        }
        return $targets;
    }

    /** Closest reachable hex adjacent to the Wrecking Ball target, to walk to before moving in. */
    private function findWreckingApproach(string $target): string {
        $hero = $this->game->getHero($this->getOwner());
        $hexMap = $this->game->hexMap;
        $reach = $hexMap->getReachableHexes($hero->getHex(), (int) $this->getCount() - 1, $hero);
        $best = null;
        $bestDist = PHP_INT_MAX;
        foreach ($hexMap->getAdjacentHexes($target) as $hex) {
            $dist = $reach[$hex] ?? null;
            if ($dist === null || $hexMap->isInGrimheim($hex)) {
                continue;
            }
            if ($dist < $bestDist) {
                $best = $hex;
                $bestDist = $dist;
            }
        }
        $this->game->systemAssert("ERR:move:noWreckingApproach:$target", $best !== null);
        return $best;
    }

    private function queueFinalTrigger(): void {
        $trigger = $this->getReason() === "Op_actionMove" ? Trigger::ActionMove : Trigger::Move;
        $this->queueTrigger($trigger);
    }

    public function getUiArgs() {
        return ["buttons" => false];
    }
}
