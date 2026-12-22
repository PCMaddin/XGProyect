<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\Enumerators\PlanetTypesEnumerator as PlanetTypes;
use App\Models\Planets;
use App\Models\User;
use App\Services\Game\HomePlanetService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes a planet or moon of a player for the admin panel, marked for
 * destruction (the player's page does the same when a planet is abandoned)
 * or at once. A planet takes its moon along.
 *
 * The rules are those of the game: a player keeps one planet, nothing goes
 * while research runs on it (the research would be lost unpaid), and the
 * player moves to another planet when they were on it or it was their home.
 *
 * Bugfix: the switch on the edit form followed none of this. It marked the
 * only planet as well, left the moon behind and the player on the planet,
 * and started the time anew with every save.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class PlanetRemoval
{
    public function __construct(private readonly HomePlanetService $homes)
    {
    }

    /**
     * Mark for destruction; what is marked already keeps its time. The key
     * of the text why not, or null.
     */
    public function schedule(User $user, Planets $planet): ?string
    {
        if ((int) $planet->planet_destroyed !== 0) {
            return null;
        }

        return $this->remove($user, $planet, static function (Builder $places): void {
            $places->where('planet_destroyed', 0)->update(['planet_destroyed' => time() + PLANETS_LIFE_TIME * 3600]);
        });
    }

    /**
     * Take the mark away again, from the moon marked with the planet too.
     */
    public function cancel(Planets $planet): void
    {
        if ((int) $planet->planet_destroyed !== 0) {
            $this->withMoon($planet)->where('planet_destroyed', $planet->planet_destroyed)->update(['planet_destroyed' => 0]);
        }
    }

    /**
     * Delete at once. The key of the text why not, or null.
     */
    public function delete(User $user, Planets $planet): ?string
    {
        return $this->remove($user, $planet, function (Builder $places): void {
            $ids = $places->pluck('planet_id');

            DB::table('buildings')->whereIn('building_planet_id', $ids)->delete();
            DB::table('defenses')->whereIn('defense_planet_id', $ids)->delete();
            DB::table('ships')->whereIn('ship_planet_id', $ids)->delete();
            DB::table('planets')->whereIn('planet_id', $ids)->delete();
        });
    }

    /**
     * @param callable(Builder<Planets>): void $removal
     */
    private function remove(User $user, Planets $planet, callable $removal): ?string
    {
        if ($this->isOnlyPlanet($user, $planet)) {
            return 'admin/users.us_cannot_delete_only_planet';
        }

        $ids = $this->withMoon($planet)->pluck('planet_id');

        if (DB::table('research_queues')->whereIn('planet_id', $ids)->exists()) {
            return 'game/planetlayer.rl_error_research';
        }

        if ($this->hasFleets($user, $planet)) {
            return 'game/planetlayer.rl_error_fleets';
        }

        DB::transaction(function () use ($user, $planet, $ids, $removal): void {
            if ($ids->contains($user->home_planet_id) || $ids->contains($user->current_planet)) {
                $this->homes->moveCurrentAfterAbandoningPlanet($user->id, $planet->planet_id, $user->home_planet_id);
            }

            $removal($this->withMoon($planet));
        });

        return null;
    }

    /**
     * The player's own fleets from or to it: they had nowhere to land.
     */
    private function hasFleets(User $user, Planets $planet): bool
    {
        $types = (int) $planet->planet_type === PlanetTypes::PLANET ? [PlanetTypes::PLANET, PlanetTypes::MOON] : [(int) $planet->planet_type];
        $at = static fn (string $end): \Closure => static fn ($place) => $place
            ->where('fleet_' . $end . '_galaxy', $planet->planet_galaxy)
            ->where('fleet_' . $end . '_system', $planet->planet_system)
            ->where('fleet_' . $end . '_planet', $planet->planet_planet)
            ->whereIn('fleet_' . $end . '_type', $types);

        return DB::table('fleets')->where('fleet_owner', $user->id)
            ->where(static fn ($either) => $either->where($at('start'))->orWhere($at('end')))
            ->exists();
    }

    private function isOnlyPlanet(User $user, Planets $planet): bool
    {
        return (int) $planet->planet_type === PlanetTypes::PLANET && Planets::where('planet_user_id', $user->id)
            ->where('planet_type', PlanetTypes::PLANET)
            ->where('planet_destroyed', 0)
            ->where('planet_id', '<>', $planet->planet_id)
            ->doesntExist();
    }

    /**
     * The planet and the moon at its position, or the moon alone.
     *
     * @return Builder<Planets>
     */
    private function withMoon(Planets $planet): Builder
    {
        $places = Planets::query();

        if ((int) $planet->planet_type !== PlanetTypes::PLANET) {
            return $places->where('planet_id', $planet->planet_id);
        }

        return $places
            ->where('planet_galaxy', $planet->planet_galaxy)
            ->where('planet_system', $planet->planet_system)
            ->where('planet_planet', $planet->planet_planet)
            ->whereIn('planet_type', [PlanetTypes::PLANET, PlanetTypes::MOON]);
    }
}
