<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Users\UsersController;
use App\Http\Requests\Admin\Users\UserInfoRequest;
use App\Libraries\PlanetLib;
use App\Models\User;
use App\Services\Admin\UsersManagementService;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\DatabaseTestCase;

/**
 * Creating and editing a player in the admin panel.
 */
#[CoversClass(UsersController::class)]
#[CoversClass(UserInfoRequest::class)]
#[CoversClass(UsersManagementService::class)]
#[CoversClass(PlanetLib::class)]
class UserAccountsTest extends DatabaseTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);

        $admin = new User(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret-password', 'home_planet_id' => 1, 'current_planet' => 1]);
        $admin->authlevel = 3;
        $admin->save();
        $this->admin = $admin;
    }

    /**
     * Regression: the home planet was the last id of the connection, that
     * of the new ships row, so a player could start on another's planet.
     */
    public function testANewPlayerLivesOnTheirOwnPlanet(): void
    {
        // the two counters differ in every grown universe
        DB::table('planets')->insert(['planet_id' => 1, 'planet_user_id' => $this->admin->id, 'planet_name' => 'Home', 'planet_galaxy' => 1, 'planet_system' => 1, 'planet_planet' => 1]);
        DB::table('ships')->insert(['ship_id' => 700, 'ship_planet_id' => 1]);

        $this->create(['password' => '<b>secret</b>'])->assertSessionHas('success', static fn (string $text): bool => str_contains($text, '&lt;b&gt;secret'));

        $player = User::where('name', 'Newbie')->firstOrFail();
        $this->assertEquals($player->id, DB::table('planets')->where('planet_id', $player->home_planet_id)->value('planet_user_id'));
        $this->assertSame($player->home_planet_id, $player->current_planet);
    }

    /**
     * Regression: the page reported success when nothing was created, and
     * took passwords of four characters.
     */
    public function testWhatCannotBeCreatedIsReported(): void
    {
        $this->create(['password' => 'short'])->assertSessionMissing('success');
        $this->create(['name' => 'ab'])->assertSessionMissing('success');

        DB::table('planets')->insert(['planet_id' => 1, 'planet_user_id' => $this->admin->id, 'planet_name' => 'Home', 'planet_relocate_at' => time() + 100, 'planet_relocate_galaxy' => 2, 'planet_relocate_system' => 3, 'planet_relocate_planet' => 4]);
        $this->create([])->assertSessionMissing('success');

        $this->assertSame(1, User::count());
    }

    /**
     * Regression: another player's planet could become the home planet, and
     * the account kept the old coordinates.
     */
    public function testTheHomePlanetIsOneOfThePlayersPlanets(): void
    {
        $player = $this->player();
        $this->planet(50, $player->id, 5);
        $this->planet(51, $player->id, 5, ['planet_type' => 3]);
        $this->planet(52, $player->id, 6, ['planet_destroyed' => 5000]);
        $this->planet(60, $this->admin->id, 7);

        foreach ([51, 52, 60, 999] as $wrong) {
            $this->update($player, ['home_planet_id' => $wrong])->assertSessionHasErrors('home_planet_id');
        }

        $this->update($player, ['current_planet' => 60])->assertSessionHasErrors('current_planet');
        $this->update($player, ['home_planet_id' => 50, 'current_planet' => 51])->assertSessionHas('success');

        $player->refresh();
        $this->assertSame([50, 51, 5], [(int) $player->home_planet_id, (int) $player->current_planet, (int) $player->planet]);
    }

    /**
     * Regression: a founder could be moved out of the alliance, which had
     * no one to lead it then, and an alliance that does not exist was saved.
     */
    public function testAFounderStaysAndTheAllianceExists(): void
    {
        $player = $this->player();
        DB::table('alliance')->insert([
            ['alliance_id' => 5, 'alliance_name' => 'Five', 'alliance_tag' => 'FIV', 'alliance_owner' => $player->id, 'alliance_register_time' => 1, 'alliance_ranks' => '[]'],
            ['alliance_id' => 6, 'alliance_name' => 'Six', 'alliance_tag' => 'SIX', 'alliance_owner' => 99, 'alliance_register_time' => 1, 'alliance_ranks' => '[]'],
        ]);
        DB::table('users')->where('id', $player->id)->update(['ally_id' => 5]);

        $this->update($player, ['ally_id' => 77])->assertSessionHasErrors('ally_id');
        $this->update($player, ['ally_id' => 6])->assertSessionHas('danger');
        $this->update($player, ['ally_id' => 0])->assertSessionHas('danger');
        $this->assertEquals(5, DB::table('users')->where('id', $player->id)->value('ally_id'));

        DB::table('alliance')->where('alliance_id', 5)->update(['alliance_owner' => 99]);
        $this->update($player, ['ally_id' => 6])->assertSessionHas('success');
        $row = DB::table('users')->where('id', $player->id)->first(['ally_id', 'ally_rank_id']);
        $this->assertNotNull($row);
        $this->assertSame([6, 1], [(int) $row->ally_id, (int) $row->ally_rank_id]);
    }

    /**
     * Regression: every save of the settings started the vacation two days
     * in the future and the seven days until the deletion anew.
     */
    public function testSavingTheSettingsKeepsTheTimesOfVacationAndDeletion(): void
    {
        $player = $this->player();
        $this->planet(50, $player->id, 5, ['planet_building_metal_mine_percent' => 10]);
        DB::table('preferences')->insert(['preference_user_id' => $player->id]);
        $on = ['preference_vacations_status' => 'on', 'preference_delete_mode' => 'on'];

        $this->settings($player, $on);
        $first = DB::table('preferences')->where('preference_user_id', $player->id)->first();
        $this->assertNotNull($first);
        $this->assertEqualsWithDelta(time(), $first->preference_vacation_mode, 5);
        $this->assertEquals(0, DB::table('planets')->where('planet_id', 50)->value('planet_building_metal_mine_percent'));

        DB::table('preferences')->update(['preference_vacation_mode' => 1000, 'preference_delete_mode' => 2000]);
        $this->settings($player, $on);
        $kept = DB::table('preferences')->where('preference_user_id', $player->id)->first();
        $this->assertNotNull($kept);
        $this->assertEquals([1000, 2000], [$kept->preference_vacation_mode, $kept->preference_delete_mode]);

        $this->settings($player, []);
        $planet = DB::table('planets')->where('planet_id', 50)->first();
        $this->assertNotNull($planet);
        $this->assertEquals(10, $planet->planet_building_metal_mine_percent);
        $this->assertEqualsWithDelta(time(), $planet->planet_last_update, 5);
    }

    /**
     * @param array<string, int|string> $changes
     *
     * @return TestResponse<Response>
     */
    private function create(array $changes): TestResponse
    {
        return $this->panel()->post('/admin/users', $changes + ['name' => 'Newbie', 'email' => 'newbie@example.com', 'password' => 'secret-password', 'galaxy' => 2, 'system' => 3, 'planet' => 4, 'authlevel' => 0]);
    }

    /**
     * @param array<string, int> $changes
     *
     * @return TestResponse<Response>
     */
    private function update(User $player, array $changes): TestResponse
    {
        if (!DB::table('planets')->where('planet_id', 40)->exists()) {
            $this->planet(40, $player->id, 1);
        }

        return $this->panel()->post('/admin/users/' . $player->id, $changes + ['username' => 'Player', 'email' => 'player@example.com', 'authlevel' => 0, 'home_planet_id' => 40, 'current_planet' => 40, 'ally_id' => 0]);
    }

    /**
     * @param array<string, string> $switches
     */
    private function settings(User $player, array $switches): void
    {
        $this->panel()->post('/admin/users/' . $player->id . '/settings', $switches + ['preference_planet_sort' => 0, 'preference_planet_sort_sequence' => 0, 'preference_spy_probes' => 1])->assertSessionHas('success');
    }

    private function panel(): static
    {
        $this->flushSession();

        return $this->actingAs($this->admin);
    }

    private function player(): User
    {
        return User::create(['name' => 'Player', 'email' => 'player@example.com', 'password' => 'secret-password', 'home_planet_id' => 40, 'current_planet' => 40]);
    }

    /**
     * @param array<string, int> $values
     */
    private function planet(int $id, int $owner, int $position, array $values = []): void
    {
        DB::table('planets')->insert($values + ['planet_id' => $id, 'planet_user_id' => $owner, 'planet_name' => 'P', 'planet_galaxy' => 1, 'planet_system' => 9, 'planet_planet' => $position]);
    }
}
