<?php

declare(strict_types=1);

use Bga\Games\Fate\Material;
use Bga\Games\Fate\Stubs\GameUT;

final class Op_shareGoldTest extends AbstractOpTestCase {
    private string $teammate;

    protected function setUp(): void {
        $this->game = new GameUT();
        $this->game->initWithHeros([1, 2]);
        $this->game->clearMachine();
        $this->owner = $this->game->getPlayerColorById((int) $this->game->getActivePlayerId());
        $this->teammate = $this->game->getHeroOwner("hero_2");
        $this->game->tokens->moveToken("hero_2", "limbo");
        $this->placeHero("hex_7_10");
        $this->setGold($this->owner, 2);
    }

    private function placeHero(string $hex, string $heroId = "hero_1"): void {
        $this->game->tokens->moveToken($heroId, $hex);
        $this->game->hexMap->invalidateOccupancy();
        $this->createOp();
    }

    private function setGold(string $owner, int $count): void {
        $this->game->tokens->moveTokens(array_keys($this->game->tokens->getTokensOfTypeInLocation("crystal_yellow", "tableau_$owner")), "supply_crystal_yellow");
        $this->game->tokens->pickTokensForLocation($count, "supply_crystal_yellow", "tableau_$owner");
        $this->createOp();
    }

    private function createAmountOp(string $target): void {
        $this->createOp(null, ["target" => $target]);
    }

    private function getGrimheimHexes(): array {
        return $this->game->hexMap->getHexesInGrimheim();
    }

    // --- step 1: area ---

    public function testNoGoldNotApplicable(): void {
        $this->setGold($this->owner, 0);
        $this->assertNoValidTargetsAndError(Material::ERR_NOT_APPLICABLE);
    }

    public function testOffersOwnHexAndAdjacentOutsideGrimheim(): void {
        $expected = array_values(array_filter($this->game->hexMap->getAdjacentHexes("hex_7_10"), fn($hex) => !in_array($hex, $this->getGrimheimHexes())));
        $this->assertValidTarget("hex_7_10");
        foreach ($expected as $hex) {
            $this->assertValidTarget($hex);
        }
        $this->assertValidTargetCount(count($expected) + 1);
        $this->assertLessThan(6, count($expected), "hex_7_10 borders Grimheim");
    }

    public function testMountainNotOffered(): void {
        $this->placeHero("hex_8_11");
        $this->assertNotValidTarget("hex_9_11");
    }

    public function testHexWithMonsterOfferedForDrop(): void {
        $this->game->tokens->moveToken("monster_goblin_1", "hex_6_10");
        $this->game->hexMap->invalidateOccupancy();
        $this->createOp();
        $this->assertValidTarget("hex_6_10");
        $this->assertNotValidTarget("monster_goblin_1");
    }

    public function testLakeNotOffered(): void {
        $hexMap = $this->game->hexMap;
        foreach (array_keys($this->game->material->getTokensWithPrefix("hex")) as $lake) {
            if ($hexMap->getHexTerrain($lake) !== "lake") {
                continue;
            }
            foreach ($hexMap->getAdjacentHexes($lake) as $hex) {
                if (!$hexMap->isImpassable($hex, $this->game->getHero($this->owner)) && !$hexMap->isInGrimheim($hex)) {
                    $this->placeHero($hex);
                    $this->assertValidTarget($hex);
                    $this->assertNotValidTarget($lake);
                    return;
                }
            }
        }
        $this->fail("need a lake next to a passable hex");
    }

    public function testTrollCavesOffered(): void {
        $caves = $this->game->hexMap->getHexesInLocation("TrollCaves")[0];
        $this->assertEquals("mountain", $this->game->hexMap->getHexTerrain($caves));
        $this->placeHero($caves);
        $this->assertValidTarget($caves);
    }

    public function testHeroInsideGrimheimNotOfferedFromOutside(): void {
        $grimheimNeighbor = array_values(array_intersect($this->game->hexMap->getAdjacentHexes("hex_7_10"), $this->getGrimheimHexes()))[0];
        $this->placeHero($grimheimNeighbor, "hero_2");
        $this->assertNotValidTarget("hero_2");
        $this->assertNotValidTarget($grimheimNeighbor);
    }

    public function testInGrimheimOnlyOtherHeroOffered(): void {
        [$hex1, $far] = $this->getFarApartGrimheimHexes();
        $this->placeHero($far, "hero_2");
        $this->placeHero($hex1);
        $this->assertValidTarget("hero_2");
        $this->assertValidTargetCount(1);
    }

    public function testAloneInGrimheimNoTargets(): void {
        $this->placeHero($this->getGrimheimHexes()[0]);
        $this->assertNoValidTargets();
    }

    private function getFarApartGrimheimHexes(): array {
        $grimheim = $this->getGrimheimHexes();
        foreach ($grimheim as $hex) {
            if ($this->game->hexMap->getHexDistance($grimheim[0], $hex) > 1) {
                return [$grimheim[0], $hex];
            }
        }
        $this->fail("need two non-adjacent Grimheim hexes");
    }

    public function testAreaSelectionQueuesAmountStep(): void {
        $this->call_resolve("hex_6_10");
        $top = $this->game->machine->getTopOperations($this->owner);
        $op = reset($top);
        $this->assertEquals("shareGold", $op["type"]);
        $this->assertEquals("hex_6_10", json_decode($op["data"], true)["target"]);
    }

    // --- step 2: amount ---

    public function testAmountOffersOneToN(): void {
        $this->createAmountOp("hex_6_10");
        $this->assertValidTarget(1);
        $this->assertValidTarget(2);
        $this->assertNotValidTarget(3);
        $this->assertTrue($this->op->canSkip());
    }

    public function testGiveMovesGoldToAdjacentHero(): void {
        $this->placeHero("hex_6_10", "hero_2");
        $this->setGold($this->teammate, 1);
        $this->createAmountOp("hero_2");
        $this->assertEquals("hero_2", $this->op->getExtraArgs()["char_name"]);
        $this->call_resolve("2");
        $this->assertEquals(0, $this->countYellowCrystals("tableau_{$this->owner}"));
        $this->assertEquals(3, $this->countYellowCrystals("tableau_{$this->teammate}"));
        $this->assertEquals(0, $this->countYellowCrystals("hex_6_10"));
    }

    public function testDropOnAdjacentHex(): void {
        $this->createAmountOp("hex_6_10");
        $this->call_resolve("1");
        $this->assertEquals(1, $this->countYellowCrystals("tableau_{$this->owner}"));
        $this->assertEquals(1, $this->countYellowCrystals("hex_6_10"));
    }

    public function testDropOnOwnHex(): void {
        $this->createAmountOp("hex_7_10");
        $this->call_resolve("2");
        $this->assertEquals(2, $this->countYellowCrystals("hex_7_10"));
    }

    // --- Op_turn entry point ---

    public function testTurnOffersShareGoldOnPanelGoldIcon(): void {
        $this->createOp("turn");
        $info = $this->getTargetInfo("shareGold");
        $this->assertEquals("minicomposite_gold_{$this->owner}", $info["tokenIdUi"]);
        $this->assertArrayNotHasKey("buttons", $info);
        $this->assertTrue($info["nozombie"], "zombies must not give their gold away");
    }

    public function testTurnHidesShareGoldWhenAloneInGrimheim(): void {
        $this->placeHero($this->getGrimheimHexes()[0]);
        $this->createOp("turn");
        $this->assertArrayNotHasKey("shareGold", $this->op->getArgsInfo());
    }

    public function testTurnHidesShareGoldWithNoGold(): void {
        $this->setGold($this->owner, 0);
        $this->createOp("turn");
        $this->assertArrayNotHasKey("shareGold", $this->op->getArgsInfo());
    }
}
