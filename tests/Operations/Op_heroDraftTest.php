<?php

declare(strict_types=1);

use Bga\Games\Fate\StateConstants;
use Bga\Games\Fate\Stubs\GameUT;

/** Op_heroDraft: 2p draft, PCOLOR player picks first, BCOLOR player second. */
class Op_heroDraftTest extends AbstractOpTestCase {
    private int $firstId;
    private int $secondId;

    protected function setUp(): void {
        $this->game = new GameUT();
        $this->game->setPlayersNumber(2);
        $this->game->setGameStateValue("var_hero_draft", 1);
        $this->firstId = $this->game->custom_getPlayerIdByColor(PCOLOR);
        $this->secondId = $this->game->custom_getPlayerIdByColor(BCOLOR);
        $this->game->gamestate->changeActivePlayer($this->firstId);
        $this->game->setupGameTables();
        $this->game->gamestate->jumpToState(StateConstants::STATE_GAME_DISPATCH);
        $this->owner = PCOLOR;
        $this->game->clearMachine();
        $this->createOp();
    }

    private function opTypes(): array {
        return array_values(array_map(fn($o) => $o["type"] . ":" . $o["owner"], $this->game->machine->db->getOperations()));
    }

    public function testAllHeroesAvailableBeforeAnyPick(): void {
        $this->assertValidTargetCount(4);
        $this->assertNull($this->game->tokens->getTokenLocation("marker_" . PCOLOR . "_1"), "no color tokens yet");
    }

    public function testPickHeldByUndraftedPlayerSwapsColors(): void {
        $this->call_resolve("hero_2");
        $this->assertEquals(BCOLOR, $this->game->getPlayerColorById($this->firstId));
        $this->assertEquals(PCOLOR, $this->game->getPlayerColorById($this->secondId));
        $this->assertEquals(2, $this->game->getHeroNumber(BCOLOR));
        $this->assertEquals("tableau_" . BCOLOR, $this->game->tokens->getTokenLocation("marker_" . BCOLOR . "_3"));
        $this->assertEquals(["heroDraft:" . PCOLOR], $this->opTypes(), "second player picks next");
    }

    public function testPickUnheldColorKeepsOtherPlayer(): void {
        $red = $this->game->getHeroColor(4);
        $this->call_resolve("hero_4");
        $this->assertEquals($red, $this->game->getPlayerColorById($this->firstId));
        $this->assertEquals(BCOLOR, $this->game->getPlayerColorById($this->secondId));
        $this->assertEquals(["heroDraft:" . BCOLOR], $this->opTypes());

        $this->owner = BCOLOR;
        $this->createOp();
        $this->assertNotValidTarget("hero_4");
        $this->assertValidTargetCount(3);
    }

    public function testLastPickStartsFirstTurnWithUnusedHeroesRemoved(): void {
        $this->call_resolve("hero_3");
        $this->owner = $this->game->getPlayerColorById($this->secondId);
        $this->game->clearMachine();
        $this->createOp();
        $this->call_resolve("hero_1");

        $firstColor = $this->game->getHeroColor(3);
        $this->assertEquals(["reinforcement:$firstColor", "turnStart:$firstColor"], $this->opTypes());
        $this->assertEquals("limbo", $this->game->tokens->getTokenLocation("hero_2"));
        $this->assertEquals("limbo", $this->game->tokens->getTokenLocation("hero_4"));
        $this->assertNotEquals("limbo", $this->game->tokens->getTokenLocation("hero_1"));
    }

    public function testPickSendsReloadNotification(): void {
        $this->call_resolve("hero_1");
        $types = array_column($this->game->notify->_getNotifications(), "type");
        $this->assertContains("undoRestorePoint", $types);
    }
}
