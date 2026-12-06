<?php

declare(strict_types=1);

require_once __DIR__ . "/CampaignBase.php";

/**
 * Integration tests for Bjorn's equipment cards.
 * Scripts full game turns using the harness GameDriver in-process.
 * Split from Campaign_BjornSoloTest for readability.
 */
class Campaign_BjornEquipTest extends CampaignBaseTest {
    private string $heroId;

    protected function setUp(): void {
        parent::setUp();
        $this->setupGame([1]); // Solo Bjorn
        $this->heroId = $this->game->getHeroTokenId($this->getActivePlayerColor());

        // Seed monster deck - need several simple cards (setup draws 1, each turn end draws 1)
        $this->seedDeck("deck_monster_yellow", [
            "card_monster_7", // Fiery Projectiles (Highlands, J,J,E)
            "card_monster_8", // Whirlwinds (Highlands, E,E,E,E,E)
            "card_monster_9", // Trending Monsters (Highlands, J,E,E,S,S)
            "card_monster_10", // Burnt Offerings
        ]);
        // Seed event deck with non-custom cards (Rest x2) to avoid Op_custom errors
        $this->seedDeck("deck_event_" . $this->getActivePlayerColor(), [
            "card_event_1_27_1", // Rest
            "card_event_1_27_2", // Rest
        ]);
        // Clear random event cards from hand to avoid flaky triggers
        $hand = $this->game->tokens->getTokensOfTypeInLocation("card_event", "hand_" . $this->getActivePlayerColor());
        foreach ($hand as $card) {
            $this->game->tokens->moveToken($card["key"], "limbo");
        }
        $this->clearMonstersFromMap();
    }

    // --- Home Sewn Cape (card_equip_1_24) ---

    public function testHomeSewnCapeGainsManaPerRuneRolled(): void {
        $cape = "card_equip_1_24";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($cape, "tableau_$color");

        $this->moveHeroOutOfGrimheim();
        // Place a goblin adjacent so the attack has a target.
        $this->spawnMonsterAdjacent("goblin");

        // Roll: 2 runes (3) + 1 hit (5)
        $this->seedRand([3, 3, 5]);
        $this->respond("actionAttack");

        // Cape's onRoll hook should have placed 2 green crystals on it.
        $crystals = $this->game->tokens->getTokensOfTypeInLocation("crystal_green", $cape);
        $this->assertCount(2, $crystals, "Home Sewn Cape should have 2 mana from 2 runes rolled");
    }

    // --- Black Arrows (card_equip_1_20) ---

    public function testBlackArrowsOnEnterSeeds3Arrows(): void {
        $blackArrows = "card_equip_1_20";
        $color = $this->getActivePlayerColor();

        // Card starts in supply - no yellow crystals on it
        $this->assertEquals(0, $this->countTokens("crystal_yellow", $blackArrows));

        // Gain equipment via Op_gainEquip - seeds deck so Black Arrows is on top, then run the op
        $this->seedDeck("deck_equip_$color", [$blackArrows]);
        $this->game->machine->push("gainEquip", $color);
        $this->game->machine->dispatchAll();
        $this->confirmGainEquip();

        // Card should now be on tableau with 3 yellow crystals (arrows)
        $this->assertEquals("tableau_$color", $this->tokenLocation($blackArrows));
        $this->assertEquals(3, $this->countTokens("crystal_yellow", $blackArrows));
    }

    public function testBlackArrowsSpendArrowAdds3Damage(): void {
        $blackArrows = "card_equip_1_20";
        $color = $this->getActivePlayerColor();
        $goblin = "monster_goblin_20";
        $heroHex = "hex_5_9";
        $goblinHex = "hex_5_8";

        // Gain equipment via Op_gainEquip - onEnter seeds 3 arrows. Pin the next card too: once
        // Black Arrows is taken, the new top of deck_equip becomes the active quest. Leave it random
        // and it can land on Leather Purse (killed(trollkin):2spawn(brute)), whose quest fires when
        // we kill the goblin (a trollkin) and queues an interactive spawn that desyncs this test.
        // Bone Bane Bow's quest does not react to kills, so it is inert here.
        $this->seedDeck("deck_equip_$color", [$blackArrows, "card_equip_1_16"]);
        $this->game->machine->push("gainEquip", $color);
        $this->game->machine->dispatchAll();
        $this->confirmGainEquip();
        $this->assertEquals(3, $this->countTokens("crystal_yellow", $blackArrows));

        // Place goblin adjacent to heroHex (Goblin has 2 health).
        $this->game->getMonster($goblin)->moveTo($goblinHex, "");

        // Rig the roll to all misses (face 1) so the base attack deals 0 damage - the goblin can
        // only die from the 3 guaranteed-hit dice that Black Arrows adds to THIS attack action.
        $this->seedRand([1, 1, 1]);

        // Action 1: Move hero from Grimheim to heroHex (adjacent to goblin)
        $this->respond($heroHex);

        // Action 2: Attack the goblin
        $this->respond($goblinHex);

        // TActionAttack trigger fires mid-attack (after the roll, before hits resolve) -
        // Black Arrows should be offered here so its +3 damage lands on this attack action.
        $this->assertValidTarget($blackArrows, "Black Arrows should be offered during the attack");

        // Use Black Arrows - spends 1 arrow, adds 3 damage dice to this attack
        $this->respond($blackArrows);
        $this->confirmCardEffect();

        // 1 arrow spent (2 remaining), and the 3 arrow hits killed the goblin (proving the damage
        // landed on this attack action, not after it resolved).
        $this->assertEquals(2, $this->countTokens("crystal_yellow", $blackArrows));
        $this->assertEquals("supply_monster", $this->tokenLocation($goblin), "Goblin should be killed by the 3 arrow hits");
    }

    public function testBlackArrowsNotOfferedWhenNoArrows(): void {
        $blackArrows = "card_equip_1_20";
        $color = $this->getActivePlayerColor();
        $goblin = "monster_goblin_20";
        $heroHex = "hex_5_9";
        $goblinHex = "hex_5_8";

        // Place Black Arrows on tableau with 0 arrows
        $this->game->tokens->moveToken($blackArrows, "tableau_$color");

        // Place goblin adjacent to heroHex
        $this->game->getMonster($goblin)->moveTo($goblinHex, "");

        // Action 1: Move hero to heroHex
        $this->respond($heroHex);

        // Action 2: Attack goblin
        $this->respond($goblinHex);

        // Black Arrows should NOT be offered - no arrows to spend
        $this->assertNotValidTarget($blackArrows, "Black Arrows should not be usable with 0 arrows");
    }

    // --- Helmet (card_equip_1_21) ---
    // r=spendDurab:preventDamage, on=TResolveHits, durability=3.
    // Reactively prevent 1 incoming damage at the cost of 1 durability (red crystal on the card).

    public function testHelmetPreventsOneIncomingDamageAtDurabilityCost(): void {
        $helmet = "card_equip_1_21";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($helmet, "tableau_$color");

        // Place Bjorn adjacent to a goblin so it will attack him on the monster turn.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $goblin = "monster_goblin_20";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->seedRand([5]); // goblin str=1 - one guaranteed hit

        // Burn both player actions → end of player turn → monster turn → goblin attacks Bjorn.
        $this->respond("actionPractice");
        $this->respond("actionFocus");

        $this->skipOp("turn");
        $this->skipOp("drawEvent");

        // TResolveHits fires before dealDamage resolves - Helmet offered as a useCard target.
        $this->assertOperation("useCard");
        $this->assertValidTarget($helmet);
        $this->respond($helmet);

        // 1 hit prevented → Bjorn takes 0 damage; Helmet absorbs 1 durability.
        $this->assertEquals(0, $this->countDamage($this->heroId));
        $this->assertEquals(1, $this->countDamage($helmet));
        // Helmet stays on tableau (durability 3, still has 2 uses left).
        $this->assertEquals("tableau_$color", $this->tokenLocation($helmet));
    }

    private function setupHelmetAndTunicVs(string $monster, array $rolls): array {
        $color = $this->getActivePlayerColor();
        $helmet = "card_equip_1_21";
        $tunic = "card_equip_1_23";
        $this->game->tokens->moveToken($helmet, "tableau_$color");
        $this->game->tokens->moveToken($tunic, "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $this->game->getMonster($monster)->moveTo("hex_7_8", "");
        $this->seedRand($rolls);

        $this->respond("actionPractice");
        $this->respond("actionFocus");
        $this->skipOp("turn");
        $this->skipOp("drawEvent");

        $this->assertOperation("useCard");
        $this->assertValidTarget($helmet);
        $this->assertValidTarget($tunic);
        $this->respond($helmet);
        return [$helmet, $tunic];
    }

    /** BGA #251305: no second prevention prompt once damage is fully prevented. */
    public function testNoPreventionPromptAfterDamageFullyPrevented(): void {
        [$helmet, $tunic] = $this->setupHelmetAndTunicVs("monster_goblin_20", [5]); // goblin str=1 - one hit

        $this->assertEquals(0, $this->countDamage($this->heroId));
        $this->assertNotEquals("useCard", $this->getOpArgs()["type"] ?? "");
        $this->assertEquals(1, $this->countDamage($helmet));
        $this->assertEquals(0, $this->countDamage($tunic));
    }

    /** BGA #251305: damage left after the first prevention card still chains to the next one. */
    public function testSecondPreventionCardOfferedWhileDamageRemains(): void {
        [$helmet, $tunic] = $this->setupHelmetAndTunicVs("monster_brute_1", [5, 5, 1]); // brute str=3 - two hits

        $this->assertOperation("useCard");
        $this->assertValidTarget($tunic);
        $this->respond($tunic);

        $this->assertNotEquals("useCard", $this->getOpArgs()["type"] ?? "");
        $this->assertEquals(0, $this->countDamage($this->heroId));
        $this->assertEquals(1, $this->countDamage($helmet));
        $this->assertEquals(1, $this->countDamage($tunic));
    }

    // --- Trollbane (card_equip_1_22) ---

    public function testTrollbaneOfferedWhenAttackingTrollkin(): void {
        $trollbane = "card_equip_1_22";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($trollbane, "tableau_$color");

        $this->moveHeroOutOfGrimheim();
        [$goblin] = $this->spawnMonsterAdjacent("goblin");
        $goblinHex = $this->tokenLocation($goblin);

        $this->seedRand([5, 5, 5]);
        $this->respond($goblinHex);

        // Hierarchical dispatch: Trigger::ActionAttack chains through Roll, so
        // Bjorn Hero I (on=Roll) and Trollbane (on=ActionAttack) share one
        // useCard prompt. Trollbane should be a valid target directly.
        $this->assertOperation("useCard");
        $this->assertValidTarget($trollbane, "Trollbane should be offered when attacking trollkin");
    }

    // --- Quiver (card_equip_1_18) ---
    // r=spendDurab:addDamage, on=TActionAttack, durability=3, strength=1.
    // Passive +1 strength; during an attack, spend 1 durability (red crystal on card)
    // → add 1 hit die to the attack.

    public function testQuiverAddsDamageDuringAttackAtDurabilityCost(): void {
        $quiver = "card_equip_1_18";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($quiver, "tableau_$color");

        // Place Bjorn out of Grimheim, brute (health=3) at range 2
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $brute = "monster_brute_1";
        $this->game->getMonster($brute)->moveTo("hex_5_9", "");

        // Seed all miss dice so base attack damage = 0; Quiver adds 1 guaranteed hit.
        // Strength = Bjorn I(2) + First Bow(1) + Quiver(1) = 4 → 4 dice rolled.
        $this->seedRand([1, 1, 1, 1]);
        $this->respond("hex_5_9");

        // TActionAttack + TRoll chain share one useCard prompt that lists both
        // Quiver and Bjorn Hero I as options - pick Quiver directly.
        $this->assertOperation("useCard");
        $this->assertValidTarget($quiver);
        $this->respond($quiver);
        // Quiver's addDamage auto-resolves; useCard re-queues offering Bjorn Hero I - dismiss it.
        $this->skipUseCard("card_hero_1_1");

        // 1 durability spent (1 red crystal on the card)
        $this->assertEquals(1, $this->countDamage($quiver));
        // Brute takes 1 damage (base=0 + addDamage 1)
        $this->assertEquals(1, $this->countDamage($brute));
        $this->assertEquals("hex_5_9", $this->tokenLocation($brute));
    }

    /** BGA #251305: only the prevention prompt is dropped - an attack prompt still re-queues while a card is playable, showing disabled cards too. */
    public function testAttackPromptRequeuedWithDisabledCard(): void {
        $quiver = "card_equip_1_18";
        $blackArrows = "card_equip_1_20"; // 0 arrows - shown but not playable
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($quiver, "tableau_$color");
        $this->game->tokens->moveToken($blackArrows, "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $this->game->getMonster("monster_brute_1")->moveTo("hex_5_9", "");
        $this->seedRand([1, 1, 1, 1]);
        $this->respond("hex_5_9");

        $this->assertOperation("useCard");
        $this->respond($quiver);

        $this->assertOperation("useCard");
        $this->assertNotValidTarget($blackArrows);
        $this->assertNotEquals(0, $this->getOpArgs()["info"][$blackArrows]["q"] ?? 0);
    }

    // --- Bone Bane Bow (card_equip_1_16) ---
    // r=counter(countRunes):dealDamage(adj_attack), on=TActionAttack, strength=3, range=2.
    // Main weapon. On attack: count runes rolled → deal that much damage to a
    // monster adjacent to the attack target hex.

    public function testBoneBaneBowDealsRuneCountDamageToAdjacentMonster(): void {
        $bow = "card_equip_1_16";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($bow, "tableau_$color");
        // Remove First Bow so Bone Bane Bow is the sole main weapon.
        $this->game->tokens->moveToken("card_equip_1_15", "limbo");

        // Bjorn at hex_7_9, primary target at hex_5_9 (range 2),
        // secondary (adjacent to primary) at hex_4_9.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $primary = "monster_brute_1"; // health=3, survives 1 damage
        $secondary = "monster_brute_2"; // health=3, survives 2 damage
        $this->game->getMonster($primary)->moveTo("hex_5_9", "");
        $this->game->getMonster($secondary)->moveTo("hex_4_9", "");

        // Seed 2 runes + 1 hit. Strength = Bjorn I(2) + Bone Bane Bow(3) = 5 dice.
        // 2 runes (3), 1 hit (5), 2 miss (1) → primary takes 1 damage, 2 runes count.
        $this->seedRand([3, 3, 5, 1, 1]);
        $this->respond("hex_5_9");

        // TActionAttack useCard prompt - pick Bone Bane Bow.
        $this->assertOperation("useCard");
        $this->assertValidTarget($bow);
        $this->respond($bow);
        // dealDamage(adj_attack) auto-resolves (one adjacent target),
        // then a chained useCard prompt offers Bjorn Hero I - dismiss it.
        $this->skipUseCard("card_hero_1_1");

        // Primary took 1 damage from attack roll; secondary took 2 (rune count) from bow.
        $this->assertEquals(1, $this->countDamage($primary));
        $this->assertEquals(2, $this->countDamage($secondary));
    }

    /**
     * The bow deals its rune damage while the TActionAttack prompt is still chaining, so a kill
     * it causes fires TMonsterKilled with the answered prompt's continuation still queued. That
     * is the state Card::promptUseCard keys on when deciding not to merge a later trigger into
     * an already-answered prompt (see Op_useCardTest). No shipped card is playable on
     * TMonsterKilled at that instant - c_nailed and c_sweep both need attack overkill, which
     * only exists after resolveHits - so this pins the state, not the merge.
     */
    public function testBoneBaneBowKillLeavesAnAnsweredPromptPending(): void {
        $bow = "card_equip_1_16";
        $color = $this->getActivePlayerColor();
        $this->clearHand($color);
        $this->clearEquipDecks();
        $this->game->tokens->moveToken($bow, "tableau_$color");
        $this->game->tokens->moveToken("card_equip_1_15", "limbo"); // leave Bone Bane Bow the sole main weapon
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $this->game->getMonster("monster_brute_1")->moveTo("hex_5_9", "");
        $this->game->getMonster("monster_brute_2")->moveTo("hex_4_9", "");

        $this->seedRand([3, 3, 3, 3, 5]); // 4 runes + 1 hit: the bow deals 4 to a 3-health brute
        $this->respond("hex_5_9");
        $this->assertOperation("useCard");
        $this->respond($bow);

        $this->assertEquals("supply_monster", $this->tokenLocation("monster_brute_2"), "bow killed the second brute");
        $pending = $this->game->machine->findOperation($color, "useCard");
        $this->assertNotNull($pending, "the TActionAttack prompt is still chaining after the kill");
        $this->assertEquals([$bow], $pending->getDataField("excluded", []), "it is the answered prompt's continuation");
        $this->assertEquals(["TActionAttack"], $pending->getDataField("on", []), "no shipped card prompts on the kill here");
    }

    // --- Home Sewn Cape (card_equip_1_24) spend branches ---
    // r=(spendUse:2spendMana:1move)/(on(TResolveHits):3spendMana:2preventDamage), on=custom.

    public function testHomeSewnCapeSpendManaToMove(): void {
        $cape = "card_equip_1_24";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($cape, "tableau_$color", 0);
        // Seed 2 mana on the cape (required to spend).
        $this->game->effect_moveCrystals($this->heroId, "green", 2, $cape, ["message" => ""]);

        // Place Bjorn outside Grimheim so move has somewhere to go.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");

        $this->assertValidTarget($cape);
        $this->respond($cape);

        // Two branches: choice_0 = 2spendMana:1move, choice_1 = 3spendMana:2preventDamage.
        // Only choice_0 is valid (2 mana available, no pending dealDamage for prevent).
        $this->assertValidTarget("choice_0");
        $this->assertNotValidTarget("choice_1");
        $this->respond("choice_0");

        // 1move sub-op prompts for destination hex.
        $this->respond("hex_6_9");

        $this->assertEquals(0, $this->countTokens("crystal_green", $cape));
        $this->assertEquals("hex_6_9", $this->tokenLocation($this->heroId));
    }

    public function testHomeSewnCapeSpendManaToPreventDamage(): void {
        $cape = "card_equip_1_24";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($cape, "tableau_$color");
        // Seed 3 mana on the cape (required for the prevent branch).
        $this->game->effect_moveCrystals($this->heroId, "green", 3, $cape, ["message" => ""]);

        // Place Bjorn adjacent to a goblin that will attack him on the monster turn.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $goblin = "monster_goblin_20";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $this->seedRand([5]); // goblin str=1, one hit

        // Burn two real actions → end of player turn → monster turn → goblin attacks Bjorn.
        $this->respond("actionPractice");
        $this->respond("actionFocus");

        $this->skipOp("turn"); // end turn → monster turn
        $this->skipOp("drawEvent");

        // Monster attack should now have a pending dealDamage → cape prevent branch is valid.

        $this->assertOperation("useCard");
        $this->assertValidTarget($cape);
        $this->respond($cape);

        $this->respond("choice_1");

        $this->assertEquals(0, $this->countTokens("crystal_green", $cape));
        $this->assertEquals(0, $this->countDamage($this->heroId));
    }

    // --- Throwing Axes (card_equip_1_17, two copies since BGA #259388) ---
    // quest_r=in(forest):spendAction(actionPractice):gainEquip, r=spendUse:spendDurab:3roll(adj), durability 2.

    private function completeThrowingAxesQuest(string $axes): void {
        $this->game->tokens->moveToken($this->heroId, "hex_5_11"); // forest
        $this->respond("completeQuest");
        $this->assertOperation("completeQuest");
        $this->assertValidTarget($axes);
        $this->respond($axes);
        $this->confirmGainEquip();
    }

    /** A new turn frees the practice action slot again. */
    private function resetActionSlots(): void {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("marker_{$color}_1", "aslot_{$color}_empty_1");
        $this->game->tokens->moveToken("marker_{$color}_2", "aslot_{$color}_empty_2");
    }

    /** One hit out of 3 dice; Bjorn Hero I's roll prompt is dismissed. */
    private function throwAxes(string $axes): void {
        $this->seedRand([5, 1, 1]);
        $this->respond($axes);
        $this->skipUseCard("card_hero_1_1");
    }

    public function testSecondThrowingAxesBecomesQuestAndCanBeGained(): void {
        $color = $this->getActivePlayerColor();
        $first = "card_equip_1_17_1";
        $second = "card_equip_1_17_2";
        $this->seedDeck("deck_equip_$color", [$first, $second, "card_equip_1_16"]);

        $this->completeThrowingAxesQuest($first);
        $this->assertEquals("tableau_$color", $this->tokenLocation($first));
        $this->assertEquals($second, $this->game->tokens->getTokenOnTop("deck_equip_$color")["key"], "second copy is the next quest");

        $this->resetActionSlots();
        $this->completeThrowingAxesQuest($second);

        $this->assertEquals("tableau_$color", $this->tokenLocation($second));
        $this->assertEquals("tableau_$color", $this->tokenLocation($first));
        $this->assertEquals("card_equip_1_16", $this->game->tokens->getTokenOnTop("deck_equip_$color")["key"]);
    }

    public function testBothThrowingAxesUsableOncePerTurnEach(): void {
        $color = $this->getActivePlayerColor();
        $first = "card_equip_1_17_1";
        $second = "card_equip_1_17_2";
        $this->game->tokens->moveToken($first, "tableau_$color");
        $this->game->tokens->moveToken($second, "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $brute = "monster_brute_1"; // health 3, survives both throws
        $this->game->getMonster($brute)->moveTo("hex_7_8", "");

        $this->assertValidTarget($first);
        $this->assertValidTarget($second);
        $this->throwAxes($first);
        $this->assertEquals(1, $this->countDamage($brute));

        $this->assertNotValidTarget($first, "used copy is not offered again this turn");
        $this->assertValidTarget($second, "the other copy is still usable");
        $this->assertEquals(1, $this->countDamage($first));
        $this->assertEquals(0, $this->countDamage($second));

        $this->throwAxes($second);

        $this->assertEquals(2, $this->countDamage($brute));
        $this->assertEquals(1, $this->countDamage($second));
        $this->assertNotValidTarget($first);
        $this->assertNotValidTarget($second);
    }

    /** Legacy id from tables started before BGA #259388: a single card_equip_1_17 with no copy index, on top of the equip deck. */
    private function seedLegacyThrowingAxes(): string {
        $legacy = "card_equip_1_17";
        $this->game->tokens->moveToken("card_equip_1_17_1", "limbo");
        $this->game->tokens->moveToken("card_equip_1_17_2", "limbo");
        $this->game->tokens->createToken($legacy, "limbo");
        $this->seedDeck("deck_equip_" . $this->getActivePlayerColor(), [$legacy, "card_equip_1_16"]);
        return $legacy;
    }

    /** Legacy id from tables started before BGA #259388. */
    public function testLegacyThrowingAxesQuestAndUse(): void {
        $color = $this->getActivePlayerColor();
        $legacy = $this->seedLegacyThrowingAxes();

        $this->completeThrowingAxesQuest($legacy);
        $this->assertEquals("tableau_$color", $this->tokenLocation($legacy));
        $this->assertEquals("card_equip_1_16", $this->game->tokens->getTokenOnTop("deck_equip_$color")["key"]);

        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $brute = "monster_brute_1";
        $this->game->getMonster($brute)->moveTo("hex_7_8", "");
        $this->throwAxes($legacy);
        $this->assertEquals(1, $this->countDamage($brute), "legacy axes roll against the adjacent brute");

        $this->assertEquals(1, $this->countDamage($legacy));
        $this->assertNotValidTarget($legacy);
    }

    public function testTrollbaneNotOfferedAgainstNonTrollkin(): void {
        $trollbane = "card_equip_1_22";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($trollbane, "tableau_$color");

        $this->moveHeroOutOfGrimheim();
        $this->spawnMonsterAdjacent("sprite");

        $this->seedRand([5, 5, 5]);
        $this->respond("actionAttack");

        $this->assertOperation("useCard");
        $this->assertNotValidTarget($trollbane, "Trollbane should not be usable against firehorde");
        $this->skipUseCard("card_hero_1_1");
    }
}
