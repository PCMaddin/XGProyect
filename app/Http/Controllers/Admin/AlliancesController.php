<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\AllianceInfoRequest;
use App\Http\Requests\Admin\AllianceMembersRequest;
use App\Http\Requests\Admin\AllianceRankRequest;
use App\Models\Alliance;
use App\Services\Admin\AllianceEditor;
use App\Services\Admin\PlayerChoices;
use App\Services\Admin\AlliancesService;
use App\Services\Game\AllianceService;
use App\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use App\Libraries\Alliance\Ranks;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
class AlliancesController extends BaseController
{
    public function __construct(
        private readonly AlliancesService $alliancesService,
        private readonly SettingsService $settings,
        private readonly AllianceService $alliances,
        private readonly AllianceEditor $editor,
    ) {
    }

    public function index(Request $request): View
    {
        $search = trim($request->string('alliance')->toString());
        $type = trim($request->string('type', 'info')->toString());

        $alliance = null;

        if ($search !== '') {
            $alliance = Alliance::query()
                ->withCount('members')
                ->with('owner:id,name')
                ->where('alliance_name', $search)
                ->orWhere('alliance_tag', $search)
                ->first();

            if ($alliance === null) {
                session()->flash('danger', __('admin/alliances.al_nothing_found'));
            }
        }

        return view('admin.alliances', [
            'alliance' => $alliance,
            'search' => $search,
            'type' => $type,
        ]);
    }

    public function create(): View
    {
        $founders = app(PlayerChoices::class)->choose(static fn ($query) => $query->where('ally_id', 0)->where('ally_request', 0));

        return view('admin.alliances_create', [
            'users' => $founders['players'],
            'player_find' => $founders,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $created = $this->editor->createAlliance(
            trim($request->string('name')->toString()),
            trim($request->string('tag')->toString()),
            $request->integer('founder')
        );

        session()->flash($created ? 'success' : 'warning', __('admin/alliances.' . ($created ? 'al_create_added' : 'al_create_all_fields')));

        return redirect()->route('admin.alliances.create');
    }

    public function showInfo(Alliance $alliance): View
    {
        $allianceData = $this->alliancesService->loadAllianceWithStats($alliance->alliance_id);
        $owners = app(PlayerChoices::class)->choose(static fn ($query) => $query->where('ally_id', $alliance->alliance_id), (int) $alliance->alliance_owner);
        $users = $owners['players'];
        $dateFormat = $this->settings->getString('date_format_extended') ?: 'Y-m-d H:i:s';

        return view('admin.alliances_information', [
            'alliance' => $allianceData,
            'users' => $users,
            'player_find' => $owners,
            'register_time' => $allianceData->alliance_register_time === 0
                ? '-'
                : date($dateFormat, $allianceData->alliance_register_time),
        ]);
    }

    public function showRanks(Alliance $alliance): View
    {
        $ranks = new Ranks($alliance->alliance_ranks);
        $ranksArray = $this->alliancesService->buildRanksViewData($ranks->getAllRanksAsArray());

        return view('admin.alliances_ranks', [
            'alliance' => $alliance,
            'ranks' => $ranksArray,
        ]);
    }

    public function showMembers(Alliance $alliance): View
    {
        $ranks = new Ranks($alliance->alliance_ranks);
        $members = $this->alliancesService->buildMembersViewData($alliance->alliance_id, $ranks);
        $rankOptions = $this->alliancesService->buildRankOptions($ranks->getAllRanksAsArray());

        return view('admin.alliances_members', [
            'alliance' => $alliance,
            'members' => $members,
            'rank_options' => $rankOptions,
        ]);
    }

    public function updateInfo(AllianceInfoRequest $request, Alliance $alliance): RedirectResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $saved = $this->editor->saveInfo($alliance, $validated);

        session()->flash($saved ? 'success' : 'warning', __('admin/alliances.' . ($saved ? 'al_all_ok_message' : 'al_error_founder')));

        return redirect()->route('admin.alliances.info', $alliance->alliance_id);
    }

    /**
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function updateRanks(AllianceRankRequest $request, Alliance $alliance): RedirectResponse
    {
        $ranks = new Ranks($alliance->alliance_ranks);

        if ($request->filled('create_rank')) {
            $this->alliancesService->createRank($request, $ranks);
        } elseif ($request->has('save_ranks')) {
            $this->alliancesService->saveRankPermissions($request, $ranks);
        } elseif ($request->has('delete_ranks')) {
            $this->alliancesService->deleteRanks($request, $alliance->alliance_id, $ranks);
        }

        $alliance->update(['alliance_ranks' => $ranks->getAllRanksAsJsonString()]);

        return redirect()->route('admin.alliances.ranks', $alliance->alliance_id);
    }

    /**
     * Remove selected members from an alliance.
     */
    public function removeMembers(AllianceMembersRequest $request, Alliance $alliance): RedirectResponse
    {
        /** @var array<int|string, string> $deletions */
        $deletions = (array) $request->input('delete_message', []);

        $ids = collect($deletions)
            ->filter(fn ($status, $userId) => $status === 'on' && $userId > 0)
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->all();

        $removed = $this->editor->removeMembers($alliance, $ids);

        session()->flash($removed ? 'success' : 'warning', __('admin/alliances.' . ($removed ? 'al_all_ok_message' : 'al_cant_remove_founder')));

        return redirect()->route('admin.alliances.members', $alliance->alliance_id);
    }

    public function updateMemberRanks(Request $request, Alliance $alliance): RedirectResponse
    {
        /** @var array<int|string, int|string> $memberRanks */
        $memberRanks = (array) $request->input('member_rank', []);

        $this->editor->saveMemberRanks($alliance, $memberRanks);

        session()->flash('success', __('admin/alliances.al_all_ok_message'));

        return redirect()->route('admin.alliances.members', $alliance->alliance_id);
    }

    public function destroy(Alliance $alliance): RedirectResponse
    {
        $this->alliances->dissolve($alliance->alliance_id);

        session()->flash('success', __('admin/alliances.al_all_ok_message'));

        return redirect()->route('admin.alliances');
    }
}
