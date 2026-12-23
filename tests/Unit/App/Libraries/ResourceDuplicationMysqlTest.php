<?php

declare(strict_types=1);

namespace Tests\Unit\App\Libraries;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Core\Enumerators\ShipsEnumerator as Ships;
use App\Exceptions\NoLongerOnPlanet;
use App\Libraries\MissionControlLib;
use App\Libraries\UpdatesLibrary;
use App\Models\BuildingQueue;
use App\Models\Planets;
use App\Models\Preferences;
use App\Models\ResearchQueue;
use App\Models\User;
use App\Services\Game\BuildingQueueService;
use App\Services\Game\PlanetStock;
use App\Services\Game\ResearchQueueService;
use App\Services\Game\VacationModeService;
use App\Services\RegistrationService;
use App\Support\FleetShips;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use Tests\MysqlTestCase;

/**
 * Every page view of every player runs the game's updates, so two views at
 * the same moment see the same fleets, queues and planets. Nothing may
 * happen twice because of it: no fleet lands twice, no debris is loaded
 * twice, no level rises twice, and no write from an old reading undoes what
 * another view took meanwhile (resources and ships doubled).
 */
#[CoversClass(MissionControlLib::class)]
#[CoversClass(UpdatesLibrary::class)]
#[CoversClass(PlanetStock::class)]
#[CoversClass(BuildingQueueService::class)]
#[CoversClass(ResearchQueueService::class)]
class ResourceDuplicationMysqlTest extends MysqlTestCase
{
    private User $player;

    /** @var array{planet_id: int, galaxy: int, system: int, planet: int} */
    private array $home;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret', 'version.files' => '4.0.0']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        DB::table('options')->whereIn('name', ['last_cleanup', 'last_backup', 'stat_last_update'])->update(['value' => (string) time()]);

        $player = app(RegistrationService::class)->register(['name' => 'Doubler', 'email' => 'doubler@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $player);
        $this->player = $player;
        $planet = DB::table('planets')->where('planet_user_id', $player->id)->first();
        $this->assertNotNull($planet);
        $this->home = ['planet_id' => self::int($planet->planet_id), 'galaxy' => self::int($planet->planet_galaxy), 'system' => self::int($planet->planet_system), 'planet' => self::int($planet->planet_planet)];
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => 1000, 'planet_crystal' => 1000, 'planet_deuterium' => 1000, 'planet_last_update' => time()]);
    }

    public function testAReturningFleetLandsOnce(): void
    {
        $fleet = $this->fleet(['fleet_mission' => 3, 'fleet_mess' => 1, 'fleet_resource_metal' => 5000, 'fleet_end_time' => time() - 1]);
        $due = $this->due('getReturningFleets');

        // two views saw the same fleet
        $this->process($due);
        $this->process($due);

        $this->assertSame(10, $this->ships('ship_small_cargo_ship'));
        $this->assertSame(6000, $this->resource('planet_metal'));
        $this->assertSame(0, DB::table('fleets')->where('fleet_id', $fleet)->count());
    }

    /**
     * Regression: the mission of a fleet to a planet that moved away (or
     * whose player is gone) failed on every run; the fleet never came back.
     */
    #[DataProvider('missionsWithATarget')]
    public function testAFleetWhoseTargetIsGoneFliesHome(int $mission): void
    {
        $arrival = time() - 5;
        $fleet = $this->fleet([
            'fleet_mission' => $mission, 'fleet_end_system' => 499, 'fleet_end_planet' => 1, 'fleet_group' => '0',
            'fleet_start_time' => $arrival, 'fleet_end_time' => $arrival + ($mission === 5 ? 4200 : 600), 'fleet_end_stay' => $mission === 5 ? $arrival + 3600 : 0,
        ]);

        $this->process($this->due('getArrivingFleets'));

        $row = DB::table('fleets')->where('fleet_id', $fleet)->first(['fleet_mess', 'fleet_end_time', 'fleet_end_stay']);

        if ($mission === 10) {
            $this->assertNull($row);

            return;
        }

        $this->assertNotNull($row);
        $this->assertSame([1, $arrival + 600, 0], [self::int($row->fleet_mess), self::int($row->fleet_end_time), self::int($row->fleet_end_stay)]);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function missionsWithATarget(): array
    {
        return ['attack' => [1], 'transport' => [3], 'deployment' => [4], 'holding' => [5], 'espionage' => [6], 'moon destruction' => [9], 'missiles' => [10]];
    }

    /**
     * Regression: a colony ship that arrived and was due back before anybody
     * looked founded the colony and then landed as it had left: with the
     * colony ship, the others and the cargo a second time.
     */
    public function testALateColonizationLandsNothingTwice(): void
    {
        DB::table('research')->where('research_user_id', $this->player->id)->update(['research_astrophysics' => 20]);
        $fleet = $this->fleet([
            'fleet_mission' => 7, 'fleet_array' => FleetShips::encode([Ships::SHIP_COLONY_SHIP => 1, Ships::SHIP_SMALL_CARGO_SHIP => 5]), 'fleet_amount' => 6,
            'fleet_end_system' => $this->home['system'] % 400 + 7, 'fleet_end_planet' => 8, 'fleet_resource_metal' => 700,
            'fleet_start_time' => time() - 900, 'fleet_end_time' => time() - 300,
        ]);

        $this->process($this->due('getArrivingFleets'));
        $this->process($this->due('getReturningFleets'));

        $this->assertSame(0, DB::table('fleets')->where('fleet_id', $fleet)->count());
        $this->assertSame([0, 5], [$this->ships('ship_colony_ship'), $this->ships('ship_small_cargo_ship')]);
        $this->assertSame(1000, $this->resource('planet_metal'));
        $this->assertSame(2, DB::table('planets')->where('planet_user_id', $this->player->id)->count());
    }

    /**
     * Regression: without any other defense the interceptors used up stayed.
     */
    public function testInterceptorsAreUsedUpOnABarePlanet(): void
    {
        DB::table('defenses')->where('defense_planet_id', $this->home['planet_id'])->update(['defense_anti-ballistic_missile' => 3]);
        $this->fleet([
            'fleet_mission' => 10, 'fleet_array' => FleetShips::encode([503 => 10]), 'fleet_amount' => 10, 'fleet_target_obj' => 0,
            'fleet_start_time' => time() - 1, 'fleet_end_time' => time() - 1,
        ]);

        $this->process($this->due('getArrivingFleets'));

        $this->assertSame(0, self::int(DB::table('defenses')->where('defense_planet_id', $this->home['planet_id'])->value('defense_anti-ballistic_missile')));
    }

    /**
     * As in the original: armour protects from missiles, shields do not.
     */
    public function testArmourProtectsFromMissilesShieldsDoNot(): void
    {
        $destroyed = function (string $technology, int $level): int {
            DB::table('research')->update(['research_armour_technology' => 0, 'research_shielding_technology' => 0]);
            DB::table('research')->update([$technology => $level]);
            DB::table('defenses')->where('defense_planet_id', $this->home['planet_id'])->update(['defense_rocket_launcher' => 1000]);
            $this->fleet(['fleet_mission' => 10, 'fleet_array' => FleetShips::encode([503 => 1]), 'fleet_amount' => 1, 'fleet_start_time' => time() - 1]);
            $this->process($this->due('getArrivingFleets'));

            return 1000 - self::int(DB::table('defenses')->where('defense_planet_id', $this->home['planet_id'])->value('defense_rocket_launcher'));
        };

        $this->assertSame(60, $destroyed('research_armour_technology', 0));
        $this->assertSame(30, $destroyed('research_armour_technology', 10));
        $this->assertSame(60, $destroyed('research_shielding_technology', 10));
    }

    public function testADebrisFieldIsLoadedOnce(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_debris_metal' => 3000, 'planet_debris_crystal' => 0]);
        $fleet = $this->fleet([
            'fleet_mission' => 8, 'fleet_array' => FleetShips::encode([Ships::SHIP_RECYCLER => 5]), 'fleet_amount' => 5,
            'fleet_start_time' => time() - 1, 'fleet_end_time' => time() + 600,
        ]);
        $due = $this->due('getArrivingFleets');

        $this->process($due);
        $this->process($due);

        $this->assertSame(3000, self::int(DB::table('fleets')->where('fleet_id', $fleet)->value('fleet_resource_metal')));
        $this->assertSame(0, self::int(DB::table('planets')->where('planet_id', $this->home['planet_id'])->value('planet_debris_metal')));
    }

    public function testATargetStaysLockedWhileAMissionRuns(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_debris_metal' => 3000]);
        $this->fleet([
            'fleet_mission' => 8, 'fleet_array' => FleetShips::encode([Ships::SHIP_RECYCLER => 5]), 'fleet_amount' => 5,
            'fleet_start_time' => time() - 1, 'fleet_end_time' => time() + 600,
        ]);
        $other = null;

        // while the first recycler loads, a second view (another connection) tries to read the field
        $this->interject('`planet_debris_metal` = `planet_debris_metal` - ?', function () use (&$other): void {
            $other = $this->otherConnectionReads($this->home['planet_id']);
        });
        $this->process($this->due('getArrivingFleets'));

        $this->assertSame('waited', $other);
    }

    public function testProductionNeverUndoesWhatWasTakenMeanwhile(): void
    {
        $this->dock(10);
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_last_update' => time() - 3600]);
        [$user, $planet] = $this->read();

        // a fleet leaves with cargo and ships while this view computes the production
        $this->interject('`planet_metal` = `planet_metal` + ?', function (): void {
            DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => DB::raw('planet_metal - 900')]);
            DB::table('ships')->where('ship_planet_id', $this->home['planet_id'])->update(['ship_small_cargo_ship' => DB::raw('ship_small_cargo_ship - 10')]);
        });
        UpdatesLibrary::updatePlanetResources($user, $planet, time());

        $produced = $this->resource('planet_metal') - 100;
        $this->assertGreaterThan(0, $produced);
        $this->assertLessThan(900, $produced);
        $this->assertSame(0, $this->ships('ship_small_cargo_ship'));
    }

    public function testBuiltShipsAreAddedNotSet(): void
    {
        $this->dock(10);
        // a small cargo ship ordered long ago is finished by this view
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_last_update' => time() - 86400, 'planet_b_hangar_id' => '202,1;', 'planet_b_hangar' => 0]);
        [$user, $planet] = $this->read();

        // the ten docked ones leave while this view finishes the new one
        $this->interject('`planet_metal` = `planet_metal` + ?', function (): void {
            DB::table('ships')->where('ship_planet_id', $this->home['planet_id'])->update(['ship_small_cargo_ship' => DB::raw('ship_small_cargo_ship - 10')]);
        });
        UpdatesLibrary::updatePlanetResources($user, $planet, time());

        $this->assertSame(1, $this->ships('ship_small_cargo_ship'));
    }

    public function testASecondViewDoesNotProduceTwice(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_last_update' => time() - 3600]);
        [$user, $first] = $this->read();
        [, $second] = $this->read();

        UpdatesLibrary::updatePlanetResources($user, $first, time());
        $once = $this->resource('planet_metal');
        UpdatesLibrary::updatePlanetResources($user, $second, time());

        $this->assertSame($once, $this->resource('planet_metal'));
        // the second view shows what is stored
        $this->assertSame($once, self::int($second['planet_metal']));
    }

    public function testShipsAndCargoAreTakenOnlyIfStillThere(): void
    {
        $this->dock(10);
        $stock = app(PlanetStock::class);
        $stock->take($this->home['planet_id'], ['ship_small_cargo_ship' => 10], ['metal' => 600]);

        try {
            // the same ships again (a second request at the same moment)
            $stock->take($this->home['planet_id'], ['ship_small_cargo_ship' => 10], ['metal' => 300]);
            $this->fail('taken twice');
        } catch (NoLongerOnPlanet) {
            $this->assertSame(0, $this->ships('ship_small_cargo_ship'));
            $this->assertSame(400, $this->resource('planet_metal'));
        }
    }

    public function testABuildingLevelRisesOnce(): void
    {
        $planet = Planets::with('buildings')->findOrFail($this->home['planet_id']);
        BuildingQueue::create(['planet_id' => $planet->planet_id, 'position' => 1, 'building_id' => 1, 'target_level' => 1, 'mode' => 'build', 'duration' => 10, 'end_time' => time() - 1]);
        $service = app(BuildingQueueService::class);

        // a second view saw the same finished order and gets to it first
        $this->interject('delete from `xgp_building_queue', function () use ($service): void {
            $service->processCompletions(Planets::with('buildings')->findOrFail($this->home['planet_id']), []);
        });
        $service->processCompletions($planet, []);

        $this->assertSame(1, self::int(DB::table('buildings')->where('building_planet_id', $this->home['planet_id'])->value('building_metal_mine')));
    }

    public function testAResearchLevelRisesOnce(): void
    {
        ResearchQueue::create(['user_id' => $this->player->id, 'planet_id' => $this->home['planet_id'], 'position' => 1, 'tech_id' => 106, 'target_level' => 1, 'duration' => 10, 'end_time' => time() - 1]);
        $service = app(ResearchQueueService::class);

        $this->interject('delete from `xgp_research_queue', function () use ($service): void {
            $service->processCompletions(User::findOrFail($this->player->id));
        });
        $service->processCompletions(User::findOrFail($this->player->id));

        $this->assertSame(1, self::int(DB::table('research')->where('research_user_id', $this->player->id)->value('research_espionage_technology')));
    }

    public function testAQueuedResearchThatCannotBePaidIsDroppedNotPaidBelowZero(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => 0, 'planet_crystal' => 0, 'planet_deuterium' => 0]);
        ResearchQueue::create(['user_id' => $this->player->id, 'planet_id' => $this->home['planet_id'], 'position' => 1, 'tech_id' => 106, 'target_level' => 1, 'duration' => 10, 'end_time' => time() - 1]);
        ResearchQueue::create(['user_id' => $this->player->id, 'planet_id' => $this->home['planet_id'], 'position' => 2, 'tech_id' => 113, 'target_level' => 1, 'duration' => 10, 'end_time' => time() + 100]);

        app(ResearchQueueService::class)->processCompletions(User::findOrFail($this->player->id));

        $this->assertSame(0, ResearchQueue::where('user_id', $this->player->id)->count());
        $this->assertSame(0, $this->resource('planet_metal'));
        $this->assertGreaterThanOrEqual(0, $this->resource('planet_crystal'));
    }

    /**
     * Regression: graviton costs energy alone, which was asked for only when
     * nothing else was in line.
     */
    public function testAQueuedGravitonNeedsItsEnergy(): void
    {
        $queue = function (): int {
            DB::table('research')->update(['research_graviton_technology' => 0]);
            ResearchQueue::create(['user_id' => $this->player->id, 'planet_id' => $this->home['planet_id'], 'position' => 1, 'tech_id' => 106, 'target_level' => 1, 'duration' => 10, 'end_time' => time() - 5]);
            ResearchQueue::create(['user_id' => $this->player->id, 'planet_id' => $this->home['planet_id'], 'position' => 2, 'tech_id' => 199, 'target_level' => 1, 'duration' => 1, 'end_time' => time() - 4]);
            app(ResearchQueueService::class)->processCompletions(User::findOrFail($this->player->id));

            return self::int(DB::table('research')->where('research_user_id', $this->player->id)->value('research_graviton_technology'));
        };

        DB::table('planets')->update(['planet_energy_max' => 299_999]);
        $this->assertSame(0, $queue());
        DB::table('planets')->update(['planet_energy_max' => 300_000]);
        $this->assertSame(1, $queue());
    }

    /**
     * Regression: a request that read the level before another finished the
     * research ordered the next level at the price of the last.
     */
    public function testTheNextLevelCostsItsOwnPrice(): void
    {
        DB::table('buildings')->where('building_planet_id', $this->home['planet_id'])->update(['building_laboratory' => 3]);
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => 100_000, 'planet_crystal' => 100_000, 'planet_deuterium' => 100_000]);
        $user = User::with('research')->findOrFail($this->player->id);
        $planet = Planets::with('buildings')->findOrFail($this->home['planet_id']);
        [$userData] = $this->read();
        // meanwhile, in the other request
        DB::table('research')->where('research_user_id', $this->player->id)->update(['research_computer_technology' => 1]);
        DB::table('buildings')->where('building_planet_id', $this->home['planet_id'])->update(['building_metal_mine' => 1]);

        $this->assertTrue(app(ResearchQueueService::class)->add($user, $planet, $userData, 108, false));
        $this->assertTrue(app(BuildingQueueService::class)->add($planet, $userData, 1));

        $this->assertSame(2, ResearchQueue::firstOrFail()->target_level);
        $this->assertSame(100_000 - 800, $this->resource('planet_crystal') + self::int(app(\App\Services\Game\Formulas\DevelopmentsService::class)->developmentPrice(1, 1)['crystal']));
        $this->assertSame(2, BuildingQueue::firstOrFail()->target_level);
    }

    /**
     * Regression: behind a dropped research the next level of the same one
     * was paid for a level it did not reach.
     */
    public function testBehindADroppedResearchTheLevelsMoveDown(): void
    {
        $rich = DB::table('planets')->insertGetId(['planet_user_id' => $this->player->id, 'planet_name' => 'Rich', 'planet_type' => 1, 'planet_galaxy' => 9, 'planet_system' => 1, 'planet_planet' => 1, 'planet_metal' => 10_000, 'planet_crystal' => 10_000, 'planet_deuterium' => 10_000]);
        DB::table('buildings')->insert(['building_planet_id' => $rich, 'building_laboratory' => 1]);
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => 0, 'planet_crystal' => 0, 'planet_deuterium' => 0]);

        foreach ([[106, 1, $this->home['planet_id']], [108, 1, $this->home['planet_id']], [108, 2, $rich]] as $i => [$tech, $level, $planet]) {
            ResearchQueue::create(['user_id' => $this->player->id, 'planet_id' => $planet, 'position' => $i + 1, 'tech_id' => $tech, 'target_level' => $level, 'duration' => 1000, 'end_time' => time() - 1 + $i * 1000]);
        }

        app(ResearchQueueService::class)->processCompletions(User::findOrFail($this->player->id));

        $left = ResearchQueue::where('user_id', $this->player->id)->get();
        $this->assertSame([[108, 1, 1]], $left->map(static fn (ResearchQueue $order): array => [$order->tech_id, $order->target_level, $order->position])->all());
        $this->assertSame(10_000 - 400, self::int(DB::table('planets')->where('planet_id', $rich)->value('planet_crystal')));
    }

    /**
     * Regression: a second sale at the same time was paid at the rate
     * bargained for the first.
     */
    public function testABargainedRateIsForOneSale(): void
    {
        DB::table('premium')->where('premium_user_id', $this->player->id)->update(['premium_scrap_rate' => 75]);
        DB::table('buildings')->where('building_planet_id', $this->home['planet_id'])->update(['building_metal_store' => 8, 'building_crystal_store' => 8]);
        $this->dock(2);
        $merchant = app(\App\Services\Game\ScrapMerchantService::class);

        // the other sale gets there first
        $this->interject('from `xgp_premium`', function () use ($merchant): void {
            $merchant->scrap($this->player->id, $this->home['planet_id'], [Ships::SHIP_SMALL_CARGO_SHIP => 1]);
        });
        $sale = $merchant->scrap($this->player->id, $this->home['planet_id'], [Ships::SHIP_SMALL_CARGO_SHIP => 1]);

        $this->assertSame(['metal' => 700, 'crystal' => 700, 'deuterium' => 0], $sale['payment'] ?? null);
    }

    public function testACancelledBuildingIsRefundedOnce(): void
    {
        $planet = Planets::with('buildings')->findOrFail($this->home['planet_id']);
        $service = app(BuildingQueueService::class);
        $this->assertTrue($service->add($planet, ['id' => $this->player->id], 1, 'build'));
        $paid = $this->resource('planet_metal');

        // the same click from a second view, which gets there first
        $this->interject('delete from `xgp_building_queue', function () use ($service): void {
            $service->cancelFirst(Planets::with('buildings')->findOrFail($this->home['planet_id']), []);
        });
        $service->cancelFirst(Planets::with('buildings')->findOrFail($this->home['planet_id']), []);

        $this->assertSame(1000, $this->resource('planet_metal'));
        $this->assertGreaterThan($paid, $this->resource('planet_metal'));
    }

    /**
     * Regression: the planet a fleet flies home from was gone meanwhile (its
     * player deleted): start and target in one inner join left no row, and
     * the fleet failed to land on every run.
     */
    #[DataProvider('peacefulMissions')]
    public function testAReturningFleetLandsWithoutItsTargetPlanet(int $mission): void
    {
        $fleet = $this->fleet(['fleet_mission' => $mission, 'fleet_mess' => 1, 'fleet_end_system' => 499, 'fleet_end_planet' => 1, 'fleet_resource_metal' => 500]);

        $this->process($this->due('getReturningFleets'));

        $this->assertSame(0, DB::table('fleets')->where('fleet_id', $fleet)->count());
        $this->assertSame([10, 1500], [$this->ships('ship_small_cargo_ship'), $this->resource('planet_metal')]);
        $this->assertGreaterThan(0, DB::table('messages')->where('message_receiver', $this->player->id)->count());
        $this->assertSame(0, DB::table('messages')->where('message_receiver', 0)->count());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function peacefulMissions(): array
    {
        return ['transport' => [3], 'deployment' => [4]];
    }

    /**
     * Regression: recyclers whose field was gone reported it empty on every
     * run and never turned round.
     */
    public function testRecyclersTurnRoundWithoutAField(): void
    {
        $fleet = $this->fleet([
            'fleet_mission' => 8, 'fleet_array' => FleetShips::encode([Ships::SHIP_RECYCLER => 5]), 'fleet_amount' => 5, 'fleet_end_type' => 2,
            'fleet_end_system' => 499, 'fleet_end_planet' => 1, 'fleet_start_time' => time() - 1, 'fleet_end_time' => time() + 600,
        ]);

        $this->process($this->due('getArrivingFleets'));

        $this->assertSame(1, self::int(DB::table('fleets')->where('fleet_id', $fleet)->value('fleet_mess')));
    }

    /**
     * Regression: missiles called back could not land and stayed for good.
     */
    public function testMissilesCalledBackAreGone(): void
    {
        $fleet = $this->fleet(['fleet_mission' => 10, 'fleet_mess' => 1, 'fleet_array' => FleetShips::encode([503 => 10])]);

        $this->process($this->due('getReturningFleets'));

        $this->assertSame(0, DB::table('fleets')->where('fleet_id', $fleet)->count());
    }

    /**
     * Regression: the value per hour held the basic income already, and it
     * was added once more.
     */
    public function testTheBasicIncomeCountsOnce(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_last_update' => time() - 36000]);
        [$user, $planet] = $this->read();

        UpdatesLibrary::updatePlanetResources($user, $planet, time());

        // 90 an hour, no mine
        $this->assertEqualsWithDelta(1000 + 10 * 90, $this->resource('planet_metal'), 1);
    }

    /**
     * Regression: the time left over when the shipyard ran empty stayed, and
     * the next order was finished at once.
     */
    public function testAnIdleShipyardSavesNoTime(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_last_update' => time() - 86400 * 5, 'planet_b_hangar_id' => '202,1;', 'planet_b_hangar' => 0]);
        [$user, $planet] = $this->read();

        UpdatesLibrary::updatePlanetResources($user, $planet, time());

        $this->assertSame(1, $this->ships('ship_small_cargo_ship'));
        $this->assertSame(0, $this->resource('planet_b_hangar'));
    }

    /**
     * Regression: vacation mode sets the mines to 0 %, and a planet not
     * looked at since then lost all it had produced before.
     */
    public function testVacationKeepsWhatWasProducedBefore(): void
    {
        DB::table('buildings')->where('building_planet_id', $this->home['planet_id'])->update(['building_metal_mine' => 10, 'building_solar_plant' => 20]);
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_last_update' => time() - 3600, 'planet_building_metal_mine_percent' => 10, 'planet_building_solar_plant_percent' => 10]);

        app(VacationModeService::class)->toggle($this->player->refresh(), Preferences::where('preference_user_id', $this->player->id)->firstOrFail());

        $this->assertGreaterThan(1000 + 90 + 100, $this->resource('planet_metal'));
        $this->assertSame(0, $this->resource('planet_building_metal_mine_percent'));
    }

    /**
     * Regression: the orders behind one that could not be paid waited for
     * the time it would have taken.
     */
    public function testADroppedOrderMakesNobodyWait(): void
    {
        $now = time();
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => 200, 'planet_crystal' => 100]);
        DB::table('buildings')->where('building_planet_id', $this->home['planet_id'])->update(['building_metal_mine' => 29]);

        // finished; far too dear (metal mine 30); affordable
        foreach ([[1, 4, 1, 10, $now - 1], [2, 1, 30, 50000, $now + 49999], [3, 2, 1, 100, $now + 50099]] as [$position, $building, $level, $duration, $end]) {
            BuildingQueue::create(['planet_id' => $this->home['planet_id'], 'position' => $position, 'building_id' => $building, 'target_level' => $level, 'mode' => 'build', 'duration' => $duration, 'end_time' => $end]);
        }

        app(BuildingQueueService::class)->processCompletions(Planets::with('buildings')->findOrFail($this->home['planet_id']), ['id' => $this->player->id]);

        $left = BuildingQueue::where('planet_id', $this->home['planet_id'])->get();
        $this->assertSame([[1, 2, $now + 99]], $left->map(static fn (BuildingQueue $order): array => [$order->position, $order->building_id, $order->end_time])->all());
    }

    /**
     * Regression: after a pause every arrival was worked out before every
     * return: the attack met a planet whose fleet had long been home.
     */
    public function testAFleetHomeBeforeTheAttackDefends(): void
    {
        $this->attack(['fleet_start_time' => time() - 10]);
        $this->fleet(['fleet_mess' => 1, 'fleet_array' => FleetShips::encode([Ships::SHIP_BATTLESHIP => 200]), 'fleet_amount' => 200, 'fleet_end_time' => time() - 50]);

        (new MissionControlLib())->dueFleets();

        $this->assertSame(0, DB::table('fleets')->count());
        $this->assertSame(200, $this->ships('ship_battleship'));
    }

    /**
     * Regression: a fleet whose hold ended between the attack and the next
     * tick was not asked.
     */
    public function testWhoHeldWhenTheAttackArrivedDefends(): void
    {
        $attack = $this->attack(['fleet_start_time' => time() - 30]);
        $this->fleet(['fleet_mission' => 5, 'fleet_mess' => 2, 'fleet_array' => FleetShips::encode([Ships::SHIP_BATTLESHIP => 200]), 'fleet_amount' => 200, 'fleet_end_stay' => time() - 10, 'fleet_end_time' => time() + 100]);

        (new MissionControlLib())->dueFleets();

        $this->assertSame(0, DB::table('fleets')->where('fleet_id', $attack)->count());
    }

    /**
     * Regression: a fleet full of cargo came home with twice what it holds.
     */
    public function testAFullFleetLootsNothing(): void
    {
        DB::table('planets')->where('planet_id', $this->home['planet_id'])->update(['planet_metal' => 1_000_000]);
        $ships = ['fleet_array' => FleetShips::encode([Ships::SHIP_SMALL_CARGO_SHIP => 10]), 'fleet_amount' => 10];
        $full = $this->attack($ships + ['fleet_resource_crystal' => 50_000]);
        $half = $this->attack($ships + ['fleet_resource_crystal' => 30_000]);

        (new MissionControlLib())->dueFleets();

        $cargo = static fn (int $id): int => (int) DB::table('fleets')->where('fleet_id', $id)->sum(DB::raw('fleet_resource_metal + fleet_resource_crystal + fleet_resource_deuterium'));
        $this->assertSame(50_000, $cargo($full));
        $this->assertGreaterThan(30_000, $cargo($half));
        $this->assertLessThanOrEqual(50_000, $cargo($half));
    }

    /**
     * Regression: what is left of probes lay at the moon, where no recycler
     * can go.
     */
    public function testProbesShotDownAtAMoonLeaveTheirFieldAtThePlanet(): void
    {
        $moon = (array) DB::table('planets')->where('planet_id', $this->home['planet_id'])->first();
        unset($moon['planet_id']);
        $id = DB::table('planets')->insertGetId(['planet_type' => 3] + $moon);
        DB::table('buildings')->insert(['building_planet_id' => $id]);
        DB::table('defenses')->insert(['defense_planet_id' => $id]);
        DB::table('ships')->insert(['ship_planet_id' => $id, 'ship_battleship' => 1000]);

        // noticed every second time
        for ($i = 0; $i < 30; $i++) {
            $this->attack(['fleet_mission' => 6, 'fleet_end_type' => 3, 'fleet_array' => FleetShips::encode([Ships::SHIP_ESPIONAGE_PROBE => 10]), 'fleet_amount' => 10]);
        }

        (new MissionControlLib())->dueFleets();

        $this->assertGreaterThan(0, $this->resource('planet_debris_crystal'));
        $this->assertSame(0, self::int(DB::table('planets')->where('planet_id', $id)->value('planet_debris_crystal')));
    }

    /**
     * A light fighter of another player at the planet, unless told otherwise.
     *
     * @param array<string, mixed> $changes
     */
    private function attack(array $changes): int
    {
        $pirate = User::where('name', 'Pirate')->first() ?? app(RegistrationService::class)->register(['name' => 'Pirate', 'email' => 'pirate@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $pirate);
        $base = DB::table('planets')->where('planet_user_id', $pirate->id)->first();
        $this->assertNotNull($base);

        return $this->fleet($changes + [
            'fleet_owner' => $pirate->id, 'fleet_mission' => 1, 'fleet_amount' => 1, 'fleet_array' => FleetShips::encode([Ships::SHIP_LIGHT_FIGHTER => 1]),
            'fleet_start_galaxy' => $base->planet_galaxy, 'fleet_start_system' => $base->planet_system, 'fleet_start_planet' => $base->planet_planet,
            'fleet_start_time' => time() - 20, 'fleet_end_time' => time() + 1000,
        ]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function fleet(array $changes): int
    {
        return (int) DB::table('fleets')->insertGetId($changes + [
            'fleet_owner' => $this->player->id, 'fleet_mission' => 3, 'fleet_amount' => 10,
            'fleet_array' => FleetShips::encode([Ships::SHIP_SMALL_CARGO_SHIP => 10]),
            'fleet_start_time' => time() - 100, 'fleet_start_galaxy' => $this->home['galaxy'], 'fleet_start_system' => $this->home['system'],
            'fleet_start_planet' => $this->home['planet'], 'fleet_start_type' => 1, 'fleet_end_time' => time() - 1, 'fleet_end_stay' => 0,
            'fleet_end_galaxy' => $this->home['galaxy'], 'fleet_end_system' => $this->home['system'], 'fleet_end_planet' => $this->home['planet'],
            'fleet_end_type' => 1, 'fleet_target_obj' => 0, 'fleet_resource_metal' => 0, 'fleet_resource_crystal' => 0, 'fleet_resource_deuterium' => 0,
            'fleet_fuel' => 0, 'fleet_target_owner' => $this->player->id, 'fleet_group' => '0', 'fleet_mess' => 0, 'fleet_creation' => time() - 200,
        ]);
    }

    /**
     * The fleets a view sees as due.
     *
     * @return array<int, array<string, mixed>>
     */
    private function due(string $which): array
    {
        $fleets = (new ReflectionMethod(MissionControlLib::class, $which))->invoke(new MissionControlLib());
        $this->assertIsArray($fleets);
        $this->assertNotEmpty($fleets);

        /** @var array<int, array<string, mixed>> $fleets */
        return $fleets;
    }

    /**
     * @param array<int, array<string, mixed>> $fleets
     */
    private function process(array $fleets): void
    {
        (new ReflectionMethod(MissionControlLib::class, 'processMissions'))->invoke(new MissionControlLib(), $fleets);
    }

    /**
     * The player and the planet as a game page reads them.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function read(): array
    {
        $planet = (array) DB::table('planets AS p')
            ->join('buildings AS b', 'b.building_planet_id', '=', 'p.planet_id')
            ->join('ships AS s', 's.ship_planet_id', '=', 'p.planet_id')
            ->join('defenses AS d', 'd.defense_planet_id', '=', 'p.planet_id')
            ->where('p.planet_id', $this->home['planet_id'])->first();
        $user = (array) DB::table('users AS u')
            ->join('research AS r', 'r.research_user_id', '=', 'u.id')
            ->join('premium AS pr', 'pr.premium_user_id', '=', 'u.id')
            ->join('preferences AS pf', 'pf.preference_user_id', '=', 'u.id')
            ->where('u.id', $this->player->id)->first();

        return [$user, $planet];
    }

    /**
     * Another connection, as another view would: does it wait for the lock?
     */
    private function otherConnectionReads(int $planetId): string
    {
        $setting = static fn (string $key): string => is_string($value = config('database.connections.mysql_test.' . $key)) ? $value : '';
        $pdo = new \PDO('mysql:host=' . $setting('host') . ';port=' . $setting('port') . ';dbname=' . $setting('database'), $setting('username'), $setting('password'));
        $pdo->exec('SET innodb_lock_wait_timeout = 1');

        try {
            $pdo->query('SELECT `planet_debris_metal` FROM `xgp_planets` WHERE `planet_id` = ' . $planetId . ' FOR UPDATE');

            return 'read at once';
        } catch (\PDOException) {
            return 'waited';
        }
    }

    private function dock(int $cargoShips): void
    {
        DB::table('ships')->where('ship_planet_id', $this->home['planet_id'])->update(['ship_small_cargo_ship' => $cargoShips]);
    }

    private function ships(string $column): int
    {
        return self::int(DB::table('ships')->where('ship_planet_id', $this->home['planet_id'])->value($column));
    }

    private function resource(string $column): int
    {
        return self::int(DB::table('planets')->where('planet_id', $this->home['planet_id'])->value($column));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Runs $other once, right before the first query that holds $sql.
     */
    private function interject(string $sql, callable $other): void
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $query) use ($sql, $other, &$done): void {
            if (!$done && str_contains($query, $sql)) {
                $done = true;
                $other();
            }
        });
    }
}
