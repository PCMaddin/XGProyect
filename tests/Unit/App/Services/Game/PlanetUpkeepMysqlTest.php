<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Game;

use App\Libraries\UpdatesLibrary;
use App\Models\Planets;
use App\Models\User;
use App\Services\Game\BuildingQueueService;
use App\Services\Game\Formulas\EnergyBalance;
use App\Services\Game\PlanetUpkeep;
use App\Services\Game\ResearchQueueService;
use App\Services\RegistrationService;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\MysqlTestCase;

/**
 * Orders on planets nobody looks at: what the planet produced is credited
 * with the levels it had at the time, before a level changes and before the
 * next order is paid. And the mines run by the energy there is now.
 */
#[CoversClass(PlanetUpkeep::class)]
#[CoversClass(EnergyBalance::class)]
#[CoversClass(BuildingQueueService::class)]
#[CoversClass(ResearchQueueService::class)]
class PlanetUpkeepMysqlTest extends MysqlTestCase
{
    private User $player;

    private int $planet;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        config(['version.files' => '4.0.0']);
        $this->seed(OptionsTableSeeder::class);

        $player = app(RegistrationService::class)->register(['name' => 'Player', 'email' => 'player@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $player);
        $this->player = $player->refresh();
        $this->planet = $this->player->home_planet_id;
        $this->now = time();

        // ten hours ago, with mines that run
        DB::table('buildings')->where('building_planet_id', $this->planet)->update(['building_metal_mine' => 5, 'building_crystal_mine' => 5, 'building_solar_plant' => 15, 'building_metal_store' => 5, 'building_crystal_store' => 5, 'building_laboratory' => 3]);
        DB::table('planets')->where('planet_id', $this->planet)->update([
            'planet_metal' => 0, 'planet_crystal' => 0, 'planet_deuterium' => 0, 'planet_last_update' => $this->now - 36_000,
            'planet_building_metal_mine_percent' => 10, 'planet_building_crystal_mine_percent' => 10, 'planet_building_solar_plant_percent' => 10,
        ]);
    }

    /**
     * Regression: a colony's next order was dropped for lack of resources
     * the planet had made long ago, and the new level counted for all the
     * time before it was there.
     */
    public function testTheNextOrderIsPaidFromWhatThePlanetMade(): void
    {
        // the metal mine was ready a minute ago, the crystal mine comes next
        foreach ([[1, 1, 6], [2, 2, 6]] as [$position, $building, $level]) {
            DB::table('building_queues')->insert(['planet_id' => $this->planet, 'position' => $position, 'building_id' => $building, 'target_level' => $level, 'mode' => 'build', 'duration' => 600, 'end_time' => $this->now - 60 + 600 * ($position - 1)]);
        }

        $withOldLevel = $this->producedIn(36_000 - 60);
        $planet = Planets::with('buildings')->findOrFail($this->planet);
        app(BuildingQueueService::class)->processCompletions($planet, $this->userRow());

        $this->assertSame(6, self::int(DB::table('buildings')->where('building_planet_id', $this->planet)->value('building_metal_mine')));
        // still ordered: paid from the ten hours
        $this->assertSame([2], DB::table('building_queues')->where('planet_id', $this->planet)->pluck('building_id')->map(self::int(...))->all());

        $left = (array) DB::table('planets')->where('planet_id', $this->planet)->first(['planet_metal', 'planet_last_update']);
        $this->assertGreaterThanOrEqual($this->now, self::int($left['planet_last_update']));
        // what the crystal mine cost is gone, nothing beyond a minute more was made
        $this->assertGreaterThan(0, $withOldLevel);
        $this->assertLessThan($withOldLevel + 50, self::int($left['planet_metal']));
    }

    /**
     * Regression: research paid by a planet not looked at for hours was
     * dropped the same way.
     */
    public function testResearchIsPaidFromWhatThePlanetMade(): void
    {
        DB::table('research_queues')->insert([
            ['user_id' => $this->player->id, 'planet_id' => $this->planet, 'position' => 1, 'tech_id' => 113, 'target_level' => 1, 'duration' => 600, 'end_time' => $this->now - 60],
            ['user_id' => $this->player->id, 'planet_id' => $this->planet, 'position' => 2, 'tech_id' => 106, 'target_level' => 1, 'duration' => 600, 'end_time' => $this->now + 540],
        ]);
        DB::table('research')->update(['research_espionage_technology' => 0]);
        // 200 metal, 1000 crystal and 200 deuterium: the crystal is made there
        DB::table('planets')->where('planet_id', $this->planet)->update(['planet_deuterium' => 500]);

        app(ResearchQueueService::class)->processCompletions($this->player);

        $this->assertSame([106], DB::table('research_queues')->pluck('tech_id')->map(self::int(...))->all());
        $this->assertLessThan(500, self::int(DB::table('planets')->where('planet_id', $this->planet)->value('planet_deuterium')));
    }

    /**
     * Regression: the mines ran by the energy stored at the last look:
     * switched off, looked at and switched on again they ran at full power
     * without any energy.
     */
    public function testTheMinesRunByTheEnergyThereIs(): void
    {
        $withEnergy = $this->producedIn(3600);

        // the power plants are off; stored is what was there before
        DB::table('planets')->where('planet_id', $this->planet)->update(['planet_building_solar_plant_percent' => 0, 'planet_energy_max' => 100_000, 'planet_energy_used' => -1]);
        $without = $this->producedIn(3600);

        $this->assertLessThan($withEnergy, $without);
        $this->assertSame(self::int(DB::table('options')->where('name', 'metal_basic_income')->value('value')), $without);

        app(PlanetUpkeep::class)->settle($this->planet, $this->now);
        $this->assertSame(0, self::int(DB::table('planets')->where('planet_id', $this->planet)->value('planet_energy_max')));
    }

    public function testAPlanetIsNotSettledBackwards(): void
    {
        $upkeep = app(PlanetUpkeep::class);

        $this->assertTrue($upkeep->settle($this->planet, $this->now));
        $this->assertFalse($upkeep->settle($this->planet, $this->now));
        $this->assertFalse($upkeep->settle($this->planet, $this->now - 600));
        $this->assertFalse($upkeep->settle(999_999, $this->now));
    }

    /**
     * Metal made in so many seconds with the levels there are now, without
     * writing anything.
     */
    private function producedIn(int $seconds): int
    {
        $planet = (array) DB::table('planets as p')
            ->join('buildings as b', 'b.building_planet_id', '=', 'p.planet_id')
            ->join('defenses as d', 'd.defense_planet_id', '=', 'p.planet_id')
            ->join('ships as s', 's.ship_planet_id', '=', 'p.planet_id')
            ->where('p.planet_id', $this->planet)->first();
        $user = $this->userRow();
        UpdatesLibrary::updatePlanetResources($user, $planet, self::int($planet['planet_last_update']) + $seconds, true);

        return self::int($planet['planet_metal']);
    }

    /**
     * @return array<string, mixed>
     */
    private function userRow(): array
    {
        return (array) DB::table('users as u')->join('research as r', 'r.research_user_id', '=', 'u.id')->join('premium as p', 'p.premium_user_id', '=', 'u.id')
            ->join('preferences as pr', 'pr.preference_user_id', '=', 'u.id')->where('u.id', $this->player->id)->first();
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
