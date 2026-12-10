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
use Exception;

/**
 * Main player turn operation.
 *
 * Turn structure:
 * - Player must select 2 different actions from: move, attack, prepare, focus, mend, practice
 * - Cannot pick the same action twice
 * - Free actions (use equipment, use ability, play event, share gold) can be done between/after actions
 * - After 2 actions are taken, proceeds to end-of-turn sequence
 *
 * Data fields:
 * - "actions_taken": array of action types already taken this turn (e.g. ["actionMove", "actionAttack"])
 * - "actions_remaining": int, number of main actions still available (starts at 2)
 */
class Op_turn extends Operation {
    const ACTIONS_PER_TURN = 2;

    function canSkip() {
        $remaining = $this->getActionsRemaining();
        return $remaining === 0; //only can skip if no mandatory actions
    }

    function getSkipName() {
        return clienttranslate("End Turn");
    }

    function skip() {
        parent::skip();
        $this->queueEndOfTurn();
    }

    private function getActionKind(string $action): string {
        return $this->game->getRulesFor("Op_$action", "kind", "");
    }

    private function getTurnOperations(): array {
        $result = [];
        $token_types = $this->game->material->get();
        foreach ($token_types as $key => $data) {
            $kind = $data["kind"] ?? "";
            if (str_starts_with($key, "Op_")) {
                if ($kind == "main" || $kind == "free") {
                    $optype = str_replace("Op_", "", $key);
                    $result[$optype] = $data + [
                        "name" => $this->game->getTokenName($key),
                        "key" => $key,
                    ];
                }
            }
        }
        return $result;
    }

    public function requireConfirmation() {
        return true;
    }
    public function getPossibleMoves() {
        $res = [];
        $hero = $this->game->getHero($this->getOwner());
        $actionsTaken = $hero->getActionsTaken();
        $remaining = $hero->getActionsRemaining();
        $allops = $this->getTurnOperations();

        // Offer main actions if the player still has actions remaining

        foreach ($allops as $action => $actionInfo) {
            $inline = $actionInfo["inline"] ?? 0;
            $kind = $actionInfo["kind"] ?? "main";
            $res[$action] = ["q" => 0, "name" => $actionInfo["name"]];
            if ($kind == "main") {
                $res[$action]["tokenIdUi"] = "aslot_{$this->getOwner()}_{$action}";
            } else {
                $res[$action]["buttons"] = true;
            }
            if (in_array($action, $actionsTaken)) {
                $res[$action]["q"] = Material::ERR_MAX;
                $res[$action]["err"] = clienttranslate("Action cannot be performed second time");
            } elseif ($remaining == 0 && $kind == "main") {
                $res[$action]["q"] = Material::ERR_NOT_APPLICABLE;
                $res[$action]["err"] = clienttranslate("Main action cannot be performed anymore");
            } else {
                $op = $this->instantiateOperation($action);
                $res[$action] = array_merge($res[$action], $op->getErrorInfo());
                if ($res[$action]["q"] == 0 && $inline) {
                    // action is available, shortcut - send action parameters also
                    $info = $op->getArgsInfo();
                    foreach ($info as $key => $value) {
                        if ($key === Operation::TARGET_SKIP) {
                            continue;
                        }
                        $existingQ = $res[$key]["q"] ?? null;
                        $newQ = $value["q"] ?? 0;
                        if ($existingQ === 0) {
                            // Target already claimed by a previous action. If this action also
                            // claims it, remember all claimants so resolve() can disambiguate.
                            if ($newQ === 0) {
                                $first = $res[$key]["action"] ?? "";
                                $res[$key]["actions"] = array_merge($res[$key]["actions"] ?? [$first], [$action]);
                            }
                            continue;
                        }
                        $res[$key] = $value;
                        $res[$key]["action"] = $action;
                    }
                }
                // client renders a button for any target without a DOM node, so drop the entry instead of the flag
                if ($kind == "free") {
                    $tokenIdUi = $op->getTurnTokenIdUi();
                    if ($res[$action]["q"] != 0) {
                        unset($res[$action]);
                    } elseif ($tokenIdUi) {
                        // rare action on a page element (Share Gold): zombies would give all their gold away
                        $res[$action]["tokenIdUi"] = $tokenIdUi;
                        $res[$action]["nozombie"] = true;
                        unset($res[$action]["buttons"]);
                    } elseif (!$op->showTurnButton()) {
                        unset($res[$action]);
                    }
                }
            }
        }
        $hasValid = false;
        foreach ($res as $entry) {
            if (($entry["q"] ?? 0) == 0) {
                $hasValid = true;
                break;
            }
        }
        if (!$hasValid) {
            $res["q"] = Material::ERR_SILENT;
        }
        return $res;
    }

    public function getUiArgs() {
        return ["buttons" => false];
    }

    function resolve(): void {
        $optype = $this->getCheckedArg();
        $kind = $this->getActionKind($optype);

        if ($kind === "") {
            // delegate: user picked a sub-target directly (e.g. a hex), resolve via parent action
            $argInfo = $this->getArgsInfo()[$optype];
            $actions = $argInfo["actions"] ?? [];
            if (count($actions) > 1) {
                // Target claimed by several actions let the player pick via or-expression.
                $this->queue(implode("/", $actions), null, ["target" => $optype, "spend" => 1, "reason" => ""]);
                $this->queue("turn", null, ["reason" => ""]);
                return;
            }
            $action = $argInfo["action"] ?? "";
            $this->game->systemAssert("ERR:turn:invalidDelegateAction", $action);
            $kind = $this->getActionKind($action);

            $this->queue($action, null, ["target" => $optype, "spend" => $kind === "main", "reason" => ""]);
            $this->queue("turn", null, ["reason" => ""]);
        } else {
            $this->queue($optype, null, ["spend" => $kind === "main", "reason" => ""]);
            $this->queue("turn", null, ["reason" => ""]);
        }
    }

    private function queueEndOfTurn(): void {
        $this->queue("turnEnd");
        $this->game->queueNextTurnOrEnd($this->getPlayerId());
    }

    public function getActionsTaken(): array {
        return $this->game->getHero($this->getOwner())->getActionsTaken();
    }

    public function getActionsRemaining(): int {
        return $this->game->getHero($this->getOwner())->getActionsRemaining();
    }

    public function getPrompt() {
        $remaining = $this->getActionsRemaining();
        if ($remaining == self::ACTIONS_PER_TURN) {
            return clienttranslate('${char_name} must select their first action or a free action');
        } elseif ($remaining == 1) {
            return clienttranslate('${char_name} must select their second action or a free action');
        } elseif ($this->noValidTargets()) {
            return clienttranslate("Confirm end of turn");
        }
        return clienttranslate('${char_name} may select a free action or end the turn');
    }

    public function getSubTitle() {
        if ($this->noValidTargets()) {
            return clienttranslate("No valid actions remain");
        }
        return "";
    }

    public function getDescription() {
        return clienttranslate('${actplayer} must select an action');
    }

    public function getExtraArgs() {
        return [
            "actions_taken" => $this->getActionsTaken(),
            "actions_remaining" => $this->getActionsRemaining(),
            "char_name" => $this->game->getHero($this->getOwner())->getId(),
        ];
    }
}
