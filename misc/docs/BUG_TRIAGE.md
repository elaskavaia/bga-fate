# Bug Triage - project config and state

Game-specific configuration and running state for the `game-bug-triage` skill.
The skill itself is game-independent; everything project-specific lives here.
Read this file at the start of every triage run.

## Game reference

- **BGA game id:** 2758 (Fate: Defenders of Grimheim)
- **Bug list:** https://boardgamearena.com/bugs?game=2758
- **Single report:** https://boardgamearena.com/bug?id=<REPORT_ID>
- **Studio error log:** https://studio.boardgamearena.com/studioissues?game=fate - studio short name is `fate`, not the numeric id above. Add `&tableId=<TABLE_ID>` for one table, `&id=<ERROR_ID>` for one error, `&projects=frontend|backend` to filter. Verified working 2026-08-17.
- **Table game log:** `GET /archive/archive/logs.html?table=<TABLE_ID>&translated=true&from=<packet_id>` (needs `x-request-token`), paginate by the last `packet_id` + 1. Undone moves are missing from it.
- **Designer:** BGA user **Lord Aethan** (player id 91033064) is the game designer. His reports are design rulings, not player claims - never post comments or change status on his reports without Victoria's explicit go-ahead.

## Rules sources (for `rules`-type reports)

Check a reporter's claim against these, in order, before assuming the code is wrong:

1. [RULES.md](RULES.md) - the rulebook - you must read this no matter what you doing.
2. [FORUM.md](FORUM.md) - designer clarifications and rulings saved from the forum.

## Deploy model

Process: **creating a git tag = deployed.** To decide if a fix is live:

- Find the fix commit: `git log --oneline -i --grep='#<reportid>'` (commit messages reference `BGA #<id>`).
- Is it in the latest tag: `git merge-base --is-ancestor <commit> <latest-tag> && echo LIVE`.
- List tags containing it: `git tag --contains <commit> --sort=creatordate | head`.

In the latest deployed tag -> **Fixed**. Committed/tagged but that tag not deployed -> **Waiting for deploy**. When unsure whether a tag is deployed, ask.

## Investigation and tests

- All investigation (code reading, logs, repro tests) goes to background agents; the triage session only reads reports and decides status.
- Integration tests live under `tests/Campaign/`. Targeted unit tests mirror source layout.
- A reproducing test must be **green**, asserting the current buggy behavior, with a comment pinning it for `BGA #<id>` (flip the assertion when the fix lands) - see the skill's CONFIRMED note.

## Bug triage last checked

**2026-12-05 19:05 EST** - only triage BGA reports created/updated after this time; bump this line to `date` at run start after each run.

## Tracked bugs

Internal record of triaged reports (root cause, fix, test) - never put this detail in a public bug comment. Entries are removed once Fixed; history is in git and the run log.

Priority (set on triage, revisit each run): **P1** error / stuck UI, or a cheap fix with broad effect; **P2** rules wrong (for or against players); **P3** large feature-sized work or display only. No tag = waiting on info or a ruling.

### Confirmed (green pinning test in tree)

- [ ] P3 **#240269 (dup #251273) Trollkin attack label stale after a kill (client).** Test `src/tests/TrollkinLabel.spec.ts`. `prepareToken` ([src/Game1Tokens.ts](../../src/Game1Tokens.ts)) refreshes labels before `slideAndPlace` moves the token. FIX: refresh after the DOM move for monster tokens.
- [ ] P2 **#251878 Seek Shelter does not stop later card moves.** Test `Campaign_Bug251878Test::testManeuverStillMovesAfterSeekShelter`. FORUM.md "## Seek Shelter", designer: "the restriction applies after using the card". FIX: per-turn "no more movement" flag checked by [Op_move](../../modules/php/Operations/Op_move.php) (not the move tracker).
- [ ] P2 **#251438 Hero spawn can place a monster on a lake.** Test `Op_spawnLakeTest::testSpawnFromTrollCavesOffersLakeHex`. [Op_spawn::getFreeAdjacentHexes](../../modules/php/Operations/Op_spawn.php) ignores terrain. FIX: `hexMap->canStopOn`, decide Nailfare for monsters.
- [ ] P3 **#251892 Monster next to two heroes auto-picks its target.** Test `Campaign_Bug251892Test::testMonsterAdjacentToTwoHeroesAttacksWithoutPrompt`. [RULES.md:284](RULES.md#L284) "the players decide which one is attacked". [Op_monsterAttack::pickTarget](../../modules/php/Operations/Op_monsterAttack.php) takes `$hexes[0]`. Open: who decides in multiplayer; attack order too.
- [x] P1 **Clicking a greyed card plays the only valid one (found fixing #251305, no report).** FIXED on main 2026-11-07 ("fix: validate an explicit target even when only one is valid"), not deployed. `Operation::_getCheckedArg` no longer swaps in the single valid target for an explicit target; the shortcut stays for no-target sends (auto-resolve, Confirm). Same as bga-euro 424162f. Test `Op_useCardTest::testGreyedCardClickRejectedWhenOneCardIsValid`; 6 campaign tests were relying on the swap (fixed). Decided (Victoria): a target missing from the op info (stale UI / double click) throws VisibleSystemException "Operation is not allowed by the rules" (visible + logged); systemAssert also throws VisibleSystemException now. Test `Op_useCardTest::testUnknownTargetSaysNotAllowedByRules`. Server only, not browser-verified.
- [ ] P2 **#253990 (dup #255176) Dwarf Mail prevents on every attack in a monster turn.** Test `Campaign_Bug253990Test::testDwarfMailOfferedAgainOnSecondAttackInOneMonsterTurn`. FORUM.md "## Dwarf Mail": "Effectively, this will prevent 1 damage per monster turn." FIX: per-monster-turn use tracking. UX: auto-apply?
- [ ] P2 **#253550 Mastery double-counts Singing Bow quest dice.** Test `Campaign_Bug253550Test::testMasteryAddRollDoubleCountsSingingBowProgress`. `countDice` counts all dice on `display_battle`. FIX: `countNewDice` high-water mark. Windbite likely same.
- [ ] P2 **#253223 Home Sewn Cape quest offered with a monster adjacent.** Test `Campaign_BjornQuestTest::testHomeSewnCapeQuestBlockedWhenMonsterAdjacent`. [Op_check](../../modules/php/Operations/Op_check.php) always returns `confirm`. FIX: ERR_PREREQ when false; rewrite the test end then.
- [ ] P2 **#252286 Tiara pass-through pickup.** Test `Campaign_AlvaQuestTest::testTiaraPassingThroughDarkForestMidMove`. FORUM.md "## Alva - Tiara in the Dark Forest": "if you are in the Dark Forest at any time, you may find it". FIX: `quest_on=TStep` + genmat. Edge: starting in the forest without moving.
- [ ] P2 **#254830 Seek Shelter playable with no location in reach, then fizzles.** Test `Campaign_Bug254830Test::testSeekShelterWithNoLocationInReachIsPlayedForNothing`. [FORUM.md:3326](FORUM.md#L3326) "you must end in the location". `mcount==0` makes the filtered move skippable so it is never void. FIX: filtered Op_move is void with no target (Treetreader same). Open: may a card with no legal effect be played.
- [ ] P2 **#256311 Stitching ignores heroes elsewhere in Grimheim.** Test `Campaign_BjornStitchingGrimheimTest::testStitchingIInGrimheimIgnoresDamagedHeroOnNonAdjacentGrimheimHex`. [RULES.md](RULES.md) "Grimheim": "Heroes inside Grimheim are considered to be adjacent to each other". `Op_removeDamage::getAdjacentHeroes` uses plain `getHexesInRange(hex, 1)`. FIX: in Grimheim scan all Grimheim hexes; outside, skip Grimheim hexes (mirror bug, untested). Consider a shared HexMap helper after auditing `getHexesInRange(..., 1)` callers. Unproven that both heroes were in Grimheim on the table.
- [x] P3 **#260457 Empty "Cannot be used now" prompt after a Riposte kill.** FIXED: [Op_useCard](../../modules/php/Operations/Op_useCard.php) `canResolveAutomatically()` auto-skips a chained prompt (`excluded` set) once nothing in it is playable (Riposte counter-damage killed the Troll after `dropPreventionPrompt()` had kept the prompt for Retaliation). First (non-chained) prompt unchanged. Test `Campaign_EmblaAbilityTest::testRiposteKillSkipsEmptyRetaliationPrompt`. UX expectation, no rules citation. NOTE: reverses the #251305 "chained prompt keeps showing greyed cards" behavior for the all-greyed case, any trigger. Report still Open (status not posted).
- [x] P2 **#259388 Bjorn has 1 Throwing Axes, the deck has 2.** FIXED: `EN_Bjorn_Fronts.txt` (bga-assets) lists Throwing Axes twice. New trailing `count` column in [card_equip_material.csv](../card_equip_material.csv), 2 on Throwing Axes; `Hero::createHeroCards` creates `card_equip_1_17_1` / `_2` like events. Test `Campaign_BjornQuestTest::testEquipDeckHasTwoThrowingAxes`. Games in progress keep one axe (no migration, would change hidden deck order): reply should say new games only. Client not browser-verified. Report still Open (status not posted).
- [x] P3 **#260070 "insureance" typo on Mining Equipment.** FIXED (18c04ea). [card_equip_material.csv:56](../card_equip_material.csv#L56). Report still Open.
- [ ] P1 **#260634 Ability/equipment piles show no top card on old browsers.** [Board.scss](../../src/css/Board.scss) pile rule shows the top card only via `:not(:has(~ .card))`, all others `display: none`; no `:has()` (Mypal, Firefox < 121 incl. ESR 115) hides every pile card, so no upgrade pick from the pile. FIXED (34398ca): pile cards stack visible by default (last DOM card paints on top), the hide/show rule only inside `@supports selector(:has(a))`. Not browser-verified: check one pile on Firefox ESR 115. Open: Mypal may be Gecko 68, which also lacks `aspect-ratio` (pile cards 0 wide); if so add `@supports not (aspect-ratio: 1) { .deck .card { width: 100% } }` - ask the reporter for their exact UA. Report still Open.

### Waiting for deploy (fixed on main, not tagged)

- [ ] **#259264 Game cannot load after undo.** Fixed by e7793d3 (Victoria confirmed): framework `undoRestorePoint` handler needs `bgaPlayerScores`. Report still Open, do not flip until told.

### Confirmed, older

- [ ] P2 **#257126 Repair effects strip Smiterbiter's stored crystals.** Ruling (Victoria 2026-11-21): Smiterbiter stores crystals, not damage, so mend does not apply. Test `Campaign_Bug257126Test::testGrimheimMendStripsSmiterbiterStoredDamage`. Stored excess uses the red damage crystals; `Op_removeDamage::getCandidates()` / `damageOn()` count every card. Also hit (untested): Stitching `repairCard(adj)`, Sewing `removeDamage(all)`, Durability `repairCard(max)`. FIX: exclude it in `getCandidates` and `damageOn` (better: a card flag/hook like `isRepairable()` instead of a hardcoded id like `CARD_TUNIC`).


### Open / Info needed

- [ ] P2 **#235051 Wrecking Ball on all movement.** FORUM.md designer: "Yes, it is always active". Unfiltered moves done; filtered (Seek Shelter, Treetreader) still missing, on [TODO.md](TODO.md). **Confirmed** 2026-11-08 (known gap, no test).
- [ ] P3 **#255225 Share Gold not available.** Not implemented: `#shareGold` commented out in [misc/op_material.csv](../op_material.csv), [TODO.md](TODO.md) "Share Gold - non-interactive". [RULES.md:189](RULES.md#L189) "You may give or receive gold (yellow) from any adjacent hero." Known, on [TODO.md](TODO.md) Low priority; Victoria: not implemented yet. **Confirmed** 2026-11-07 (known gap, no test). Table 943996516.
- [ ] P3 **#255224 Cannot choose hero in multiplayer.** Heroes shuffled in [Game.php](../../modules/php/Game.php) setup (`bgaShuffle(range(1, 4))`); only the solo option 100 picks a hero. [RULES.md:143](RULES.md#L143) "Each player chooses one of the hero decks". Victoria: random for now, added to [TODO.md](TODO.md) Low priority. **Confirmed** 2026-11-07 (known gap, no test). Table 943996516.

- [ ] **#252103 Bonus crystals from the exact area (Portuguese).** Info needed since 2026-11-04 (EN + PT comment). Claim 1 contradicts the designer (FORUM.md: resources sit on a specific area); claim 2 too vague.
- [ ] P3 **#251306 Equipment pile shows old top card after demote (client).** Info needed. Lead: `slideAndPlace` returns early when the parent is unchanged, so a cycled pile does not reorder. Reporter: happens after cycling the whole deck, F5 fixes it. No JS test yet.
- [ ] **#236791 Sweeping Strike re-kills the same monsters.** Re-entry hypothesis DISPROVED (`Campaign_BoldurSweepTest::testSweepMultiKillScoresEachMonsterOnce`, `spendsExcess` survives the queue). Untested: 4-player, Sweeping II + Rapid Strike II. Ask: exact log lines, did XP/gold really rise, Smiterbiter in play. Table 893045130. **Info needed** 2026-11-08 (asked move number, gold rise, Boldur cards in play). Possible link (unproven): the #254509 fix (31cd3dc, live in v261122-0238) stops sweep/pierce overkill outside an attack action, so sweeps repeating on later free-action damage would be gone; if the reporter answers, check against that first.
- [ ] **#257845 Bone Bane Bow splash missed after a Draugr kill.** Not reproduced: `Campaign_Bug257845Test::testBoneBaneBowDamagesForestSkeletonWhenDraugrKilled` passes (correct behavior, regression test). Leads: optional TActionAttack prompt skipped, or not an attack action. **Info needed** 2026-11-21. Table 951622449. 2026-11-22 reporter: regular Attack action (log confirms), remembers no prompt; roll had 1 rune (side 3, `Game::countRunes`). The kill also completed the Quiver quest (gainEquip mid-attack), still not reproduced: `testBoneBaneBowDamagesForestSkeletonWhenDraugrKillCompletesQuiverQuest` passes, bow prompt comes before the kill and the quest. Remaining lead: optional bow prompt passed or skipped. Reporter also asked for a pop-up dialog or key shortcuts instead of top-bar prompts (feature ask, not filed).
- [ ] P2 **#257127 Wrecking Ball on the first step out of Grimheim.** Reopened by Victoria 2026-12-05 after the reporter cited a designer ruling "always active" (BGG thread 3804620, not read: do not visit BGG). Card text: "Boldur may move into occupied areas. Deal 1 damage to that character and move it 1 area." FIXED (57ff9b1), reverts 44d30e2: first step out of Grimheim may wreck. Spec (Victoria): Boldur steps in, 1 damage (prevention applies), kill/knock-out resolves with no push, else push to any free area incl. Grimheim (monster destroys house(s), hero ends in town). Damage-before-push now applies to every wreck; Boldur steps in before the damage (Queen of the Dead I adjacency), accepted. Also fixes a monster pushed onto a town hex not destroying a house. Tests `Campaign_BoldurWreckingGrimheimTest` (13). Tables on an old queued push prompt at deploy get the push without damage (accepted). Hero-vs-hero wreck opens prevention window; not browser-verified. Report still Open (reopened; status not posted).

### Unreported / follow-ups

- [ ] **Treetreader lets Alva walk out of Grimheim.** [FORUM.md:7036](FORUM.md#L7036) "may move into Grimheim but not out of it". Branch `move(forest)` ungated; needs a negated gate. No test.
- [ ] **`killed(<expr>)` quest predicates score the wrong monster in a multi-kill.** [Op_killed](../../modules/php/Operations/Op_killed.php) reads `marker_attack` after it moved. FIX: carry the dying monster id in the trigger data; assert `$expectedTracker` in `Campaign_BjornQuestTest`.
- [ ] **Legend card returns to the deck while its Legend is alive.** [RULES.md:383](RULES.md#L383). `Op_turnMonster::cleanupMonsterDisplay` moves Legend cards too. No test.
- [ ] **"Multiple conceder team found" in `Table::completeGameResult` (studio log).** Framework error, ~25 tables/week, no report. Hypothesis: all-0 scores on a coop loss.
- [x] P2 **Hero on the exact Grimheim hex blocks an entering monster.** FIXED on main 2026-11-07 ("fix: let monsters enter Grimheim past a hero standing on the entry hex"), not deployed. [RULES.md](RULES.md) "Grimheim": heroes inside cannot interact with characters outside, so they never block. [Op_monsterMoveAll](../../modules/php/Operations/Op_monsterMoveAll.php) `moveMonsterOneStep` checks Grimheim entry before `isOccupied` / the Legend swap (charge steps too). Other paths already fine. Tests `Op_monsterMoveAllTest::testHeroOnGrimheimEntryHexDoesNotBlockMonster`, `::testHeroOnGrimheimEntryHexDoesNotBlockLegend`.
- [ ] **Monster die push skips a hero blocked by another hero on the Grimheim hex.** [Op_monsterDiePush](../../modules/php/Operations/Op_monsterDiePush.php) skips the push when `getMonsterNextHex` is occupied, but Grimheim holds any number of heroes. Same rule as above. No test.
- [ ] **Undo barrier gap: multiplayer reinforcement with no seat switch** (only one seat left) gets no barrier before input. Rule (Victoria 2026-11-07): every reveal of hidden or random info writes an undo barrier. No test.
- [ ] **Undo hygiene.** [DbMultiUndo.php](../../modules/php/Db/DbMultiUndo.php) `doSaveUndoSnapshot` clears all players' rows at `player_id == 0` (two monster-turn callers pass `getActivePlayerId()` unchecked) - assert instead; `if ($hasmove)` falsy for "0"; [Base.php](../../modules/php/Base.php) `doUndoSavePoint` swallows a failed write; one pending `undoSavepointMeta` per request. NOT a diagnosis for any report.
- [ ] **`cardFlip` null front node (studio error 811635, frontend, no report).** "null is not an object (evaluating 't.classList')", 1 event, Safari, table 949959506, fate 261111-0340. [LaAnimations.ts](../../src/LaAnimations.ts) `cardFlip` reads `$(frontNode).classList` unguarded; the upgrade-flip caller in [Game.ts](../../src/Game.ts) passes `args.flip_from`, which can be missing from the DOM. FIX: fall back to the single-node flip when the front node is gone. No test.
- [ ] **Attack hex switches during Bone Bane Bow damage (found investigating #257845, no bug seen).** While the bow's `dealDamage(adj_attack)` resolves, `getAttackHex()` points at the splashed monster's hex, then back. Any effect reading the attack hex in that window could pick the wrong target. Unverified lead, no test.
- [ ] **Misc leftovers.** Smiterbiter CSV text differs from the printed card. Knock-out return fires no TStep; push queues no `encounter`. Quest revealed mid-move: same move usable? Stub `TableStats::set` accepts bool. Queen II leaving through Grimheim leaves boosted monsters at 0 health. Cascaded kills fire no TMonsterKilled. `debug_reinforcement` Legend skip untested. Solo barrier at the start of `Op_turnMonster`. Black Arrows once-per-turn like Quiver; recheck Fire Spark / Elementary Student with hero 5.

## Triage run log

Short log of each run: date, reports touched, outcome.

- **2026-12-05** - #259939 -> **Works for me** (BGA platform error GS14, nothing in the studio log; rule added to the triage skill). Fixed today on main, statuses held until deploy (Victoria): #260457, #259388, #260070, #260634, #259264. #260457 agent test green (Confirmed pending post). #259388, #260070, #260634 causes found (data / typo / CSS `:has()`). #259264 fixed by e7793d3, waiting for deploy. #259939 no server trace. #257127 reporter cites a BGG designer ruling, Victoria to decide. Suggestions #260458 (end when all monsters dead), #260455 (auto-play Raven's Claw) left Awaiting. #260489 closed by its reporter. #235314 now Fixed on BGA, entry removed. Error log 7d: only known noise (crawler `action_resolve`, "Multiple conceder", greyed-card rejections), no frontend errors. Marker bumped.

- **2026-11-22** - No Waiting-for-deploy or Open rows. #256311 reporter thanks only. #257845 reporter reply (regular attack, no prompt remembered): Quiver-quest lead not reproduced (agent test added, green, correct behavior), still **Info needed**, asked whether the bow prompt showed at move 30 and to file the pop-up idea as a suggestion. #257127 reporter disputes the Not a bug ruling (Wrecking Ball is passive, exiting Grimheim is not interacting); stays **Not a bug**, comment quotes RULES.md "Grimheim" and the designer (BGG 3431404, "inside one of the houses"), points to BGG for an official ruling. Error log 7d: v261122-0238 recheck clean, only 810694 greyed-card rejection (1 event per release); new frontend 811635 `cardFlip` null front node (1 event, old release, tracked above); bga-autofit and module-load errors are cross-game noise. Marker bumped.
- **2026-11-21 (deploy)** - Deployed **v261122-0238** (Studio smoke test table 1007166): #257482, #251884, #254509, #252119 Confirmed -> **Fixed** (template comment); internal #257127 (report stays Not a bug) shipped. No Waiting-for-deploy or Open rows, no new player activity since 19:59. Fresh release, recheck the Release breakdown next run. Marker bumped.
- **2026-11-21** - No Waiting-for-deploy rows, no new tag. #257482 -> **Confirmed** (mid-turn recalcTrackers). #256311 -> **Confirmed** (Grimheim adjacency). #257845 -> **Info needed**. #257127 -> **Not a bug** (Victoria ruling; internal fix in progress). #257128 -> **Duplicate** of #251892. #257834 -> **Not a bug** (win is the time track, not killing every monster). #257126 -> **Confirmed** (Victoria ruling: stored crystals are not damage; test written). Archived table logs unavailable ("Cannot find gamenotifs log file"). Error log 7d: nothing new on ours; 771958 bga-zoom import failure (12k events) is cross-game noise, culprit castlecombo, we never load bga-zoom. Marker bumped.

- **2026-11-16** - No Waiting-for-deploy rows. #256311 (Stitching target choice) -> **Info needed**. #256758 new suggestion (confirm before an attack roll, Boldur Wrecking Ball misclicks), left Awaiting for Victoria. Error log 7d on v261111-0340: no new crash types, no frontend errors; "Operation is not allowed by the rules" across 5 ids (~10 events, 1-2 users each) = expected greyed-card rejections; 795351 `action_resolve` crawler noise; "Multiple conceder team found" 9 events. Marker bumped.

- **2026-11-10 (deploy)** - Deployed **v261111-0340** (first deploy with the Studio smoke test, table 991879): #252904 Confirmed, #255758 and #255804 Waiting for deploy -> **Fixed** (template comment). Fresh release, recheck the Release breakdown next run. Status flip only, marker not bumped.

- **2026-11-10** - No Waiting-for-deploy rows. #255758 (Stitching II health) fixed on main by Victoria's call (CSV data), status not changed yet. #255804 -> **Confirmed** (agent test, banner from `getAllDatas`). #236519 -> **Works for me** (reporter no longer remembers details). #255447 (suggestion) -> **Acknowledged** ("We will mark the first player on the player panel"), added to TODO.md Low priority. Error log 7d: new 782785 "Operation is not allowed by the rules" (table 945794483, 1 user, 3 events): player clicked Alva's tableau ability `card_ability_3_3` during the end-of-turn demote prompt; expected rejection from the greyed-card fix, not stuck (used the ability 36 s later). No frontend errors. Marker bumped.

- **2026-11-08** - Open sweep. #236178 -> **Fixed** (improve undo works; "cannot be undone" warning live in v261108-0218). #235051 -> **Confirmed** (designer ruling, filtered moves gap). #252119 -> **Confirmed** (Victoria ruling, test `Campaign_Bug252119Test`). #236519, #236791 -> **Info needed**. #255447 (suggestion) already answered by Victoria. Error log: 757602 `action_resolve` is web-crawler GETs on old releases; 19387 iOS module-load noise. Marker bumped.

- **2026-11-08 (deploy)** - Deployed **v261108-1905**: #251068, #251630 Confirmed -> **Fixed** (template comment). Starsong TTurnEnd moved after upgrade (44246b1); designer agreement still second-hand (BGG 3785234). Status flip only, marker not bumped.
- **2026-11-07 (deploy)** - Deployed **v261108-0218**: #255238, #253727, #253962, #251077, #251305, #251864, #250666 Confirmed -> **Fixed** (template comment). No error-log recheck (fresh release); recheck Release breakdown next run. Status flip only, marker not bumped.
- **2026-11-07** - 5 new reports, no Waiting-for-deploy rows. #255176 -> **Duplicate** of #253990. #255238 -> **Confirmed** (agent, Boneyard + Marshing spawn strings shifted). #255184 -> **Not a bug** (Leather Purse was the active quest; its quest spawns 2 brutes on a trollkin kill). #255225 (Share Gold), #255224 (hero choice): not implemented, on TODO.md, "on our list" comment posted, then **Confirmed** (Victoria's call, known gap, no test). #251068 Open -> **Confirmed** (ruled 10-19, matches #251630). File compacted. Marker bumped.

- **2026-11-05** - #254830 English translation + **Confirmed**. #254408 reopened, then closed Fixed by Victoria (card art is English, only the tooltip is translatable). Marker bumped.
- **2026-11-04** - Deployed **v261105-0350**: #251284, #251620, #254408 -> Fixed. 8 reports Confirmed with pinning tests (#254509, #252904, #253990, #253727, #253962, #253550, #253223, #251077 reopened, #252286). #252103 -> Info needed.
- **2026-10-24** - v261020-0432 sweep: #236814, #245127, #251077 -> Fixed. 9 Confirmed. Not a bug: #236916, #251412. Works for me: #234817. #251273 Duplicate of #240269.
- Older runs (2026-08-16 .. 2026-10-19): in git history of this file.
