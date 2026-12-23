<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Game;

use App\Support\FleetShips;
use App\Libraries\UpdatesLibrary;
use ReflectionClass;
use ReflectionMethod;
use App\Http\Controllers\Game\AllianceController;
use App\Http\Controllers\Game\BuildingsController;
use App\Http\Controllers\Game\Fleet4Controller;
use App\Http\Controllers\Game\PhalanxController;
use App\Http\Controllers\Game\PlanetlayerController;
use App\Http\Controllers\Game\ResearchController;
use App\Http\Controllers\Game\ShipyardController;
use App\Libraries\Users;
use App\Models\User;
use App\Services\Game\AllianceService;
use App\Services\Game\FleetRoute;
use App\Services\RegistrationService;
use App\Services\SettingsService;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\MysqlTestCase;

/**
 * What a page does not offer, a request sent by hand must not get either:
 * another alliance's administration, the founder's rank, building on
 * vacation, a fleet with the distance and fuel of another planet.
 */
#[CoversClass(AllianceController::class)]
#[CoversClass(BuildingsController::class)]
#[CoversClass(ResearchController::class)]
#[CoversClass(ShipyardController::class)]
#[CoversClass(Fleet4Controller::class)]
#[CoversClass(FleetRoute::class)]
#[CoversClass(PhalanxController::class)]
#[CoversClass(PlanetlayerController::class)]
class ForgedRequestsMysqlTest extends MysqlTestCase
{
    private User $attacker;

    private User $victim;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret', 'version.files' => '4.0.0']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        DB::table('options')->whereIn('name', ['last_cleanup', 'last_backup', 'stat_last_update'])->update(['value' => (string) time()]);
        app(SettingsService::class)->write('noobprotection', 0);

        [$this->attacker, $this->victim] = array_map(function (string $name): User {
            $player = app(RegistrationService::class)->register(['name' => $name, 'email' => $name . '@example.com', 'password' => 'secret-password']);
            $this->assertInstanceOf(User::class, $player);

            return $player;
        }, ['Attacker', 'Victim']);
        DB::table('planets')->update(['planet_metal' => 50_000, 'planet_crystal' => 50_000, 'planet_deuterium' => 50_000, 'planet_last_update' => time()]);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('foreignAlliance')]
    public function testTheFounderOfOneAllianceDoesNotRuleTheOthers(string $page, array $data): void
    {
        $alliances = app(AllianceService::class);
        $own = $alliances->found($this->attacker->id, 'Pirates', 'PIR', time());
        $other = $alliances->found($this->victim->id, 'Traders', 'TRD', time());
        $before = DB::table('alliance')->where('alliance_id', $other)->first();

        $this->asPlayer($this->attacker)->post('/game.php?page=alliance&mode=admin&' . str_replace('{id}', (string) $other, $page), $data + ['allyid' => $other]);

        $this->assertEquals($before, DB::table('alliance')->where('alliance_id', $other)->first());
        $this->assertSame($other, self::int(DB::table('users')->where('id', $this->victim->id)->value('ally_id')));
        $this->assertGreaterThan(0, $own);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function foreignAlliance(): array
    {
        return [
            'dissolve' => ['edit=exit&allyid={id}', []],
            'rename' => ['edit=name&allyid={id}', ['nametag' => 'Conquered']],
            'texts' => ['edit=ally&allyid={id}', ['t' => 1, 'text' => 'ours now']],
            'settings' => ['edit=ally&allyid={id}', ['options' => 1, 'owner_range' => 'Loser']],
        ];
    }

    public function testNobodyIsGivenTheFoundersRank(): void
    {
        $alliance = app(AllianceService::class)->found($this->attacker->id, 'Pirates', 'PIR', time());
        DB::table('users')->where('id', $this->victim->id)->update(['ally_id' => $alliance, 'ally_rank_id' => 1]);

        foreach ([0, 7] as $rank) {
            $this->asPlayer($this->attacker)->post('/game.php?page=alliance&mode=admin&edit=members', ['id' => $this->victim->id, 'newrang' => $rank]);
            $this->assertSame(1, self::int(DB::table('users')->where('id', $this->victim->id)->value('ally_rank_id')));
        }
    }

    public function testNothingIsBuiltOnVacation(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('buildings')->where('building_planet_id', $planet)->update(['building_hangar' => 2, 'building_laboratory' => 1]);
        DB::table('research')->update(['research_energy_technology' => 1]);
        DB::table('planets')->update(['planet_b_hangar_id' => '']);
        DB::table('preferences')->where('preference_user_id', $this->attacker->id)->update(['preference_vacation_mode' => time()]);

        $this->orderEverything();
        $this->assertSame([0, 0, ''], $this->orders($planet));

        DB::table('preferences')->where('preference_user_id', $this->attacker->id)->update(['preference_vacation_mode' => 0]);
        $this->orderEverything();
        $this->assertSame([1, 1, '401,1;'], $this->orders($planet));
    }

    public function testTheShipyardRestsWhileItIsRebuilt(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('buildings')->where('building_planet_id', $planet)->update(['building_hangar' => 2]);
        DB::table('planets')->update(['planet_b_hangar_id' => '']);
        DB::table('building_queues')->insert(['planet_id' => $planet, 'position' => 1, 'building_id' => 21, 'target_level' => 3, 'mode' => 'build', 'duration' => 600, 'end_time' => time() + 600]);

        $this->asPlayer($this->attacker)->post('/game.php?page=defenses', ['fmenge' => [401 => 1]]);

        $this->assertSame('', $this->orders($planet)[2]);
    }

    /**
     * Regression: "0407" is the small shield dome too, and a second one.
     */
    public function testOneShieldDomeHoweverItsNumberIsSpelt(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('buildings')->where('building_planet_id', $planet)->update(['building_hangar' => 8]);
        DB::table('research')->update(['research_shielding_technology' => 6, 'research_energy_technology' => 6]);
        DB::table('planets')->update(['planet_b_hangar_id' => '']);

        $this->asPlayer($this->attacker)->post('/game.php?page=defenses', ['fmenge' => ['407' => 1, '0407' => 1, '00407' => 1]]);
        $this->asPlayer($this->attacker)->post('/game.php?page=defenses', ['fmenge' => ['407' => 1]]);

        $this->assertSame('407,1;', $this->orders($planet)[2]);
    }

    /**
     * Regression: the queue is the commander's, but only the page knew.
     */
    public function testASecondOrderTakesTheCommander(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('buildings')->where('building_planet_id', $planet)->update(['building_laboratory' => 1]);
        $order = function () use ($planet): array {
            foreach (['supplies&cmd=insert&building=1', 'supplies&cmd=insert&building=4', 'research&cmd=search&tech=113', 'research&cmd=search&tech=113'] as $page) {
                $this->asPlayer($this->attacker)->post('/game.php?page=' . $page);
            }

            return array_slice($this->orders($planet), 0, 2);
        };

        $this->assertSame([1, 1], $order());
        DB::table('premium')->where('premium_user_id', $this->attacker->id)->update(['premium_officier_commander' => time() + 1000]);
        $this->assertSame([3, 3], $order());
    }

    public function testNoResearchWhileTheLaboratoryIsRebuilt(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('buildings')->where('building_planet_id', $planet)->update(['building_laboratory' => 1]);
        DB::table('building_queues')->insert(['planet_id' => $planet, 'position' => 1, 'building_id' => 31, 'target_level' => 2, 'mode' => 'build', 'duration' => 600, 'end_time' => time() + 600]);

        $this->asPlayer($this->attacker)->post('/game.php?page=research&cmd=search&tech=113');

        $this->assertSame(0, $this->orders($planet)[1]);
    }

    public function testAFleetFliesTheWayThatWasWorkedOut(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('ships')->where('ship_planet_id', $planet)->update(['ship_small_cargo_ship' => 50]);
        $target = DB::table('planets')->where('planet_user_id', $this->victim->id)->first();
        $this->assertNotNull($target);
        $data = [
            'fleetarray' => str_rot13(base64_encode(serialize([202 => 2]))), 'fleet_speed' => 5000, 'speed' => 10, 'distance' => 1000, 'consumption' => 10,
            'target' => ['galaxy' => $target->planet_galaxy, 'system' => $target->planet_system, 'planet' => $target->planet_planet, 'type' => 1, 'group' => 0, 'acs_target' => '0'],
        ];
        $send = fn (array $fleet): int => $this->send($fleet);

        // never worked out; for another planet; other ships; a mission not offered
        $this->assertSame(0, $send($data));
        $this->assertSame(0, $send(FleetRoute::seal($data, $planet + 1, [3])));
        $this->assertSame(0, $send(['fleetarray' => str_rot13(base64_encode(serialize([202 => 50])))] + FleetRoute::seal($data, $planet, [3])));
        $this->assertSame(0, $send(FleetRoute::seal($data, $planet, [1])));

        $this->assertSame(1, $send(FleetRoute::seal($data, $planet, [1, 3])));
    }

    public function testAGroupsNumberOnATransportDoesNotDelayTheGroup(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('ships')->where('ship_planet_id', $planet)->update(['ship_small_cargo_ship' => 50]);
        $target = DB::table('planets')->where('planet_user_id', $this->victim->id)->first();
        $this->assertNotNull($target);
        $arrival = time() + 60;
        $fleet = DB::table('fleets')->insertGetId([
            'fleet_owner' => $this->victim->id, 'fleet_mission' => 1, 'fleet_amount' => 1, 'fleet_array' => serialize([204 => 1]), 'fleet_group' => '5',
            'fleet_start_time' => $arrival, 'fleet_end_time' => $arrival + 60, 'fleet_mess' => 0, 'fleet_creation' => time(),
        ]);

        $this->assertSame(1, $this->send(FleetRoute::seal([
            'fleetarray' => str_rot13(base64_encode(serialize([202 => 2]))), 'fleet_speed' => 5000, 'speed' => 1, 'distance' => 20000, 'consumption' => 10,
            'target' => ['galaxy' => $target->planet_galaxy, 'system' => $target->planet_system, 'planet' => $target->planet_planet, 'type' => 1, 'group' => 5, 'acs_target' => '0'],
        ], $planet, [3])));

        $this->assertSame($arrival, self::int(DB::table('fleets')->where('fleet_id', $fleet)->value('fleet_start_time')));
    }

    public function testAPlanetWithRunningResearchIsNotGivenUp(): void
    {
        $colony = (array) DB::table('planets')->where('planet_user_id', $this->attacker->id)->first();
        unset($colony['planet_id']);
        $id = (int) DB::table('planets')->insertGetId(['planet_planet' => self::int($colony['planet_planet']) % 15 + 1] + $colony);
        DB::table('buildings')->insert(['building_planet_id' => $id]);
        DB::table('defenses')->insert(['defense_planet_id' => $id]);
        DB::table('ships')->insert(['ship_planet_id' => $id]);
        DB::table('users')->where('id', $this->attacker->id)->update(['current_planet' => $id]);
        DB::table('research_queues')->insert(['user_id' => $this->attacker->id, 'planet_id' => $id, 'position' => 1, 'tech_id' => 113, 'target_level' => 1, 'duration' => 600, 'end_time' => time() + 600]);
        $destroyed = fn (): int => self::int(DB::table('planets')->where('planet_id', $id)->value('planet_destroyed'));

        $this->asPlayer($this->attacker)->post('/game.php?page=planetlayer', ['password' => 'secret-password']);
        $this->assertSame(0, $destroyed());

        DB::table('research_queues')->delete();
        $this->asPlayer($this->attacker)->post('/game.php?page=planetlayer', ['password' => 'secret-password']);
        $this->assertGreaterThan(time(), $destroyed());
    }

    /**
     * Regression: ships sent along with probes were deleted without a
     * battle when the target noticed them.
     */
    public function testOnlyProbesSpy(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('ships')->where('ship_planet_id', $planet)->update(['ship_espionage_probe' => 50, 'ship_cruiser' => 50]);

        $this->assertSame(0, $this->send($this->route($planet, [210 => 1, 206 => 10], 6), 6));
        $this->assertSame(1, $this->send($this->route($planet, [210 => 1], 6), 6));
    }

    /**
     * Regression: a guest with a slow fleet put the attack of the others
     * off for hours; the original allows 30 % of the remaining flight.
     */
    public function testAGuestDelaysTheGroupByAThirdAtMost(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('ships')->where('ship_planet_id', $planet)->update(['ship_cruiser' => 50]);
        $target = $this->target();
        DB::table('acs')->insert(['acs_id' => 5, 'acs_name' => 'KV5', 'acs_owner' => $this->victim->id, 'acs_galaxy' => $target['galaxy'], 'acs_system' => $target['system'], 'acs_planet' => $target['planet'], 'acs_planet_type' => 1]);
        DB::table('acs_members')->insert(['acs_group_id' => 5, 'acs_user_id' => $this->attacker->id]);
        $joins = function (int $arrivesIn) use ($planet): int {
            DB::table('fleets')->delete();
            DB::table('fleets')->insert([
                'fleet_owner' => $this->victim->id, 'fleet_mission' => 1, 'fleet_amount' => 1, 'fleet_array' => serialize([204 => 1]), 'fleet_group' => '5',
                'fleet_start_time' => time() + $arrivesIn, 'fleet_end_time' => time() + 2 * $arrivesIn, 'fleet_mess' => 0, 'fleet_creation' => time(),
            ]);

            return $this->send($this->route($planet, [206 => 1], 2, 5), 2);
        };

        $this->assertSame(1, $joins(1_000_000));
        $flight = self::int(DB::table('fleets')->where('fleet_owner', $this->attacker->id)->value('fleet_end_time')) - 1_000_000 - time();
        $this->assertGreaterThan(100, $flight);
        $this->assertSame(1, $joins((int) ($flight / 1.2)));
        $this->assertSame(0, $joins((int) ($flight / 1.4)));
    }

    /**
     * Regression: fleets respected the protection of the staff, missiles not.
     */
    public function testNoMissilesAtProtectedStaff(): void
    {
        $planet = $this->planetOf($this->attacker);
        DB::table('buildings')->where('building_planet_id', $planet)->update(['building_missile_silo' => 4]);
        DB::table('defenses')->where('defense_planet_id', $planet)->update(['defense_interplanetary_missile' => 5]);
        DB::table('research')->update(['research_impulse_drive' => 20]);
        DB::table('users')->where('id', $this->victim->id)->update(['authlevel' => 3]);
        $target = $this->target();
        DB::table('planets')->where('planet_id', $planet)->update(['planet_galaxy' => $target['galaxy'], 'planet_system' => $target['system']]);
        $launch = function (int $protected) use ($target): int {
            app(SettingsService::class)->write('adm_attack', $protected);
            $this->asPlayer($this->attacker)->post('/game.php?page=galaxy&mode=3&missiles=true&galaxy=' . $target['galaxy'] . '&system=' . $target['system'] . '&planet=' . $target['planet'], ['SendMI' => 1, 'Target' => 'all']);

            return DB::table('fleets')->where('fleet_mission', 10)->count();
        };

        $this->assertSame(0, $launch(1));
        $this->assertSame(1, $launch(0));
    }

    public function testAFleetOnHoldCanBeCalledBack(): void
    {
        $target = $this->target();
        $home = (array) DB::table('planets')->where('planet_user_id', $this->attacker->id)->first();
        $id = DB::table('fleets')->insertGetId([
            'fleet_owner' => $this->attacker->id, 'fleet_mission' => 5, 'fleet_amount' => 1, 'fleet_array' => FleetShips::encode([204 => 1]), 'fleet_group' => '0',
            'fleet_start_time' => time() - 100, 'fleet_end_stay' => time() + 3600, 'fleet_end_time' => time() + 3800, 'fleet_mess' => 2, 'fleet_creation' => time() - 300,
            'fleet_start_galaxy' => $home['planet_galaxy'], 'fleet_start_system' => $home['planet_system'], 'fleet_start_planet' => $home['planet_planet'], 'fleet_start_type' => 1,
            'fleet_end_galaxy' => $target['galaxy'], 'fleet_end_system' => $target['system'], 'fleet_end_planet' => $target['planet'], 'fleet_end_type' => 1, 'fleet_target_owner' => $this->victim->id,
        ]);

        $this->asPlayer($this->attacker)->get('/game.php?page=movement')->assertOk()->assertSee('name="fleetid" value="' . $id . '"', false);
        $this->asPlayer($this->attacker)->post('/game.php?page=movement&action=return', ['fleetid' => $id]);
        $this->assertSame(1, self::int(DB::table('fleets')->where('fleet_id', $id)->value('fleet_mess')));
    }

    /**
     * Regression: a request sent and taken back in a loop filled an inbox.
     */
    public function testRequestsInALoopDoNotFillAnInbox(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->asPlayer($this->attacker)->post('/game.php?page=buddies&mode=1&sm=3', ['user' => $this->victim->id, 'text' => 'hi']);
            $this->assertSame(1, DB::table('buddys')->count());
            DB::table('buddys')->delete();
        }

        $this->assertSame(3, DB::table('messages')->where('message_receiver', $this->victim->id)->where('message_sender', $this->attacker->id)->count());
    }

    /**
     * Regression: an admin who ticked the box lost the account (and the
     * universe its admin); the privacy page refuses staff.
     */
    public function testStaffDoNotAskForTheirDeletion(): void
    {
        $asked = function (): bool {
            $this->asPlayer($this->attacker)->post('/game.php?page=preferences', ['preference_delete_mode' => 'on']);

            return self::int(DB::table('preferences')->where('preference_user_id', $this->attacker->id)->value('preference_delete_mode')) > 0;
        };

        $this->assertTrue($asked());
        DB::table('users')->where('id', $this->attacker->id)->update(['authlevel' => 3]);
        $this->attacker->refresh();
        $this->assertFalse($asked());

        // asked for before the promotion: the cleanup leaves an admin alone
        DB::table('preferences')->update(['preference_delete_mode' => 1]);
        (new ReflectionMethod(UpdatesLibrary::class, 'runCleanUp'))->invoke((new ReflectionClass(UpdatesLibrary::class))->newInstanceWithoutConstructor());
        $this->assertSame([$this->attacker->id], DB::table('users')->pluck('id')->all());
    }

    /**
     * Regression: the vacation mode promises protection during a long
     * absence, but after a month the account was deleted.
     */
    public function testAPlayerOnVacationIsNotDeletedForStayingAway(): void
    {
        DB::table('users')->update(['onlinetime' => time() - 60 * 86400]);
        DB::table('preferences')->where('preference_user_id', $this->attacker->id)->update(['preference_vacation_mode' => time() - 60 * 86400]);
        $cleanUp = function (): array {
            (new ReflectionMethod(UpdatesLibrary::class, 'runCleanUp'))->invoke((new ReflectionClass(UpdatesLibrary::class))->newInstanceWithoutConstructor());

            return DB::table('users')->pluck('id')->all();
        };

        $this->assertSame([$this->attacker->id], $cleanUp());

        // who asked for the deletion gets it on vacation too
        DB::table('preferences')->update(['preference_delete_mode' => time() - 8 * 86400]);
        $this->assertSame([], $cleanUp());
    }

    /**
     * @return array{galaxy: int, system: int, planet: int}
     */
    private function target(): array
    {
        $target = (array) DB::table('planets')->where('planet_user_id', $this->victim->id)->first();

        return ['galaxy' => self::int($target['planet_galaxy']), 'system' => self::int($target['planet_system']), 'planet' => self::int($target['planet_planet'])];
    }

    /**
     * A fleet to the victim's planet, as step 3 hands it on.
     *
     * @param array<int, int> $ships
     *
     * @return array<string, mixed>
     */
    private function route(int $planet, array $ships, int $mission, int $group = 0): array
    {
        return FleetRoute::seal([
            'fleetarray' => str_rot13(base64_encode(serialize($ships))), 'fleet_speed' => 5000, 'speed' => 10, 'distance' => 1000, 'consumption' => 10,
            'target' => $this->target() + ['type' => 1, 'group' => $group, 'acs_target' => '0'],
        ], $planet, [$mission]);
    }

    /**
     * @param array<string, mixed> $fleet
     */
    private function send(array $fleet, int $mission = 3): int
    {
        $before = DB::table('fleets')->where('fleet_owner', $this->attacker->id)->count();
        $this->asPlayer($this->attacker)->withSession(['fleet_data' => $fleet])->post('/game.php?page=fleet4', ['mission' => $mission, 'resource1' => $mission === 3 ? 100 : 0, 'resource2' => 0, 'resource3' => 0]);

        return DB::table('fleets')->where('fleet_owner', $this->attacker->id)->count() - $before;
    }

    private function orderEverything(): void
    {
        $this->asPlayer($this->attacker)->post('/game.php?page=research&cmd=search&tech=113');
        $this->asPlayer($this->attacker)->post('/game.php?page=defenses', ['fmenge' => [401 => 1]]);
        $this->asPlayer($this->attacker)->post('/game.php?page=supplies&cmd=insert&building=1');
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private function orders(int $planet): array
    {
        $yard = DB::table('planets')->where('planet_id', $planet)->value('planet_b_hangar_id');

        return [
            DB::table('building_queues')->where('planet_id', $planet)->where('building_id', '!=', 21)->where('building_id', '!=', 31)->count(),
            DB::table('research_queues')->where('planet_id', $planet)->count(),
            is_string($yard) ? $yard : '',
        ];
    }

    private function planetOf(User $player): int
    {
        return self::int(DB::table('planets')->where('planet_user_id', $player->id)->value('planet_id'));
    }

    private function asPlayer(User $player): static
    {
        (new ReflectionProperty(Users::class, 'instance'))->setValue(null, null);
        $password = User::findOrFail($player->id)->getAuthPassword();

        return $this->actingAs($player)->withSession([
            'user_id' => $player->id,
            'user_password' => Hash::make($password . '-test-secret'),
        ]);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
