## TODO

Bug triage state (last-checked marker, tracked BGA reports, run log) lives in [BUG_TRIAGE.md](BUG_TRIAGE.md).

[ ] Quest UI polish: progress badge (`X / N`) on deck-top card, `completeQuest` button styling/icon, completion fanfare animation, enriched log lines (running progress + completion).
[ ] Dice roll animation

### Beta review feedback (BGA request #6423645, 2026-10-06)
see guidelines A.1, A.2:

- [x] **Card collection: one collapsible section with filter checkboxes** instead of a section per collection (reviewer asked for tabs, filters keep multiple types visible at once). Checkboxes enable/disable card/token types.
  - DONE: `setupCardCatalog()` builds one "Card Reference" section with a shared search, an All checkbox and one checkbox per hero + Monsters; defaults to own hero (spectators: all), state saved in localStorage (`fate.catalog_groups`); notes search matches hidden in unchecked groups.
- [x] **Action bar: drop "Use Card" button, show "Complete Quest" only when valid** - FIXED: Op_turn drops a free action's menu entry when invalid or when `Operation::showTurnButton()` is false (Op_useCard); cards stay clickable. Op_completeQuest skip renamed "Not now" -> "Cancel". Tests: `Op_turnTest::testUseCardHasNoTurnButton`, `testCompletableQuestHasTurnButton`, `testDisabledQuestHasNoTurnButton`.
  - NOTE: not browser-verified - please check the bar on Studio
- [ ] **"Show me" button: use an eye icon** (with tooltip) instead of the text label to save action bar space.
  - Idea: keep both, label `<i class="fa fa-eye"></i><span class="showme_label"> Show me</span>` + `tooltip: _("Show me")`, hide only the span via CSS
  - Option a: hide when many buttons: `#generalactions:has(> .bgabutton:nth-child(5)) .showme_label { display: none; }` (verify bar markup in harness first)
  - Option b: hide on small bar: `@media (max-width: 600px)` or a container query on the action bar
  - Note: button count is a proxy for overflow (long labels can overflow with fewer buttons); exact fix needs ResizeObserver - not doing


### Random stuff

- [x] FIXED 2026-11-07 ("fix: fill ${actplayer} from the active player when formatting logs"): `bgaFormatText` fills `actplayer` from `getActivePlayerId()` when missing; tests in `src/tests/Game.spec.ts`. Not browser-verified. **Console error on every turn: "Invalid or missing substitution argument for log message: ${actplayer} must select an action"** (Studio, seen by the inactive player, also in spectator/replay). `GameMachine.onEnteringStatePrivate` inactive branch formats `opInfo.description` with `opInfo` as args, which has no `actplayer`. Fill it from the real active player (`getActivePlayerId()` + name), NOT `opInfo.owner` (owner can differ from active player).
- [ ] **Game review log shows raw token ids** ("card_monster_7 cannot be placed...", "Monster card drawn: card_monster_2") on the gamereview page, where the game JS is not loaded so the client `token_name` resolution does not run. Affects every `${token_name}`/`${char_name}` message. Fix belongs in `Base::notifyWithName` (e.g. send a nested translatable name `{log, args, i18n}` or a pre-translated arg).
- [ ] **Full replay console error on load: "Uncaught (in promise) TypeError: Cannot read properties of null (reading 'ownerDocument')"** (Studio "View game replay" after Express stop). Cause unknown.
- [ ] **In-game replay: console error "Unknown place hand_0000ff for card_event_2_31_2"** (Studio, 2p, "Replay from this move" on a log item, viewing as the other player). Only the viewer's own `hand_<color>` exists in the DOM. Need to understand why replay delivers another player's hand move and how live play avoids it before fixing (rejected quick fix: redirect other hands to limbo in `Game.getPlaceRedirect`).
- [ ] **Card "Sophisticated": Mend throws a SERVER ERROR on click (hero HAD damage).** STILL OPEN. Repro (2026-07-09): hero had 4 damage, had JUST MOVED into Grimheim that same turn, then played Sophisticated; the choice dialog OFFERED Mend, clicking it threw a server error "like it was invalid choice" (checkUserTargetSelection rejection). So the choice was built as valid but re-validated as void on resolve - suspect stale state between args build and resolve (delegate switch `2heal` vs `5removeDamage` depends on hero hex; occupancy/args caching). Trace path: `Op_or -> Op_actionMend -> 5removeDamage` ([Op_actionMend.php](../../modules/php/Operations/Op_actionMend.php), [Op_removeDamage.php](../../modules/php/Operations/Op_removeDamage.php)). Harness STILL cannot reproduce even with the exact scenario: `Op_actionMendGrimheimMoveTest` is green. `checkUserTargetSelection:01` ("Internal Error"; since 2026-11-07 shown as VisibleSystemException "Operation is not allowed by the rules") means the picked choice key was MISSING from freshly recomputed moves - `Op_or::getPossibleMoves` returns bare `ERR_COST` when ALL choices are void at resolve time. Remaining suspects: multiplayer state, the real card-play path (costs), playing the card mid step-move, undo savepoint interaction. NEED: exact error text from BGA log / table id.
- [ ] **Zombie turn uses wrong player id in `MultiPlayerTurnPrivate`/`MultiPlayerWaitPrivate::zombie()`** - passes `getCurrentPlayerId()` (no request player during a zombie turn) instead of `$playerId`, and calls the misspelled `multiplayerDistpatchAfterAction`. Dead code: `OpMachine::isMultiplayerSupported()` returns false. Port scholars `c1153e3`: delete the three MultiPlayer* states, the `STATE_MULTI_*` constants, the OpMachine multiplayer dispatch code and the `Operation::onEnteringGameState` branch.
- [ ] **Queen II walking into Grimheim leaves her 0-health Dead on the board** (sibling of BGA #236814, fixed in 331fbbb). Expected: when she leaves the board this way, every Dead monster at exactly 0 remaining health dies, NO XP awarded (nobody killed them). The #236814 cleanup lives only in her kill path ([Monster::finalizeDamage](../../modules/php/Model/Monster.php)); [Game::effect_monsterEntersGrimheim](../../modules/php/Game.php) just moves her to `supply_monster`. Fix: pull the loop into a helper taking an optional attacker (null = no XP) and call it from both places.
- [x] **Zombie turn stalls in the confirm state** - DONE in 6e6a065 (`zombie()` resolves, null on a halted machine). `PlayerTurnConfirm::zombie()` is a bare `return`, so a player quitting while a confirmation is pending leaves the table stuck. Port scholars `6f838ba`: delegate to `action_resolve()`, but return null when the game is not over and the machine is empty (otherwise MachineHalted -> confirm -> GameDispatch loops with no click to break it). Test there: `Campaign_TurnFlowTest::testZombieConfirmsLikeThePlayer`.
- [ ] **`Op_seq` drops the count on a non-Countable delegate** (`2<op>` where op has no CountableInterface runs once). Port scholars `3235914` (BGA #250123): in `Op_seq::expandOperation` queue such a delegate `$c` times, `mulCounts` only for Countable. First check whether any fate material uses a counted non-Countable op. Scholars TODO also has a review item for that code's shape - port the cleaned-up version if done first.

### Rules-sweep gaps (RLIST 2026-06-02)

Surfaced by the 7-agent code-review pass against [RLIST.md](RLIST.md). Cross-refs back to RLIST rule IDs.

#### Missing rules / unimplemented options

- [ ] **R.14.1 — No player choice on monster attack resolution order.** [Op_monsterAttackAll.php:24–44](../../modules/php/Operations/Op_monsterAttackAll.php#L24) auto-buckets by hero hex with no prompt. Rule (RULES.md:284): "In whichever order the players decide". Matters when ≥2 monsters attack the same hero and chain effects (Trollkin adjacency, KO timing) depend on order. Distinct from R.14.2 (which monster picks which hero); this one is which monster goes first.
- [x] **Wrecking Ball on filtered moves** (Seek Shelter; Treetreader is not Boldur's card). FIXED 2026-12-05, see BUG_TRIAGE.md (BGA #235051).
- [ ] **R.21.3 — No gameoption for "skip starting kit"** (start with no gold, mana, or hand). [gameoptions.json](../../gameoptions.json) has only options 100/101/102.
- [ ] **R.21.4 — No gameoption for "start one step up on upgrade-cost track"** to make upgrades more expensive. Same file.


#### Missing test coverage (implemented but no test pins it)

- [ ] **R.1.2** — Roads work via `dir` clock-tag indirection; CSV has a `road` column code never reads explicitly. No test exercises a non-`dir` road semantic.
- [ ] **R.1.5** — Forest cover (`hitcov` in `Character::countHit`) has no dedicated unit test.
- [ ] **R.2.4** — Exit-Grimheim-blocked-by-mountain works via `canStopOn` but no explicit test asserts it.
- [x] **R.3.4** — Win-by-track-end branch in `Game::isEndOfGame` has no test. Covered by `Campaign_StatsTest::testCompletingTheTimeTrackSetsTheEndStats`, `Campaign_TimeTrackTest::testWinBannerAfterTheFinalMonsterTurn`.
- [ ] **R.4 (most rows)** — Setup steps R.4.1, R.4.2, R.4.5, R.4.6, R.4.8 (action markers), R.4.9, R.4.10, R.4.11, R.4.12 are implemented but largely under-asserted. A single `Campaign_SetupTest` covering "post-setup state matches RULES.md §4" would close most.
- [ ] **R.5.5** — Round → monster turn transition only covered indirectly via campaign tests.
- [ ] **R.6.6** — No dedicated `Op_actionPracticeTest`.
- [ ] **R.7.4, R.7.5, R.7.8** — Event-card timing rules ("can't interrupt mid-action", "after roll", "free actions never count as attack action") work architecturally but no rule-named tests pin them. R.7.8 partly pinned: `testNailedTogetherNotOfferedAfterSureShotKill`, `testNoSweepAfterSureShotKill`.
- [ ] **R.10.7** — Mana-on-gained-ability fires this turn; `Campaign_UpgradeTest::testUpgradeGainNewAbility` doesn't assert.
- [ ] **R.13.15** — Suppressive Fire `stunmarker` is only checked in the normal-move loop (correct per rule); no test confirms Monster-Dice rotation / Legend push *bypass* it.
- [ ] **R.15.4** — Legend yellow/red side selection (correct side per turn track) not asserted.

#### Open per-card sweeps (not a code search — needs reading every card's `r` declaration)

- [ ] **R.7.9** — Always-on / on-trigger abilities skipping `spendUse` — correctness depends on each card's `r` declaration.



### Code TODOs / XXX (swept from source on 2026-05-13)

- [ ] [Op_monsterAttack.php:60](../../modules/php/Operations/Op_monsterAttack.php#L60) — Hero selection picks first hex; rules may want closest / random / player choice. **Valid, gameplay-affecting.** *(matches RLIST **R.14.2**)*
- [ ] [Operation.php:790](../../modules/php/OpCommon/Operation.php#L790) — AI/auto-resolve picks one target at random when op expects multi-select. **Valid** — only matters once multi-select ops are auto-resolved (e.g. NPC turns), low impact today.
- [ ] [Game.php:331](../../modules/php/Game.php#L331) — Crystal supply assumes infinite; `pickTokensForLocation` will return fewer than requested if the supply runs out. **Probably valid** — confirm rules cap (do we ever exhaust the supply?) and either log or auto-create.
- [ ] [GameMachine.ts:484](../../src/GameMachine.ts#L484) — `const skippable = false; // XXX` hardcoded in `onMultiSelectionUpdate`. **Valid** — multi-select ops can't currently expose a skip button; revisit if any op needs it.




### Low priority

[ ] Allow moveMonster to push into Grimheim (designer-confirmed) *(matches RLIST **R.22.6**)*
[x] Share Gold - non-interactive, like "e-mail" it or drop on the board, do not want to stop game to give other player control *(matches RLIST **R.7.7**)*
[x] Hero choice in multiplayer - heroes are random (`bgaShuffle` in Game.php setup), only solo option 100 picks one. RULES.md:143 "Each player chooses one of the hero decks" (BGA #255224) - done: option 103 Hero Draft
[ ] Hero draft polish: hero tooltips are empty during the draft (no owner, no trackers), so players cannot compare heroes before picking
[x] Hero draft polish: empty tableaus during the draft show deck labels without a hero name ("'s Abilities Deck") - player area is built only after the pick
[x] Hero draft: Undo button is shown during the draft with no savepoint yet - hidden via `ui.undo` false
  [ ] **Remove `Op_performAction` — useless wrapper.** `performAction(X)` does `$this->queue($X)` which the DSL already does for bare `X` (see Speedy Attack `discardEvent:actionAttack` vs Rapid Strike `performAction(actionAttack)` — equivalent). Migrate Rapid Strike I/II, Alva's Bracers, and any other callers to bare-action form, then delete `Op_performAction.php` and the `performAction` row from `op_material.csv`.
[ ] Mark the first player on the player panel - own panel is always on top, so turn order is unclear (BGA #255447, suggestion acknowledged)
[ ] Add `tracker_armor` for consistency with other stats — move armor out of Material-only read path so it can be modified by cards
[ ] Turn signal in title bar — currently says "laskava1 performs an action" using player name; should say "Bjorn / laskava1" or just hero name so the active *hero* is identifiable.
[ ] [Game.php:427](../../modules/php/Game.php#L427) `effect_rollAttackDice` — thread through a "reason"/source (e.g. which card queued the attack) so the roll notification/log explains *why* this attack happened. Debugging Eitri's Pick showed a roll firing with no visible source; a reason field would make the flow self-explanatory.
