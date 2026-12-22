<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Users;

use App\Support\Html;
use App\Http\Requests\Admin\Users\UserPlanetRequest;
use App\Http\Traits\Admin\Users\UserPlanetTrait;
use App\Models\User;
use App\Services\Admin\PlanetRemoval;
use App\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use App\Core\Enumerators\PlanetTypesEnumerator;
use App\Libraries\PlanetLib;

/**
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
class UserPlanetController extends BaseController
{
    use UserPlanetTrait;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PlanetRemoval $removal,
    ) {
    }

    public function showPlanets(User $user): View
    {
        return view('admin.users_planets', [
            'user' => $user,
            'planets' => $this->getPlanetsWithMoons($user->id),
        ]);
    }

    public function createPlanet(User $user): View
    {
        return view('admin.users_planet_create', [
            'user' => $user,
        ]);
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     * @SuppressWarnings("PHPMD.ElseExpression")
     */
    public function storePlanet(Request $request, User $user): RedirectResponse
    {
        $galaxy = $request->integer('galaxy');
        $system = $request->integer('system');
        $planet = $request->integer('planet');
        $name = mb_substr(Html::cleanName($request->string('name')->toString()), 0, 30);
        $fieldMax = min($request->integer('planet_field_max'), 999);
        $planetExists = DB::table('planets')
            ->where('planet_galaxy', $galaxy)
            ->where('planet_system', $system)
            ->where('planet_planet', $planet)
            ->exists();

        if (!$planetExists) {
            $error = self::coordinatesError($galaxy, $system, $planet);

            if ($error === '') {
                if ($fieldMax <= 0) {
                    $fieldMax = 163;
                }

                if (strlen($name) <= 0) {
                    $name = (string) __('admin/users.us_create_planet_default_name');
                }

                if ($this->createNewPlanet($galaxy, $system, $planet, $user->id, $fieldMax, $name)) {
                    session()->flash('success', __('admin/users.us_create_planet_added'));

                    return redirect()->route('admin.users.planets', $user->id);
                }

                // reserved by a relocation
                $error = (string) __('admin/users.us_create_planet_unavailable_coords');
            }

            session()->flash('warning', $error);
        } else {
            session()->flash('warning', __('admin/users.us_create_planet_unavailable_coords'));
        }

        return redirect()->route('admin.users.planet.create', $user->id);
    }

    public function showPlanet(User $user, int $planet): View
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        $planetData = $this->getPlanetData($planet, PlanetTypesEnumerator::PLANET);
        if (!$planetData) {
            abort(404);
        }

        return view('admin.users_planet_edit', [
            'user' => $user,
            'planet' => $this->preparePlanetViewData($planetData, $this->dateFormatExtended()),
            'images' => $this->getPlanetImages(),
            'percent_options' => $this->percentOptions(),
            'queue_options' => $this->buildProcessQueue((string) ($planetData->planet_b_building_id ?? '')),
        ]);
    }

    /** @SuppressWarnings("PHPMD.ElseExpression") */
    public function updatePlanet(UserPlanetRequest $request, User $user, int $planet): RedirectResponse
    {
        $place = $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);
        $error = null;

        if ($request->boolean('planet_destroyed')) {
            $error = $this->removal->schedule($user, $place);
        } else {
            $this->removal->cancel($place);
        }

        if ($error !== null) {
            session()->flash('danger', __($error));

            return redirect()->route('admin.users.planet.edit', [$user->id, $planet]);
        }

        $this->savePlanetData($request, $planet);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.planets', $user->id);
    }

    public function showPlanetBuildings(User $user, int $planet): View
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        return view('admin.users_planet_buildings', [
            'user' => $user,
            'planet_id' => $planet,
            'planet_type' => PlanetTypesEnumerator::PLANET,
            'buildings' => $this->buildBuildingsList($this->getBuildingsData($planet), PlanetTypesEnumerator::PLANET),
        ]);
    }

    public function updatePlanetBuildings(Request $request, User $user, int $planet): RedirectResponse
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        $this->saveBuildingsData($request, $planet, PlanetTypesEnumerator::PLANET);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.planet.buildings', [$user->id, $planet]);
    }

    public function showPlanetShips(User $user, int $planet): View
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        return view('admin.users_planet_ships', [
            'user' => $user,
            'planet_id' => $planet,
            'planet_type' => PlanetTypesEnumerator::PLANET,
            'ships' => $this->buildShipsList($this->getShipsData($planet)),
        ]);
    }

    public function updatePlanetShips(Request $request, User $user, int $planet): RedirectResponse
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        $this->saveShipsData($request, $planet);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.planet.ships', [$user->id, $planet]);
    }

    public function showPlanetDefenses(User $user, int $planet): View
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        return view('admin.users_planet_defenses', [
            'user' => $user,
            'planet_id' => $planet,
            'planet_type' => PlanetTypesEnumerator::PLANET,
            'defenses' => $this->buildDefensesList($this->getDefensesData($planet), PlanetTypesEnumerator::PLANET),
        ]);
    }

    public function updatePlanetDefenses(Request $request, User $user, int $planet): RedirectResponse
    {
        $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET);

        $this->saveDefensesData($request, $planet);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.planet.defenses', [$user->id, $planet]);
    }

    public function softDeletePlanet(User $user, int $planet): RedirectResponse
    {
        $error = $this->removal->schedule($user, $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET));
        session()->flash($error === null ? 'success' : 'danger', __($error ?? 'admin/users.us_planet_soft_deleted'));

        return redirect()->route('admin.users.planets', $user->id);
    }

    public function hardDeletePlanet(User $user, int $planet): RedirectResponse
    {
        $error = $this->removal->delete($user, $this->placeOf($user, $planet, PlanetTypesEnumerator::PLANET));
        session()->flash($error === null ? 'success' : 'danger', __($error ?? 'admin/users.us_planet_hard_deleted'));

        return redirect()->route('admin.users.planets', $user->id);
    }

    private function dateFormatExtended(): string
    {
        return $this->settings->getString('date_format_extended') ?: 'Y-m-d H:i:s';
    }

    private static function coordinatesError(int $galaxy, int $system, int $planet): string
    {
        if ($galaxy < 1 || $system < 1 || $planet < 1) {
            return (string) __('admin/users.us_create_planet_unavailable_coords');
        }

        return $galaxy > MAX_GALAXY_IN_WORLD || $system > MAX_SYSTEM_IN_GALAXY || $planet > MAX_PLANET_IN_SYSTEM
            ? (string) __('admin/users.us_create_planet_wrong_coords')
            : '';
    }

    /** @SuppressWarnings("PHPMD.StaticAccess") */
    private function createNewPlanet(int $galaxy, int $system, int $planet, int $userId, int $fieldMax, string $name): bool
    {
        return DB::transaction(function () use ($galaxy, $system, $planet, $userId, $fieldMax, $name): bool {
            $planetId = (new PlanetLib())->createPlanet($galaxy, $system, $planet, $userId, $name);

            if ($planetId === null) {
                return false;
            }

            DB::table('planets')->where('planet_id', $planetId)->update(['planet_field_max' => $fieldMax]);

            return true;
        });
    }
}
