<?php

declare(strict_types=1);

require_once __DIR__ . "/CampaignBase.php";

/**
 * BGA #255225 Share Gold (RULES.md "You may give or receive gold from any adjacent hero"):
 * the active hero clicks the panel gold icon (shareGold in the turn), picks an area, then an amount.
 * A hero on the area receives it, otherwise it is dropped and picked up later by stepping in.
 */
class Campaign_ShareGoldTest extends CampaignBaseTest {
    private string $color;
    private string $bjorn;

    protected function setUp(): void {
        parent::setUp();
        $this->setupGame([1, 2]); // Bjorn, Alva
        $this->clearMonstersFromMap();
        $this->color = $this->getActivePlayerColor();
        $this->bjorn = $this->game->getHeroTokenId($this->color);
    }

    private function placeHeroes(string $bjornHex, string $alvaHex): void {
        $this->game->tokens->moveToken($this->bjorn, $bjornHex);
        $this->game->tokens->moveToken("hero_2", $alvaHex);
        $this->game->hexMap->invalidateOccupancy();
    }

    private function shareGold(string $target, int $count): void {
        $this->respond("shareGold");
        $this->assertOperation("shareGold");
        $this->respond($target);
        $this->assertOperation("shareGold");
        $this->respond($count);
    }

    public function testGiveGoldToAdjacentHero(): void {
        $this->placeHeroes("hex_7_10", "hex_6_10");
        $alvaColor = $this->game->getHeroOwner("hero_2");
        $before = $this->countTokens("crystal_yellow", "tableau_$alvaColor");

        $this->respond("shareGold");
        $this->assertValidTarget("hero_2");
        $this->assertNotValidTarget("hex_6_10", "the hero is the target, not their area");
        $this->respond("hero_2");
        $this->respond(2);

        $this->assertEquals(0, $this->countXp(), "Bjorn gave both starting gold");
        $this->assertEquals($before + 2, $this->countTokens("crystal_yellow", "tableau_$alvaColor"), "Alva receives without being asked");
        $this->assertOperation("turn");
    }

    public function testDropThenStepInToPickUp(): void {
        $this->placeHeroes("hex_7_10", "limbo");

        $this->shareGold("hex_6_10", 2);
        $this->assertEquals(2, $this->countTokens("crystal_yellow", "hex_6_10"), "dropped on the empty area");
        $this->assertOperation("turn");

        $this->respond("hex_6_10");
        $this->assertOperation("encounter");
        $this->respond(2);

        $this->assertEquals(0, $this->countTokens("crystal_yellow", "hex_6_10"));
        $this->assertEquals(2, $this->countXp(), "gold picked back up");
    }

    public function testGoldDroppedOnTrollCavesOffersBothPickUps(): void {
        $caves = "hex_5_7";
        $this->assertEquals(3, $this->countTokens("crystal_red", $caves), "setup: 3 red on Troll Caves");
        $hero = $this->game->getHero($this->color);
        $next = array_values(
            array_filter($this->game->hexMap->getAdjacentHexes($caves), fn($hex) => !$this->game->hexMap->isImpassable($hex, $hero))
        )[0];
        $this->placeHeroes($next, "limbo");

        $this->shareGold($caves, 1);
        $this->respond($caves);

        $this->assertOperation("encounter");
        $this->skip(); // red stays
        $this->assertOperation("encounter");
        $this->respond(1);

        $this->assertEquals(3, $this->countTokens("crystal_red", $caves));
        $this->assertEquals(0, $this->countTokens("crystal_yellow", $caves), "gold is not hidden by the red crystals");
        $this->assertEquals(2, $this->countXp());
    }
}
