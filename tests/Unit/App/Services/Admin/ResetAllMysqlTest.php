<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Admin;

use Illuminate\Support\Facades\Schema;
use App\Models\User;
use App\Services\Admin\ResetService;
use App\Services\RegistrationService;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\MysqlTestCase;

/**
 * The full reset starts every player over with a new home planet; queues,
 * items and boosters go too (with the foreign key checks off nothing
 * cascades, so they stayed behind before).
 */
#[CoversClass(ResetService::class)]
class ResetAllMysqlTest extends MysqlTestCase
{
    public function testEverythingStartsOver(): void
    {
        config(['version.files' => '4.0.0']);
        $this->seed(OptionsTableSeeder::class);

        $player = app(RegistrationService::class)->register(['name' => 'Player', 'email' => 'player@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $player);
        $planetId = (int) $player->fresh()?->home_planet_id;

        DB::table('user_items')->insert(['user_id' => $player->id, 'item' => 'kraken_gold', 'amount' => 2]);
        DB::table('planet_boosters')->insert(['planet_id' => $planetId, 'resource' => 'metal', 'percent' => 10, 'starts_at' => 1, 'ends_at' => time() + 100]);
        DB::table('building_queues')->insert(['planet_id' => $planetId, 'position' => 1, 'building_id' => 1, 'target_level' => 1, 'mode' => 'build', 'duration' => 10, 'end_time' => time() + 10]);

        app(ResetService::class)->resetAll();

        foreach (['user_items', 'planet_boosters', 'building_queues', 'research_queues'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }

        $newPlanet = (int) $player->fresh()?->home_planet_id;
        $this->assertNotSame($planetId, $newPlanet);
        $this->assertSame(1, DB::table('planets')->where('planet_id', $newPlanet)->where('planet_user_id', $player->id)->count());
    }

    /**
     * Regression: the home planet was the last id of the connection, that
     * of the ships row, and a player whose old coordinates another had got
     * none at all.
     */
    public function testEveryPlayerGetsTheirOwnPlanet(): void
    {
        config(['version.files' => '4.0.0']);
        $this->seed(OptionsTableSeeder::class);

        foreach (['One', 'Two', 'Three'] as $name) {
            app(RegistrationService::class)->register(['name' => $name, 'email' => $name . '@example.com', 'password' => 'secret-password']);
        }

        DB::statement('ALTER TABLE `' . DB::getTablePrefix() . 'ships` AUTO_INCREMENT = 5000');
        DB::table('users')->update(['galaxy' => 1, 'system' => 1, 'planet' => 5]);

        app(ResetService::class)->resetAll();

        $places = [];

        foreach (User::all() as $user) {
            $home = DB::table('planets')->where('planet_id', $user->home_planet_id)->first();
            $this->assertNotNull($home);
            $this->assertEquals($user->id, $home->planet_user_id);
            $this->assertEquals([$user->galaxy, $user->system, $user->planet], [$home->planet_galaxy, $home->planet_system, $home->planet_planet]);
            $places[] = $home->planet_galaxy . ':' . $home->planet_system . ':' . $home->planet_planet;
        }

        $this->assertCount(3, array_unique($places));
    }

    /**
     * Regression: honour points and the built, destroyed and lost points of
     * the last round stayed.
     */
    public function testEveryNumberOfTheStatisticsIsReset(): void
    {
        config(['version.files' => '4.0.0']);
        $this->seed(OptionsTableSeeder::class);
        $player = app(RegistrationService::class)->register(['name' => 'Player', 'email' => 'player@example.com', 'password' => 'secret-password']);
        $this->assertInstanceOf(User::class, $player);
        $numbers = array_filter(Schema::getColumnListing('users_statistics'), static fn (string $column): bool => !str_ends_with($column, '_id'));
        DB::table('users_statistics')->update(array_fill_keys($numbers, 7));

        app(ResetService::class)->resetAll();

        $row = (array) DB::table('users_statistics')->where('user_statistic_user_id', $player->id)->first();
        $this->assertSame([], array_filter(array_intersect_key($row, array_flip($numbers)), static fn (mixed $value): bool => is_numeric($value) && (float) $value !== 0.0));
        $this->assertGreaterThan(20, count($numbers));
    }
}
