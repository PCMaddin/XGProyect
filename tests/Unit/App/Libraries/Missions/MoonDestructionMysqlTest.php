<?php

declare(strict_types=1);

namespace Tests\Unit\App\Libraries\Missions;

use App\Core\Enumerators\MissionsEnumerator as Missions;
use App\Core\Enumerators\PlanetTypesEnumerator as PlanetTypes;
use App\Core\Enumerators\ShipsEnumerator as Ships;
use App\Libraries\MissionControlLib;
use App\Libraries\Missions\Destroy;
use App\Libraries\PlanetLib;
use App\Models\User;
use App\Services\RegistrationService;
use App\Support\FleetShips;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\MysqlTestCase;

/**
 * Death stars at a moon, from the fleet's arrival to the report: what goes
 * with the moon, what stays, and what the players are told.
 */
#[CoversClass(Destroy::class)]
class MoonDestructionMysqlTest extends MysqlTestCase
{
    /** @var array{id: int, planet: int, galaxy: int, system: int, position: int} */
    private array $owner;

    /** @var array{id: int, planet: int, galaxy: int, system: int, position: int} */
    private array $attacker;

    private int $moon;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret', 'version.files' => '4.0.0']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        $this->owner = $this->player('Moonowner');
        $this->attacker = $this->player('Moonhunter');

        // so small that two death stars always destroy it
        $this->assertTrue((new PlanetLib())->setNewMoon($this->owner['galaxy'], $this->owner['system'], $this->owner['position'], $this->owner['id'], '', 0, 1));
        $this->moon = self::int(DB::table('planets')->where('planet_type', PlanetTypes::MOON)->value('planet_id'));
        DB::table('users')->where('id', $this->owner['id'])->update(['current_planet' => $this->moon]);
    }

    public function testFleetsOfADestroyedMoonUseThePlanetAndRecyclersStillFlyToTheDebris(): void
    {
        $this->deathStars(2);
        // the owner's fleet from the moon, on its way home; an attack on the
        // moon; recyclers on their way to the debris field below it
        $home = $this->fleet($this->owner, Missions::TRANSPORT, [Ships::SHIP_SMALL_CARGO_SHIP => 1], PlanetTypes::PLANET, ['fleet_start_type' => PlanetTypes::MOON, 'fleet_mess' => 1, 'fleet_start_time' => time() - 5, 'fleet_end_time' => time() + 600]);
        $attack = $this->fleet($this->attacker, Missions::ATTACK, [Ships::SHIP_LIGHT_FIGHTER => 1], PlanetTypes::MOON, ['fleet_start_time' => time() + 600]);
        $harvest = $this->fleet($this->attacker, Missions::RECYCLE, [Ships::SHIP_RECYCLER => 1], PlanetTypes::DEBRIS, ['fleet_start_time' => time() + 600]);

        (new MissionControlLib())->dueFleets();

        $this->assertGreaterThan(0, self::int(DB::table('planets')->where('planet_id', $this->moon)->value('planet_destroyed')));
        $this->assertSame(0, self::int(DB::table('planets')->where('planet_id', $this->owner['planet'])->value('planet_destroyed')), 'the planet stands');
        $this->assertSame($this->owner['planet'], self::int(DB::table('users')->where('id', $this->owner['id'])->value('current_planet')), 'the owner is not left on the moon');
        $this->assertSame(PlanetTypes::PLANET, self::int(DB::table('fleets')->where('fleet_id', $home)->value('fleet_start_type')));
        $this->assertSame(PlanetTypes::PLANET, self::int(DB::table('fleets')->where('fleet_id', $attack)->value('fleet_end_type')));
        $this->assertSame(PlanetTypes::DEBRIS, self::int(DB::table('fleets')->where('fleet_id', $harvest)->value('fleet_end_type')));
        $this->assertStringContainsString(self::text(__('game/destroy.des_result_moon')), $this->report());
    }

    /**
     * Regression: no moon could form there until the daily cleanup.
     */
    public function testANewMoonCanFormAsSoonAsTheOldOneIsDestroyed(): void
    {
        $this->deathStars(2);
        (new MissionControlLib())->dueFleets();
        // they went back to the moon while it was destroyed
        DB::table('users')->where('id', $this->owner['id'])->update(['current_planet' => $this->moon]);

        $this->assertTrue((new PlanetLib())->setNewMoon($this->owner['galaxy'], $this->owner['system'], $this->owner['position'], $this->owner['id'], '', 0, 5000));

        $new = DB::table('planets')->where('planet_type', PlanetTypes::MOON)->sole();
        $this->assertSame([5000, 0], [self::int($new->planet_diameter), self::int($new->planet_destroyed)]);
        $this->assertSame($this->owner['planet'], self::int(DB::table('users')->where('id', $this->owner['id'])->value('current_planet')));

        // a fleet to the moon finds the new one
        $delivery = $this->fleet($this->owner, Missions::TRANSPORT, [Ships::SHIP_SMALL_CARGO_SHIP => 1], PlanetTypes::MOON, ['fleet_resource_metal' => 700]);
        (new MissionControlLib())->dueFleets();
        $this->assertSame(1, self::int(DB::table('fleets')->where('fleet_id', $delivery)->value('fleet_mess')));
        $this->assertSame(700, self::int(DB::table('planets')->where('planet_id', $new->planet_id)->value('planet_metal')));
    }

    /**
     * Regression: a repelled attack was reported as "the defender has failed
     * to stop the destruction of the moon", in every language but Spanish.
     */
    public function testAReportOfARepelledAttackSaysThatTheMoonWasSaved(): void
    {
        DB::table('defenses')->where('defense_planet_id', $this->moon)->update(['defense_plasma_turret' => 5000]);
        $this->deathStars(1);

        (new MissionControlLib())->dueFleets();

        $this->assertSame(0, self::int(DB::table('planets')->where('planet_id', $this->moon)->value('planet_destroyed')));
        $this->assertStringContainsString('The defender has stopped the destruction of the moon.', $this->report());
    }

    /**
     * Regression: the key of a report was made of its text and the second,
     * so the second of two equal waves failed on the duplicate key.
     */
    public function testTwoEqualWavesInTheSameSecondBothFight(): void
    {
        DB::table('planets')->where('planet_id', $this->moon)->update(['planet_metal' => 0, 'planet_crystal' => 0, 'planet_deuterium' => 0]);
        $waves = [
            $this->fleet($this->attacker, Missions::ATTACK, [Ships::SHIP_LIGHT_FIGHTER => 5], PlanetTypes::MOON),
            $this->fleet($this->attacker, Missions::ATTACK, [Ships::SHIP_LIGHT_FIGHTER => 5], PlanetTypes::MOON),
        ];

        (new MissionControlLib())->dueFleets();

        $this->assertSame(2, DB::table('fleets')->whereIn('fleet_id', $waves)->where('fleet_mess', 1)->count(), 'both fly home');
        $this->assertSame(2, DB::table('reports')->count());
    }

    /**
     * Regression: a roll of 0 to 100 made every chance higher than the
     * report says, 5 % came to 5.9 %.
     */
    public function testTheMoonIsDestroyedAsOftenAsTheReportSays(): void
    {
        mt_srand(1);
        $try = new ReflectionMethod(Destroy::class, 'tryToDestroyMoon');
        $result = new ReflectionProperty(Destroy::class, 'destruction');
        $destroyed = 0;
        $lost = 0;

        for ($i = 0; $i < 20000; $i++) {
            $mission = app(Destroy::class);
            // the largest moon and one death star
            $try->invoke($mission, 9025, 1);
            $destruction = $result->getValue($mission);
            $this->assertIsArray($destruction);
            $this->assertSame(5, $destruction['moonChance']);
            $destroyed += $destruction['destroyed'] === 'moon' ? 1 : 0;
            $lost += $destruction['destroyed'] === 'ds' ? 1 : 0;
        }

        $this->assertEqualsWithDelta(0.05, $destroyed / 20000, 0.005);
        // 48 % of the times the moon stands
        $this->assertEqualsWithDelta(0.48, $lost / (20000 - $destroyed), 0.01);
    }

    private function deathStars(int $amount): void
    {
        $this->fleet($this->attacker, Missions::DESTROY, [Ships::SHIP_DEATHSTAR => $amount], PlanetTypes::MOON);
    }

    /**
     * A fleet to the owner's coordinates, just arrived unless told otherwise.
     *
     * @param array{id: int, planet: int, galaxy: int, system: int, position: int} $from
     * @param array<int, int>                                                      $ships
     * @param array<string, int>                                                   $changes
     */
    private function fleet(array $from, int $mission, array $ships, int $type, array $changes = []): int
    {
        return (int) DB::table('fleets')->insertGetId($changes + [
            'fleet_owner' => $from['id'], 'fleet_mission' => $mission, 'fleet_amount' => array_sum($ships), 'fleet_array' => FleetShips::encode($ships),
            'fleet_start_time' => time() - 5, 'fleet_start_galaxy' => $from['galaxy'], 'fleet_start_system' => $from['system'],
            'fleet_start_planet' => $from['position'], 'fleet_start_type' => PlanetTypes::PLANET, 'fleet_end_time' => time() + 1200, 'fleet_end_stay' => 0,
            'fleet_end_galaxy' => $this->owner['galaxy'], 'fleet_end_system' => $this->owner['system'], 'fleet_end_planet' => $this->owner['position'],
            'fleet_end_type' => $type, 'fleet_target_obj' => 0, 'fleet_resource_metal' => 0, 'fleet_resource_crystal' => 0, 'fleet_resource_deuterium' => 0,
            'fleet_fuel' => 0, 'fleet_target_owner' => $this->owner['id'], 'fleet_group' => '0', 'fleet_mess' => 0, 'fleet_creation' => time() - 200,
        ]);
    }

    /**
     * @return array{id: int, planet: int, galaxy: int, system: int, position: int}
     */
    private function player(string $name): array
    {
        $player = app(RegistrationService::class)->register(['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $player);
        $planet = DB::table('planets')->where('planet_user_id', $player->id)->first();
        $this->assertNotNull($planet);

        return [
            'id' => $player->id, 'planet' => self::int($planet->planet_id), 'galaxy' => self::int($planet->planet_galaxy),
            'system' => self::int($planet->planet_system), 'position' => self::int($planet->planet_planet),
        ];
    }

    private function report(): string
    {
        return self::text(DB::table('reports')->value('report_content'));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
