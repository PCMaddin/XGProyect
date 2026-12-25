<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\ResetRequest;
use App\Models\User;
use App\Services\Admin\ResetService;
use App\Services\Operators\OperatorLog;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ResetController extends BaseController
{
    public function __construct(private readonly ResetService $resetService, private readonly OperatorLog $log)
    {
    }

    public function index(): View
    {
        return view('admin.reset');
    }

    public function reset(ResetRequest $request): RedirectResponse
    {
        $data = $request->validated();

        // worth money, as in UserProgressController: out of reach of the admin
        if (isset($data['resetall']) || isset($data['dark'])) {
            $admin = $request->user();
            $this->log->recordAdmin($admin instanceof User ? $admin->email : '', OperatorLog::ADMIN_DARK_MATTER, (string) $request->ip(), [
                'admin_id' => $admin instanceof User ? $admin->id : 0,
                'reset' => isset($data['resetall']) ? 'universe' : 'dark matter of all players',
                'from' => (int) DB::table('premium')->sum('premium_dark_matter'),
            ]);
        }

        if (isset($data['resetall'])) {
            $this->resetService->resetAll();

            return redirect()->route('admin.reset')->with('success', __('admin/reset.re_reset_excess'));
        }

        foreach ($this->resets() as $field => $reset) {
            if (isset($data[$field])) {
                $reset();
            }
        }

        return redirect()->route('admin.reset')->with('success', __('admin/reset.re_reset_excess'));
    }

    /**
     * The partial resets by form field, in the order they run.
     *
     * @return array<string, Closure(): void>
     */
    private function resets(): array
    {
        $service = $this->resetService;

        return [
            'defenses' => $service->resetDefenses(...),
            'ships' => $service->resetShips(...),
            'h_d' => $service->resetShipyardQueues(...),
            'edif_p' => $service->resetPlanetBuildings(...),
            'edif_l' => $service->resetMoonBuildings(...),
            'edif' => $service->resetBuildingsQueues(...),
            'inves' => $service->resetResearch(...),
            'inves_c' => $service->resetResearchQueues(...),
            'ofis' => $service->resetOfficiers(...),
            'dark' => $service->resetDarkMatter(...),
            'resources' => $service->resetResources(...),
            'notes' => $service->resetNotes(...),
            'rw' => $service->resetReports(...),
            'friends' => $service->resetFriends(...),
            'alliances' => $service->resetAlliances(...),
            'fleets' => $service->resetFleets(...),
            'banneds' => $service->resetBanned(...),
            'messages' => $service->resetMessages(...),
            'statpoints' => $service->resetStatistics(...),
            'moons' => $service->resetMoons(...),
        ];
    }
}
