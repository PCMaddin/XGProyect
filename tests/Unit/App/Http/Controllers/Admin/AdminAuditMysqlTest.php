<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\BanController;
use App\Http\Controllers\Admin\FleetsController;
use App\Http\Controllers\Admin\RepairController;
use App\Http\Controllers\Admin\Users\UserProgressController;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Requests\Admin\ServerRequest;
use App\Models\User;
use App\Services\Account\AccountEraser;
use App\Services\Admin\Bans;
use App\Services\Admin\ResetService;
use App\Services\RegistrationService;
use App\Services\SettingsService;
use App\Support\FleetShips;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\MysqlTestCase;

/**
 * What the admin area did with side effects nobody saw: a ban left the
 * mines off, an empty speed stopped the game, the premium form undid
 * purchases, resets left fields and fleets behind.
 */
#[CoversClass(BanController::class)]
#[CoversClass(Bans::class)]
#[CoversClass(FleetsController::class)]
#[CoversClass(RepairController::class)]
#[CoversClass(ServerRequest::class)]
#[CoversClass(ResetService::class)]
#[CoversClass(UserProgressController::class)]
class AdminAuditMysqlTest extends MysqlTestCase
{
    private User $admin;

    private User $player;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true', 'SECRETWORD' => 'test-secret', 'version.files' => '4.0.0']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        $this->withoutMiddleware(RequireTwoFactor::class);
        $this->admin = $this->register('Boss', 3);
        $this->player = $this->register('Player', 0);
    }

    public function testABanLiftedBringsTheMinesBack(): void
    {
        $this->panel()->post(route('admin.ban.form.post'), ['ban_name' => 'Player', 'days' => 0, 'hour' => 0, 'bannow' => 1]);
        $this->assertSame(0, DB::table('bans')->count(), 'a ban of no length');
        $this->assertSame(10, $this->planet('planet_building_metal_mine_percent'));

        // the player is on vacation: a ban without the switch does not end it
        DB::table('preferences')->where('preference_user_id', $this->player->id)->update(['preference_vacation_mode' => 1000]);
        $this->panel()->post(route('admin.ban.form.post'), ['ban_name' => 'Player', 'days' => 1, 'hour' => 0, 'bannow' => 1]);
        $this->assertSame(0, $this->planet('planet_building_metal_mine_percent'));
        $this->assertSame(1000, self::int(DB::table('preferences')->where('preference_user_id', $this->player->id)->value('preference_vacation_mode')));

        DB::table('preferences')->where('preference_user_id', $this->player->id)->update(['preference_vacation_mode' => null]);
        $this->panel()->post(route('admin.ban.unban'), ['unban_name' => 'Player']);

        $this->assertSame(0, DB::table('bans')->count());
        $this->assertSame(10, $this->planet('planet_building_metal_mine_percent'));
    }

    public function testAnEmptySpeedLeavesTheSpeed(): void
    {
        $this->panel()->post(route('admin.server.update'), ['game_name' => 'New name', 'game_speed' => '', 'fleet_speed' => '', 'resource_multiplier' => ''])->assertRedirect();

        $values = DB::table('options')->whereIn('name', ['game_speed', 'fleet_speed', 'resource_multiplier'])->pluck('value')->map(self::int(...))->all();
        $this->assertCount(3, array_filter($values, static fn (int $value): bool => $value > 0));
        $this->assertSame('New name', DB::table('options')->where('name', 'game_name')->value('value'));
    }

    public function testThePremiumFormKeepsWhatWasBoughtMeanwhile(): void
    {
        DB::table('premium')->where('premium_user_id', $this->player->id)->update(['premium_dark_matter' => 10_100]);

        // the form showed 100, then 10,000 were bought; the admin gives 50
        $this->panel()->post(route('admin.users.premium.update', $this->player->id), ['dark_matter_shown' => 100, 'premium_dark_matter' => 150])->assertRedirect();

        $this->assertSame(10_150, self::int(DB::table('premium')->where('premium_user_id', $this->player->id)->value('premium_dark_matter')));
    }

    public function testTheTablesAreListedAndTheAnswerIsTheDatabases(): void
    {
        $this->panel()->get(route('admin.repair'))->assertOk()->assertSee('xgp_users');
        $this->panel()->post(route('admin.repair.run'), ['table' => ['xgp_users'], 'repair' => '1'])->assertOk()
            ->assertSee(__('admin/repair.db_check_ok'))
            // InnoDB cannot repair: the page said "Repaired!"
            ->assertDontSee(__('admin/repair.db_rep'))->assertSee('support repair');
    }

    public function testResetsLeaveNothingBehind(): void
    {
        $home = (int) $this->player->home_planet_id;
        $place = (array) DB::table('planets')->where('planet_id', $home)->first(['planet_galaxy', 'planet_system', 'planet_planet']);
        $moon = DB::table('planets')->insertGetId($place + ['planet_user_id' => $this->player->id, 'planet_name' => 'Moon', 'planet_type' => 3, 'planet_field_current' => 5, 'planet_field_max' => 12]);
        DB::table('buildings')->insert(['building_planet_id' => $moon, 'building_mondbasis' => 2]);
        DB::table('users')->where('id', $this->player->id)->update(['current_planet' => $moon]);
        DB::table('planets')->where('planet_id', $home)->update(['planet_field_current' => 40]);
        $fleet = $this->fleet($place, ['fleet_start_type' => 3, 'fleet_mess' => 1]);
        $reset = app(ResetService::class);

        $reset->resetPlanetBuildings();
        $reset->resetMoonBuildings();
        $this->assertSame([0, 0, 6], [$this->planet('planet_field_current'), ...array_map(self::int(...), array_values((array) DB::table('planets')->where('planet_id', $moon)->first(['planet_field_current', 'planet_field_max'])))]);

        $reset->resetMoons();
        $this->assertSame($home, self::int(DB::table('users')->where('id', $this->player->id)->value('current_planet')));
        $this->assertSame(1, self::int(DB::table('fleets')->where('fleet_id', $fleet)->value('fleet_start_type')));
    }

    public function testAFleetIsCalledBackAsByItsPlayer(): void
    {
        $place = (array) DB::table('planets')->where('planet_id', $this->player->home_planet_id)->first(['planet_galaxy', 'planet_system', 'planet_planet']);
        // flew ten minutes, holds for an hour
        $holding = $this->fleet($place, ['fleet_creation' => time() - 4200, 'fleet_start_time' => time() - 3600, 'fleet_end_time' => time() + 4200, 'fleet_mess' => 2]);
        $home = $this->fleet($place, ['fleet_end_time' => 2_000_000_000, 'fleet_mess' => 1]);

        foreach ([$holding, $home] as $fleet) {
            $this->panel()->post(route('admin.fleets.return', $fleet));
        }

        $this->assertEqualsWithDelta(time() + 600, self::int(DB::table('fleets')->where('fleet_id', $holding)->value('fleet_end_time')), 5);
        $this->assertSame(2_000_000_000, self::int(DB::table('fleets')->where('fleet_id', $home)->value('fleet_end_time')));
    }

    public function testStaffWhoBannedSomebodyCanBeDeleted(): void
    {
        $operator = $this->register('Helper', 1);
        DB::table('bans')->insert(['user_id' => $this->player->id, 'admin_id' => $operator->id, 'details' => '', 'until' => now()->addDay()]);

        app(AccountEraser::class)->erase($operator->id);

        $this->assertNull(User::find($operator->id));
        $this->assertSame($this->admin->id, self::int(DB::table('bans')->value('admin_id')));
    }

    public function testNewPlayersGetTheDarkMatterOfTheRegistration(): void
    {
        app(SettingsService::class)->write('registration_dark_matter', 750);

        $this->assertSame(750, self::int(DB::table('premium')->where('premium_user_id', $this->register('Fresh', 0)->id)->value('premium_dark_matter')));
    }

    private function panel(): static
    {
        $password = User::findOrFail($this->admin->id)->getAuthPassword();

        return $this->actingAs($this->admin)->withSession(['user_id' => $this->admin->id, 'user_password' => Hash::make($password . '-test-secret')]);
    }

    private function planet(string $column): int
    {
        return self::int(DB::table('planets')->where('planet_id', $this->player->home_planet_id)->value($column));
    }

    /**
     * @param array<string, mixed> $place
     * @param array<string, mixed> $changes
     */
    private function fleet(array $place, array $changes): int
    {
        $ends = [];

        foreach (['start', 'end'] as $end) {
            foreach (['galaxy', 'system', 'planet'] as $part) {
                $ends['fleet_' . $end . '_' . $part] = $place['planet_' . $part];
            }
        }

        return (int) DB::table('fleets')->insertGetId($changes + $ends + [
            'fleet_owner' => $this->player->id, 'fleet_mission' => 5, 'fleet_amount' => 1, 'fleet_array' => FleetShips::encode([202 => 1]),
            'fleet_start_time' => time() + 600, 'fleet_start_type' => 1, 'fleet_end_time' => time() + 1200, 'fleet_end_stay' => 0, 'fleet_end_type' => 1,
            'fleet_target_obj' => 0, 'fleet_resource_metal' => 0, 'fleet_resource_crystal' => 0, 'fleet_resource_deuterium' => 0, 'fleet_fuel' => 0,
            'fleet_target_owner' => $this->player->id, 'fleet_group' => '0', 'fleet_mess' => 0, 'fleet_creation' => time() - 600,
        ]);
    }

    private function register(string $name, int $rank): User
    {
        $user = app(RegistrationService::class)->register(['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $user);
        User::whereKey($user->id)->update(['authlevel' => $rank]);

        return $user->refresh();
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
