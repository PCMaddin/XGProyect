<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Enumerators\MissionsEnumerator as Missions;
use App\Support\FleetShips;
use App\Models\Fleets;
use App\Services\FormatService;
use App\Services\Game\Formulas\FleetsService;
use App\Services\TimingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;

class FleetsController extends BaseController
{
    private const SHOWN = 500;

    public function __construct(
        private FleetsService $fleetsService,
        private FormatService $formatService,
        private TimingService $timingService,
    ) {
    }

    public function index(): View
    {
        return view('admin.fleets', [
            'fleetMovements' => $this->buildFleetMovements(),
        ]);
    }

    public function restart(Fleets $fleet): RedirectResponse
    {
        DB::transaction(function () use ($fleet) {
            $missionTime = $fleet->fleet_end_time - $fleet->fleet_start_time;
            $base = time();

            $fleet->update([
                'fleet_start_time' => $base + $missionTime,
                'fleet_end_stay' => 0,
                'fleet_end_time' => $base + $missionTime * 2,
            ]);
        });

        return redirect()->route('admin.fleets');
    }

    public function end(Fleets $fleet): RedirectResponse
    {
        $fleet->update([
            'fleet_start_time' => time(),
            'fleet_end_time' => time(),
            'fleet_end_stay' => 0,
        ]);

        return redirect()->route('admin.fleets');
    }

    /**
     * As when its player calls it back: a fleet flying home already flew
     * longer than before, one that holds flew home for as long as it held,
     * and missiles never landed.
     */
    public function returnFleet(Fleets $fleet): RedirectResponse
    {
        if ((int) $fleet->fleet_mess === 1 || (int) $fleet->fleet_mission === Missions::MISSILE) {
            return redirect()->route('admin.fleets');
        }

        $flown = min(time(), (int) $fleet->fleet_start_time) - (int) $fleet->fleet_creation;

        DB::transaction(static function () use ($fleet, $flown): void {
            $group = (int) $fleet->fleet_group;
            $fleet->update([
                'fleet_start_time' => time(),
                'fleet_end_stay' => 0,
                'fleet_end_time' => time() + $flown,
                'fleet_target_owner' => $fleet->fleet_owner,
                'fleet_mess' => 1,
                'fleet_group' => 0,
            ]);

            // nobody left to attack together
            if ($group > 0 && Fleets::where('fleet_group', $group)->doesntExist()) {
                DB::table('acs_members')->where('acs_group_id', $group)->delete();
                DB::table('acs')->where('acs_id', $group)->delete();
            }
        });

        return redirect()->route('admin.fleets');
    }

    public function destroy(Fleets $fleet): RedirectResponse
    {
        $fleet->delete();

        return redirect()->route('admin.fleets');
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function buildFleetMovements(): array
    {
        // the next ones to come back; all fleets of a big universe make a page PHP cannot build
        return Fleets::orderBy('fleet_end_time')
            ->limit(self::SHOWN)
            ->get()
            ->map(function (Fleets $fleet): array {
                $shipLines = collect(FleetShips::decode($fleet->fleet_array))
                    ->map(fn ($amount, $ship) => __('admin/objects.objects')[$ship] . ': ' . $this->formatService->prettyNumber((int) $amount))
                    ->values()
                    ->implode('<br>');

                return [
                    'fleet_id' => $fleet->fleet_id,
                    'mission' => __('admin/fleets.ff_type_mission')[$fleet->fleet_mission]
                                        . ' '
                                        . ($this->fleetsService->isFleetReturning((int) $fleet->fleet_mess)
                                            ? __('admin/fleets.ff_r')
                                            : __('admin/fleets.ff_a')),
                    'resources_content' => __('admin/fleets.ff_metal') . ': ' . $this->formatService->prettyNumber((int) $fleet->fleet_resource_metal)
                        . '<br>' . __('admin/fleets.ff_crystal') . ': ' . $this->formatService->prettyNumber((int) $fleet->fleet_resource_crystal)
                        . '<br>' . __('admin/fleets.ff_deuterium') . ': ' . $this->formatService->prettyNumber((int) $fleet->fleet_resource_deuterium),
                    'amount' => __('admin/fleets.ff_ships'),
                    'amount_content' => $shipLines,
                    'beginning' => $this->formatService->prettyCoords($fleet->fleet_start_galaxy, $fleet->fleet_start_system, $fleet->fleet_start_planet),
                    'departure' => $this->timingService->formatExtendedDate((string) $fleet->fleet_creation),
                    'objective' => $this->formatService->prettyCoords($fleet->fleet_end_galaxy, $fleet->fleet_end_system, $fleet->fleet_end_planet),
                    'arrival' => $this->timingService->formatExtendedDate((string) $fleet->fleet_start_time),
                    'return' => $this->timingService->formatExtendedDate((string) $fleet->fleet_end_time),
                ];
            })
            ->all();
    }
}
