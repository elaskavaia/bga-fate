<?php

declare(strict_types=1);

require_once __DIR__ . "/CampaignBase.php";

/**
 * Integration tests for Boldur's ability and hero cards.
 * Scripts full game turns using the harness GameDriver in-process.
 */
class Campaign_BoldurAbilityTest extends CampaignBaseTest {
    private string $heroId;

    protected function setUp(): void {
        parent::setUp();
        $this->setupGame([4]); // Solo Boldur
        $this->heroId = $this->game->getHeroTokenId($this->getActivePlayerColor());

        $this->clearMonstersFromMap();
        $this->clearHand($this->getActivePlayerColor());
    }

    // --- Beefy Berserker I (card_ability_4_9) ---
    // No r/on — passive: runes [RUNE] always count as hits when this hero attacks.
    // Hooked in Character::countHit: if attacker is a hero whose tableau holds 4_9 or 4_10,
    // a "rune" die result is treated as a hit.
    // Card also grants +1 strength (one extra die).

    public function testBeefyBerserkerICountsRunesAsHits(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_ability_4_9";
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        // strength tracker only recomputes on setup/turnEnd/upgrade — recalc to pick up the +1 die
        $this->game->getHero($color)->recalcTrackers();

        // Boldur I (3) + Boldur's First Pick (1) + Beefy Berserker I (1) = 5 dice.
        $this->assertEquals(5, $this->game->getHero($color)->getAttackStrength());

        // Boldur on plains outside Grimheim, troll (health=6) adjacent — survives the attack.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");

        // 2 runes (3) + 3 misses (1). Without the card, runes wouldn't count → 0 damage.
        // With Beefy Berserker I, both runes count as hits → 2 damage.
        $this->seedRand([3, 3, 1, 1, 1]);
        // Op_turn inlines attack-target hexes — pick the troll's hex directly.
        $this->respond("hex_7_8");

        $this->assertEquals(2, $this->countDamage($troll));
        $this->assertEquals("hex_7_8", $this->tokenLocation($troll));
        $this->assertEmpty($this->game->randQueue, "Strength should consume exactly 5 dice");
    }

    // --- Beefy Berserker II (card_ability_4_10) ---
    // Same passive rune-as-hit hook, but grants +3 strength instead of +1.

    public function testBeefyBerserkerIICountsRunesAsHits(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_ability_4_10";
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        $this->game->getHero($color)->recalcTrackers();

        // Boldur I (3) + Boldur's First Pick (1) + Beefy Berserker II (3) = 7 dice.
        $this->assertEquals(7, $this->game->getHero($color)->getAttackStrength());

        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");

        // 3 runes + 4 misses. Without the card runes wouldn't count → 0 damage.
        // With Beefy Berserker II all 3 runes count as hits → 3 damage (troll h=6 survives).
        $this->seedRand([3, 3, 3, 1, 1, 1, 1]);
        $this->respond("hex_7_8");

        $this->assertEquals(3, $this->countDamage($troll));
        $this->assertEquals("hex_7_8", $this->tokenLocation($troll));
        $this->assertEmpty($this->game->randQueue, "Strength should consume exactly 7 dice");
    }

    // --- Wrecking Ball I (card_ability_4_7) ---
    // r=nop, on=custom — the card makes Boldur move in step mode (Op_move step incentive),
    // which offers occupied hexes within the move budget as targets; picking one steps in and
    // dispatches Op_c_wrecking for the push. At the turn level an adjacent monster
    // hex is claimed by BOTH actionAttack and actionMove (Wrecking Ball move), so clicking it asks
    // via or-expression: choice_0 = actionMove (material order), choice_1 = actionAttack.
    // Designer rule clarifications: pendulum swap allowed (push displaced into the hex
    // Boldur came from); "character" includes heroes; cannot push out of Grimheim.

    /** Move Boldur to a plains hex outside Grimheim and arm the Wrecking Ball card. */
    private function placeWreckingBallI(string $hex = "hex_7_9"): void {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_ability_4_7", "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, $hex);
        $this->game->hexMap->invalidateOccupancy();
    }

    /** Click the occupied hex at the turn level, then pick "move" in the attack-or-move chooser. */
    private function wreckingMoveViaTurn(string $hex): void {
        $this->assertValidTarget($hex);
        $this->respond($hex);
        $this->assertValidTarget("choice_0", "ambiguous hex asks attack vs move");
        $this->respond("choice_0"); // actionMove -> the move op moves into the preset hex
    }

    public function testWreckingBallIMovesIntoAdjacentMonsterDealsDamageAndPushes(): void {
        $this->placeWreckingBallI();
        $goblin = "monster_goblin_1";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->game->hexMap->invalidateOccupancy();

        // Occupied adjacent hex is directly clickable (BGA #238475); attack also
        // claims it, so the or-chooser comes up first.
        $this->wreckingMoveViaTurn("hex_7_8");
        // Push phase — choose where the displaced goblin goes. Pick hex_6_8 (a non-came-from neighbor).
        $this->assertOperation("c_wrecking");
        $this->respond("hex_6_8");
        // Loop continues; end the action.
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_7_8", $this->tokenLocation($this->heroId), "Boldur ended on the monster hex");
        $this->assertEquals("hex_6_8", $this->tokenLocation($goblin), "Goblin pushed to hex_6_8");
        $this->assertEquals(1, $this->countDamage($goblin), "Wrecking Ball deals 1 damage to displaced character");
    }

    public function testWreckingBallIPendulumSwapsWithCameFromHex(): void {
        $this->placeWreckingBallI();
        $goblin = "monster_goblin_2";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->game->hexMap->invalidateOccupancy();

        $this->wreckingMoveViaTurn("hex_7_8");
        // Pendulum: push displaced goblin into the hex Boldur just came from.
        $this->respond("hex_7_9");
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_7_8", $this->tokenLocation($this->heroId), "Boldur ended on goblin's old hex");
        $this->assertEquals("hex_7_9", $this->tokenLocation($goblin), "Goblin swapped into Boldur's old hex");
        $this->assertEquals(1, $this->countDamage($goblin));
    }

    public function testWreckingBallIChainsMultipleHitsInOneAction(): void {
        // Boldur's move = 3. Use a troll (health=7) so it survives multiple hits.
        $this->placeWreckingBallI();
        $troll = "monster_troll_1";
        $bystander = "monster_goblin_4";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");
        $this->game->getMonster($bystander)->moveTo("hex_7_10", "");
        $this->game->hexMap->invalidateOccupancy();

        $this->wreckingMoveViaTurn("hex_7_8"); // move into the troll hex
        $this->respond("hex_7_9"); // pendulum-swap troll back to Boldur's start
        // Boldur on hex_7_8 now; hex_7_9 (occupied by troll) is a wrecking target mid-loop — no chooser.
        $this->respond("hex_7_9");
        $this->respond("hex_7_8"); // shove troll back to hex_7_8
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_7_9", $this->tokenLocation($this->heroId));
        $this->assertEquals("hex_7_8", $this->tokenLocation($troll));
        $this->assertEquals(2, $this->countDamage($troll), "Troll hit twice = 2 damage");
        $this->assertEquals(0, $this->countDamage($bystander), "Bystander never engaged");
    }

    /**
     * Regression (BGA #238475 / #235051 spirit): a monster 2 hexes away is still reachable
     * in one move action — the occupied hex is offered at the turn level and clicking it
     * auto-routes (walk adjacent, then move in), like the old card-click pendulum did.
     */
    public function testWreckingBallIMovesIntoDistantMonsterWithAutoRoute(): void {
        $this->placeWreckingBallI();
        $goblin = "monster_goblin_3";
        // Boldur at hex_7_9 (set by placeWreckingBallI); goblin at hex_7_7 — distance 2.
        $this->game->getMonster($goblin)->moveTo("hex_7_7", "");
        $this->game->hexMap->invalidateOccupancy();

        // Out of attack range (melee), so no chooser: the click goes straight to the move.
        $this->assertValidTarget("hex_7_7", "distant occupied hex is offered at the turn level");
        $this->respond("hex_7_7");
        // Push phase — pendulum the goblin into the hex Boldur just came from.
        $this->assertOperation("c_wrecking");
        $this->respond("hex_7_8");
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_7_7", $this->tokenLocation($this->heroId), "Boldur walked and moved in");
        $this->assertEquals("hex_7_8", $this->tokenLocation($goblin), "Goblin pushed to the approach hex");
        $this->assertEquals(1, $this->countDamage($goblin));
    }

    public function testMoveWithoutWreckingSpendsActionAndLeavesMonsterAlone(): void {
        $this->placeWreckingBallI();
        $goblin = "monster_goblin_5";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->game->hexMap->invalidateOccupancy();

        // Moving into the occupied hex is optional: step to a free hex and end the move.
        $this->respond("hex_7_10");
        $this->assertValidTarget("endOfMove");
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_7_10", $this->tokenLocation($this->heroId), "Boldur took the plain step");
        $this->assertEquals("hex_7_8", $this->tokenLocation($goblin), "Goblin not displaced");
        $this->assertEquals(0, $this->countDamage($goblin));
        // Move action consumed (the marker is placed by actionMove itself via the spend flag).
        $hero = $this->game->getHero($this->getActivePlayerColor());
        $this->assertContains("actionMove", $hero->getActionsTaken());
    }

    /** BGA #257127: a monster pushed into Grimheim takes the 1 damage, then enters Grimheim (removed, town piece lost). */
    public function testWreckingBallIPushesIntoGrimheim(): void {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_ability_4_7", "tableau_$color");
        // Park Boldur at hex_8_7; goblin at hex_8_8 adjacent. After moving in, Boldur on hex_8_8
        // whose neighbours include Grimheim hexes hex_8_9 and hex_9_8.
        $this->game->tokens->moveToken($this->heroId, "hex_8_7");
        $goblin = "monster_goblin_6";
        $this->game->getMonster($goblin)->moveTo("hex_8_8", "");
        $this->game->hexMap->invalidateOccupancy();

        $housesBefore = $this->countTokens("house", "hex%");

        $this->wreckingMoveViaTurn("hex_8_8");
        $this->assertValidTarget("hex_8_9");
        $this->respond("hex_8_9");
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_8_8", $this->tokenLocation($this->heroId));
        $this->assertEquals("supply_monster", $this->tokenLocation($goblin), "goblin entered Grimheim and went home");
        $this->assertEquals($housesBefore - 1, $this->countTokens("house", "hex%"), "monster entering Grimheim destroys a town piece");
    }

    /** BGA #240644: a hero pushed by Wrecking Ball enters the area, so Embla's Raven's Claw ticks on a forest. */
    public function testWreckingBallPushingHeroIntoForestTicksTheirStepQuest(): void {
        $this->rebuildGame();
        $this->setupGame([4, 3]); // Boldur, Embla
        $this->clearMonstersFromMap();
        $embla = "hero_3";
        $emblaColor = $this->game->getHeroOwner($embla);
        $ravensClaw = "card_equip_3_22";
        $this->seedDeck("deck_equip_$emblaColor", [$ravensClaw, "card_equip_3_16"]);
        $forestHex = "hex_10_4";
        $this->game->tokens->moveToken($this->heroId, "hex_10_3");
        $this->game->tokens->moveToken($embla, "hex_10_3");
        $this->game->hexMap->invalidateOccupancy();

        $this->game->machine->push("c_wrecking", $this->getActivePlayerColor(), ["displaced" => $embla]);
        $this->game->machine->dispatchAll();
        $this->respond($forestHex);

        $this->assertEquals($forestHex, $this->tokenLocation($embla));
        $this->assertEquals(1, $this->countTokens("crystal_red", $ravensClaw), "push into forest counts toward Raven's Claw");
    }

    /**
     * BGA #240644: the pushed teammate's step trigger and quest resolve on their own, so they must not
     * hand the turn to Embla or put an undo barrier on Boldur's Wrecking Ball move.
     */
    public function testWreckingBallPushingTeammateKeepsBoldurActiveAndUndoable(): void {
        $this->rebuildGame();
        $this->setupGame([4, 3]); // Boldur, Embla
        $this->clearMonstersFromMap();
        $boldurPlayerId = (int) $this->game->getActivePlayerId();
        $this->game->_setCurrentPlayerId($boldurPlayerId);
        $embla = "hero_3";
        $ravensClaw = "card_equip_3_22";
        $this->seedDeck("deck_equip_" . $this->game->getHeroOwner($embla), [$ravensClaw, "card_equip_3_16"]);
        $this->game->tokens->moveToken("card_ability_4_7", "tableau_" . $this->getActivePlayerColor());
        $boldurStart = "hex_11_3";
        $emblaStart = "hex_10_3";
        $forestHex = "hex_10_4";
        $this->game->tokens->moveToken($this->heroId, $boldurStart);
        $this->game->tokens->moveToken($embla, $emblaStart);
        $this->game->hexMap->invalidateOccupancy();
        // Re-arm the turn-start barrier on the seeded board
        $this->game->customUndoSavepoint($boldurPlayerId, 1);
        $this->game->sendNotifications();

        $this->respond($emblaStart);
        $this->assertOperation("c_wrecking");
        $this->respond($forestHex);

        $this->assertEquals($forestHex, $this->tokenLocation($embla));
        $this->assertEquals(1, $this->countTokens("crystal_red", $ravensClaw), "Embla's quest ticked");
        $this->assertEquals($boldurPlayerId, (int) $this->game->getActivePlayerId(), "Boldur keeps the turn");

        $this->driver->runStep("action_undo", ["move_id" => 0]);

        $this->assertEquals($boldurStart, $this->tokenLocation($this->heroId), "undo reaches Boldur's turn start");
        $this->assertEquals($emblaStart, $this->tokenLocation($embla));
        $this->assertEquals(0, $this->countTokens("crystal_red", $ravensClaw));
    }

    public function testAmbiguousHexChoosingAttackRollsDice(): void {
        // The other side of the chooser: choice_1 = actionAttack performs a normal attack
        // and spends the attack action, not the move.
        $this->placeWreckingBallI();
        $goblin = "monster_goblin_1";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->game->hexMap->invalidateOccupancy();

        // Boldur I (3) + First Pick (1) = 4 dice; 1 hit + 3 misses kills the goblin (h=1).
        $this->seedRand([5, 1, 1, 1]);
        $this->respond("hex_7_8");
        $this->assertValidTarget("choice_1");
        $this->respond("choice_1");

        $this->assertEmpty($this->game->randQueue, "attack rolled its 4 dice");
        $hero = $this->game->getHero($this->getActivePlayerColor());
        $this->assertContains("actionAttack", $hero->getActionsTaken(), "attack action spent");
        $this->assertNotContains("actionMove", $hero->getActionsTaken(), "move action untouched");
    }

    /** Boldur on plains 2 steps south of Temple Ruins (hex_12_4), Seek Shelter played with Wrecking Ball I. */
    private function playSeekShelterWithWreckingBall(string $hex = "hex_12_6"): void {
        $color = $this->getActivePlayerColor();
        $this->placeWreckingBallI($hex);
        $seekShelter = "card_event_4_37_1";
        $this->seedHand($seekShelter, $color);
        $this->respond($seekShelter);
        $this->confirmCardEffect();
    }

    /** BGA #235051: Seek Shelter may push a character off a plain hex on the way, as long as the move ends in a location. */
    public function testWreckingBallOnSeekShelterPushesOnTheWayIntoLocation(): void {
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_12_5", "");
        $this->playSeekShelterWithWreckingBall();

        $this->assertValidTarget("hex_12_5", "occupied plain hex on the way to Temple Ruins");
        $this->respond("hex_12_5");
        $this->assertOperation("c_wrecking");
        $this->respond("hex_13_5");
        // No "End Move" on the plain hex, so the single step left into Temple Ruins resolves on its own.
        $this->assertEquals("hex_12_4", $this->tokenLocation($this->heroId), "Boldur ended in Temple Ruins");
        $this->assertEquals("hex_13_5", $this->tokenLocation($troll));
        $this->assertEquals(1, $this->countDamage($troll));
        $this->assertEquals(0, $this->game->getHero($this->getActivePlayerColor())->getNumberOfMoves());
    }

    /**
     * BGA #235051: a step (free or occupied) that leaves no location within the remaining move is not
     * offered; an occupied location hex is, and so is a free hex from which Boldur can push into it.
     */
    public function testWreckingBallOnSeekShelterSkipsDeadEndHexes(): void {
        $this->game->getMonster("monster_troll_1")->moveTo("hex_12_7", "");
        $this->game->getMonster("monster_troll_2")->moveTo("hex_12_4", "");
        $this->playSeekShelterWithWreckingBall();

        $this->assertValidTarget("hex_12_4", "occupied Temple Ruins hex");
        $this->assertValidTarget("hex_12_5");
        $this->assertNotValidTarget("hex_12_7", "occupied hex 3 steps from any location");
        $this->assertNotValidTarget("hex_13_6", "free hex 2 steps from any location");
    }

    /** BGA #235051 review: Boldur's own hex is never a Wrecking Ball target, in a normal move or in Seek Shelter. */
    public function testWreckingBallNeverTargetsBoldursOwnHex(): void {
        $this->placeWreckingBallI();
        $this->assertNotValidTarget("hex_7_9", "action move");

        $this->playSeekShelterWithWreckingBall("hex_12_4");
        $this->assertNotValidTarget("hex_12_4", "Seek Shelter standing in Temple Ruins");
    }

    // --- Wrecking Ball II (card_ability_4_8) ---
    // Same move-in/push behaviour as I, plus passive +1 move (Hero::calcBaseMove).

    public function testWreckingBallIIGrantsPassivePlusOneMove(): void {
        $color = $this->getActivePlayerColor();
        $hero = $this->game->getHero($color);

        // Boldur's base move is 3.
        $this->assertEquals(3, $hero->getNumberOfMoves(), "Baseline Boldur move = 3");

        // Place Wrecking Ball II on tableau and recompute trackers.
        $this->game->tokens->moveToken("card_ability_4_8", "tableau_$color");
        $hero->recalcTrackers();

        $this->assertEquals(4, $hero->getNumberOfMoves(), "Wrecking Ball II grants passive +1 move");
    }

    public function testWreckingBallIIMovesIntoOccupiedLikeLevelI(): void {
        // Level II shares the mechanic; verify the occupied hex works as a move target.
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_ability_4_8", "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $goblin = "monster_goblin_7";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->game->hexMap->invalidateOccupancy();

        $this->wreckingMoveViaTurn("hex_7_8");
        $this->respond("hex_6_8");
        $this->respond("endOfMove");
        $this->skipIfOp("drawEvent");

        $this->assertEquals("hex_7_8", $this->tokenLocation($this->heroId));
        $this->assertEquals("hex_6_8", $this->tokenLocation($goblin));
        $this->assertEquals(1, $this->countDamage($goblin));
    }

    // --- Rapid Strike II (card_ability_4_4) ---
    // r=2spendMana:actionAttack — pay 2 mana to perform an attack action.
    // Unlike Rapid Strike I (which has spendUse), II has no spendUse and may be
    // activated multiple times per turn — that's the distinguishing feature.

    public function testRapidStrikeIIPerformsAttackTwiceInOneTurn(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_ability_4_4";
        // Heroes start at Level I — move Rapid Strike II onto the tableau manually.
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        // Seed 4 mana on the card so we can pay 2+2 (two activations in one turn).
        $this->game->effect_moveCrystals($this->heroId, "green", 4, $cardId, ["message" => ""]);

        // Park Boldur outside Grimheim with a beefy troll (h=6) adjacent so it survives both attacks.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");

        // Boldur I (3) + Boldur's First Pick (1) = 4 dice per attack. Two activations = 8 dice.
        // Seed 1 hit + 3 misses per activation → 1 damage each, 2 total (troll h=6 survives).
        $this->seedRand([5, 1, 1, 1, 5, 1, 1, 1]);

        // First activation: respond(cardId) pays 2 mana and auto-runs actionAttack
        // (single adjacent monster → target inlined into the turn op, no second prompt).
        $this->assertValidTarget($cardId);
        $this->respond($cardId);
        $this->assertEquals(1, $this->countDamage($troll), "First Rapid Strike II attack deals 1 damage");
        $this->assertEquals(2, $this->countTokens("crystal_green", $cardId), "2 of 4 mana spent");

        // Second activation in the same turn — proves "may be used several times per turn"
        // (no spendUse in r → no per-turn lockout, unlike Rapid Strike I).
        $this->assertValidTarget($cardId);
        $this->respond($cardId);
        $this->assertEquals(2, $this->countDamage($troll), "Second Rapid Strike II attack deals another 1 damage");
        $this->assertEquals(0, $this->countTokens("crystal_green", $cardId), "All 4 mana spent");
        $this->assertEquals("hex_7_8", $this->tokenLocation($troll), "Troll still alive after 2 damage");
        $this->assertEmpty($this->game->randQueue, "Exactly 8 dice rolled (4 per attack x 2 attacks)");
    }

    // --- Boldur Hero I (card_hero_4_1) ---
    // No r/on — passive: "Armor. (Always prevents 1 damage)".
    // Implemented in Hero::getArmor() returning 1 for heroNum===4. Op_resolveHits
    // calls Character::applyArmor before queueing dealDamage so total incoming
    // hits are reduced by 1 (floor 0). Driven via direct monsterAttack op to
    // isolate the armor pipeline from monsterAttackAll's defender grouping.

    private function runMonsterAttack(string $monsterId, string $heroHex): void {
        $this->game->hexMap->invalidateOccupancy();
        $op = $this->game->machine->instantiateOperation("monsterAttack", null, [
            "char" => $monsterId,
            "target" => $heroHex,
        ]);
        $op->resolve();
        $this->game->machine->dispatchAll();
    }

    public function testBoldurHeroIArmorAbsorbsOneDamagePerAttack(): void {
        $this->assertEquals(1, $this->game->getHero($this->getActivePlayerColor())->getArmor(), "Boldur has armor=1");
        // Brute (str=3) adjacent. Seed 2 hits + 1 miss → 2 hits, armor → 1 damage.
        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        $brute = "monster_brute_1";
        $this->game->getMonster($brute)->moveTo("hex_7_8", "");

        $damageBefore = $this->countDamage($this->heroId);
        $this->seedRand([5, 5, 1]);

        $this->runMonsterAttack($brute, $boldurHex);

        $this->assertEquals(
            $damageBefore + 1,
            $this->countDamage($this->heroId),
            "Boldur takes 2 hits - 1 armor = 1 damage"
        );
    }

    public function testBoldurHeroIArmorAbsorbsSingleHitToZero(): void {
        // Goblin (str=1) adjacent → 1 die. Seed 1 hit → armor absorbs fully → 0 damage.
        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        $goblin = "monster_goblin_1";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");

        $damageBefore = $this->countDamage($this->heroId);
        $this->seedRand([5]);

        $this->runMonsterAttack($goblin, $boldurHex);

        $this->assertEquals(
            $damageBefore,
            $this->countDamage($this->heroId),
            "Single hit fully absorbed by armor"
        );
    }

    // --- Dreadnought II (card_ability_4_12) ---
    // Passive: "Each adjacent monster that attacks you is dealt 1 damage after its attack."
    // Hardcoded in Op_monsterAttack: queues a 1dealDamage targeting the attacker's hex
    // after the roll, gated on (defender has card_ability_4_12) AND (attacker adjacent).

    public function testDreadnoughtIIDeals1DamageToAdjacentAttacker(): void {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_ability_4_12", "tableau_$color");

        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        $brute = "monster_brute_1";
        $bruteHex = "hex_7_8";
        $this->game->getMonster($brute)->moveTo($bruteHex, "");

        // Brute str=3 → 3 dice. Seed all hits (Boldur takes 3 - 1 armor = 2 dmg).
        $this->seedRand([5, 5, 5]);
        $this->runMonsterAttack($brute, $boldurHex);

        $this->assertEquals(1, $this->countDamage($brute), "Dreadnought II reflects 1 damage to the brute");
    }

    public function testDreadnoughtIIDoesNotReflectFromNonAdjacentAttacker(): void {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_ability_4_12", "tableau_$color");

        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        // Wisp = ranged (range 2). Place 2 hexes away so it can attack but isn't adjacent.
        $wisp = "monster_wisp_1";
        $wispHex = "hex_7_7";
        $this->game->getMonster($wisp)->moveTo($wispHex, "");

        $this->seedRand([5, 5, 5]);
        $this->runMonsterAttack($wisp, $boldurHex);

        $this->assertEquals(0, $this->countDamage($wisp), "Ranged (non-adjacent) attacker is not reflected");
    }

    public function testNoReflectWithoutDreadnoughtIIOnTableau(): void {
        // Sanity check: same setup as the positive test, minus the card → no reflect.
        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        $brute = "monster_brute_1";
        $this->game->getMonster($brute)->moveTo("hex_7_8", "");

        $this->seedRand([5, 5, 5]);
        $this->runMonsterAttack($brute, $boldurHex);

        $this->assertEquals(0, $this->countDamage($brute), "Without the card, attacker takes no reflect damage");
    }

    /**
     * Pins down DESIGN.md open question #6 for Dreadnought II: the reflect resolves
     * as part of the same attack, so it still fires even when the attack itself
     * knocks Boldur out. Same assumption we apply to Embla's Riposte.
     */
    public function testDreadnoughtIIReflectsEvenWhenBoldurKnockedOut(): void {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_ability_4_12", "tableau_$color");
        $boldur = $this->game->getHero($color);
        $boldur->recalcTrackers();

        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        $brute = "monster_brute_1";
        $this->game->getMonster($brute)->moveTo("hex_7_8", "");

        // Pre-damage so the incoming 2 damage (3 hits - 1 armor) takes Boldur to 0.
        $preDmg = $boldur->getEffectiveHealth() - 2;
        $this->game->effect_moveCrystals($this->heroId, "red", $preDmg, $this->heroId, ["message" => ""]);

        $this->seedRand([5, 5, 5]);
        $this->runMonsterAttack($brute, $boldurHex);

        $this->assertEquals(1, $this->countDamage($brute), "Reflect still fires even when the attack KOs Boldur");
    }

    // --- Fortified I (card_ability_4_13) ---
    // r=spendUse:1heal(self) — flip card as used, then heal 1 damage from Boldur.

    public function testFortifiedIResolveHealsBoldurAndMarksUsed(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_ability_4_13";
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        $this->game->effect_moveCrystals($this->heroId, "red", 2, $this->heroId, ["message" => ""]);
        $this->assertEquals(2, $this->countDamage($this->heroId));

        $this->assertValidTarget($cardId);
        $this->respond($cardId);
        $this->confirmCardEffect();

        $this->assertEquals(1, $this->countDamage($this->heroId), "Fortified I should heal 1 damage from Boldur");
        $this->assertEquals(1, $this->game->tokens->getTokenState($cardId), "card should be marked used (state=1)");
    }

    // --- Fortified II (card_ability_4_14) ---
    // Same active effect as Fortified I (r=spendUse:1heal(self)) but with passive
    // stat bonuses: strength=+1, health=+2.

    public function testFortifiedIIHealsAndGrantsPassiveStatBonuses(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_ability_4_14";
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        $hero = $this->game->getHero($color);
        $hero->recalcTrackers();

        // Passive stats: Boldur Hero I (3) + First Pick (1) + Fortified II (1) = 5 dice.
        $this->assertEquals(5, $hero->getAttackStrength(), "Fortified II grants +1 strength");
        // Health: Boldur Hero I (6) + Fortified II (2) = 8 max.
        $this->assertEquals(8, $hero->getMaxHealth(), "Fortified II grants +2 health");

        // Active effect: spendUse:1heal(self) — heal 1 damage and mark card used.
        $this->game->effect_moveCrystals($this->heroId, "red", 2, $this->heroId, ["message" => ""]);
        $this->assertEquals(2, $this->countDamage($this->heroId));

        $this->assertValidTarget($cardId);
        $this->respond($cardId);
        $this->confirmCardEffect();

        $this->assertEquals(1, $this->countDamage($this->heroId), "Fortified II should heal 1 damage from Boldur");
        $this->assertEquals(1, $this->game->tokens->getTokenState($cardId), "card should be marked used (state=1)");
    }

    // --- Boldur Hero II (card_hero_4_2) ---
    // r=empty, on=empty → passive stat-bearing card. strength=5, health=7.
    // Effect text "Armor. (Always prevents 1 damage)" is delivered by Hero::getArmor (hno==4 → 1),
    // shared with Hero I.

    public function testBoldurHeroIIRaisesStrengthAndHealthKeepsArmor(): void {
        $color = $this->getActivePlayerColor();
        // Swap Hero I out for Hero II (setup places card_hero_4_1).
        $this->game->tokens->moveToken("card_hero_4_1", "limbo");
        $this->game->tokens->moveToken("card_hero_4_2", "tableau_$color");
        $this->game->getHero($color)->recalcTrackers();

        $hero = $this->game->getHero($color);
        // Strength = 5 (Hero II) + 1 (Boldur's First Pick in starter tableau).
        $this->assertEquals(6, $hero->getAttackStrength(), "Hero II + First Pick strength");
        $this->assertEquals(7, $hero->getMaxHealth(), "Hero II health");
        $this->assertEquals(1, $hero->getArmor(), "Boldur retains armor=1 with Hero II");
    }
}
