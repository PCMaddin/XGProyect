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
class UserMoonController extends BaseController
{
    use UserPlanetTrait;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PlanetRemoval $removal,
    ) {
    }

    public function showMoons(User $user): View
    {
        return view('admin.users_moons', [
            'user' => $user,
            'moons' => $this->getMoons($user->id),
        ]);
    }

    public function createMoon(User $user): View
    {
        $planets = DB::table('planets')
            ->select('planet_id', 'planet_name', 'planet_galaxy', 'planet_system', 'planet_planet')
            ->where('planet_user_id', $user->id)
            ->where('planet_destroyed', 0)
            ->where('planet_type', PlanetTypesEnumerator::PLANET)
            ->orderBy('planet_galaxy')->orderBy('planet_system')->orderBy('planet_planet')
            ->get();

        return view('admin.users_moon_create', [
            'user' => $user,
            'planets' => $planets,
        ]);
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.ElseExpression")
     */
    public function storeMoon(Request $request, User $user): RedirectResponse
    {
        $planetId = $request->integer('planet');
        $moonName = mb_substr(Html::cleanName($request->string('name')->toString()), 0, 30);
        $diameter = min($request->integer('planet_diameter'), 99999);
        $tempMin = min(max($request->integer('planet_temp_min'), -1000), 1000);
        $tempMax = min(max($request->integer('planet_temp_max'), -1000), 1000);
        $maxFields = min(max($request->integer('planet_field_max'), 1), 999);

        $planet = DB::table('planets')
            ->where('planet_id', $planetId)
            ->where('planet_user_id', $user->id)
            ->where('planet_type', PlanetTypesEnumerator::PLANET)
            ->first();

        if (!$planet) {
            session()->flash('danger', __('admin/users.us_create_moon_planet_doesnt_exist'));

            return redirect()->route('admin.users.moon.create', $user->id);
        }

        $existingMoon = DB::table('planets')
            ->where('planet_galaxy', $planet->planet_galaxy)
            ->where('planet_system', $planet->planet_system)
            ->where('planet_planet', $planet->planet_planet)
            ->where('planet_type', PlanetTypesEnumerator::MOON)
            ->value('planet_id');

        if ($existingMoon || $planet->planet_destroyed != 0) {
            session()->flash('warning', __('admin/users.us_create_moon_add_errors'));

            return redirect()->route('admin.users.moon.create', $user->id);
        }

        $size = 0;
        $mintemp = 0;
        $maxtemp = 0;
        $errors = 0;

        if (!$request->has('diameter_check')) {
            if ($diameter > 0) {
                $size = $diameter;
            } else {
                $errors++;
                session()->flash('warning', __('admin/users.us_create_moon_only_numbers'));
            }
        }

        if (!$request->has('temp_check')) {
            if ($tempMax !== 0 || $tempMin !== 0) {
                $mintemp = $tempMin;
                $maxtemp = $tempMax;
            } else {
                $errors++;
                session()->flash('warning', __('admin/users.us_create_moon_only_numbers'));
            }
        }

        if ($errors === 0) {
            $created = (new PlanetLib())->setNewMoon(
                (int) $planet->planet_galaxy,
                (int) $planet->planet_system,
                (int) $planet->planet_planet,
                $user->id,
                $moonName,
                0,
                $size,
                $maxFields,
                $mintemp,
                $maxtemp
            );

            session()->flash($created ? 'success' : 'warning', __('admin/users.' . ($created ? 'us_create_moon_added' : 'us_create_moon_add_errors')));

            return redirect()->route('admin.users.moons', $user->id);
        }

        return redirect()->route('admin.users.moon.create', $user->id);
    }

    public function showMoon(User $user, int $moon): View
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        $moonData = $this->getPlanetData($moon, PlanetTypesEnumerator::MOON);
        if (!$moonData) {
            abort(404);
        }

        return view('admin.users_moon_edit', [
            'user' => $user,
            'moon' => $this->preparePlanetViewData($moonData, $this->dateFormatExtended()),
            'images' => $this->getPlanetImages(),
            'percent_options' => $this->percentOptions(),
            'queue_options' => $this->buildProcessQueue((string) ($moonData->planet_b_building_id ?? '')),
        ]);
    }

    /** @SuppressWarnings("PHPMD.ElseExpression") */
    public function updateMoon(UserPlanetRequest $request, User $user, int $moon): RedirectResponse
    {
        $place = $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);
        $error = null;

        if ($request->boolean('planet_destroyed')) {
            $error = $this->removal->schedule($user, $place);
        } else {
            $this->removal->cancel($place);
        }

        if ($error !== null) {
            session()->flash('danger', __($error));

            return redirect()->route('admin.users.moon.edit', [$user->id, $moon]);
        }

        $this->savePlanetData($request, $moon);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.moons', $user->id);
    }

    public function showMoonBuildings(User $user, int $moon): View
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        return view('admin.users_planet_buildings', [
            'user' => $user,
            'planet_id' => $moon,
            'planet_type' => PlanetTypesEnumerator::MOON,
            'buildings' => $this->buildBuildingsList($this->getBuildingsData($moon), PlanetTypesEnumerator::MOON),
        ]);
    }

    public function updateMoonBuildings(Request $request, User $user, int $moon): RedirectResponse
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        $this->saveBuildingsData($request, $moon, PlanetTypesEnumerator::MOON);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.moon.buildings', [$user->id, $moon]);
    }

    public function showMoonShips(User $user, int $moon): View
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        return view('admin.users_planet_ships', [
            'user' => $user,
            'planet_id' => $moon,
            'planet_type' => PlanetTypesEnumerator::MOON,
            'ships' => $this->buildShipsList($this->getShipsData($moon)),
        ]);
    }

    public function updateMoonShips(Request $request, User $user, int $moon): RedirectResponse
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        $this->saveShipsData($request, $moon);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.moon.ships', [$user->id, $moon]);
    }

    public function showMoonDefenses(User $user, int $moon): View
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        return view('admin.users_planet_defenses', [
            'user' => $user,
            'planet_id' => $moon,
            'planet_type' => PlanetTypesEnumerator::MOON,
            'defenses' => $this->buildDefensesList($this->getDefensesData($moon), PlanetTypesEnumerator::MOON),
        ]);
    }

    public function updateMoonDefenses(Request $request, User $user, int $moon): RedirectResponse
    {
        $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON);

        $this->saveDefensesData($request, $moon);
        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.moon.defenses', [$user->id, $moon]);
    }

    public function softDeleteMoon(User $user, int $moon): RedirectResponse
    {
        $error = $this->removal->schedule($user, $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON));
        session()->flash($error === null ? 'success' : 'danger', __($error ?? 'admin/users.us_moon_soft_deleted'));

        return redirect()->route('admin.users.moons', $user->id);
    }

    public function hardDeleteMoon(User $user, int $moon): RedirectResponse
    {
        $error = $this->removal->delete($user, $this->placeOf($user, $moon, PlanetTypesEnumerator::MOON));
        session()->flash($error === null ? 'success' : 'danger', __($error ?? 'admin/users.us_moon_hard_deleted'));

        return redirect()->route('admin.users.moons', $user->id);
    }

    private function dateFormatExtended(): string
    {
        return $this->settings->getString('date_format_extended') ?: 'Y-m-d H:i:s';
    }
}
