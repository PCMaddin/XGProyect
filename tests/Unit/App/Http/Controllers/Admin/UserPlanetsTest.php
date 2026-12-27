<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Users\UserMoonController;
use App\Http\Controllers\Admin\Users\UserPlanetController;
use App\Models\User;
use App\Services\Admin\PlanetRemoval;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\DatabaseTestCase;

/**
 * The planets and moons of a player in the admin panel: only the player's
 * own, and removed under the rules of the game.
 */
#[CoversClass(UserPlanetController::class)]
#[CoversClass(UserMoonController::class)]
#[CoversClass(PlanetRemoval::class)]
class UserPlanetsTest extends DatabaseTestCase
{
    private const HOME = 10;
    private const COLONY = 11;
    private const MOON = 12;
    private const FOREIGN = 20;

    private User $admin;

    private User $player;

    protected function setUp(): void
    {
        parent::setUp();

        config(['INSTALLED' => 'true']);
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);

        $this->admin = $this->user('Admin', 1, 3);
        $this->player = $this->user('Player', self::HOME);
        $other = $this->user('Other', self::FOREIGN);

        $this->place(self::HOME, $this->player, 1);
        $this->place(self::COLONY, $this->player, 2);
        $this->place(self::MOON, $this->player, 2, 3);
        $this->place(self::FOREIGN, $other, 3);
    }

    /**
     * Regression: any planet could be edited and deleted under any player,
     * so the rules were checked against the wrong one.
     */
    public function testOnlyThePlayersOwnPlacesOfTheRightKindAreFound(): void
    {
        foreach (['planets/' . self::FOREIGN, 'planets/' . self::MOON, 'moons/' . self::COLONY] as $path) {
            foreach (['', '/buildings', '/ships', '/defenses'] as $page) {
                $this->panel()->get($this->url($path . $page))->assertNotFound();
            }

            $this->panel()->post($this->url($path . '/buildings'), [])->assertNotFound();
            $this->panel()->post($this->url($path . '/soft-delete'))->assertNotFound();
            $this->panel()->delete($this->url($path))->assertNotFound();
        }

        $this->assertSame(4, DB::table('planets')->count());

        foreach (['planets/' . self::COLONY, 'moons/' . self::MOON] as $path) {
            foreach (['', '/buildings', '/ships', '/defenses'] as $page) {
                $this->panel()->get($this->url($path . $page))->assertOk();
            }
        }
    }

    /**
     * Regression: the switch marked the planet but not its moon, left the
     * player on it and started the time anew with every save.
     */
    public function testTheSwitchMarksThePlanetWithItsMoonOnceAndTakesItBack(): void
    {
        DB::table('users')->where('id', $this->player->id)->update(['current_planet' => self::MOON]);

        $this->save(['planet_destroyed' => 1])->assertSessionHas('success');
        $until = $this->destroyed(self::COLONY);
        $this->assertGreaterThan(time() + 3600, $until);
        $this->assertSame($until, $this->destroyed(self::MOON));
        $this->assertEquals(self::HOME, DB::table('users')->where('id', $this->player->id)->value('current_planet'));

        DB::table('planets')->whereIn('planet_id', [self::COLONY, self::MOON])->update(['planet_destroyed' => 5000]);
        $this->save(['planet_destroyed' => 1])->assertSessionHas('success');
        $this->assertSame(5000, $this->destroyed(self::COLONY));

        $this->save(['planet_destroyed' => 0]);
        $this->assertSame([0, 0], [$this->destroyed(self::COLONY), $this->destroyed(self::MOON)]);
    }

    /**
     * Regression: the only planet could be marked by the switch, and a
     * marked planet counted as the other one that stays.
     */
    public function testAPlayerKeepsOnePlanet(): void
    {
        DB::table('planets')->where('planet_id', self::HOME)->update(['planet_destroyed' => 5000]);

        $this->save(['planet_destroyed' => 1])->assertSessionHas('danger');
        $this->panel()->post($this->url('planets/' . self::COLONY . '/soft-delete'))->assertSessionHas('danger');
        $this->panel()->delete($this->url('planets/' . self::COLONY))->assertSessionHas('danger');

        $this->assertSame(0, $this->destroyed(self::COLONY));
    }

    public function testNothingGoesWhileResearchRunsThere(): void
    {
        DB::table('research_queues')->insert(['user_id' => $this->player->id, 'planet_id' => self::COLONY, 'position' => 1, 'tech_id' => 113, 'target_level' => 1, 'duration' => 10, 'end_time' => time() + 10]);

        $this->panel()->delete($this->url('planets/' . self::COLONY))->assertSessionHas('danger', __('game/planetlayer.rl_error_research'));
        $this->assertSame(4, DB::table('planets')->count());
    }

    public function testDeletingTheHomePlanetMovesThePlayerAndLeavesNoRows(): void
    {
        $this->panel()->delete($this->url('planets/' . self::HOME))->assertSessionHas('success');

        $player = $this->player->fresh();
        $this->assertNotNull($player);
        $this->assertSame([self::COLONY, self::COLONY, 2], [(int) $player->home_planet_id, (int) $player->current_planet, (int) $player->planet]);

        // the colony is the only one now; its moon can go
        $this->panel()->delete($this->url('moons/' . self::MOON))->assertSessionHas('success');

        foreach (['planets' => 'planet_id', 'buildings' => 'building_planet_id', 'ships' => 'ship_planet_id', 'defenses' => 'defense_planet_id'] as $table => $key) {
            $this->assertEqualsCanonicalizing([self::COLONY, self::FOREIGN], DB::table($table)->pluck($key)->all(), $table);
        }
    }

    /**
     * Regression: levels above the column's 255 or below zero failed in the
     * database, the space dock counted as a field, and saving the moon base
     * took a general's five extra fields away.
     */
    public function testLevelsStayWithinTheColumnsAndFieldsAreCountedAsInTheGame(): void
    {
        $this->panel()->post($this->url('planets/' . self::COLONY . '/buildings'), ['building_metal_mine' => 999, 'building_crystal_mine' => -4, 'building_space_dock' => 3])->assertSessionHas('success');

        $buildings = DB::table('buildings')->where('building_planet_id', self::COLONY)->first();
        $this->assertNotNull($buildings);
        $this->assertSame([255, 0], [(int) $buildings->building_metal_mine, (int) $buildings->building_crystal_mine]);
        $this->assertEquals(255, DB::table('planets')->where('planet_id', self::COLONY)->value('planet_field_current'));

        DB::table('planets')->where('planet_id', self::MOON)->update(['planet_field_max' => 6]);

        foreach ([[2, 12], [2, 12], [1, 9], [0, 6]] as [$level, $fields]) {
            $this->panel()->post($this->url('moons/' . self::MOON . '/buildings'), ['building_mondbasis' => $level]);
            $this->assertEquals($fields, DB::table('planets')->where('planet_id', self::MOON)->value('planet_field_max'));
        }

        $this->panel()->post($this->url('planets/' . self::COLONY . '/ships'), ['ship_light_fighter' => '99999999999'])->assertSessionHas('success');
        $this->assertEquals(2147483647, DB::table('ships')->where('ship_planet_id', self::COLONY)->value('ship_light_fighter'));
    }

    /**
     * Regression: the fields went to the planet with the id of the new ships
     * row, and a moon could be added to another player's planet.
     */
    public function testNewPlanetsAndMoonsGoToTheRightPlace(): void
    {
        DB::table('ships')->where('ship_planet_id', self::HOME)->update(['ship_id' => 500]);

        $this->panel()->post($this->url('planets'), ['galaxy' => 4, 'system' => 4, 'planet' => 4, 'name' => str_repeat('n', 50), 'planet_field_max' => 222])->assertSessionHas('success');
        $planet = DB::table('planets')->where('planet_galaxy', 4)->sole();
        $this->assertSame([222, str_repeat('n', 30)], [(int) $planet->planet_field_max, $planet->planet_name]);

        $this->panel()->post($this->url('moons'), ['planet' => self::FOREIGN, 'name' => 'Moon'])->assertSessionHas('danger');
        $this->assertSame(0, DB::table('planets')->where('planet_planet', 3)->where('planet_type', 3)->count());

        // one moon per planet, but a destroyed one does not count
        $new = ['planet' => self::COLONY, 'name' => 'Second', 'diameter_check' => 1, 'temp_check' => 1, 'planet_field_max' => 1];
        $this->panel()->post($this->url('moons'), $new)->assertSessionHas('warning');
        DB::table('planets')->where('planet_id', self::MOON)->update(['planet_destroyed' => time()]);
        $this->panel()->post($this->url('moons'), $new)->assertSessionHas('success');
        $this->assertSame('Second', DB::table('planets')->where('planet_planet', 2)->where('planet_type', 3)->sole()->planet_name);
    }

    /**
     * @param array<string, int|string> $changes
     *
     * @return TestResponse<Response>
     */
    private function save(array $changes): TestResponse
    {
        return $this->panel()->post($this->url('planets/' . self::COLONY), $changes + [
            'planet_name' => 'Colony', 'planet_image' => 'wuestenplanet01', 'planet_diameter' => 12000,
            'planet_metal' => 1, 'planet_crystal' => 1, 'planet_deuterium' => 1,
        ]);
    }

    private function panel(): static
    {
        $this->flushSession();

        return $this->actingAs($this->admin);
    }

    private function url(string $path): string
    {
        return '/admin/users/' . $this->player->id . '/' . $path;
    }

    private function destroyed(int $id): int
    {
        $value = DB::table('planets')->where('planet_id', $id)->value('planet_destroyed');

        return is_numeric($value) ? (int) $value : -1;
    }

    private function user(string $name, int $planet, int $level = 0): User
    {
        $user = new User(['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-password', 'home_planet_id' => $planet, 'current_planet' => $planet]);
        $user->authlevel = $level;
        $user->save();

        return $user;
    }

    private function place(int $id, User $owner, int $position, int $type = 1): void
    {
        DB::table('planets')->insert(['planet_id' => $id, 'planet_user_id' => $owner->id, 'planet_name' => 'P' . $id, 'planet_galaxy' => 1, 'planet_system' => 1, 'planet_planet' => $position, 'planet_type' => $type, 'planet_image' => 'wuestenplanet01']);
        DB::table('buildings')->insert(['building_planet_id' => $id]);
        DB::table('defenses')->insert(['defense_planet_id' => $id]);
        DB::table('ships')->insert(['ship_planet_id' => $id]);
    }
}
