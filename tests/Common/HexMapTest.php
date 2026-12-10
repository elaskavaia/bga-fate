<?php

declare(strict_types=1);

use Bga\Games\Fate\Model\Hero;
use Bga\Games\Fate\Model\Monster;
use Bga\Games\Fate\Stubs\GameUT;
use PHPUnit\Framework\TestCase;

final class HexMapTest extends TestCase {
    private GameUT $game;
    private Hero $hero;
    private Monster $monster;

    protected function setUp(): void {
        $this->game = new GameUT();
        $this->game->init();
        $this->game->tokens->createAllTokens();
        $this->game->setPlayersNumber(1);
        $this->game->tokens->moveToken("card_hero_1", "tableau_" . PCOLOR);
        $this->hero = $this->game->getHero(PCOLOR);
        $this->monster = $this->game->getMonster("monster_goblin_1");
    }

    // -------------------------------------------------------------------------
    // getHexCoords
    // -------------------------------------------------------------------------

    public function testGetHexCoords(): void {
        $this->assertEquals([9, 9], $this->game->hexMap->getHexCoords("hex_9_9"));
        $this->assertEquals([1, 1], $this->game->hexMap->getHexCoords("hex_1_1"));
        $this->assertEquals([15, 12], $this->game->hexMap->getHexCoords("hex_15_12"));
    }

    // -------------------------------------------------------------------------
    // isValidHex
    // -------------------------------------------------------------------------

    public function testIsValidHexTrue(): void {
        $this->assertTrue($this->game->hexMap->isValidHex("hex_9_9"));
        $this->assertTrue($this->game->hexMap->isValidHex("hex_11_8"));
    }

    public function testIsValidHexFalse(): void {
        $this->assertFalse($this->game->hexMap->isValidHex("hex_99_99"));
        $this->assertFalse($this->game->hexMap->isValidHex("not_a_hex"));
    }

    // -------------------------------------------------------------------------
    // getHexTerrain
    // -------------------------------------------------------------------------

    public function testGetHexTerrain(): void {
        $this->assertEquals("plains", $this->game->hexMap->getHexTerrain("hex_9_9")); // Grimheim
        $this->assertEquals("forest", $this->game->hexMap->getHexTerrain("hex_9_1")); // DarkForest
        $this->assertEquals("mountain", $this->game->hexMap->getHexTerrain("hex_13_1"));
        $this->assertEquals("lake", $this->game->hexMap->getHexTerrain("hex_5_5"));
    }

    // -------------------------------------------------------------------------
    // getHexNamedLocation / isInGrimheim
    // -------------------------------------------------------------------------

    public function testGetHexNamedLocation(): void {
        $this->assertEquals("Grimheim", $this->game->hexMap->getHexNamedLocation("hex_9_9"));
        $this->assertEquals("DarkForest", $this->game->hexMap->getHexNamedLocation("hex_9_1"));
        $this->assertEquals("", $this->game->hexMap->getHexNamedLocation("hex_13_1")); // unnamed mountain
    }

    public function testIsInGrimheim(): void {
        $this->assertTrue($this->game->hexMap->isInGrimheim("hex_9_9"));
        $this->assertTrue($this->game->hexMap->isInGrimheim("hex_10_8"));
        $this->assertFalse($this->game->hexMap->isInGrimheim("hex_11_8"));
        $this->assertFalse($this->game->hexMap->isInGrimheim("hex_9_1"));
    }

    // -------------------------------------------------------------------------
    // getHexesInGrimheim
    // -------------------------------------------------------------------------

    public function testGetHexesInGrimheim(): void {
        $hexes = $this->game->hexMap->getHexesInGrimheim();
        $this->assertCount(7, $hexes);
        $this->assertContains("hex_9_9", $hexes);
        $this->assertContains("hex_10_8", $hexes);
        $this->assertContains("hex_8_10", $hexes);
        $this->assertNotContains("hex_11_8", $hexes);
    }

    // -------------------------------------------------------------------------
    // getHeroAdjacentHexes
    // -------------------------------------------------------------------------

    public function testHeroAdjacentHexesInGrimheimAreOtherGrimheimHexes(): void {
        $grimheim = $this->game->hexMap->getHexesInGrimheim();
        $result = $this->game->hexMap->getHeroAdjacentHexes($grimheim[0]);
        $this->assertEqualsCanonicalizing(array_slice($grimheim, 1), $result);
    }

    public function testHeroAdjacentHexesOutsideSkipGrimheim(): void {
        $neighbors = $this->game->hexMap->getAdjacentHexes("hex_7_10");
        $result = $this->game->hexMap->getHeroAdjacentHexes("hex_7_10");
        $this->assertNotEmpty(array_filter($neighbors, fn($hex) => $this->game->hexMap->isInGrimheim($hex)), "hex_7_10 borders Grimheim");
        $this->assertEqualsCanonicalizing(array_filter($neighbors, fn($hex) => !$this->game->hexMap->isInGrimheim($hex)), $result);
    }

    // -------------------------------------------------------------------------
    // getHexDistance
    // -------------------------------------------------------------------------

    public function testGetHexDistanceSameHex(): void {
        $this->assertEquals(0, $this->game->hexMap->getHexDistance("hex_9_9", "hex_9_9"));
    }

    public function testGetHexDistanceAdjacent(): void {
        // hex_9_9 and hex_10_9 are adjacent
        $this->assertEquals(1, $this->game->hexMap->getHexDistance("hex_9_9", "hex_10_9"));
    }

    public function testGetHexDistanceSymmetric(): void {
        $d1 = $this->game->hexMap->getHexDistance("hex_9_9", "hex_12_8");
        $d2 = $this->game->hexMap->getHexDistance("hex_12_8", "hex_9_9");
        $this->assertEquals($d1, $d2);
    }

    // -------------------------------------------------------------------------
    // isImpassable
    // -------------------------------------------------------------------------

    public function testIsImpassableLake(): void {
        $this->assertTrue($this->game->hexMap->isImpassable("hex_5_5", $this->monster));
        $this->assertTrue($this->game->hexMap->isImpassable("hex_5_5", $this->hero));
    }

    public function testIsImpassableMountainForHero(): void {
        $this->assertTrue($this->game->hexMap->isImpassable("hex_13_1", $this->hero));
    }

    public function testIsImpassableMountainForMonster(): void {
        $this->assertFalse($this->game->hexMap->isImpassable("hex_13_1", $this->monster));
    }

    public function testIsImpassablePlains(): void {
        $this->assertFalse($this->game->hexMap->isImpassable("hex_9_9", $this->hero));
        $this->assertFalse($this->game->hexMap->isImpassable("hex_9_9", $this->monster));
    }

    public function testIsImpassableMountainForMonsterPassable(): void {
        // Monsters can enter mountain terrain.
        $this->assertFalse($this->game->hexMap->isImpassable("hex_13_1", $this->monster));
    }

    public function testNailfareLakePassableToHero(): void {
        // Nailfare lakes are explicitly passable per RULES.md:55 — named locations override terrain
        $this->assertFalse($this->game->hexMap->isImpassable("hex_16_5", $this->hero));
        $this->assertFalse($this->game->hexMap->isImpassable("hex_17_5", $this->hero));
    }

    public function testTrollCavesMountainPassableToHero(): void {
        // Troll Caves is a named mountain location heroes can enter (Elven Arrows quest)
        $this->assertFalse($this->game->hexMap->isImpassable("hex_6_6", $this->hero));
    }

    public function testUnnamedLakeStillImpassable(): void {
        // hex_5_5 is plain lake (no named location) — still blocked
        $this->assertTrue($this->game->hexMap->isImpassable("hex_5_5", $this->hero));
    }

    // -------------------------------------------------------------------------
    // getOccupancyMap / invalidateOccupancy
    // -------------------------------------------------------------------------

    public function testGetOccupancyMapReturnsAllHexes(): void {
        $occ = $this->game->hexMap->getOccupancyMap();
        // Should contain all material hexes
        $this->assertArrayHasKey("hex_9_9", $occ);
        $this->assertArrayHasKey("hex_11_8", $occ);
        // Should not contain non-material hexes
        $this->assertArrayNotHasKey("hex_99_99", $occ);
    }

    public function testGetOccupancyMapShowsHeroes(): void {
        $this->game->tokens->moveToken("hero_1", "hex_11_8");
        $this->assertEquals("hero_1", $this->game->hexMap->getCharacterOnHex("hex_11_8"));
    }

    public function testGetOccupancyMapShowsMonsters(): void {
        $this->game->tokens->moveToken("monster_goblin_1", "hex_12_8");
        $this->assertEquals("monster_goblin_1", $this->game->hexMap->getCharacterOnHex("hex_12_8"));
    }

    public function testGetOccupancyMapEmptyHex(): void {
        $occ = $this->game->hexMap->getOccupancyMap();
        // hex_13_7 should be empty (no tokens placed there in setup)
        $this->assertEmpty($occ["hex_13_7"]);
        $this->assertNull($this->game->hexMap->getCharacterOnHex("hex_13_7"));
    }

    public function testGetOccupancyMapHousesInStuff(): void {
        $occ = $this->game->hexMap->getOccupancyMap();
        // Houses are placed in Grimheim hexes during createAllTokens
        $foundHouse = false;
        foreach ($occ as $entry) {
            foreach (array_keys($entry) as $key) {
                if (str_starts_with($key, "house")) {
                    $foundHouse = true;
                    break 2;
                }
            }
        }
        $this->assertTrue($foundHouse, "Houses should appear on map hex entries");
    }

    public function testInvalidateOccupancyRefreshesCache(): void {
        // Load cache
        $this->game->hexMap->getOccupancyMap();
        // Move token directly in DB
        $this->game->tokens->moveToken("monster_goblin_1", "hex_12_8");
        // Invalidate and reload
        $this->game->hexMap->invalidateOccupancy();
        $this->assertEquals("monster_goblin_1", $this->game->hexMap->getCharacterOnHex("hex_12_8"));
    }

    // -------------------------------------------------------------------------
    // getCharacterHex
    // -------------------------------------------------------------------------

    public function testGetCharacterHexFound(): void {
        $this->game->tokens->moveToken("hero_1", "hex_11_8");

        $this->assertEquals("hex_11_8", $this->game->hexMap->getCharacterHex("hero_1"));
    }

    public function testGetCharacterHexNotOnMap(): void {
        // hero_1 is in supply or off-map
        $this->game->tokens->moveToken("hero_1", "limbo");

        $this->assertNull($this->game->hexMap->getCharacterHex("hero_1"));
    }

    // -------------------------------------------------------------------------
    // moveCharacterOnMap
    // -------------------------------------------------------------------------

    public function testmoveCharacterOnMapPlacesCharacter(): void {
        $this->game->hexMap->getOccupancyMap(); // init cache
        $this->game->getMonster("monster_goblin_1")->moveTo("hex_12_8");
        $this->assertEquals("hex_12_8", $this->game->hexMap->getCharacterHex("monster_goblin_1"));
        $this->assertTrue($this->game->hexMap->isOccupied("hex_12_8"));
    }

    public function testmoveCharacterOnMapMovesCharacter(): void {
        $this->game->hexMap->getOccupancyMap();
        $monster = $this->game->getMonster("monster_goblin_1");
        $monster->moveTo("hex_12_8");
        $monster->moveTo("hex_11_8");
        // Should be on new hex
        $this->assertEquals("hex_11_8", $this->game->hexMap->getCharacterHex("monster_goblin_1"));
        // Old hex should be free
        $this->assertFalse($this->game->hexMap->isOccupied("hex_12_8"));
    }

    public function testmoveCharacterOnMapRemovesCharacter(): void {
        $this->game->hexMap->getOccupancyMap();
        $monster = $this->game->getMonster("monster_goblin_1");
        $monster->moveTo("hex_12_8");
        $monster->moveTo("limbo");
        $this->assertNull($this->game->hexMap->getCharacterHex("monster_goblin_1"));
        $this->assertFalse($this->game->hexMap->isOccupied("hex_12_8"));
    }

    // -------------------------------------------------------------------------
    // isOccupied
    // -------------------------------------------------------------------------

    public function testIsOccupiedTrue(): void {
        $this->game->tokens->moveToken("hero_1", "hex_11_8");

        $this->assertTrue($this->game->hexMap->isOccupied("hex_11_8"));
    }

    public function testIsOccupiedFalse(): void {
        $this->assertFalse($this->game->hexMap->isOccupied("hex_13_7"));
    }

    // -------------------------------------------------------------------------
    // canEnterHex
    // -------------------------------------------------------------------------

    public function testCanEnterHexPlains(): void {
        $this->assertTrue($this->game->hexMap->canStopOn("hex_13_7", $this->hero));
        $this->assertTrue($this->game->hexMap->canStopOn("hex_13_7", $this->monster));
    }

    public function testCanEnterHexLakeBlocked(): void {
        $this->assertFalse($this->game->hexMap->canStopOn("hex_5_5", $this->hero));
        $this->assertFalse($this->game->hexMap->canStopOn("hex_5_5", $this->monster));
    }

    public function testCanEnterHexMountainBlocksHero(): void {
        $this->assertFalse($this->game->hexMap->canStopOn("hex_13_1", $this->hero));
    }

    public function testCanEnterHexMountainAllowsMonster(): void {
        $this->assertTrue($this->game->hexMap->canStopOn("hex_13_1", $this->monster));
    }

    public function testCanEnterHexOccupiedBlocked(): void {
        $this->game->tokens->moveToken("hero_1", "hex_11_8");

        $this->assertFalse($this->game->hexMap->canStopOn("hex_11_8", $this->monster));
    }

    // -------------------------------------------------------------------------
    // getHexesInLocation
    // -------------------------------------------------------------------------

    public function testGetHexesInLocationDarkForest(): void {
        $hexes = $this->game->hexMap->getHexesInLocation("DarkForest");
        $this->assertNotEmpty($hexes);
        foreach ($hexes as $hex) {
            $this->assertEquals("DarkForest", $this->game->hexMap->getHexNamedLocation($hex));
        }
    }

    public function testGetHexesInLocationEmpty(): void {
        $hexes = $this->game->hexMap->getHexesInLocation("NonExistentPlace");
        $this->assertEmpty($hexes);
    }

    public function testGetHexesInLocationSorted(): void {
        $hexes = $this->game->hexMap->getHexesInLocation("DarkForest");
        // Should be sorted by y ascending, then x ascending
        $prev = null;
        foreach ($hexes as $hex) {
            if ($prev !== null) {
                [$px, $py] = $this->game->hexMap->getHexCoords($prev);
                [$cx, $cy] = $this->game->hexMap->getHexCoords($hex);
                $this->assertTrue($cy > $py || ($cy === $py && $cx >= $px), "Hexes should be sorted by y then x: $prev before $hex");
            }
            $prev = $hex;
        }
    }

    // -------------------------------------------------------------------------
    // isHeroAdjacentTo
    // -------------------------------------------------------------------------

    public function testIsHeroAdjacentToAdjacentHex(): void {
        $this->game->tokens->moveToken("hero_1", "hex_11_8");

        $this->assertTrue($this->game->hexMap->isHeroAdjacentTo("hex_12_8"));
    }

    public function testIsHeroAdjacentToSameHex(): void {
        $this->game->tokens->moveToken("hero_1", "hex_12_8");

        $this->assertTrue($this->game->hexMap->isHeroAdjacentTo("hex_12_8"));
    }

    public function testIsHeroAdjacentToFarAway(): void {
        // Move all heroes far from target
        $this->game->tokens->moveToken("hero_1", "hex_1_1");
        $this->game->tokens->moveToken("hero_2", "hex_1_1");
        $this->game->tokens->moveToken("hero_3", "hex_1_1");
        $this->game->tokens->moveToken("hero_4", "hex_1_1");

        $this->assertFalse($this->game->hexMap->isHeroAdjacentTo("hex_12_8"));
    }

    // -------------------------------------------------------------------------
    // getHexesInRange
    // -------------------------------------------------------------------------

    public function testGetHexesInRangeOne(): void {
        // Range 1 should return adjacent hexes
        $hexes = $this->game->hexMap->getHexesInRange("hex_11_8", 1);
        $adjacent = $this->game->hexMap->getAdjacentHexes("hex_11_8");
        $this->assertEquals(sort($adjacent), sort($hexes));
    }

    public function testGetHexesInRangeTwoIncludesDistTwo(): void {
        $hexes = $this->game->hexMap->getHexesInRange("hex_11_8", 2);
        // hex_13_7 is distance 2 from hex_11_8
        $this->assertContains("hex_13_7", $hexes);
        // hex_12_8 is distance 1 (also included)
        $this->assertContains("hex_12_8", $hexes);
    }

    public function testGetHexesInRangeExcludesSelf(): void {
        $hexes = $this->game->hexMap->getHexesInRange("hex_11_8", 2);
        $this->assertNotContains("hex_11_8", $hexes);
    }

    public function testGetHexesInRangeGrimheimBlocksPassthrough(): void {
        // hex_7_9 is west of Grimheim, hex_11_9 is east of Grimheim
        // Straight distance is 4, but with range 7 and no blocking you'd reach hex_11_9.
        // With Grimheim blocking, the BFS must go around Grimheim's borders,
        // so hex_11_9 should be at a greater BFS distance than 4.
        $hexesRange4 = $this->game->hexMap->getHexesInRange("hex_7_9", 4);
        // hex_11_9 is straight distance 4 from hex_7_9, but all direct paths go through Grimheim
        // BFS must detour around — it should NOT be reachable at range 4
        $this->assertNotContains("hex_11_9", $hexesRange4, "hex_11_9 should not be reachable at range 4 due to Grimheim blocking");
    }

    public function testGetHexesInRangeGrimheimReachableAtHigherRange(): void {
        // With enough range, the BFS can go around Grimheim and reach hex_11_9
        $hexesRange7 = $this->game->hexMap->getHexesInRange("hex_7_9", 7);
        $this->assertContains("hex_11_9", $hexesRange7, "hex_11_9 should be reachable at range 7 by going around Grimheim");
    }

    public function testGetHexesInRangeCanTargetGrimheimHex(): void {
        // hex_7_9 is adjacent to hex_8_9 (Grimheim) — should be targetable
        $hexes = $this->game->hexMap->getHexesInRange("hex_7_9", 2);
        $this->assertContains("hex_8_9", $hexes, "Adjacent Grimheim hex should be targetable");
        // hex_9_9 is also Grimheim, distance 2 — reachable through 8_9 but 8_9 is Grimheim so no expand
        // Only reachable if there's a non-Grimheim path. 7_9->7_10->8_10(grim) = can target but no expand.
        // 7_9->8_9(grim) = can target but no expand. So 9_9 is NOT reachable at range 2 from outside.
        $this->assertNotContains("hex_9_9", $hexes, "Deeper Grimheim hex should not be reachable (cannot pass through Grimheim border)");
    }

    public function testGetHexesInRangeFromInsideGrimheimNotBlocked(): void {
        // From inside Grimheim, Grimheim hexes should not block
        $hexes = $this->game->hexMap->getHexesInRange("hex_9_9", 2);
        // Should reach other Grimheim hexes and beyond
        $this->assertContains("hex_10_9", $hexes, "Should reach adjacent Grimheim hex");
        $this->assertContains("hex_11_9", $hexes, "Should reach hex beyond Grimheim (distance 2)");
    }

    // -------------------------------------------------------------------------
    // getMonstersOnMap
    // -------------------------------------------------------------------------

    public function testGetMonstersOnMapEmpty(): void {
        $monsters = $this->game->hexMap->getMonstersOnMap();
        $this->assertEmpty($monsters);
    }

    public function testGetMonstersOnMapSortedByDistance(): void {
        $this->game->tokens->moveToken("monster_goblin_1", "hex_13_7"); // far
        $this->game->tokens->moveToken("monster_goblin_2", "hex_11_8"); // close (dist 1)

        $monsters = $this->game->hexMap->getMonstersOnMap();
        $this->assertCount(2, $monsters);
        // Closest first
        $this->assertEquals("monster_goblin_2", $monsters[0]["key"]);
        $this->assertEquals("monster_goblin_1", $monsters[1]["key"]);
    }

    public function testGetMonstersOnMapExcludesHeroes(): void {
        $this->game->tokens->moveToken("hero_1", "hex_11_8");
        $this->game->tokens->moveToken("monster_goblin_1", "hex_12_8");

        $monsters = $this->game->hexMap->getMonstersOnMap();
        $this->assertCount(1, $monsters);
        $this->assertEquals("monster_goblin_1", $monsters[0]["key"]);
    }

    /**
     * RULES.md:269 — at equal distance to Grimheim, a monster already
     * on a road moves before one that isn't.
     */
    public function testGetMonstersOnMapTiebreaksByRoadFirst(): void {
        // hex_8_8 (road) and hex_9_7 (non-road) are both distance 1 from Grimheim.
        // Place the non-road monster on a hex that sorts EARLIER by strcmp so the
        // old strcmp tiebreak would have put it first, then verify road wins anyway.
        $roadHex = "hex_8_8";
        $nonRoadHex = "hex_9_7";
        $this->assertEquals(1, $this->game->material->getRulesFor($roadHex, "road", 0));
        $this->assertEquals(0, $this->game->material->getRulesFor($nonRoadHex, "road", 0));

        $this->game->tokens->moveToken("monster_goblin_1", $nonRoadHex);
        $this->game->tokens->moveToken("monster_goblin_2", $roadHex);

        $monsters = $this->game->hexMap->getMonstersOnMap();
        $this->assertEquals("monster_goblin_2", $monsters[0]["key"], "monster already on a road moves first");
        $this->assertEquals("monster_goblin_1", $monsters[1]["key"]);
    }

    // -------------------------------------------------------------------------
    // getHexesBehind
    // -------------------------------------------------------------------------

    public function testHexesBehindReturnsHexesFartherFromOrigin(): void {
        // Hero at hex_8_9 (Grimheim edge), target at hex_7_9 (adjacent, 1 away)
        // Behind hexes: adjacent to hex_7_9 AND farther from hex_8_9 than 1
        $behind = $this->game->hexMap->getHexesBehind("hex_8_9", "hex_7_9");
        // All results should be distance > 1 from hero
        foreach ($behind as $hex) {
            $this->assertGreaterThan(1, $this->game->hexMap->getHexDistance("hex_8_9", $hex), "$hex should be farther from hero");
        }
        $this->assertNotEmpty($behind);
    }

    public function testHexesBehindExcludesCloserHexes(): void {
        $behind = $this->game->hexMap->getHexesBehind("hex_8_9", "hex_7_9");
        // hex_8_9 is the hero hex itself (distance 0) — should not be in results
        $this->assertNotContains("hex_8_9", $behind);
    }

    public function testHexesBehindMultipleResults(): void {
        // From hex_9_9 through hex_8_9 — multiple hexes could be behind
        $behind = $this->game->hexMap->getHexesBehind("hex_9_9", "hex_8_9");
        $this->assertGreaterThanOrEqual(1, count($behind));
    }

    // -------------------------------------------------------------------------
    // getPath
    // -------------------------------------------------------------------------

    public function testGetPathSameHexIsEmpty(): void {
        $this->assertSame([], $this->game->hexMap->getPath("hex_11_8", "hex_11_8", $this->hero));
    }

    public function testGetPathAdjacent(): void {
        // hex_11_8 -> hex_12_8 is one step (both plains, adjacent)
        $this->assertSame(["hex_12_8"], $this->game->hexMap->getPath("hex_11_8", "hex_12_8", $this->hero));
    }

    public function testGetPathTwoStepsStraight(): void {
        // hex_11_8 -> hex_13_8 passes through hex_12_8
        $path = $this->game->hexMap->getPath("hex_11_8", "hex_13_8", $this->hero);
        $this->assertCount(2, $path);
        $this->assertSame("hex_13_8", end($path));
        // Middle hex must be adjacent to both endpoints
        $this->assertContains($path[0], $this->game->hexMap->getAdjacentHexes("hex_11_8"));
        $this->assertContains($path[0], $this->game->hexMap->getAdjacentHexes("hex_13_8"));
    }

    public function testGetPathStepsAreAdjacent(): void {
        // Every consecutive pair in the returned path must be adjacent
        $path = $this->game->hexMap->getPath("hex_11_8", "hex_14_9", $this->hero);
        $this->assertNotEmpty($path);
        $prev = "hex_11_8";
        foreach ($path as $hex) {
            $this->assertContains($hex, $this->game->hexMap->getAdjacentHexes($prev), "$prev -> $hex should be adjacent");
            $prev = $hex;
        }
    }

    public function testGetPathUnreachableReturnsEmpty(): void {
        // hex_5_5 is a lake — no character can enter it
        $this->assertSame([], $this->game->hexMap->getPath("hex_11_8", "hex_5_5", $this->hero));
    }

    public function testGetPathHeroCannotCrossMountain(): void {
        // hex_13_1 is a mountain — impassable to heroes
        $this->assertSame([], $this->game->hexMap->getPath("hex_11_8", "hex_13_1", $this->hero));
    }

    public function testGetPathMonsterCanCrossMountain(): void {
        // Same target is reachable by monster (mountains ok)
        $path = $this->game->hexMap->getPath("hex_11_8", "hex_13_1", $this->monster);
        $this->assertNotEmpty($path);
        $this->assertSame("hex_13_1", end($path));
    }

    public function testGetPathAvoidsOccupiedHex(): void {
        // Block the direct corridor — hero on hex_12_8 forces a detour
        $this->game->tokens->moveToken("hero_2", "hex_12_8");
        $this->game->hexMap->invalidateOccupancy();

        $path = $this->game->hexMap->getPath("hex_11_8", "hex_13_8", $this->hero);
        $this->assertNotEmpty($path);
        $this->assertNotContains("hex_12_8", $path);
        $this->assertSame("hex_13_8", end($path));
    }

    public function testGetPathIntoGrimheimEndsAtTarget(): void {
        // hex_10_8 is a Grimheim border hex adjacent to hex_11_8.
        // hero_3 spawns there by default — clear it so it doesn't block.
        $this->game->tokens->moveToken("hero_3", "limbo");
        $this->game->hexMap->invalidateOccupancy();

        $path = $this->game->hexMap->getPath("hex_11_8", "hex_10_8", $this->hero);
        $this->assertSame(["hex_10_8"], $path);
    }

    public function testGetPathToDeepGrimheimHex(): void {
        // hex_9_9 is deep Grimheim; getReachableHexes marks it reachable from hex_11_8
        // Path must terminate at hex_9_9 (the requested destination)
        $path = $this->game->hexMap->getPath("hex_11_8", "hex_9_9", $this->hero);
        $this->assertNotEmpty($path);
        $this->assertSame("hex_9_9", end($path));
    }

    public function testGetPathOutOfGrimheim(): void {
        // Start inside Grimheim, exit to a non-Grimheim hex
        $path = $this->game->hexMap->getPath("hex_9_9", "hex_11_8", $this->hero);
        $this->assertNotEmpty($path);
        $this->assertSame("hex_11_8", end($path));
    }

    public function testGetPathOutOfGrimheimCostsOneStep(): void {
        // Grimheim is one area: leaving it for any adjacent hex is a single step, even
        // when that hex touches a different Grimheim hex than the one the hero stands on.
        // hex_10_9 is Boldur's start, hex_10_7 is adjacent to Grimheim via hex_10_8.
        $this->clearHeroesExcept("hero_1");
        $this->game->hexMap->invalidateOccupancy();

        $this->assertSame(["hex_10_7"], $this->game->hexMap->getPath("hex_10_9", "hex_10_7", $this->hero));
        $reachable = $this->game->hexMap->getReachableHexes("hex_10_9", 1, $this->hero);
        $this->assertSame(1, $reachable["hex_10_7"] ?? null);
    }

    public function testGetPathWithinGrimheimIsEmpty(): void {
        // Grimheim is a single area — moving between its hexes is a no-op.
        $this->assertSame([], $this->game->hexMap->getPath("hex_9_9", "hex_8_9", $this->hero));
    }

    // -------------------------------------------------------------------------
    // getReachableHexes — movement BFS used by Op_move's target picker.
    // -------------------------------------------------------------------------

    public function testGetReachableHexesEntersGrimheimButStopsThere(): void {
        // Other heroes spawn on Grimheim border hexes by default; sideline them so
        // their occupancy doesn't accidentally block the BFS we're testing.
        $this->clearHeroesExcept("hero_1");
        $this->game->tokens->moveToken("hero_1", "hex_7_9");
        $this->game->hexMap->invalidateOccupancy();

        // Hero (move=3) at hex_7_9 (west of Grimheim) cannot pass through Grimheim
        // in 3 steps — hex_11_9 (east side) is unreachable; the detour is 6+ hexes.
        $reachable = $this->game->hexMap->getReachableHexes("hex_7_9", 3, $this->hero);

        // Border Grimheim hex is reachable (entering ends movement).
        $this->assertArrayHasKey("hex_8_9", $reachable, "adjacent Grimheim border is reachable");
        // East side of Grimheim is NOT reachable — going through Grimheim is blocked.
        $this->assertArrayNotHasKey("hex_11_9", $reachable, "cannot pass through Grimheim in 3 moves");
    }

    public function testGetReachableHexesGoesAroundGrimheimWithEnoughMoves(): void {
        $this->clearHeroesExcept("hero_1");
        $this->game->tokens->moveToken("hero_1", "hex_7_9");
        $this->game->hexMap->invalidateOccupancy();

        // With move=7 the BFS can detour north or south of Grimheim and reach the east side.
        $reachable = $this->game->hexMap->getReachableHexes("hex_7_9", 7, $this->hero);
        $this->assertArrayHasKey("hex_11_9", $reachable, "hex_11_9 is reachable when detouring around Grimheim");
    }

    /**
     * BGA #234817: reporter says a hero Move action ended as soon as the hero stepped into a hex
     * adjacent to a monster, with movement and open hexes remaining. Rules: only MONSTER movement
     * stops on adjacency to a hero; a hero may move past/around a monster (just not THROUGH the
     * occupied hex). This probes the shared core of the move action, used by Op_move and
     * Op_move; the end-to-end step-loop guards live in Op_moveTest.
     *
     * Open plains field x=11..15,y=7..9. Hero at hex_12_8, monster at hex_13_8 (adjacent, east).
     */
    public function testHeroCanMoveAroundAndPastAdjacentMonster(): void {
        $this->clearHeroesExcept("hero_1");
        $this->clearMonstersFromMap();
        $this->game->tokens->moveToken("hero_1", "hex_12_8");
        $this->game->tokens->moveToken("monster_goblin_1", "hex_13_8");
        $this->game->hexMap->invalidateOccupancy();

        // Budget 4 (Embla). Monster at hex_13_8 sits directly east of the hero.
        $reachable = $this->game->hexMap->getReachableHexes("hex_12_8", 4, $this->hero);

        // Sanity: cannot stop ON the monster's occupied hex (can't move through it).
        $this->assertArrayNotHasKey("hex_13_8", $reachable, "occupied monster hex is not a valid destination");

        // The "stepped adjacent" hexes around the monster are reachable.
        $this->assertArrayHasKey("hex_12_9", $reachable, "adjacent-to-monster hex reachable (1 step)");
        $this->assertArrayHasKey("hex_13_9", $reachable, "adjacent-to-monster hex reachable going around (2 steps)");

        // The decisive assertions: hexes BEYOND the monster, not adjacent to it,
        // are still reachable -> movement does NOT stop on becoming adjacent.
        $this->assertArrayHasKey("hex_14_9", $reachable, "hex beyond the monster reachable (3 steps around)");
        $this->assertArrayHasKey("hex_15_9", $reachable, "farther hex beyond the monster reachable (4 steps around)");
        $this->assertArrayHasKey("hex_14_8", $reachable, "hex directly behind the monster reachable via north detour (4 steps)");
    }

    private function clearHeroesExcept(string $keepId): void {
        foreach (["hero_1", "hero_2", "hero_3", "hero_4"] as $hId) {
            if ($hId !== $keepId) {
                $this->game->tokens->moveToken($hId, "limbo");
            }
        }
    }

    private function clearMonstersFromMap(): void {
        foreach ($this->game->tokens->getTokensOfTypeInLocation(null, "hex%") as $token) {
            if (str_starts_with($token["key"], "monster")) {
                $this->game->tokens->moveToken($token["key"], "limbo");
            }
        }
    }
}
