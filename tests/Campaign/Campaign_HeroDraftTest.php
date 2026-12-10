<?php

declare(strict_types=1);

use Bga\Games\Fate\StateConstants;

require_once __DIR__ . "/CampaignBase.php";

/** Option "Hero Draft": players pick heroes in turn order, colors follow the picked hero (BGA #255224). */
class Campaign_HeroDraftTest extends CampaignBaseTest {
    /** @var int[] player ids in turn order */
    private array $playerIds;

    protected function setUp(): void {
        parent::setUp();
        $this->setupDraft(3);
    }

    private function setupDraft(int $playerCount): void {
        $this->rebuildGame();
        $this->game->setPlayersNumber($playerCount);
        $this->game->loadDbState([]);
        $this->game->setGameStateValue("var_hero_draft", 1);
        $this->game->setupGameTables();
        $this->game->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
        $this->driver->runDispatchLoop();
        $this->driver->emitGameStateChange();
        $this->playerIds = $this->game->getPlayerIdsInOrder($this->game->getFirstPlayer());
    }

    private function pick(int $playerId, int $heroNo): void {
        $this->assertEquals($playerId, (int) $this->game->getActivePlayerId(), "picking player is active");
        $this->game->_setCurrentPlayerId($playerId);
        $this->assertOperation("heroDraft");
        $this->respond("hero_$heroNo");
    }

    private function colorOf(int $playerId): string {
        return $this->game->getPlayerColorById($playerId);
    }

    public function testSetupWaitsForFirstPlayerPick(): void {
        $this->assertEquals($this->playerIds[0], (int) $this->game->getActivePlayerId());
        $this->assertOperation("heroDraft");
        $this->assertEquals(["hero_1", "hero_2", "hero_3", "hero_4"], $this->getOpArgs()["target"]);
        foreach ($this->playerIds as $playerId) {
            $this->assertEquals(0, $this->game->getHeroNumber($this->colorOf($playerId), false));
            $this->assertNull(
                $this->game->tokens->getTokenLocation("marker_" . $this->colorOf($playerId) . "_1"),
                "no color tokens before the pick"
            );
        }
        $this->assertEquals(0, $this->game->getAllDatas()["players"][$this->playerIds[0]]["heroNo"]);
    }

    public function testDraftSwapsColorsAndStartsFirstTurn(): void {
        [$first, $second, $third] = $this->playerIds;
        $firstColorBefore = $this->colorOf($first);
        $this->assertEquals($this->game->getHeroColor(3), $this->colorOf($third), "precondition: third holds hero 3 color");

        $this->pick($first, 3);
        $this->assertEquals($this->game->getHeroColor(3), $this->colorOf($first));
        $this->assertEquals($firstColorBefore, $this->colorOf($third), "undrafted holder gets the picker's old color");
        $this->assertEquals("tableau_" . $this->colorOf($first), $this->tokenLocation("card_hero_3_1"));

        $this->pick($second, 4); // hero 4 color is unheld in 3p
        $this->assertNotValidTarget("hero_3");
        $this->assertNotValidTarget("hero_4");
        $this->pick($third, 2);

        $this->assertEquals($this->game->getHeroColor(4), $this->colorOf($second));
        $this->assertEquals($this->game->getHeroColor(2), $this->colorOf($third));
        $this->assertEquals("limbo", $this->tokenLocation("hero_1"));
        $this->assertEquals($first, (int) $this->game->getActivePlayerId(), "first player starts turn 1");
        $this->game->_setCurrentPlayerId($first);
        $this->assertOperation("turn");
    }

    public function testFourPlayerLastPickIsAutomatic(): void {
        $this->setupDraft(4);
        [$first, $second, $third, $fourth] = $this->playerIds;
        $this->pick($first, 4);
        $this->pick($second, 3);
        $this->pick($third, 2);

        $this->assertEquals($this->game->getHeroColor(1), $this->colorOf($fourth));
        $this->assertEquals(1, $this->game->getHeroNumber($this->colorOf($fourth)));
        $this->assertEquals($first, (int) $this->game->getActivePlayerId(), "first player starts turn 1");
        $this->game->_setCurrentPlayerId($first);
        $this->assertOperation("turn");
    }

    /** Waiting players only get public args: the draft must tell them to hide Undo, a normal turn must not send ui */
    public function testPublicArgsHideUndoOnlyDuringDraft(): void {
        $this->assertSame(["undo" => false], $this->getStateArgs(false)["args"]["ui"] ?? null);

        [$first, $second, $third] = $this->playerIds;
        $this->pick($first, 1);
        $this->pick($second, 2);
        $this->pick($third, 3);
        $this->assertArrayNotHasKey("ui", $this->getStateArgs(false)["args"]);
    }

    public function testZombiePicksAHero(): void {
        $first = $this->playerIds[0];
        $this->driver->runZombie($first);
        $this->assertGreaterThan(0, $this->game->getHeroNumber($this->colorOf($first), false));
        $this->assertEquals($this->playerIds[1], (int) $this->game->getActivePlayerId());
    }
}
