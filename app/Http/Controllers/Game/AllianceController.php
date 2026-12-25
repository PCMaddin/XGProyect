<?php

declare(strict_types=1);

namespace App\Http\Controllers\Game;

use App\Enums\AllianceClass;
use App\Enums\Module;
use App\Services\Game\AllianceClassService;
use App\Services\Game\AllianceRankService;
use App\Services\Game\AllianceService;
use App\Services\FormatService;
use App\Services\Instances\InstanceContext;
use App\Services\TimingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use App\Core\Concerns\PreparesSql;
use App\Core\Enumerators\AllianceRanksEnumerator as AllianceRanks;
use App\Core\Enumerators\SwitchIntEnumerator as SwitchInt;
use App\Libraries\Alliance\Alliances;
use App\Libraries\Alliance\Ranks;
use App\Libraries\BBCodeLib;
use App\Support\Html;
use App\Helpers\UrlHelper;
use App\Libraries\Functions;
use App\Libraries\Users;

/**
 * Alliance page (public browsing and member front). The write actions
 * (make/apply/exit/memberslist/circular) and the admin subsystem are being
 * migrated in following stages; until then the legacy controller still serves
 * game.php?page=alliance (this controller is not yet promoted).
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.StaticAccess")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyMethods")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength")
 */
class AllianceController extends BaseController
{
    use PreparesSql;

    /** the pages about an alliance named in the address */
    private const OF_ANY_ALLIANCE = ['ainfo', 'apply'];

    private const DEFAULT_RANKS = ['founder' => 0, 'newcomer' => 1];

    /** the language keys of each alliance class's bonuses */
    private const CLASS_BONUSES = [
        1 => ['al_class_bonus_cargo_speed', 'al_class_bonus_production', 'al_class_bonus_storage'],
        2 => ['al_class_bonus_planet_size', 'al_class_bonus_expedition_speed'],
        3 => ['al_class_bonus_ally_speed', 'al_class_bonus_combat_tech', 'al_class_bonus_espionage'],
    ];

    /** as the forms state */
    private const MAX_TEXT = 5000;
    private const MAX_APPLICATION = 6000;
    private const MAX_ANSWER = 500;
    private const MAX_URL = 255;
    private const SORT_ONLINE = 5;

    private const ALLIANCE_ASSET = 'assets/upload/skins/xgproyect/alliance/';

    /** @var array<string, mixed> */
    private array $user = [];

    private BBCodeLib $bbcode;

    private Alliances $alliance;

    public function __construct(
        private FormatService $formatService,
        private TimingService $timingService,
        private AllianceRankService $rankService,
        private AllianceService $alliances = new AllianceService(),
    ) {
    }

    public function __invoke(Request $request): View | RedirectResponse
    {
        Functions::moduleMessage(Functions::isModuleAccesible(Module::Alliance));

        $this->user = Users::getInstance()->getUserData();
        $this->bbcode = app(BBCodeLib::class);
        $this->alliance = $this->setUpAlliances($request);

        $section = $this->currentSection($request);

        if (!$this->isPageAllowed($section)) {
            return redirect('game.php?page=alliance');
        }

        return match ($section) {
            'ainfo' => $this->ainfoSection(),
            'search' => $this->searchSection($request),
            'make' => $this->makeSection($request),
            'apply' => $this->applySection($request),
            'exit' => $this->exitSection($request),
            'memberslist' => $this->memberslistSection($request),
            'circular' => $this->circularSection($request),
            'admin' => $this->adminSection($request),
            default => $this->defaultSection($request),
        };
    }

    private function adminSection(Request $request): View | RedirectResponse
    {
        $sections = [
            'ally' => AllianceRanks::ADMINISTRATION,
            'class' => AllianceRanks::ADMINISTRATION,
            'exit' => AllianceRanks::DELETE,
            'members' => AllianceRanks::ADMINISTRATION,
            'name' => AllianceRanks::ADMINISTRATION,
            'requests' => $this->alliance->hasAccess(AllianceRanks::APPLICATIONS) ? AllianceRanks::APPLICATIONS : AllianceRanks::APPLICATION_MANAGEMENT,
            'rights' => AllianceRanks::RIGHT_HAND,
            'tag' => AllianceRanks::ADMINISTRATION,
            'transfer' => AllianceRanks::ADMINISTRATION,
        ];

        $edit = is_string($raw = $request->query('edit')) ? $raw : '';

        if (!isset($sections[$edit]) || !$this->alliance->hasAccess($sections[$edit])) {
            return redirect('game.php?page=alliance');
        }

        return match ($edit) {
            'ally' => $this->adminAllySection($request),
            'class' => $this->adminClassSection($request),
            'exit' => $this->adminExitSection($request),
            'members' => $this->adminMembersSection($request),
            'name' => $this->adminNameSection($request),
            'requests' => $this->adminRequestsSection($request),
            'rights' => $this->adminRightsSection($request),
            'tag' => $this->adminTagSection($request),
            default => $this->adminTransferSection($request),
        };
    }

    private function adminAllySection(Request $request): View | RedirectResponse
    {
        if ($request->isMethod('post') && $request->has('options')) {
            return $this->saveAllianceSettings($request);
        }

        if ($request->isMethod('post') && $request->has('t')) {
            return $this->saveAllianceText($request);
        }

        $current = $this->alliance->getCurrentAlliance();
        $ranks = $this->alliance->getCurrentAllianceRankObject();
        $tab = min(max($request->integer('t', 1), 1), 3);

        $requestType = [
            1 => (string) __('game/alliance.al_outside_text'),
            2 => (string) __('game/alliance.al_inside_text'),
            3 => (string) __('game/alliance.al_request_text'),
        ];
        $text = [
            1 => $current->alliance_description,
            2 => $current->alliance_text,
            3 => $current->alliance_request,
        ];

        return view('alliance.admin.view', [
            't' => $tab,
            'request_type' => $requestType[$tab],
            'text' => $text[$tab],
            'alliance_web' => $current->alliance_web,
            'alliance_image' => $current->alliance_image,
            'alliance_request_notallow_0' => $current->alliance_request_notallow === SwitchInt::OFF ? 'selected' : '',
            'alliance_request_notallow_1' => $current->alliance_request_notallow === SwitchInt::ON ? 'selected' : '',
            'alliance_owner_range' => $this->rankName($ranks, self::DEFAULT_RANKS['founder']),
            'alliance_newcomer_range' => $this->rankName($ranks, self::DEFAULT_RANKS['newcomer']),
        ]);
    }

    private function saveAllianceSettings(Request $request): RedirectResponse
    {
        DB::update(
            $this->prepareSql(
                'UPDATE `' . ALLIANCE . '`
                    SET `alliance_image` = ?, `alliance_web` = ?, `alliance_request_notallow` = ?
                WHERE `alliance_id` = ?;'
            ),
            [
                $this->validUrl($request->input('image')),
                $this->validUrl($request->input('web')),
                min(max($request->integer('request_notallow', 1), 0), 1),
                $this->allianceId($request),
            ]
        );

        $ranks = $this->alliance->getCurrentAllianceRankObject();

        if ($request->has('owner_range')) {
            $ranks->editRankNameById(self::DEFAULT_RANKS['founder'], $this->asString($request->input('owner_range')));
        }

        if ($request->has('newcomer_range')) {
            $ranks->editRankNameById(self::DEFAULT_RANKS['newcomer'], $this->asString($request->input('newcomer_range')));
        }

        DB::update(
            $this->prepareSql('UPDATE `' . ALLIANCE . '` SET `alliance_ranks` = ? WHERE `alliance_id` = ?;'),
            [$ranks->getAllRanksAsJsonString(), $this->allianceId($request)]
        );

        return redirect('game.php?page=alliance&mode=admin&edit=ally');
    }

    /**
     * The text of the form, at most as long as the page states: one above
     * the column's 64 KB fails in the database.
     */
    private function playerText(Request $request, int $length = self::MAX_TEXT): string
    {
        return mb_substr($this->asString($request->input('text')), 0, $length);
    }

    private function saveAllianceText(Request $request): RedirectResponse
    {
        $tab = min(max($request->integer('t', 1), 1), 3);
        $field = match ($tab) {
            2 => 'alliance_text',
            3 => 'alliance_request',
            default => 'alliance_description',
        };

        // The column is chosen from a fixed whitelist; the text is bound.
        DB::update(
            $this->prepareSql('UPDATE `' . ALLIANCE . '` SET `' . $field . '` = ? WHERE `alliance_id` = ?;'),
            [$this->playerText($request), $this->allianceId($request)]
        );

        return redirect('game.php?page=alliance&mode=admin&edit=ally&t=' . $tab);
    }

    /**
     * Choose the alliance class (OGame 7): the first choice is free, a
     * change costs the administrator dark matter.
     */
    private function adminClassSection(Request $request): View | RedirectResponse
    {
        $classes = app(AllianceClassService::class);
        $allianceId = $this->userInt('ally_id');
        $error = '';

        if ($request->isMethod('post')) {
            $result = $classes->choose($allianceId, $this->userInt('id'), AllianceClass::fromInt($request->integer('class')));

            if ($result === null) {
                return redirect('game.php?page=alliance&mode=admin&edit=class')->with('alliance_class_success', (string) __('game/alliance.al_class_chosen'));
            }

            $error = (string) __('game/alliance.' . $result);
        }

        $current = $classes->classOf($allianceId);
        $success = session('alliance_class_success');

        return view('alliance.admin.class', [
            'color' => $error !== '' ? '#ff0000' : (is_string($success) ? 'lime' : ''),
            'message' => $error !== '' ? $error : (is_string($success) ? $success : ''),
            'current' => $current->value,
            'price' => $this->classPriceText($classes, $allianceId, $current),
            'classes' => array_map(fn (AllianceClass $class): array => [
                'value' => $class->value,
                'name' => (string) __('game/alliance.' . $class->nameKey()),
                'bonuses' => array_map(
                    fn (string $key): string => (string) __('game/alliance.' . $key),
                    self::CLASS_BONUSES[$class->value]
                ),
            ], [AllianceClass::Trader, AllianceClass::Researcher, AllianceClass::Warrior]),
        ]);
    }

    private function classPriceText(AllianceClassService $classes, int $allianceId, AllianceClass $current): string
    {
        $price = sprintf((string) __('game/alliance.al_class_change_price'), $this->formatService->prettyNumber($classes->changePrice()));

        if ($current !== AllianceClass::None) {
            return $price;
        }

        if ($classes->priceOf($allianceId, time()) === 0) {
            return (string) __('game/alliance.al_class_first_free');
        }

        return $price . ' ' . sprintf((string) __('game/alliance.al_class_free_from'), $this->timingService->formatExtendedDate($classes->freeFrom($allianceId)));
    }

    private function adminExitSection(Request $request): RedirectResponse
    {
        // a plain link used to disband the alliance at once: ask first, and
        // only a POST (with the CSRF token) does it
        if (!$request->isMethod('post')) {
            Functions::messageBox(
                (string) __('game/alliance.al_disolve_alliance'),
                '<br>',
                'game.php?page=alliance&mode=admin&edit=exit',
                (string) __('game/alliance.al_go_out_yes')
            );
        }

        $allianceId = $this->allianceId($request);

        $this->alliances->dissolve($allianceId);

        return redirect('game.php?page=alliance');
    }

    private function adminMembersSection(Request $request): View
    {
        $this->handleMemberKick($request);
        $this->handleMemberRankChange($request);

        $sortOrder = $request->integer('sort2');
        $requestedRank = $request->integer('rank');
        $seesOnline = $this->alliance->hasAccess(AllianceRanks::ONLINE_STATUS);

        $members = array_map(
            fn (object $row): array => get_object_vars($row),
            DB::select(
                $this->prepareSql(
                    'SELECT u.`id`, u.`onlinetime`, u.`name`, u.`galaxy`, u.`system`, u.`planet`,
                        u.`ally_register_time`, u.`ally_rank_id`, s.`user_statistic_total_points`
                    FROM `' . USERS . '` AS u
                    INNER JOIN `' . USERS_STATISTICS . '` AS s ON u.`id` = s.`user_statistic_user_id`
                    WHERE u.`ally_id` = ?' . $this->membersSort($this->membersSortField($request), $sortOrder) . ';'
                ),
                [$this->userInt('ally_id')]
            )
        );

        $list = [];
        $position = 0;

        foreach ($members as $member) {
            $position++;
            $memberId = $this->asInt($member['id'] ?? 0);
            $list[] = [
                'position' => $position,
                'name' => $this->asString($member['name'] ?? ''),
                'id' => $memberId,
                'write_message' => (string) __('game/global.write_message'),
                'ally_range' => $this->adminMemberRankBlock($memberId, $this->asInt($member['ally_rank_id'] ?? 0), $requestedRank),
                'points' => $this->formatService->prettyNumber($this->asInt($member['user_statistic_total_points'] ?? 0)),
                'galaxy' => $this->asInt($member['galaxy'] ?? 0),
                'system' => $this->asInt($member['system'] ?? 0),
                'coords' => $this->formatService->prettyCoords(
                    $this->asInt($member['galaxy'] ?? 0),
                    $this->asInt($member['system'] ?? 0),
                    $this->asInt($member['planet'] ?? 0)
                ),
                'ally_register_time' => $this->timingService->formatExtendedDate($this->asInt($member['ally_register_time'] ?? 0)),
                'online_time' => $seesOnline ? $this->timingService->formatDaysElapsed($this->asInt($member['onlinetime'] ?? 0), time()) : '-',
                'actions' => $this->adminMemberActionBlock($memberId, $this->asString($member['name'] ?? ''), $requestedRank),
            ];
        }

        $orderRules = [1 => 2, 2 => 1];

        return view('alliance.admin.members', [
            'total' => $position,
            's' => $orderRules[$sortOrder] ?? 1,
            'list_of_members' => $list,
        ]);
    }

    private function handleMemberKick(Request $request): void
    {
        if (!$request->isMethod('post') || !$request->has('kick') || !$this->alliance->hasAccess(AllianceRanks::KICK)) {
            return;
        }

        $kick = $request->integer('kick');

        if ($kick === $this->alliance->getCurrentAlliance()->alliance_owner) {
            return;
        }

        DB::update(
            $this->prepareSql(
                'UPDATE `' . USERS . '` SET `ally_id` = 0, `ally_rank_id` = 0 WHERE `id` = ? AND `ally_id` = ?;'
            ),
            [$kick, $this->allianceId($request)]
        );
    }

    private function handleMemberRankChange(Request $request): void
    {
        if (!$request->isMethod('post') || !$request->has('newrang') || !$request->has('id')) {
            return;
        }

        $memberId = $request->integer('id');

        // nobody picks a rank for themselves: with "manage alliance" alone
        // that was the way to any right, dissolving the alliance included
        if ($memberId === $this->alliance->getCurrentAlliance()->alliance_owner || $memberId === $this->userInt('id')) {
            return;
        }

        $newRank = $request->integer('newrang');

        // the founder's rank holds every right and only goes with the
        // alliance (transfer); a rank the alliance does not have is none
        if ($newRank === self::DEFAULT_RANKS['founder'] || !isset($this->alliance->getCurrentAllianceRankObject()->getAllRanksAsArray()[$newRank])) {
            return;
        }

        if (!$this->mayGrantRank($newRank)) {
            return;
        }

        // only members of this alliance (the id came unchecked from the form)
        DB::update(
            $this->prepareSql('UPDATE `' . USERS . '` SET `ally_rank_id` = ? WHERE `id` = ? AND `ally_id` = ?;'),
            [$newRank, $memberId, $this->allianceId($request)]
        );
    }

    private function adminNameSection(Request $request): View | RedirectResponse
    {
        if ($request->isMethod('post') && $request->has('nametag')) {
            $name = $this->asString($request->input('nametag'));
            $editUrl = 'game.php?page=alliance&mode=admin&edit=name';

            $error = $this->invalidLabel($name, 'name');

            if ($error !== null) {
                Functions::message($error, $editUrl, 3);
            }

            if ($this->alliances->nameTaken($name)) {
                Functions::message(strtr((string) __('game/alliance.al_name_already_exists'), ['%s' => $name]), $editUrl, 3);
            }

            // The alliance name is bound; the legacy code interpolated it.
            DB::update(
                $this->prepareSql('UPDATE `' . ALLIANCE . '` SET `alliance_name` = ? WHERE `alliance_id` = ?;'),
                [$name, $this->allianceId($request)]
            );

            return redirect('game.php?page=alliance&mode=admin&edit=ally');
        }

        return view('alliance.admin.edit', [
            'case' => strtr((string) __('game/alliance.al_change_title'), ['%s' => $this->alliance->getCurrentAlliance()->alliance_name]),
            'title' => (string) __('game/alliance.al_new_name'),
        ]);
    }

    private function adminTagSection(Request $request): View | RedirectResponse
    {
        if ($request->isMethod('post') && $request->has('nametag')) {
            $tag = $this->asString($request->input('nametag'));
            $editUrl = 'game.php?page=alliance&mode=admin&edit=tag';

            $error = $this->invalidLabel($tag, 'tag');

            if ($error !== null) {
                Functions::message($error, $editUrl, 3);
            }

            if ($this->alliances->tagTaken($tag)) {
                Functions::message(strtr((string) __('game/alliance.al_tag_already_exists'), ['%s' => $tag]), $editUrl, 3);
            }

            // The alliance tag is bound; the legacy code interpolated it.
            DB::update(
                $this->prepareSql('UPDATE `' . ALLIANCE . '` SET `alliance_tag` = ? WHERE `alliance_id` = ?;'),
                [$tag, $this->allianceId($request)]
            );

            return redirect('game.php?page=alliance&mode=admin&edit=ally');
        }

        return view('alliance.admin.edit', [
            'case' => strtr((string) __('game/alliance.al_change_title'), ['%s' => $this->alliance->getCurrentAlliance()->alliance_tag]),
            'title' => (string) __('game/alliance.al_new_tag'),
        ]);
    }

    private function adminRequestsSection(Request $request): View | RedirectResponse
    {
        $show = $request->integer('show');
        // "show applications" reads them, answering needs the other right
        $answers = $this->alliance->hasAccess(AllianceRanks::APPLICATION_MANAGEMENT);

        if ($answers && $show !== 0 && $request->isMethod('post') && ($request->has('accept') || $request->has('cancel'))) {
            return $this->resolveRequest($request, $show, $request->has('accept'));
        }

        $requests = $this->rows(
            'SELECT `id`, `name`, `ally_request_text`, `ally_register_time`
            FROM `' . USERS . '` WHERE `ally_request` = ?;',
            [$this->allianceId($request)]
        );

        $requestsList = [];

        foreach ($requests as $requestRow) {
            $id = $this->asInt($requestRow['id'] ?? 0);
            $requestsList[$id] = [
                'id' => $id,
                'username' => $this->asString($requestRow['name'] ?? ''),
                'time' => $this->timingService->formatExtendedDate($this->asInt($requestRow['ally_register_time'] ?? 0)),
                'ally_request_text' => $this->asString($requestRow['ally_request_text'] ?? ''),
            ];
        }

        $requestForm = [];

        if (isset($requestsList[$show])) {
            $requestForm = [
                'id' => $requestsList[$show]['id'],
                'request_from' => strtr((string) __('game/alliance.al_request_from'), ['%s' => $requestsList[$show]['username']]),
                'request_text' => $requestsList[$show]['ally_request_text'],
            ];
        }

        return view('alliance.admin.applications', array_merge($requestForm, [
            'pending_message' => trans_choice('game/alliance.al_no_request_pending', count($requests), ['count' => count($requests)]),
            'requestsList' => $requestsList,
            'noRequests' => $requests === [],
            'showForm' => $requestForm !== [],
            'answers' => $answers,
        ]));
    }

    private function resolveRequest(Request $request, int $show, bool $accept): RedirectResponse
    {
        // messages are shown as HTML: escape the player's input
        $text = e($this->playerText($request, self::MAX_ANSWER));
        $current = $this->alliance->getCurrentAlliance();

        if (!$this->alliances->answer($show, $this->allianceId($request), $accept)) {
            return redirect('game.php?page=alliance&mode=admin&edit=requests');
        }

        $verb = $accept ? 'al_has_accepted' : 'al_has_declined';
        $titleKey = $accept ? 'al_you_was_acceted' : 'al_you_was_declined';

        Functions::sendMessage(
            $show,
            $this->userInt('id'),
            0,
            3,
            e($current->alliance_tag),
            __('game/alliance.' . $titleKey) . e($current->alliance_name),
            __('game/alliance.al_hi_the_alliance') . e($current->alliance_name) . __('game/alliance.' . $verb) . $text
        );

        return redirect('game.php?page=alliance&mode=admin&edit=requests');
    }

    /**
     * A rank can be given by who holds every right of it (the page says so).
     */
    private function mayGrantRank(int $rankId): bool
    {
        $rights = $this->alliance->getCurrentAllianceRankObject()->getAllRanksAsArray()[$rankId]['rights'] ?? [];

        foreach ($rights as $right => $value) {
            if ($value === SwitchInt::ON && !$this->alliance->hasAccess($right)) {
                return false;
            }
        }

        return true;
    }

    private function adminRightsSection(Request $request): View
    {
        $ranks = $this->alliance->getCurrentAllianceRankObject();

        if (!$request->isMethod('post')) {
            return view('alliance.admin.rights', [
                'list_of_ranks' => $this->buildRanksMatrix($ranks),
            ]);
        }

        if ($request->has('newrangname')) {
            $ranks->addNew($this->asString($request->input('newrangname')));
            $this->persistRanks($ranks, $request);
        }

        $ids = $request->input('id');

        if (is_array($ids)) {
            // what the player held before this form, not what it changes
            $held = array_filter(range(AllianceRanks::DELETE, AllianceRanks::RIGHT_HAND), fn (int $right): bool => $this->alliance->hasAccess($right));

            foreach ($ids as $id) {
                $this->changeRankRights($request, $ranks, $this->asInt($id), $held);
            }
            $this->persistRanks($ranks, $request);
        }

        if ($request->has('d')) {
            $this->rankService->deleteRank($this->allianceId($request), $ranks, $request->integer('d'));
        }

        return view('alliance.admin.rights', [
            'list_of_ranks' => $this->buildRanksMatrix($ranks),
        ]);
    }

    /**
     * The rights ticked for a rank. The form cannot change the founder's and
     * the newcomers' rank (their boxes are locked and are not sent), and only
     * rights the player holds change: the others stay as they are. Before,
     * saving took the founder's rights and every "dissolve" the founder had
     * given away, and a right hand could hand out rights they lacked.
     *
     * @param array<int, int> $held the rights of the player who saves
     */
    private function changeRankRights(Request $request, Ranks $ranks, int $id, array $held): void
    {
        $rank = $ranks->getAllRanksAsArray()[$id] ?? null;

        if ($rank === null || in_array($id, self::DEFAULT_RANKS, true)) {
            return;
        }

        $rights = [];

        foreach (range(AllianceRanks::DELETE, AllianceRanks::RIGHT_HAND) as $right) {
            // only the founder gives away the right to dissolve the alliance
            $mayChange = $right === AllianceRanks::DELETE ? $this->alliance->isOwner() : in_array($right, $held, true);
            $ticked = $request->has('u' . $id . 'r' . $right) ? SwitchInt::ON : SwitchInt::OFF;
            $rights[$right] = $mayChange ? $ticked : ($rank['rights'][$right] ?? SwitchInt::OFF);
        }

        $ranks->editRankById($id, $rights);
    }

    private function persistRanks(Ranks $ranks, Request $request): void
    {
        DB::update(
            $this->prepareSql('UPDATE `' . ALLIANCE . '` SET `alliance_ranks` = ? WHERE `alliance_id` = ?;'),
            [$ranks->getAllRanksAsJsonString(), $this->allianceId($request)]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildRanksMatrix(Ranks $ranks): array
    {
        $list = [];

        foreach ($ranks->getAllRanksAsArray() as $rankId => $details) {
            $rights = $details['rights'];
            $locked = $rankId === self::DEFAULT_RANKS['founder'] || $rankId === self::DEFAULT_RANKS['newcomer'];
            $disabled = $locked ? ' disabled="disabled"' : '';

            $rightHand = '<b>-</b>';

            if ($this->alliance->isOwner()) {
                $rightHand = '<input type="checkbox" name="u' . $rankId . 'r1"'
                    . $this->rightChecked($rights, AllianceRanks::DELETE) . $disabled . '>';
            }

            $list[] = [
                'rank_id' => $rankId,
                'rank_delete' => $locked ? '' : '<a data-post href="game.php?page=alliance&mode=admin&edit=rights&d=' . $rankId
                    . '"><img src="' . asset(self::ALLIANCE_ASSET . 'abort.gif') . '" border="0" alt="' . __('game/alliance.al_rank_delete') . '"/></a>',
                'rank_name' => $details['rank'],
                'r1' => $rightHand,
                'checked_r2' => $this->rightChecked($rights, AllianceRanks::KICK),
                'checked_r3' => $this->rightChecked($rights, AllianceRanks::APPLICATIONS),
                'checked_r4' => $this->rightChecked($rights, AllianceRanks::VIEW_MEMBER_LIST),
                'checked_r5' => $this->rightChecked($rights, AllianceRanks::APPLICATION_MANAGEMENT),
                'checked_r6' => $this->rightChecked($rights, AllianceRanks::ADMINISTRATION),
                'checked_r7' => $this->rightChecked($rights, AllianceRanks::ONLINE_STATUS),
                'checked_r8' => $this->rightChecked($rights, AllianceRanks::SEND_CIRCULAR),
                'checked_r9' => $this->rightChecked($rights, AllianceRanks::RIGHT_HAND),
                'edit_check' => $disabled,
            ];
        }

        return $list;
    }

    /**
     * @param  array<array-key, mixed>  $rights
     */
    private function rightChecked(array $rights, int $right): string
    {
        return ($rights[$right] ?? 0) === SwitchInt::ON ? ' checked="checked"' : '';
    }

    private function adminTransferSection(Request $request): View | RedirectResponse
    {
        // only the founder hands the alliance over, and only to a member of it
        // with the "right hand" right (as the list below offers); before,
        // any member with admin rights could make any player the owner
        if (!$this->alliance->isOwner()) {
            return redirect('game.php?page=alliance');
        }

        $newLeader = $request->isMethod('post') ? $request->integer('newleader') : 0;

        if ($newLeader !== 0 && $this->isRightHand($newLeader, $request)) {
            DB::update(
                $this->prepareSql(
                    'UPDATE `' . USERS . '` AS u1, `' . ALLIANCE . '` AS a, `' . USERS . '` AS u2
                        SET u1.`ally_rank_id` = 1, a.`alliance_owner` = ?, u2.`ally_rank_id` = 0
                    WHERE u1.`id` = ? AND a.`alliance_id` = ? AND u2.`id` = ?;'
                ),
                [$newLeader, $this->userInt('id'), $this->userInt('ally_id'), $newLeader]
            );

            return redirect('game.php?page=alliance');
        }

        $ranks = $this->alliance->getCurrentAllianceRankObject();
        $members = [];

        foreach ($this->rows('SELECT `id`, `name`, `ally_rank_id` FROM `' . USERS . '` WHERE `ally_id` = ?;', [$this->allianceId($request)]) as $member) {
            $rankId = $this->asInt($member['ally_rank_id'] ?? 0);

            if ($rankId === 0) {
                continue;
            }

            $rights = $ranks->getRankById($rankId)['rights'] ?? [];

            if (($rights[AllianceRanks::RIGHT_HAND] ?? 0) === SwitchInt::ON) {
                $members[] = [
                    'id' => $this->asInt($member['id'] ?? 0),
                    'name' => $this->asString($member['name'] ?? ''),
                    'user_rank' => $this->rankName($ranks, $rankId),
                ];
            }
        }

        return view('alliance.admin.transfer', ['members' => $members]);
    }

    /**
     * Whether the player is a member of this alliance with the right hand.
     */
    private function isRightHand(int $userId, Request $request): bool
    {
        $member = $this->rows(
            'SELECT `ally_rank_id` FROM `' . USERS . '` WHERE `id` = ? AND `ally_id` = ?;',
            [$userId, $this->allianceId($request)]
        )[0] ?? null;
        $rankId = $member === null ? 0 : $this->asInt($member['ally_rank_id'] ?? 0);

        if ($rankId === 0) {
            return false;
        }

        $rights = $this->alliance->getCurrentAllianceRankObject()->getRankById($rankId)['rights'] ?? [];

        return ($rights[AllianceRanks::RIGHT_HAND] ?? 0) === SwitchInt::ON;
    }

    private function adminMemberRankBlock(int $memberId, int $memberRankId, int $requestedRank): string
    {
        if ($requestedRank !== $memberId) {
            return $this->userRank($memberId, $memberRankId);
        }

        $options = [];

        foreach ($this->alliance->getCurrentAllianceRankObject()->getAllRanksAsArray() as $id => $rank) {
            if ($id === self::DEFAULT_RANKS['founder']) {
                continue;
            }

            $options[] = [
                'id' => $id,
                'rank' => $rank['rank'],
                'selected' => $memberRankId === $id ? ' selected=selected' : '',
            ];
        }

        return view('alliance.admin.members_edit', ['id' => $memberId, 'options' => $options])->render();
    }

    private function adminMemberActionBlock(int $memberId, string $memberName, int $requestedRank): string
    {
        if ($this->alliance->getCurrentAlliance()->alliance_owner === $memberId || $requestedRank === $memberId) {
            return '-';
        }

        $kick = '';
        $changeRank = '';

        if ($this->alliance->hasAccess(AllianceRanks::KICK)) {
            $kick = $this->formatService->postLink(
                'game.php?page=alliance&mode=admin&edit=members&kick=' . $memberId,
                Functions::setImage(asset(self::ALLIANCE_ASSET . 'abort.gif')),
                '',
                'onclick="javascript:return confirm(\'' . Html::attributeScript(strtr((string) __('game/alliance.al_confirm_remove_member'), ['%s' => $memberName])) . '\');"'
            );
        }

        if ($this->alliance->hasAccess(AllianceRanks::ADMINISTRATION)) {
            $changeRank = $this->formatService->link(
                'game.php?page=alliance&mode=admin&edit=members&rank=' . $memberId,
                Functions::setImage(asset(self::ALLIANCE_ASSET . 'key.gif'))
            );
        }

        return $kick === '' && $changeRank === '' ? '-' : $kick . $changeRank;
    }

    private function rankName(Ranks $ranks, int $rankId): string
    {
        return $ranks->getRankById($rankId)['rank'] ?? '';
    }

    /**
     * Why an alliance name or tag is not acceptable, or null.
     *
     * Bugfix (stored XSS): only the length was checked, but names and tags
     * are output unescaped in many places (galaxy, statistics, search,
     * messages).
     *
     * @param 'name'|'tag' $kind
     */
    private function invalidLabel(string $value, string $kind): ?string
    {
        $maxLength = $kind === 'tag' ? 8 : 30;

        if (strlen($value) < 3 || strlen($value) > $maxLength) {
            return $this->asString(__('game/alliance.al_' . $kind . '_required'));
        }

        if (preg_match('/[<>"\'&\\\\]/', $value) === 1) {
            return $this->asString(__('game/alliance.al_' . $kind . '_invalid'));
        }

        return null;
    }

    /**
     * An http(s) address without characters that end an HTML attribute.
     *
     * Bugfix (stored XSS): FILTER_VALIDATE_URL accepts javascript: and
     * quotes, so the image or homepage could carry script. No backslashes
     * either: the galaxy's tooltip is a script string. At most what the
     * column holds, or the database refuses it.
     */
    private function validUrl(mixed $value): string
    {
        return is_string($value) && strlen($value) <= self::MAX_URL && preg_match('#^https?://[^\s"\'<>\\\\]+$#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false
            ? $value
            : '';
    }

    private function setUpAlliances(Request $request): Alliances
    {
        $row = DB::selectOne(
            $this->prepareSql(
                'SELECT a.*,
                    (SELECT COUNT(id) FROM `' . USERS . '` WHERE `ally_id` = a.`alliance_id`) AS `alliance_members`
                FROM `' . ALLIANCE . '` AS a
                WHERE a.`alliance_id` = ?
                LIMIT 1;'
            ),
            [$this->allianceId($request)]
        );

        return new Alliances(
            [is_object($row) ? get_object_vars($row) : []],
            $this->userInt('id'),
            $this->userInt('ally_rank_id')
        );
    }

    private function currentSection(Request $request): string
    {
        $mode = $request->query('mode');

        return is_string($mode) && $mode !== '' ? $mode : 'default';
    }

    private function userAccess(): string
    {
        if ($this->userInt('ally_id') === 0) {
            return $this->userInt('ally_request') === 0 ? 'public' : 'awaitingApproval';
        }

        return 'isMember';
    }

    /**
     * The alliance the page is about: the one named only where a player
     * looks at an alliance or applies to it, else always the player's own.
     *
     * Bugfix: every page took the named one, and the player's own rank was
     * then looked up in it: the founder of any alliance could rename and
     * dissolve all the others and throw out their members.
     */
    private function allianceId(Request $request): int
    {
        $requested = in_array($this->currentSection($request), self::OF_ANY_ALLIANCE, true) ? $request->integer('allyid') : 0;

        if ($requested !== 0) {
            return $requested;
        }

        if ($this->userInt('ally_id') !== 0) {
            return $this->userInt('ally_id');
        }

        return $this->userInt('ally_request');
    }

    private function isPageAllowed(string $section): bool
    {
        $allowed = [
            'public' => ['default', 'ainfo', 'make', 'search', 'apply'],
            'awaitingApproval' => ['default', 'ainfo'],
            'isMember' => ['default', 'ainfo', 'exit', 'memberslist', 'circular', 'admin'],
        ];

        return in_array($section, $allowed[$this->userAccess()] ?? [], true);
    }

    private function defaultSection(Request $request): View
    {
        return match ($this->userAccess()) {
            'awaitingApproval' => $this->awaitingApprovalSection($request),
            'isMember' => $this->memberFrontSection(),
            default => view('alliance.start'),
        };
    }

    private function awaitingApprovalSection(Request $request): View
    {
        $requestText = (string) __('game/alliance.al_request_wait_message');
        $buttonText = (string) __('game/alliance.al_delete_request');

        if ($request->isMethod('post') && $request->filled('bcancel')) {
            $this->alliances->withdraw($this->userInt('id'));

            $requestText = (string) __('game/alliance.al_request_deleted');
            $buttonText = (string) __('game/alliance.al_continue');
        }

        return view('alliance.awaiting', [
            'request_text' => str_replace('%s', e($this->currentAllianceTag()), $requestText),
            'button_text' => $buttonText,
        ]);
    }

    private function memberFrontSection(): View
    {
        $blocks = [
            $this->tagBlock(),
            $this->nameBlock(),
            $this->membersBlock(),
            $this->rankBlock(),
            $this->classBlock(),
            $this->requestsBlock(),
            $this->circularBlock(),
        ];

        $details = array_values(array_filter(
            $blocks,
            fn (array $block): bool => $block['detail_content'] !== ''
        ));

        return view('alliance.front', [
            'image' => $this->imageBlock(),
            'details' => $details,
            'description' => $this->descriptionBlock(),
            'text' => $this->textBlock(),
            'leave' => !$this->alliance->isOwner(),
        ]);
    }

    private function ainfoSection(): View
    {
        $current = $this->alliance->getCurrentAlliance();

        return view('alliance.ainfo', [
            'image' => $this->imageBlock(),
            'tag' => $current->alliance_tag,
            'name' => $current->alliance_name,
            'members' => $this->asString($current->alliance_members),
            'description' => $this->descriptionBlock(),
            'web' => $this->webBlock(),
            'requests' => $this->publicRequestsBlock(),
        ]);
    }

    private function searchSection(Request $request): View
    {
        $search = is_string($raw = $request->input('searchtext')) ? $raw : '';
        $results = [];

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $alliances = new Alliances(
                array_map(
                    fn (object $row): array => get_object_vars($row),
                    DB::select(
                        $this->prepareSql(
                            'SELECT a.`alliance_id`, a.`alliance_tag`, a.`alliance_name`,
                                (SELECT COUNT(id) FROM `' . USERS . '` WHERE `ally_id` = a.`alliance_id`) AS `alliance_members`
                            FROM `' . ALLIANCE . '` AS a
                            WHERE a.`alliance_name` LIKE ? OR a.`alliance_tag` LIKE ?
                            LIMIT 30;'
                        ),
                        [$like, $like]
                    )
                ),
                $this->userInt('id')
            );

            foreach ($alliances->getAlliances() as $result) {
                $results[] = [
                    'ally_tag' => $this->formatService->link(
                        'game.php?page=alliance&mode=apply&allyid=' . $result->alliance_id,
                        e($result->alliance_tag)
                    ),
                    'alliance_name' => e($result->alliance_name),
                    'ally_members' => $this->asString($result->alliance_members),
                ];
            }
        }

        return view('alliance.search', [
            'searchtext' => $search,
            'searchResults' => $results,
        ]);
    }

    private function makeSection(Request $request): View
    {
        if ($request->isMethod('post') && $request->filled('atag') && $request->filled('aname')) {
            $this->createAlliance($request);
        }

        return view('alliance.make');
    }

    private function createAlliance(Request $request): void
    {
        $tag = is_string($rawTag = $request->input('atag')) ? $rawTag : '';
        $name = is_string($rawName = $request->input('aname')) ? $rawName : '';
        $makeUrl = 'game.php?page=alliance&mode=make';

        $error = $this->invalidLabel($tag, 'tag');

        if ($error !== null) {
            Functions::message($error, $makeUrl, 3);
        }

        if ($this->alliances->tagTaken($tag)) {
            Functions::message(strtr((string) __('game/alliance.al_tag_already_exists'), ['%s' => $tag]), $makeUrl, 3);
        }

        $error = $this->invalidLabel($name, 'name');

        if ($error !== null) {
            Functions::message($error, $makeUrl, 3);
        }

        if ($this->alliances->nameTaken($name)) {
            Functions::message(strtr((string) __('game/alliance.al_name_already_exists'), ['%s' => $name]), $makeUrl, 3);
        }

        $this->alliances->found($this->userInt('id'), $name, $tag, time());

        $message = str_replace(['%s', '%d'], [$name, $tag], (string) __('game/alliance.al_created'));

        Functions::messageBox($message, $message . '<br><br>', 'game.php?page=alliance', (string) __('game/alliance.al_continue'));
    }

    private function applySection(Request $request): View
    {
        $current = $this->alliance->getCurrentAlliance();

        if ($current->alliance_request_notallow === 0) {
            Functions::message((string) __('game/alliance.al_alliance_closed'), 'game.php?page=alliance', 3);
        }

        $text = $this->playerText($request, self::MAX_APPLICATION);

        if ($request->isMethod('post') && $request->filled('send') && $text !== '') {
            $this->alliances->apply($this->userInt('id'), $this->allianceId($request), $text, time());

            Functions::message((string) __('game/alliance.al_request_confirmation_message'), 'game.php?page=alliance', 3);
        }

        return view('alliance.apply', [
            'allyid' => $this->allianceId($request),
            'text_apply' => $current->alliance_request !== ''
                ? $current->alliance_request
                : (string) __('game/alliance.al_default_request_text'),
            'write_to_alliance' => strtr((string) __('game/alliance.al_write_request'), ['%s' => $current->alliance_tag]),
        ]);
    }

    private function memberslistSection(Request $request): View | RedirectResponse
    {
        if (!$this->alliance->hasAccess(AllianceRanks::VIEW_MEMBER_LIST)) {
            return redirect('game.php?page=alliance');
        }

        $sortOrder = $request->integer('sort2');

        $members = array_map(
            fn (object $row): array => get_object_vars($row),
            DB::select(
                $this->prepareSql(
                    'SELECT u.`id`, u.`onlinetime`, u.`name`, u.`galaxy`, u.`system`, u.`planet`,
                        u.`ally_register_time`, u.`ally_rank_id`, s.`user_statistic_total_points`
                    FROM `' . USERS . '` AS u
                    INNER JOIN `' . USERS_STATISTICS . '` AS s ON u.`id` = s.`user_statistic_user_id`
                    WHERE u.`ally_id` = ?' . $this->membersSort($this->membersSortField($request), $sortOrder) . ';'
                ),
                [$this->userInt('ally_id')]
            )
        );

        $list = [];
        $position = 0;

        foreach ($members as $member) {
            $position++;
            $list[] = [
                'position' => $position,
                'name' => $this->asString($member['name'] ?? ''),
                'id' => $this->asInt($member['id'] ?? 0),
                'write_message' => (string) __('game/global.write_message'),
                'ally_range' => $this->userRank($this->asInt($member['id'] ?? 0), $this->asInt($member['ally_rank_id'] ?? 0)),
                'points' => $this->formatService->prettyNumber($this->asInt($member['user_statistic_total_points'] ?? 0)),
                'galaxy' => $this->asInt($member['galaxy'] ?? 0),
                'system' => $this->asInt($member['system'] ?? 0),
                'coords' => $this->formatService->prettyCoords(
                    $this->asInt($member['galaxy'] ?? 0),
                    $this->asInt($member['system'] ?? 0),
                    $this->asInt($member['planet'] ?? 0)
                ),
                'ally_register_time' => $this->timingService->formatExtendedDate($this->asInt($member['ally_register_time'] ?? 0)),
                'online_time' => $this->alliance->hasAccess(AllianceRanks::ONLINE_STATUS)
                    ? $this->timingService->getOnlineStatus($this->asInt($member['onlinetime'] ?? 0), time())
                    : '-',
            ];
        }

        $orderRules = [1 => 2, 2 => 1];

        return view('alliance.members', [
            'total' => $position,
            's' => $orderRules[$sortOrder] ?? 1,
            'list_of_members' => $list,
        ]);
    }

    /**
     * The order would tell what the column hides from ranks that may not
     * see who was online when.
     */
    private function membersSortField(Request $request): int
    {
        $field = $request->integer('sort1');

        return $field === self::SORT_ONLINE && !$this->alliance->hasAccess(AllianceRanks::ONLINE_STATUS) ? 0 : $field;
    }

    private function membersSort(int $field, int $order): string
    {
        $column = match ($field) {
            1 => '`name`',
            2 => '`ally_rank_id`',
            3 => '`user_statistic_total_points`',
            4 => '`ally_register_time`',
            self::SORT_ONLINE => '`onlinetime`',
            default => '`id`',
        };

        $direction = match ($order) {
            1 => ' DESC',
            2 => ' ASC',
            default => '',
        };

        return ' ORDER BY ' . $column . $direction;
    }

    private function circularSection(Request $request): View | RedirectResponse
    {
        if (!$this->alliance->hasAccess(AllianceRanks::SEND_CIRCULAR)) {
            return redirect('game.php?page=alliance');
        }

        if ($request->isMethod('post') && $request->integer('sendmail') !== 0) {
            $this->sendCircular($request);
        }

        $ranks = [];

        foreach ($this->alliance->getCurrentAllianceRankObject()->getAllRanksAsArray() as $id => $rank) {
            $ranks[] = ['value' => $id + 1, 'name' => $rank['rank']];
        }

        return view('alliance.circular', ['ranks_list' => $ranks]);
    }

    private function sendCircular(Request $request): void
    {
        // one message to every member: a loop filled all their inboxes
        if (RateLimiter::attempt(app(InstanceContext::class)->key('alliance-circulars:' . $this->userInt('id')), 1, static fn (): bool => true) === false) {
            Functions::message((string) __('game/chat.pm_too_many'), 'game.php?page=alliance&mode=circular', 3);
        }

        // 0 for all members, otherwise the rank's id plus one
        $rankFilter = $request->integer('r');
        // messages are shown as HTML: escape the player's input
        $text = e($this->playerText($request));
        $allyId = $this->userInt('ally_id');

        $members = $rankFilter === 0
            ? $this->rows('SELECT `id`, `name`, `ally_rank_id` FROM `' . USERS . '` WHERE `ally_id` = ?;', [$allyId])
            : $this->rows('SELECT `id`, `name` FROM `' . USERS . '` WHERE `ally_id` = ? AND `ally_rank_id` = ?;', [$allyId, $rankFilter - 1]);

        $names = [];

        foreach ($members as $member) {
            Functions::sendMessage(
                $this->asInt($member['id'] ?? 0),
                $this->userInt('id'),
                0,
                3,
                e($this->currentAllianceTag()),
                e($this->asString($this->user['name'] ?? '')),
                $text
            );

            $names[] = e($this->asString($member['name'] ?? ''));
        }

        Functions::messageBox(
            (string) __('game/alliance.al_circular_sended'),
            implode('<br>', $names),
            'game.php?page=alliance',
            (string) __('game/alliance.al_continue'),
            true
        );
    }

    private function exitSection(Request $request): RedirectResponse
    {
        if ($this->alliance->isOwner()) {
            Functions::message((string) __('game/alliance.al_founder_cant_leave_alliance'), 'game.php?page=alliance', 3);
        }

        if ($request->isMethod('post') && $request->integer('yes') !== 0) {
            DB::update(
                $this->prepareSql('UPDATE `' . USERS . '` SET `ally_id` = 0, `ally_rank_id` = 0 WHERE `id` = ? AND `ally_id` = ?;'),
                [$this->userInt('id'), $this->allianceId($request)]
            );

            Functions::messageBox(
                strtr((string) __('game/alliance.al_leave_sucess'), ['%s' => e($this->alliance->getCurrentAlliance()->alliance_name)]),
                '<br>',
                'game.php?page=alliance',
                (string) __('game/alliance.al_continue')
            );
        }

        Functions::messageBox(
            strtr((string) __('game/alliance.al_do_you_really_want_to_go_out'), ['%s' => e($this->alliance->getCurrentAlliance()->alliance_name)]),
            '<br>',
            'game.php?page=alliance&mode=exit&yes=1',
            (string) __('game/alliance.al_go_out_yes')
        );

        // Unreachable: messageBox() renders and short-circuits via HaltWithView.
        return redirect('game.php?page=alliance');
    }

    /**
     * @param  array<int, mixed>  $bindings
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $sql, array $bindings = []): array
    {
        return array_map(
            fn (object $row): array => get_object_vars($row),
            DB::select($this->prepareSql($sql), $bindings)
        );
    }

    private function publicRequestsBlock(): string
    {
        if (
            $this->userInt('ally_id') === 0 &&
            $this->userInt('ally_request') === 0 &&
            $this->alliance->getCurrentAlliance()->alliance_request_notallow !== 0
        ) {
            $url = $this->formatService->link(
                'game.php?page=alliance&mode=apply&allyid=' . $this->alliance->getCurrentAlliance()->alliance_id,
                (string) __('game/alliance.al_click_to_send_request'),
                (string) __('game/alliance.al_click_to_send_request')
            );

            return '<tr><th scope="row">' . __('game/alliance.al_request') . '</th><th role="cell">' . $url . '</th></tr>';
        }

        return '';
    }

    private function imageBlock(): string
    {
        $image = $this->alliance->getCurrentAlliance()->alliance_image;

        if ($image !== '') {
            return '<tr><th role="cell" colspan="2">' . Functions::setImage(e($image), e($image)) . '</th></tr>';
        }

        return '';
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function tagBlock(): array
    {
        return [
            'detail_title' => (string) __('game/alliance.al_ally_info_tag'),
            'detail_content' => e($this->alliance->getCurrentAlliance()->alliance_tag),
        ];
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function nameBlock(): array
    {
        return [
            'detail_title' => (string) __('game/alliance.al_ally_info_name'),
            'detail_content' => e($this->alliance->getCurrentAlliance()->alliance_name),
        ];
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function membersBlock(): array
    {
        $link = '';

        if ($this->alliance->hasAccess(AllianceRanks::VIEW_MEMBER_LIST)) {
            $link = ' (' . $this->formatService->link('game.php?page=alliance&mode=memberslist', (string) __('game/alliance.al_user_list')) . ')';
        }

        return [
            'detail_title' => (string) __('game/alliance.al_ally_info_members'),
            'detail_content' => $this->asString($this->alliance->getCurrentAlliance()->alliance_members) . $link,
        ];
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function classBlock(): array
    {
        $class = AllianceClass::fromInt($this->alliance->getCurrentAlliance()->alliance_class);
        $content = e((string) __('game/alliance.' . $class->nameKey()));

        if ($this->alliance->hasAccess(AllianceRanks::ADMINISTRATION)) {
            $content .= ' (' . $this->formatService->link('game.php?page=alliance&mode=admin&edit=class', (string) __('game/alliance.al_class_choose')) . ')';
        }

        return [
            'detail_title' => (string) __('game/alliance.al_class'),
            'detail_content' => $content,
        ];
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function rankBlock(): array
    {
        $rank = $this->userRank($this->userInt('id'), $this->userInt('ally_rank_id'));
        $admin = '';

        if ($this->alliance->hasAccess(AllianceRanks::ADMINISTRATION)) {
            $admin = ' (' . $this->formatService->link('game.php?page=alliance&mode=admin&edit=ally', (string) __('game/alliance.al_manage_alliance')) . ')';
        }

        return [
            'detail_title' => (string) __('game/alliance.al_rank'),
            'detail_content' => $rank . $admin,
        ];
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function requestsBlock(): array
    {
        $content = '';

        $row = DB::selectOne(
            $this->prepareSql('SELECT COUNT(id) AS total_requests FROM `' . USERS . '` WHERE `ally_request` = ?;'),
            [$this->alliance->getCurrentAlliance()->alliance_id]
        );

        $count = is_object($row) ? $this->asInt(get_object_vars($row)['total_requests'] ?? 0) : 0;

        if ($count !== 0 && ($this->alliance->hasAccess(AllianceRanks::APPLICATIONS) || $this->alliance->hasAccess(AllianceRanks::APPLICATION_MANAGEMENT))) {
            $content = $this->formatService->link(
                'game.php?page=alliance&mode=admin&edit=requests',
                trans_choice('game/alliance.al_new_requests', $count, ['count' => $count])
            );
        }

        return [
            'detail_title' => (string) __('game/alliance.al_requests'),
            'detail_content' => $content,
        ];
    }

    /**
     * @return array{detail_title: string, detail_content: string}
     */
    private function circularBlock(): array
    {
        if (!$this->alliance->hasAccess(AllianceRanks::SEND_CIRCULAR)) {
            return ['detail_title' => '', 'detail_content' => ''];
        }

        return [
            'detail_title' => (string) __('game/alliance.al_circular_message'),
            'detail_content' => $this->formatService->link('game.php?page=alliance&mode=circular', (string) __('game/alliance.al_send_circular_message')),
        ];
    }

    private function descriptionBlock(): string
    {
        $description = (string) __('game/alliance.al_description_message');
        $current = $this->alliance->getCurrentAlliance()->alliance_description;

        if ($current !== '') {
            $description = nl2br($this->bbcode->bbCode($current)) . '</th></tr>';
        }

        return '<tr><th role="cell" colspan="2" height="100px">' . $description . '</th></tr>';
    }

    private function webBlock(): string
    {
        $webUrl = $this->alliance->getCurrentAlliance()->alliance_web;

        if ($webUrl === '') {
            return '-';
        }

        $url = e(UrlHelper::prepUrl($webUrl));

        return $this->formatService->link($url, $url, $url, 'target="_blank"');
    }

    private function textBlock(): string
    {
        return nl2br($this->bbcode->bbCode($this->alliance->getCurrentAlliance()->alliance_text));
    }

    private function userRank(int $memberId, int $memberRankId): string
    {
        $rank = $this->alliance->getCurrentAllianceRankObject()->getRankById($memberRankId);

        if ($rank !== null) {
            return e($rank['rank']);
        }

        return $this->alliance->getCurrentAlliance()->alliance_owner === $memberId
            ? (string) __('game/alliance.al_founder_rank_text')
            : (string) __('game/alliance.al_new_member_rank_text');
    }

    private function currentAllianceTag(): string
    {
        return $this->alliance->getCurrentAlliance()->alliance_tag;
    }

    private function userInt(string $key): int
    {
        $value = $this->user[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
