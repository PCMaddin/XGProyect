<?php

declare(strict_types=1);

namespace Tests\Unit\App\Libraries\Missions;

use App\Libraries\BattleEngine\Core\BattleReport;
use App\Libraries\PlanetLib;
use App\Services\FormatService;
use App\Models\Planets;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use ReflectionProperty;
use Tests\DatabaseTestCase;
use App\Core\Enumerators\PlanetTypesEnumerator;
use App\Libraries\Missions\Attack;
use App\Libraries\Missions\Destroy;

/**
 * Regression tests for two crashes of the combat missions:
 *
 * - Attack: creating a moon from the battle debris read `planet_id` from the
 *   empty "no moon yet" row ("undefined array key").
 * - Destroy: a won battle without surviving death stars read the death star
 *   count from a missing key ("undefined array key").
 *
 * Plus the moon diameter from the battle and the death star losses.
 */
class CombatMoonTest extends DatabaseTestCase
{
    private static function moons(): int
    {
        return Planets::query()
            ->where(['planet_galaxy' => 1, 'planet_system' => 5, 'planet_planet' => 7, 'planet_type' => PlanetTypesEnumerator::MOON])
            ->count();
    }

    /**
     * @phpstan-impure
     */
    private static function destruction(Destroy $destroy): mixed
    {
        return (new ReflectionProperty(Destroy::class, 'destruction'))->getValue($destroy);
    }

    public function testAttackCreatesTheMoonOnlyOnce(): void
    {
        DB::table('options')->insert([
            ['name' => 'initial_fields', 'value' => '163', 'type' => '32'],
            ['name' => 'metal_basic_income', 'value' => '0', 'type' => '32'],
            ['name' => 'crystal_basic_income', 'value' => '0', 'type' => '32'],
            ['name' => 'deuterium_basic_income', 'value' => '0', 'type' => '32'],
        ]);
        (new PlanetLib())->setNewPlanet(1, 5, 7, 2);

        $afterBattle = new ReflectionMethod(Attack::class, 'afterBattle');
        $row = ['fleet_end_galaxy' => 1, 'fleet_end_system' => 5, 'fleet_end_planet' => 7];

        $target = ['planet_name' => 'Target', 'planet_type' => PlanetTypesEnumerator::PLANET, 'planet_destroyed' => 0];

        foreach ([[7654, 1], [3000, 0]] as [$diameter, $rolls]) {
            $report = $this->createMock(BattleReport::class);
            // around a planet with a moon none is rolled: the report announced it
            $report->expects($this->exactly($rolls))->method('tryMoon')->willReturn(['size' => $diameter, 'name' => 'Moon']);
            $afterBattle->invoke(app(Attack::class), $row, $report, $target, ['id' => 2]);
            $this->assertSame(1, self::moons(), 'after ' . $diameter);
        }

        // the diameter rolled by the battle, not a random one
        $this->assertSame(7654, Planets::query()
            ->where(['planet_galaxy' => 1, 'planet_system' => 5, 'planet_planet' => 7, 'planet_type' => PlanetTypesEnumerator::MOON])
            ->value('planet_diameter'));

        // regression: the destroyed moon counted, none was rolled. A planet
        // that was given up and a moon get none
        Planets::query()->where('planet_type', PlanetTypesEnumerator::MOON)->update(['planet_destroyed' => time()]);

        foreach ([[['planet_destroyed' => time()], 0], [['planet_type' => PlanetTypesEnumerator::MOON], 0], [[], 1]] as [$changes, $rolls]) {
            $report = $this->createMock(BattleReport::class);
            $report->expects($this->exactly($rolls))->method('tryMoon')->willReturn(['size' => 5000, 'name' => 'Moon']);
            $afterBattle->invoke(app(Attack::class), $row, $report, $changes + $target, ['id' => 2]);
            $this->assertSame(1, self::moons());
        }

        $this->assertSame(5000, Planets::query()->where('planet_type', PlanetTypesEnumerator::MOON)->where('planet_destroyed', 0)->value('planet_diameter'));
    }

    public function testDestroyWithoutSurvivingDeathStarsMakesNoAttempt(): void
    {
        $destroy = new RecordingDestroy(app(FormatService::class));
        $onVictory = new ReflectionMethod(Destroy::class, 'onAttackerVictory');

        $this->assertSame([206 => 10], $onVictory->invoke($destroy, 1, ['planet_diameter' => 8000, 'planet_type' => 3], [206 => 10]));
        $this->assertSame(
            ['attempted' => false, 'destroyed' => 'none', 'moonChance' => 0, 'dsChance' => 0],
            self::destruction($destroy)
        );
        $this->assertSame([], $destroy->recordedCalls());
    }

    /**
     * Regression: a planet was destroyed like a moon by a request that
     * named the planet as the target.
     */
    public function testOnlyAMoonIsDestroyed(): void
    {
        $destroy = new RecordingDestroy(app(FormatService::class));

        (new ReflectionMethod(Destroy::class, 'onAttackerVictory'))->invoke($destroy, 1, ['planet_diameter' => 8000, 'planet_type' => 1], [214 => 200]);
        $this->assertSame(['attempted' => false, 'destroyed' => 'none', 'moonChance' => 0, 'dsChance' => 0], self::destruction($destroy));
    }

    /**
     * Regression: when the death stars were destroyed, the whole attacking
     * fleet was removed and the lost ships were not counted.
     */
    public function testDestroyedDeathStarsAreTheOnlyLoss(): void
    {
        $destroy = new RecordingDestroy(app(FormatService::class));
        $onVictory = new ReflectionMethod(Destroy::class, 'onAttackerVictory');

        // seed 10: the moon survives, the death stars are destroyed
        mt_srand(10);
        $returning = $onVictory->invoke($destroy, 1, ['planet_diameter' => 8000, 'planet_type' => 3], [206 => 10, 214 => 2]);

        $this->assertSame(
            ['attempted' => true, 'destroyed' => 'ds', 'moonChance' => 15, 'dsChance' => 45],
            self::destruction($destroy)
        );
        $this->assertSame([206 => 10], $returning);
        $this->assertSame([['updateLostShipsAndDefensePoints', 1, [214 => 2]]], $destroy->recordedCalls());
    }
}
