<?php

declare(strict_types=1);

require_once __DIR__ . "/CampaignBase.php";

/**
 * BGA #257127: Grimheim is one area, so Boldur's first step out of it may already be a Wrecking Ball
 * into any occupied area adjacent to Grimheim (1 step), wherever his token sits in town.
 * The 1 damage comes first: a kill or knock-out frees the area and skips the push; a survivor
 * may be pushed back into Grimheim. Boldur starts on hex_10_9; Boldur I move = 3.
 */
class Campaign_BoldurWreckingGrimheimTest extends CampaignBaseTest {
    private string $heroId;

    protected function setUp(): void {
        parent::setUp();
        $this->setupBoldur([4]);
    }

    private function setupBoldur(array $heroes): void {
        $this->setupGame($heroes);
        $this->heroId = $this->game->getHeroTokenId($this->getActivePlayerColor());
        $this->clearMonstersFromMap();
        foreach ($this->game->loadPlayersBasicInfos() as $info) {
            $this->clearHand($info["player_color"]);
        }
        $this->game->tokens->moveToken("card_ability_4_7", "tableau_" . $this->getActivePlayerColor());
        $this->game->hexMap->invalidateOccupancy();
        $this->assertEquals("hex_10_9", $this->tokenLocation($this->heroId));
    }

    private function setupBoldurAndEmbla(): string {
        $this->rebuildGame();
        $this->setupBoldur([4, 3]);
        return "hero_3";
    }

    private function houses(): int {
        return $this->countTokens("house", "hex%");
    }

    /** Put $charId on $target and click it (Boldur still in Grimheim). */
    private function wreck(string $target, string $charId = "monster_goblin_1"): void {
        $this->game->tokens->moveToken($charId, $target);
        $this->game->hexMap->invalidateOccupancy();
        $this->assertValidTarget($target);
        $this->respond($target);
    }

    /** Wreck $target, push the goblin to the first non-Grimheim hex, return the follow-up move op data. */
    private function wreckAndPushOut(string $target): array {
        $this->wreck($target);
        $this->assertOperation("c_wrecking");
        $push = array_values(array_filter(
            $this->getOpArgs()["target"],
            fn($hex) => !$this->game->hexMap->isInGrimheim($hex)
        ))[0];
        $this->respond($push);
        $this->assertOperation("move");
        $this->assertEquals($target, $this->tokenLocation($this->heroId));
        $this->assertEquals(1, $this->game->getMonster("monster_goblin_1")->getDamage());
        return $this->getOpArgs()["data"];
    }

    /** Wreck hex_11_8 from Grimheim and push the survivor back into Grimheim (hex_10_9, where Boldur came from). */
    private function wreckAndPushIn(string $charId): void {
        $this->wreck("hex_11_8", $charId);
        $this->assertOperation("c_wrecking");
        $this->assertValidTarget("hex_10_9", "Grimheim is a valid push destination");
        $this->respond("hex_10_9");
        $this->assertOperation("move");
        $this->assertEquals("hex_11_8", $this->tokenLocation($this->heroId));
    }

    public function testWreckingFromGrimheimTargetTouchingHeroHexCostsOneStep(): void {
        $this->assertEquals(1, $this->game->hexMap->getHexDistance("hex_10_9", "hex_11_8"));
        $data = $this->wreckAndPushOut("hex_11_8");
        $this->assertEquals(1, $data["moved"]);
        $this->assertEquals(2, $data["count"]);
    }

    public function testWreckingFromGrimheimAnyAreaAdjacentToGrimheimCostsOneStep(): void {
        $this->assertEquals(3, $this->game->hexMap->getHexDistance("hex_10_9", "hex_8_8"));
        $this->assertEquals(1, $this->game->hexMap->getMoveDistance("hex_10_9", "hex_8_8"));
        $data = $this->wreckAndPushOut("hex_8_8");
        $this->assertEquals(1, $data["moved"], "Grimheim is one area: stepping out into hex_8_8 is the wreck itself");
        $this->assertEquals(2, $data["count"]);
    }

    public function testWreckingFromGrimheimTwoAreasOutWalksOneStepFirst(): void {
        $this->assertEquals(2, $this->game->hexMap->getMoveDistance("hex_10_9", "hex_12_8"));
        $data = $this->wreckAndPushOut("hex_12_8");
        $this->assertEquals(2, $data["moved"]);
        $this->assertEquals(1, $data["count"]);
    }

    public function testWreckingFromGrimheimOfferedWithOneStep(): void {
        $this->game->getMonster("monster_goblin_1")->moveTo("hex_8_8", "");
        $this->game->hexMap->invalidateOccupancy();
        $this->game->machine->push("move", $this->getActivePlayerColor(), ["count" => 1]);
        $this->game->machine->dispatchAll();
        $this->assertOperation("move");
        $this->assertValidTarget("hex_8_8", "first step out of Grimheim may be the wreck");
    }

    public function testMonsterKilledByTheDamageIsNotPushedAndBoldurMovesIn(): void {
        $goblin = "monster_goblin_1";
        $monster = $this->game->getMonster($goblin);
        $this->game->effect_moveCrystals($goblin, "red", $monster->getHealth() - 1, $goblin, ["message" => ""]);
        $xp = $this->countXp();
        $houses = $this->houses();
        $this->wreck("hex_11_8");
        $this->assertOperation("move", "no push prompt for a dead monster");
        $this->assertEquals("supply_monster", $this->tokenLocation($goblin));
        $this->assertEquals("hex_11_8", $this->tokenLocation($this->heroId));
        $this->assertGreaterThan($xp, $this->countXp(), "kill bonus");
        $this->assertEquals($houses, $this->houses());
    }

    public function testDraugrArmorBlocksTheDamageButNotThePush(): void {
        $draugr = "monster_draugr_1";
        $this->assertEquals(1, $this->game->getMonster($draugr)->getArmor());
        $this->wreck("hex_11_8", $draugr);
        $this->assertOperation("c_wrecking");
        $this->respond("hex_12_8");
        $this->assertEquals("hex_12_8", $this->tokenLocation($draugr));
        $this->assertEquals(0, $this->countDamage($draugr));
        $this->assertEquals("hex_11_8", $this->tokenLocation($this->heroId));
    }

    /** Queen of the Dead I only takes damage from adjacent characters: hex_8_8 is 3 hexes from Boldur's town hex. */
    public function testQueenIWreckedFromGrimheimTakesTheDamage(): void {
        $queen = "monster_legend_1_1";
        $this->wreck("hex_8_8", $queen);
        $this->assertOperation("c_wrecking");
        $this->assertEquals(1, $this->countDamage($queen));
    }

    public function testHeroPreventionCardAppliesToTheDamage(): void {
        $embla = $this->setupBoldurAndEmbla();
        $emblaColor = $this->game->getHeroOwner($embla);
        $helmet = "card_equip_3_20"; // [DAMAGE]: Prevent 1 damage
        $this->game->tokens->moveToken($helmet, "tableau_$emblaColor");
        $boldurPlayerId = (int) $this->game->getCurrentPlayerId();
        $this->wreck("hex_11_8", $embla);
        $this->game->_setCurrentPlayerId((int) $this->game->custom_getPlayerIdByColor($emblaColor));
        $this->assertOperation("useCard");
        $this->assertValidTarget($helmet);
        $this->respond($helmet);
        $this->assertEquals(0, $this->countDamage($embla));
        $this->assertEquals(1, $this->countDamage($helmet));
        $this->game->_setCurrentPlayerId($boldurPlayerId);
        $this->assertOperation("c_wrecking");
    }

    public function testMonsterPushedIntoGrimheimDestroysATownPiece(): void {
        $houses = $this->houses();
        $this->wreckAndPushIn("monster_goblin_1");
        $this->assertEquals("supply_monster", $this->tokenLocation("monster_goblin_1"));
        $this->assertEquals($houses - 1, $this->houses());
    }

    public function testLegendPushedIntoGrimheimDestroysThreeTownPieces(): void {
        $houses = $this->houses();
        $this->wreckAndPushIn("monster_legend_3_2");
        $this->assertEquals("supply_monster", $this->tokenLocation("monster_legend_3_2"));
        $this->assertEquals($houses - 3, $this->houses());
    }

    public function testMonsterPushedIntoGrimheimDestroyingTheWellEndsTheGame(): void {
        foreach (array_keys($this->game->tokens->getTokensOfTypeInLocation("house", "hex%")) as $house) {
            if ($house !== "house_0") {
                $this->game->tokens->moveToken($house, "limbo");
            }
        }
        $this->game->tableStats->set("game_heroes_won", 1);
        $this->wreck("hex_11_8");
        $this->respond("hex_10_9");
        $this->assertTrue($this->game->isWellDestroyed());
        $this->assertSame(0, $this->game->tableStats->get("game_heroes_won"), "handleEndOfGame recorded the loss");
    }

    public function testHeroPushedIntoGrimheimGoesHomeWithOneDamage(): void {
        $embla = $this->setupBoldurAndEmbla();
        $home = $this->game->getHero($this->game->getHeroOwner($embla))->getRulesFor("location");
        $this->assertNotEquals("hex_10_9", $home);
        $this->wreckAndPushIn($embla);
        $this->assertEquals($home, $this->tokenLocation($embla));
        $this->assertEquals(1, $this->countDamage($embla));
    }

    public function testHeroKnockedOutByTheDamageIsNotPushedAndBoldurMovesIn(): void {
        $embla = $this->setupBoldurAndEmbla();
        $hero = $this->game->getHero($this->game->getHeroOwner($embla));
        $this->game->effect_moveCrystals($embla, "red", $hero->getMaxHealth() - 1, $embla, ["message" => ""]);
        $houses = $this->houses();
        $this->wreck("hex_11_8", $embla);
        $this->assertOperation("move", "no push prompt for a knocked-out hero");
        $this->assertTrue($this->game->hexMap->isInGrimheim($this->tokenLocation($embla)));
        $this->assertEquals(5, $this->countDamage($embla), "knock-out sets damage to 5");
        $this->assertEquals($houses - 2, $this->houses(), "knock-out costs 2 town pieces");
        $this->assertEquals("hex_11_8", $this->tokenLocation($this->heroId));
    }
}
