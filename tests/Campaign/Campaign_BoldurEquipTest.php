<?php

declare(strict_types=1);

require_once __DIR__ . "/CampaignBase.php";

/**
 * Integration tests for Boldur's equipment cards.
 * Scripts full game turns using the harness GameDriver in-process.
 */
class Campaign_BoldurEquipTest extends CampaignBaseTest {
    private string $heroId;

    protected function setUp(): void {
        parent::setUp();
        $this->setupGame([4]); // Solo Boldur
        $this->heroId = $this->game->getHeroTokenId($this->getActivePlayerColor());

        $this->clearMonstersFromMap();
        $this->clearHand($this->getActivePlayerColor());
    }

    // --- Boldur's First Pick (card_equip_4_15) ---
    // Passive starting Main Weapon: +1 strength, mw=1. No r, no on. Auto-placed on the
    // tableau during setup. Test (a) it contributes to base strength out of the gate,
    // and (b) gaining another Main Weapon displaces it to limbo.

    public function testFirstPickIsOnTableauAndContributesOneStrengthAtSetup(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_equip_4_15";

        $this->assertEquals("tableau_$color", $this->tokenLocation($cardId), "First Pick auto-placed on tableau at setup");
        // Boldur I (3) + First Pick (1) = 4 base strength.
        $this->assertEquals(4, $this->game->getHero($color)->getAttackStrength());
    }

    public function testFirstPickIsDisplacedWhenGainingAnotherMainWeapon(): void {
        $color = $this->getActivePlayerColor();
        $firstPick = "card_equip_4_15";
        $eitri = "card_equip_4_22"; // Also mw=1.

        $this->assertEquals("tableau_$color", $this->tokenLocation($firstPick));
        $this->game->machine->push("gainEquip", $color, ["target" => $eitri]);
        $this->game->machine->dispatchAll();

        $this->confirmGainEquip();
        $this->assertEquals("tableau_$color", $this->tokenLocation($eitri), "Eitri's Pick lands on tableau");
        $this->assertEquals("limbo", $this->tokenLocation($firstPick), "First Pick displaced to limbo");
    }

    // --- Dvalin's Pick (card_equip_4_20) ---
    // r=spendAction(actionAttack):gainXp,gainMana,drawEvent — spend attack action for 1 XP, 1 mana, 1 card.

    public function testDvalinsPickSpendsAttackActionForXpManaAndCardDraw(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_equip_4_20";
        $this->game->tokens->moveToken($cardId, "tableau_$color");

        // Boldur's Rapid Strike I (mana=1) is the sole mana-holding card → gainMana auto-resolves onto it.
        $manaCard = "card_ability_4_3";
        $manaBefore = $this->countTokens("crystal_green", $manaCard);

        // Seed one event card so drawEvent has something to pull.
        $drawnCard = "card_event_4_35_1"; // Dodge
        $this->seedDeck("deck_event_$color", [$drawnCard]);

        $xpBefore = $this->countXp();

        $this->assertValidTarget($cardId);
        $this->respond($cardId);
        $this->confirmCardEffect(); // spendAction(actionAttack) confirm

        // Attack action slot consumed — can't re-take it this turn.
        $hero = $this->game->getHero($color);
        $this->assertContains("actionAttack", $hero->getActionsTaken());
        // Resources gained.
        $this->assertEquals($xpBefore + 1, $this->countXp());
        $this->assertEquals($manaBefore + 1, $this->countTokens("crystal_green", $manaCard));
        // Event drawn into hand.
        $this->assertEquals("hand_$color", $this->tokenLocation($drawnCard));
    }

    // --- Dwarf Pick (card_equip_4_25) ---
    // Passive +1 strength, no r, no on. Pure stat boost.
    // Base Boldur I = 3 + Boldur's First Pick(1) = 4 → with Dwarf Pick = 5 dice.

    public function testDwarfPickAddsOneStrengthDie(): void {
        $cardId = "card_equip_4_25";
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        // Recompute strength tracker — calcBaseStrength only runs on setup/turnEnd/upgrade.
        $this->game->getHero($color)->recalcTrackers();

        $this->assertEquals(5, $this->game->getHero($color)->getAttackStrength());

        // Boldur outside Grimheim, troll (health=6) adjacent — survives 5 hits.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");

        // Seed exactly 5 dice — confirms Dwarf Pick added the 5th die.
        $this->seedRand([5, 5, 5, 5, 5]);
        $this->respond("hex_7_8");

        // Troll took 5 damage (survives, health=6).
        $this->assertEquals(5, $this->countDamage($troll));
        $this->assertEquals("hex_7_8", $this->tokenLocation($troll));
        // Rand queue exhausted — confirms exactly 5 dice were rolled.
        $this->assertEmpty($this->game->randQueue, "Strength should consume exactly 5 dice");
    }

    // --- Orebiter (card_equip_4_19) ---
    // No r/on — Op_actionAttack scans for Orebiter on tableau and adds it to the attack
    // target list. Picking the card dispatches to Op_c_orebiter, which prompts for an
    // adjacent mountain hex, places monster_goldvein there, and runs the standard pipeline
    // (roll → resolveHits → dealDamage). GoldVein converts each damage point into 1 XP and
    // despawns. Full pipeline keeps amplifying cards (Berserk, Quiver) reactive.

    public function testOrebiterMinesGoldFromAdjacentMountain(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_equip_4_19";
        $this->game->tokens->moveToken($cardId, "tableau_$color");

        // Boldur on hex_5_8 (forest) — adjacent mountain at hex_5_7.
        $this->game->tokens->moveToken($this->heroId, "hex_5_8");

        $xpBefore = $this->countXp();

        // Boldur I(3) + Boldur's First Pick(1) = 4 dice. Seed 3 hits, 1 miss → 3 XP.
        $this->seedRand([5, 5, 5, 1]);

        // No monsters in range → Op_actionAttack auto-resolves on the sole target (the
        // Orebiter card), then prompts for the mountain hex via Op_c_orebiter.
        $this->respond("actionAttack");
        $this->respond("hex_5_7"); // pick mountain hex

        $this->assertEquals($xpBefore + 3, $this->countXp());
        // Vein returned to supply after the attack regardless of hits.
        $this->assertEquals("supply_monster", $this->tokenLocation("monster_goldvein"));
        // Attack action slot consumed.
        $this->assertContains("actionAttack", $this->game->getHero($color)->getActionsTaken());
    }

    public function testOrebiterAwardsZeroXpOnFullMiss(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_equip_4_19";
        $this->game->tokens->moveToken($cardId, "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, "hex_5_8");

        $xpBefore = $this->countXp();

        // 4 dice all missing.
        $this->seedRand([1, 1, 1, 1]);

        $this->respond("actionAttack");
        $this->respond("hex_5_7");

        $this->assertEquals($xpBefore, $this->countXp());
        // Even on a full miss, the gold vein despawns (zero-hit dealDamage still fires).
        $this->assertEquals("supply_monster", $this->tokenLocation("monster_goldvein"));
    }

    // --- Smiterbiter (card_equip_4_21) ---
    // r=c_smiter, on=TActionAttack — useCard prompt to spend stored reds for added damage.
    // Storage path is passive and lives in the damage pipeline: a kill's overkill is held on
    // the card as yellow, a sweep takes back what it deals, and Op_endOfAttack commits what
    // is left to red (max 3). Excess is the remainder after the sweep, not a parallel claim
    // on it (FORUM.md designer ruling).

    private const SMITERBITER = "card_equip_4_21";
    private const SWEEPING_STRIKE = "card_ability_4_5";

    /** Only 1 Main Weapon (RULES.md:211), so Smiterbiter replaces First Pick. */
    private function equipSmiterbiter(): string {
        $color = $this->getActivePlayerColor();
        $this->game->tokens->moveToken("card_equip_4_15", "limbo");
        $this->game->tokens->moveToken(self::SMITERBITER, "tableau_$color");
        // calcBaseStrength only runs at setup/turnEnd/upgrade
        $this->game->getHero($color)->recalcTrackers();
        return $color;
    }

    /** BGA #246556: the printed card is +3, the CSV had 1. */
    public function testSmiterbiterGrantsThreeStrength(): void {
        $color = $this->equipSmiterbiter();
        $this->game->tokens->moveToken("card_equip_4_25", "tableau_$color");
        $hero = $this->game->getHero($color);
        $hero->recalcTrackers();

        // Hero I 3 + Smiterbiter 3 + Dwarf Pick 1
        $this->assertEquals(7, $hero->calcBaseStrength());
        $this->assertEquals(7, $hero->getAttackStrength());
    }

    /** BGA #250666: a free-action roll queues a cleanup endOfAttack, which must not open the excess pool. */
    public function testSmiterbiterIgnoresOverkillFromFreeActionRoll(): void {
        $color = $this->equipSmiterbiter();
        $this->game->tokens->moveToken("card_equip_1_17_1", "tableau_$color"); // Throwing Axes, 3roll(adj)
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $this->game->getMonster("monster_goblin_1")->moveTo("hex_7_8", "");

        $this->seedRand([5, 5, 5]);
        $this->respond("card_equip_1_17_1");

        $this->assertEquals("supply_monster", $this->tokenLocation("monster_goblin_1"));
        $this->assertEquals(0, $this->countPending());
        $this->assertEquals(0, $this->countStored());
    }

    public function testSmiterbiterStoresOverkillThenSpendsOnNextAttack(): void {
        $cardId = self::SMITERBITER;
        $this->equipSmiterbiter();

        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $goblin = "monster_goblin_1";
        $this->game->getMonster($goblin)->moveTo("hex_7_8", "");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_6_9", "");

        // Turn 1 attack - Boldur I(3) + Smiterbiter(3) = 6 dice. 4 hits vs goblin (h=2) -> overkill 2.
        $this->seedRand([5, 5, 5, 5, 1, 1]);
        $this->respond("actionAttack");
        $this->respond("hex_7_8");

        $this->assertEmpty($this->game->randQueue, "Strength should consume exactly 6 dice");
        $this->assertEquals("supply_monster", $this->tokenLocation($goblin));
        $this->assertEquals(2, $this->countTokens("crystal_red", $cardId), "Smiterbiter should hold 2 reds after overkill 2");

        // Burn the remaining 2 actions to advance the turn loop.
        $this->respond("actionPractice");
        $this->skip();
        $this->skipIfOp("drawEvent");

        // Turn 2 attack — Smiterbiter offers a useCard prompt to spend stored reds.
        $this->seedRand([5, 5, 5, 5, 1, 1]); // 4 hits = 4 base damage on troll (h=6)
        $this->respond("actionAttack");
        $this->respond($cardId);

        $this->assertOperation("c_smiter");

        // c_smiter prompts for spend amount (1..2). Spend both.
        $this->respond("2");

        $this->assertEquals(0, $this->countTokens("crystal_red", $cardId), "All reds spent off card");
        $this->assertEquals(6, $this->countDamage($troll));
    }

    /**
     * Boldur at hex_5_9 holding Smiterbiter and Sweeping Strike I, two 2-health goblins:
     * the attack target W of him, the sweep target NW = next clockwise. 6 dice (Boldur I 3 +
     * Smiterbiter 3); 4 hits + the passive 1 = 5 damage, so the first kill leaves 3 over.
     */
    private function setupSweepBoard(string $secondMonster = "monster_goblin_2"): string {
        $color = $this->equipSmiterbiter();
        $this->game->tokens->moveToken(self::SWEEPING_STRIKE, "tableau_$color");

        $this->game->tokens->moveToken($this->heroId, "hex_5_9");
        $this->game->getMonster("monster_goblin_1")->moveTo("hex_4_9", "");
        $this->game->getMonster($secondMonster)->moveTo("hex_5_8", "");
        $this->seedRand([5, 5, 5, 5, 1, 1]); // 4 hits + 1 passive = 5 on a 2-health goblin
        return $color;
    }

    private function countPending(): int {
        return $this->countTokens("crystal_yellow", self::SMITERBITER);
    }

    private function countStored(): int {
        return $this->countTokens("crystal_red", self::SMITERBITER);
    }

    /**
     * The double-dip guard. Before the excess pool existed, Smiterbiter banked the whole
     * leftover at kill time AND the sweep spent the same leftover again.
     */
    public function testSmiterbiterBanksOnlyWhatTheSweepDidNotSpend(): void {
        $this->setupSweepBoard();

        $this->respond("actionAttack");
        $this->respond("hex_4_9");
        $this->assertEmpty($this->game->randQueue, "Strength should consume exactly 6 dice");
        $this->respond(self::SWEEPING_STRIKE);
        $this->confirmCardEffect(); // sweep the 3 leftover into the second goblin
        $this->skipIfOp("useCard"); // nothing left to play on the sweep kill

        $this->assertEquals("supply_monster", $this->tokenLocation("monster_goblin_1"), "attack target dead");
        $this->assertEquals("supply_monster", $this->tokenLocation("monster_goblin_2"), "second monster dead");
        $this->assertEquals(1, $this->countStored(), "all 3 leftover were dealt; the 1 stored is what the sweep kill itself left over");
        $this->assertEquals(0, $this->countPending(), "nothing left pending after the attack");
    }

    public function testDecliningTheSweepMakesTheWholeLeftoverExcess(): void {
        $this->setupSweepBoard();

        $this->respond("actionAttack");
        $this->respond("hex_4_9");
        $this->skip(); // decline the sweep
        $this->skipIfOp("useCard");

        $this->assertEquals(3, $this->countStored(), "declining is what makes the damage excess");
        $this->assertEquals(0, $this->countPending());
    }

    public function testSweepIntoASurvivorBanksNothing(): void {
        $this->setupSweepBoard("monster_troll_1"); // health 7, survives 3

        $this->respond("actionAttack");
        $this->respond("hex_4_9");
        $this->respond(self::SWEEPING_STRIKE);
        $this->confirmCardEffect();
        $this->skipIfOp("useCard");

        $this->assertEquals(3, $this->countDamage("monster_troll_1"), "all 3 leftover were dealt");
        $this->assertEquals(0, $this->countStored(), "damage that was dealt is not excess");
        $this->assertEquals(0, $this->countPending());
    }

    /** BGA #251884: armor absorbs 1 of the sweep, but all 3 were dealt, so none of it is excess. */
    public function testSweepIntoArmorBanksNothing(): void {
        $this->setupSweepBoard("monster_draugr_1"); // health 5, armor 1

        $this->respond("actionAttack");
        $this->respond("hex_4_9");
        $this->respond(self::SWEEPING_STRIKE);
        $this->confirmCardEffect();
        $this->skipIfOp("useCard");

        $this->assertEquals(2, $this->countDamage("monster_draugr_1"), "armor absorbs 1 of the 3 leftover");
        $this->assertEquals(0, $this->countStored(), "damage absorbed by armor was still dealt");
        $this->assertEquals(0, $this->countPending());
    }

    public function testASweepDoesNotEatDamageBankedEarlier(): void {
        $color = $this->setupSweepBoard();
        $this->game->effect_moveCrystals($this->heroId, "red", 2, self::SMITERBITER, ["message" => ""]);

        $this->respond("actionAttack");
        $this->respond("hex_4_9");
        $this->skipIfOp("useCard"); // decline spending the 2 already stored
        $this->respond(self::SWEEPING_STRIKE);
        $this->confirmCardEffect();
        $this->skipIfOp("useCard");

        $this->assertEquals(3, $this->countStored(), "2 banked before the attack plus 1 excess");
        $this->assertEquals(0, $this->countPending());
        $this->assertEquals("tableau_$color", $this->tokenLocation(self::SMITERBITER));
    }

    /**
     * Monster attacks run the same damage pipeline and also reach Op_endOfAttack, and a hero
     * CAN be overkilled - evaluateDamage reports the excess before Hero::finalizeDamage clamps
     * damage to 5. Smiterbiter must not bank a monster's leftover from punching its owner.
     *
     * Driven with the automa colour, the way Op_turnMonster queues it, since that owner is what
     * keeps the whole monster turn out of the player's tableau.
     */
    public function testAMonsterOverkillingBoldurBanksNothing(): void {
        $this->equipSmiterbiter();

        $boldurHex = "hex_7_9";
        $this->game->tokens->moveToken($this->heroId, $boldurHex);
        $brute = "monster_brute_1"; // strength 3
        $this->game->getMonster($brute)->moveTo("hex_7_8", "");
        // 4 damage already taken: 3 hits, 1 absorbed by Boldur's armor, so 2 land on a hero
        // one hit from knockout - one point of it is overkill.
        $this->game->effect_moveCrystals($this->heroId, "red", 4, $this->heroId, ["message" => ""]);
        $this->seedRand([5, 5, 5]);

        $this->game->hexMap->invalidateOccupancy();
        $op = $this->game->machine->instantiateOperation("monsterAttack", $this->game->getAutomaColor(), [
            "char" => $brute,
            "target" => $boldurHex,
        ]);
        $op->resolve();
        $this->game->machine->dispatchAll();

        $this->assertEquals(5, $this->countDamage($this->heroId), "sanity: Boldur was knocked out, so there WAS overkill");
        $this->assertEquals(0, $this->countStored(), "a monster's overkill is not the hero's to bank");
        $this->assertEquals(0, $this->countPending());
    }

    /**
     * "If you kill a monster in an ATTACK ACTION". Damage from anywhere else never reaches
     * Op_endOfAttack, so a deposit there would sit on the card forever and be banked as the
     * next attack's excess.
     */
    public function testAKillOutsideAnAttackActionDepositsNothing(): void {
        $color = $this->equipSmiterbiter();
        $this->game->tokens->moveToken($this->heroId, "hex_5_9");

        $goblin = "monster_goblin_1"; // health 2
        $this->game->getMonster($goblin)->moveTo("hex_4_9", "");

        // Straight into the damage pipeline with no attack action around it: 5 damage on a
        // 2-health goblin is 3 overkill, and none of it is excess.
        $this->game->machine->push("applyDamage", $color, [
            "attacker" => $this->heroId,
            "target" => $goblin,
            "amount" => 5,
        ]);
        $this->game->machine->dispatchAll();

        $this->assertEquals("supply_monster", $this->tokenLocation($goblin), "sanity: the goblin died with damage to spare");
        $this->assertEquals(0, $this->countPending(), "nothing would ever commit this, so it must not be held");
        $this->assertEquals(0, $this->countStored());
    }

    /**
     * "If you kill a MONSTER". A hero knocked out mid-attack is overkilled the same way
     * (evaluateDamage reports the excess before Hero::finalizeDamage clamps to 5), but that
     * leftover is not excess damage and must not be banked. Constructed directly: no shipped
     * card damages a hero hard enough during its owner's own attack action.
     */
    public function testKnockingOutAHeroDuringAnAttackBanksNothing(): void {
        $color = $this->equipSmiterbiter();
        $this->game->tokens->moveToken($this->heroId, "hex_5_9");

        $this->game->machine->push("endOfAttack", $color, []); // put us inside an attack action
        $this->game->machine->push("applyDamage", $color, [
            "attacker" => $this->heroId,
            "target" => $this->heroId,
            "amount" => 7, // health 5, so 2 over
        ]);
        $this->game->machine->dispatchAll();

        $this->assertEquals(5, $this->countDamage($this->heroId), "sanity: knocked out, so there WAS overkill");
        $this->assertEquals(0, $this->countPending(), "a hero's leftover damage is not excess");
        $this->assertEquals(0, $this->countStored());
    }

    // --- Eitri's Pick (card_equip_4_22) ---
    // Passive +2 strength + onActionAttack hook: when the running attack was
    // queued from Rapid Strike I/II (card data field carries the card id),
    // queue 2addRoll for 2 extra attack dice.

    public function testEitrisPickAddsTwoDiceWhenAttackingViaRapidStrike(): void {
        $this->clearEquipDecks();
        $color = $this->getActivePlayerColor();
        $eitri = "card_equip_4_22";
        $rapid = "card_ability_4_3";

        $this->game->tokens->moveToken($eitri, "tableau_$color");
        // Rapid Strike I starts on Boldur's tableau; needs 3 mana to spend.
        $this->game->effect_moveCrystals($this->heroId, "green", 3, $rapid, ["message" => ""]);
        // Recalc strength after equipping Eitri's Pick (+2 strength).
        $this->game->getHero($color)->recalcTrackers();

        // Boldur outside Grimheim, troll (h=6) adjacent — survives an all-miss volley
        // so every die of the single Rapid Strike attack is rolled and countable.
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");

        $baseStrength = $this->game->getHero($color)->getAttackStrength();

        // Seed a big pile of misses; count how many are actually consumed by the attack.
        $seeded = array_fill(0, 20, 1);
        $this->seedRand($seeded);

        // Activate Rapid Strike I; the sole monster in range auto-resolves the target,
        // so the whole attack resolves inside this one response.
        $this->respond($rapid);

        // Eitri's hook must add 2 dice on top of base strength for a Rapid Strike attack.
        $rolled = count($seeded) - count($this->game->randQueue);
        $this->assertEquals($baseStrength + 2, $rolled, "Eitri's Pick should add 2 attack dice via Rapid Strike");
    }

    // --- Precision Axes (card_equip_4_26) ---
    // r=spendUse:spendDurab:dealDamage(adj) — manual activation: spend 1 use +
    // 1 durability to deal 1 unpreventable damage to an adjacent monster (no dice).

    public function testPrecisionAxesDealsOneUnpreventableDamageToAdjacentMonster(): void {
        $color = $this->getActivePlayerColor();
        $cardId = "card_equip_4_26";
        $this->game->tokens->moveToken($cardId, "tableau_$color");

        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $troll = "monster_troll_1";
        $this->game->getMonster($troll)->moveTo("hex_7_8", "");

        $this->assertValidTarget($cardId);
        $this->respond($cardId);
        // dealDamage(adj) prompts for the adjacent monster hex — only one valid target here.
        $this->confirmCardEffect();

        // 1 unpreventable damage on troll (no dice rolled).
        $this->assertEquals(1, $this->countDamage($troll));
        $this->assertEquals("hex_7_8", $this->tokenLocation($troll));
        // Durability cost: one red crystal on the card.
        $this->assertEquals(1, $this->countTokens("crystal_red", $cardId), "spendDurab adds 1 red to the card");
        // Use marker spent — card state flips to 1 (used-this-turn).
        $this->assertEquals(1, $this->game->tokens->getTokenState($cardId), "spendUse sets card state to 1");
    }

    /** BGA #251305: armor absorbs the hit Shield leaves, so no second prevention prompt. */
    public function testNoPreventionPromptWhenArmorAbsorbsTheRest(): void {
        $color = $this->getActivePlayerColor();
        $shield = "card_equip_4_16"; // 2preventDamage
        $dwarfHelm = "card_equip_4_23";
        $this->seedDeck("deck_monster_yellow", ["card_monster_7", "card_monster_8", "card_monster_9", "card_monster_10"]);
        $this->seedDeck("deck_event_$color", ["card_event_4_30_1", "card_event_4_33_1"]);
        $this->game->tokens->moveToken($shield, "tableau_$color");
        $this->game->tokens->moveToken($dwarfHelm, "tableau_$color");
        $this->game->tokens->moveToken($this->heroId, "hex_7_9");
        $this->game->getMonster("monster_troll_1")->moveTo("hex_7_8", "");
        $this->seedRand([5, 5, 5]); // troll str=3 - three hits, armor takes one

        $this->respond("actionPractice");
        $this->respond("actionFocus");
        $this->skipOp("turn");
        $this->skipOp("drawEvent");

        $this->assertOperation("useCard");
        $this->assertValidTarget($dwarfHelm);
        $this->respond($shield);

        $this->assertNotEquals("useCard", $this->getOpArgs()["type"] ?? "");
        $this->assertEquals(0, $this->countDamage($this->heroId));
        $this->assertEquals(0, $this->countDamage($dwarfHelm));
    }
}
