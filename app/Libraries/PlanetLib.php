<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\Game\Formulas\FormulasService;
use App\Services\Game\PlayerClassService;
use App\Services\Game\RelocationService;
use App\Models\Planets;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use App\Core\Concerns\PreparesSql;
use App\Core\Enumerators\PlanetTypesEnumerator;

/**
 * Creates the planet / moon rows for new colonies. Ported from the legacy
 * class; both inserts are bound.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
 */
class PlanetLib
{
    use PreparesSql;

    public function setNewPlanet(int $galaxy, int $system, int $position, int $owner, string $name = '', bool $main = false): bool
    {
        return $this->createPlanet($galaxy, $system, $position, $owner, $name, $main) !== null;
    }

    /**
     * The id of the new planet, or null when the position is taken.
     *
     * Bugfix: callers asked the connection for the last id, which is that of
     * the planet's ships row, written last. The new player then had another
     * player's planet as home planet once the two counters differed.
     */
    public function createPlanet(int $galaxy, int $system, int $position, int $owner, string $name = '', bool $main = false): ?int
    {
        $planetExists = Planets::where([
            'planet_galaxy' => $galaxy,
            'planet_system' => $system,
            'planet_planet' => $position,
        ])->first() !== null;

        // a relocation reserves the position
        if ($planetExists || app(RelocationService::class)->taken($galaxy, $system, $position)) {
            return null;
        }

        $formulas = app(FormulasService::class);
        $planet = $formulas->getPlanetSize($position, $main);

        // discoverers colonize 10 % larger planets, members of a researcher
        // alliance 5 % larger (fields grow with the area)
        if (!$main) {
            $factor = app(PlayerClassService::class)->bonusesOf($owner)->planetSizeFactor();
            $planet['planet_diameter'] = (int) floor($planet['planet_diameter'] * $factor);
            $planet['planet_field_max'] = (int) floor($planet['planet_field_max'] * $factor * $factor);
        }
        $temp = $formulas->setPlanetTemp($position);
        $name = $name === '' ? (string) __('game/global.colony') : $name;

        if ($main) {
            $name = (string) __('game/global.homeworld');
        }

        $settings = app(SettingsService::class);
        $newPlanet = Planets::create([
            'planet_name' => $name,
            'planet_user_id' => $owner,
            'planet_galaxy' => $galaxy,
            'planet_system' => $system,
            'planet_planet' => $position,
            'planet_last_update' => time(),
            'planet_type' => PlanetTypesEnumerator::PLANET,
            'planet_image' => $formulas->setPlanetImage($system, $position),
            'planet_diameter' => $planet['planet_diameter'],
            'planet_field_max' => $planet['planet_field_max'],
            'planet_temp_min' => $temp['min'],
            'planet_temp_max' => $temp['max'],
            'planet_metal' => BUILD_METAL,
            'planet_metal_perhour' => $settings->getInt('metal_basic_income'),
            'planet_crystal' => BUILD_CRISTAL,
            'planet_crystal_perhour' => $settings->getInt('crystal_basic_income'),
            'planet_deuterium' => BUILD_DEUTERIUM,
            'planet_deuterium_perhour' => $settings->getInt('deuterium_basic_income'),
            'planet_b_building_id' => '0',
            'planet_b_hangar_id' => '',
        ]);

        $newPlanet->buildings()->create();
        $newPlanet->defenses()->create();
        $newPlanet->ships()->create();

        return $newPlanet->planet_id;
    }

    /**
     * A moon for a planet that stands and has none. What is left of a
     * destroyed one makes way: it stays in the table for a day or two, and
     * until then no new moon could form there.
     *
     * @SuppressWarnings("PHPMD.ExcessiveParameterList")
     */
    public function setNewMoon(int $galaxy, int $system, int $position, int $owner, string $name = '', int $chance = 0, int $size = 0, int $maxFields = 1, int $minTemp = 0, int $maxTemp = 0): bool
    {
        return DB::transaction(function () use ($galaxy, $system, $position, $owner, $name, $chance, $size, $maxFields, $minTemp, $maxTemp): bool {
            // two at once wait for each other here, and the second sees the
            // moon of the first even in a transaction that began before it
            $there = $this->placeAt($galaxy, $system, $position)->where('planet_destroyed', 0)->lockForUpdate()->pluck('planet_type');

            if (!$there->contains(PlanetTypesEnumerator::PLANET) || $there->contains(PlanetTypesEnumerator::MOON)) {
                return false;
            }

            $this->clearDestroyedMoon($galaxy, $system, $position);
            $this->createMoon($this->buildMoonData($galaxy, $system, $position, $owner, $name, $chance, $size, $maxFields, $minTemp, $maxTemp));

            return true;
        });
    }

    /**
     * Whether a moon stands there; a destroyed one does not count.
     */
    public function hasMoon(int $galaxy, int $system, int $position): bool
    {
        return $this->placeAt($galaxy, $system, $position)->where('planet_type', PlanetTypesEnumerator::MOON)->where('planet_destroyed', 0)->exists();
    }

    /**
     * Remove what is left of a destroyed moon before the daily cleanup does.
     * Never two rows for one place: many lookups go by the coordinates.
     */
    public function clearDestroyedMoon(int $galaxy, int $system, int $position): void
    {
        $destroyed = $this->placeAt($galaxy, $system, $position)->where('planet_type', PlanetTypesEnumerator::MOON)->where('planet_destroyed', '<>', 0)->get(['planet_id', 'planet_user_id']);

        if ($destroyed->isEmpty()) {
            return;
        }

        $moons = $destroyed->pluck('planet_id');
        // who went there while it was destroyed
        DB::table('users')->whereIn('id', $destroyed->pluck('planet_user_id'))->whereIn('current_planet', $moons)->update(['current_planet' => DB::raw('home_planet_id')]);
        DB::table('buildings')->whereIn('building_planet_id', $moons)->delete();
        DB::table('defenses')->whereIn('defense_planet_id', $moons)->delete();
        DB::table('ships')->whereIn('ship_planet_id', $moons)->delete();
        DB::table('planets')->whereIn('planet_id', $moons)->delete();
    }

    /**
     * @return Builder<Planets>
     */
    private function placeAt(int $galaxy, int $system, int $position): Builder
    {
        return Planets::query()->where([
            'planet_galaxy' => $galaxy,
            'planet_system' => $system,
            'planet_planet' => $position,
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @SuppressWarnings("PHPMD.ExcessiveParameterList")
     */
    private function buildMoonData(int $galaxy, int $system, int $position, int $owner, string $name, int $chance, int $size, int $maxFields, int $minTemp, int $maxTemp): array
    {
        $temp = app(FormulasService::class)->setPlanetTemp($position);
        $diameter = $chance === 0 ? $size : mt_rand(2000 + ($chance * 100), 6000 + ($chance * 200));
        $diameter = $diameter === 0 ? mt_rand(2000, 6000) : $diameter;

        return [
            'planet_name' => $name === '' ? (string) __('game/global.moon') : $name,
            'planet_user_id' => $owner,
            'planet_galaxy' => $galaxy,
            'planet_system' => $system,
            'planet_planet' => $position,
            'planet_last_update' => time(),
            'planet_type' => PlanetTypesEnumerator::MOON,
            'planet_image' => 'mond',
            'planet_diameter' => $diameter,
            // generals' moons have 5 more fields
            'planet_field_max' => ($maxFields === 0 ? 1 : $maxFields) + app(PlayerClassService::class)->classOf($owner)->moonFieldBonus(),
            'planet_temp_min' => $minTemp === 0 ? $temp['min'] : $minTemp,
            'planet_temp_max' => $maxTemp === 0 ? $temp['max'] : $maxTemp,
            'planet_b_building_id' => '0',
            'planet_b_hangar_id' => '',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createMoon(array $data): void
    {
        $columns = array_keys($data);
        $columnList = '`' . implode('`, `', $columns) . '`';
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));

        DB::insert(
            $this->prepareSql('INSERT INTO `' . PLANETS . '` (' . $columnList . ') VALUES (' . $placeholders . ');'),
            array_values($data)
        );

        $newMoonId = (int) DB::getPdo()->lastInsertId();

        DB::insert($this->prepareSql('INSERT INTO `' . BUILDINGS . '` (`building_planet_id`) VALUES (?);'), [$newMoonId]);
        DB::insert($this->prepareSql('INSERT INTO `' . DEFENSES . '` (`defense_planet_id`) VALUES (?);'), [$newMoonId]);
        DB::insert($this->prepareSql('INSERT INTO `' . SHIPS . '` (`ship_planet_id`) VALUES (?);'), [$newMoonId]);
    }
}
