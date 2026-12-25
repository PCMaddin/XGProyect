<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Game;

use App\Core\Enumerators\ShipsEnumerator as Ships;
use App\Services\Game\JumpGateService;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regression: a request sent by hand took solar satellites and crawlers
 * through the gate, which cannot fly.
 */
#[CoversClass(JumpGateService::class)]
class JumpGateServiceTest extends TestCase
{
    public function testOnlyShipsThatFlyJump(): void
    {
        $canJump = static fn (int $ship): mixed => (new ReflectionMethod(JumpGateService::class, 'canJump'))->invoke(app(JumpGateService::class), $ship);

        foreach ([Ships::SHIP_SMALL_CARGO_SHIP, Ships::SHIP_DEATHSTAR, Ships::SHIP_ESPIONAGE_PROBE] as $ship) {
            $this->assertTrue($canJump($ship), (string) $ship);
        }

        // satellite, crawler, a building, a defence, nothing
        foreach ([212, 217, 41, 401, 299, 0] as $id) {
            $this->assertFalse($canJump($id), (string) $id);
        }
    }
}
