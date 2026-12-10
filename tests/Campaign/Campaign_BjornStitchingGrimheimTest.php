<?php

declare(strict_types=1);

require_once __DIR__ . "/CampaignBase.php";

/**
 * BGA #256311: Stitching ignores heroes elsewhere in Grimheim.
 */
class Campaign_BjornStitchingGrimheimTest extends CampaignBaseTest {
    protected function setUp(): void {
        parent::setUp();
        $this->setupGame([1, 2]); // Bjorn, Alva
        $this->clearMonstersFromMap();
    }

    public function testStitchingInGrimheimOffersHeroOnNonAdjacentGrimheimHex(): void {
        $color = $this->getActivePlayerColor();
        $bjorn = $this->game->getHeroTokenId($color);
        $this->assertEquals("hero_1", $bjorn);
        $alva = "hero_2";

        $grimheim = $this->game->hexMap->getHexesInGrimheim();
        $bjornHex = $grimheim[0];
        $alvaHex = null;
        foreach ($grimheim as $hex) {
            if ($hex !== $bjornHex && $this->game->hexMap->getHexDistance($bjornHex, $hex) > 1) {
                $alvaHex = $hex;
                break;
            }
        }
        $this->assertNotNull($alvaHex, "need two non-adjacent Grimheim hexes");
        $this->game->tokens->moveToken($bjorn, $bjornHex);
        $this->game->tokens->moveToken($alva, $alvaHex);

        $this->game->tokens->dbSetTokenLocation("card_ability_1_7", "tableau_$color", 0);
        $this->game->effect_moveCrystals($bjorn, "red", 2, $bjorn, ["message" => ""]);
        $this->game->effect_moveCrystals($bjorn, "red", 4, $alva, ["message" => ""]);

        $this->respond("card_ability_1_7");
        $this->confirmCardEffect();

        // RULES "Grimheim": heroes inside Grimheim are adjacent to each other
        $this->assertOperation("heal");
        $this->assertValidTarget($alvaHex);
        $this->respond($alvaHex);
        $this->assertEquals(2, $this->countDamage($bjorn));
        $this->assertEquals(3, $this->countDamage($alva));
    }

    public function testStitchingOutsideGrimheimIgnoresHeroInsideNextToIt(): void {
        $color = $this->getActivePlayerColor();
        $bjorn = $this->game->getHeroTokenId($color);
        $alva = "hero_2";
        $bjornHex = "hex_7_10";
        $alvaHex = array_values(array_filter($this->game->hexMap->getAdjacentHexes($bjornHex), fn($hex) => $this->game->hexMap->isInGrimheim($hex)))[0];
        $this->game->tokens->moveToken($bjorn, $bjornHex);
        $this->game->tokens->moveToken($alva, $alvaHex);

        $this->game->tokens->dbSetTokenLocation("card_ability_1_7", "tableau_$color", 0);
        $this->game->effect_moveCrystals($bjorn, "red", 2, $bjorn, ["message" => ""]);
        $this->game->effect_moveCrystals($bjorn, "red", 4, $alva, ["message" => ""]);

        $this->respond("card_ability_1_7");
        $this->confirmCardEffect();

        // RULES "Grimheim": heroes inside cannot interact with characters outside
        $this->assertOperation("turn");
        $this->assertEquals(1, $this->countDamage($bjorn));
        $this->assertEquals(4, $this->countDamage($alva));
    }
}
