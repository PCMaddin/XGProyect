<?php

declare(strict_types=1);

namespace Tests\Unit\App\Libraries;

use App\Libraries\PlanetLib;
use App\Models\Buildings;
use App\Models\Defenses;
use App\Models\Planets;
use App\Models\Ships;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;
use App\Core\Enumerators\PlanetTypesEnumerator;

#[CoversClass(PlanetLib::class)]
class PlanetLibTest extends DatabaseTestCase
{
    private function seedSettings(): void
    {
        DB::table('options')->insert([
            ['name' => 'initial_fields', 'value' => '163', 'type' => '32'],
            ['name' => 'metal_basic_income', 'value' => '0', 'type' => '32'],
            ['name' => 'crystal_basic_income', 'value' => '0', 'type' => '32'],
            ['name' => 'deuterium_basic_income', 'value' => '0', 'type' => '32'],
        ]);
    }

    public function testSetNewPlanetCreatesThePlanetWithItsChildRows(): void
    {
        $this->seedSettings();

        $created = (new PlanetLib())->setNewPlanet(4, 5, 6, 7);

        $this->assertTrue($created);

        $planet = Planets::query()
            ->where('planet_galaxy', 4)
            ->where('planet_system', 5)
            ->where('planet_planet', 6)
            ->first();

        $this->assertNotNull($planet);
        $this->assertSame(7, $planet->planet_user_id);
        $this->assertSame(PlanetTypesEnumerator::PLANET, $planet->planet_type);
        // the child rows the game expects on a fresh planet
        $this->assertSame(1, Buildings::query()->where('building_planet_id', $planet->planet_id)->count());
        $this->assertSame(1, Defenses::query()->where('defense_planet_id', $planet->planet_id)->count());
        $this->assertSame(1, Ships::query()->where('ship_planet_id', $planet->planet_id)->count());
    }

    public function testSetNewPlanetRefusesToOverwriteAnExistingPlanet(): void
    {
        $this->seedSettings();
        $creator = new PlanetLib();

        $this->assertTrue($creator->setNewPlanet(1, 1, 1, 7));
        $this->assertFalse($creator->setNewPlanet(1, 1, 1, 9));

        // still exactly one planet on that spot, owned by the first user
        $this->assertSame(1, Planets::query()->where(['planet_galaxy' => 1, 'planet_system' => 1, 'planet_planet' => 1])->count());
        $this->assertSame(7, Planets::query()->where(['planet_galaxy' => 1, 'planet_system' => 1, 'planet_planet' => 1])->value('planet_user_id'));
    }

    public function testSetNewMoonCreatesAMoonForAnExistingPlanet(): void
    {
        $this->seedSettings();
        $creator = new PlanetLib();
        $creator->setNewPlanet(2, 3, 4, 7);

        $created = $creator->setNewMoon(2, 3, 4, 7, 'Luna', 20);

        $this->assertTrue($created);
        $this->assertSame(1, Planets::query()
            ->where(['planet_galaxy' => 2, 'planet_system' => 3, 'planet_planet' => 4, 'planet_type' => PlanetTypesEnumerator::MOON])
            ->count());
    }

    public function testSetNewMoonDoesNotCreateASecondMoon(): void
    {
        $this->seedSettings();
        $creator = new PlanetLib();
        $creator->setNewPlanet(2, 3, 4, 7);

        $this->assertTrue($creator->setNewMoon(2, 3, 4, 7));
        $this->assertFalse($creator->setNewMoon(2, 3, 4, 7));

        $this->assertSame(1, Planets::query()
            ->where(['planet_galaxy' => 2, 'planet_system' => 3, 'planet_planet' => 4, 'planet_type' => PlanetTypesEnumerator::MOON])
            ->count());
    }

    /**
     * Regression: what was left of a destroyed moon counted as a moon until
     * the daily cleanup, so for a day or two no new one could form.
     */
    public function testADestroyedMoonMakesWayForANewOne(): void
    {
        $this->seedSettings();
        $creator = new PlanetLib();
        $creator->setNewPlanet(2, 3, 4, 7);
        $creator->setNewMoon(2, 3, 4, 7, 'Old');
        // the moon next door is not touched
        $creator->setNewPlanet(2, 3, 5, 7);
        $creator->setNewMoon(2, 3, 5, 7, 'Neighbour');
        Planets::query()->where('planet_name', 'Neighbour')->update(['planet_destroyed' => time()]);
        $old = $this->moonAt(4)->planet_id;
        Planets::query()->where('planet_id', $old)->update(['planet_destroyed' => time()]);
        Buildings::query()->where('building_planet_id', $old)->update(['building_mondbasis' => 5]);

        $this->assertFalse($creator->hasMoon(2, 3, 4));
        $this->assertTrue($creator->setNewMoon(2, 3, 4, 7, 'New'));
        $this->assertTrue($creator->hasMoon(2, 3, 4));

        // the only row there (sole), and nothing of the old one is left
        $new = $this->moonAt(4);
        $this->assertSame(['New', 0], [$new->planet_name, $new->planet_destroyed]);
        $this->assertSame(0, (int) Buildings::query()->where('building_planet_id', $new->planet_id)->sole()->building_mondbasis);

        foreach (['buildings' => 'building_planet_id', 'defenses' => 'defense_planet_id', 'ships' => 'ship_planet_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $old)->count(), $table);
            $this->assertSame(1, DB::table($table)->where($column, $new->planet_id)->count(), $table);
        }

        $this->assertSame('Neighbour', $this->moonAt(5)->planet_name);
    }

    /**
     * It would stay behind alone when the planet is cleaned up.
     */
    public function testAPlanetThatWasGivenUpGetsNoMoon(): void
    {
        $this->seedSettings();
        $creator = new PlanetLib();
        $creator->setNewPlanet(2, 3, 4, 7);
        Planets::query()->update(['planet_destroyed' => time() + 100]);

        $this->assertFalse($creator->setNewMoon(2, 3, 4, 7));
        $this->assertSame(1, Planets::query()->count());
    }

    private function moonAt(int $position): Planets
    {
        return Planets::query()->where(['planet_galaxy' => 2, 'planet_system' => 3, 'planet_planet' => $position, 'planet_type' => PlanetTypesEnumerator::MOON])->sole();
    }
}
