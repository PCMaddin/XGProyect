<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Users;

use App\Services\Account\AccountEraser;
use App\Support\Html;
use App\Http\Requests\Admin\Users\UserInfoRequest;
use App\Http\Requests\Admin\Users\UserSettingsRequest;
use App\Models\Alliance;
use App\Models\User;
use App\Services\Admin\PlayerChoices;
use App\Services\Admin\StaffRanks;
use App\Services\Admin\UsersManagementService;
use App\Services\Game\VacationModeService;
use App\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Core\Enumerators\UserRanksEnumerator as UserRanks;
use App\Libraries\Functions;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class UsersController extends BaseController
{
    public function __construct(
        private readonly UsersManagementService $usersManagement,
        private readonly SettingsService $settings,
        private readonly VacationModeService $vacationMode,
    ) {
    }

    public function index(Request $request): View
    {
        $search = trim($request->string('user')->toString());
        $user = null;

        if ($search !== '') {
            $user = User::query()
                ->where('name', $search)
                ->orWhere('email', $search)
                ->first(['id', 'name', 'authlevel', 'onlinetime']);

            if ($user === null) {
                session()->flash('danger', __('admin/users.us_nothing_found'));
            }
        }

        return view('admin.users', [
            'search' => $search,
            'user' => $user,
        ]);
    }

    public function create(): View
    {
        $userLevels = array_map(fn (int $rank) => [
            'id' => $rank,
            'name' => ((array) __('admin/global.user_level'))[$rank],
        ], [UserRanks::PLAYER, UserRanks::GO, UserRanks::SGO, UserRanks::ADMIN]);

        return view('admin.users_create', [
            'user_levels' => $userLevels,
        ]);
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.ElseExpression")
     */
    public function store(Request $request): RedirectResponse
    {
        $name = Html::cleanName($request->string('name')->toString());
        $pass = trim($request->string('password')->toString());
        $email = trim($request->string('email')->toString());
        $galaxy = $request->integer('galaxy');
        $system = $request->integer('system');
        $planet = $request->integer('planet');
        $auth = $request->integer('authlevel');
        $error = '';
        $errors = 0;

        if (!StaffRanks::mayGrant(self::actor(), $auth)) {
            $error = (string) __('admin/users.us_error_authlevel');
            $errors++;
        }

        if (
            $galaxy > MAX_GALAXY_IN_WORLD ||
            $system > MAX_SYSTEM_IN_GALAXY ||
            $planet > MAX_PLANET_IN_SYSTEM ||
            $galaxy < 1 || $system < 1 || $planet < 1
        ) {
            $error .= (string) __('admin/users.us_create_wrong_coords');
            $errors++;
        }

        if (!$name || !$email || !$galaxy || !$system || !$planet) {
            $error .= (string) __('admin/users.us_create_complete_all');
            $errors++;
        }

        if ($name !== '' && (mb_strlen($name) < 3 || mb_strlen($name) > 64)) {
            $error .= (string) __('admin/users.us_create_invalid_name');
            $errors++;
        }

        if (!Functions::validEmail(strip_tags($email))) {
            $error .= (string) __('admin/users.us_create_invalid_email');
            $errors++;
        }

        if (User::where('name', $name)->exists()) {
            $error .= (string) __('admin/users.us_create_existing_name');
            $errors++;
        }

        if (User::where('email', $email)->exists()) {
            $error .= (string) __('admin/users.us_create_existing_email');
            $errors++;
        }

        $planetExists = DB::table('planets')
            ->where('planet_galaxy', $galaxy)
            ->where('planet_system', $system)
            ->where('planet_planet', $planet)
            ->exists();

        if ($planetExists) {
            $error .= (string) __('admin/users.us_create_existing_planet');
            $errors++;
        }

        if ($request->has('password_check')) {
            $pass = Functions::generatePassword();
        } elseif (strlen($pass) < 8) {
            $error .= (string) __('admin/users.us_create_invalid_password');
            $errors++;
        }

        if ($errors === 0 && !$this->usersManagement->createUser($name, $email, $auth, $pass, $galaxy, $system, $planet)) {
            // the position can be reserved by a relocation
            $error = (string) __('admin/users.us_create_existing_planet');
            $errors++;
        }

        if ($errors === 0) {
            session()->flash('success', strtr((string) __('admin/users.us_create_added'), ['%s' => e($pass)]));
        } else {
            session()->flash('warning', '<br>' . $error);
        }

        return redirect()->route('admin.users.create');
    }

    public function showInfo(User $user): View
    {
        $data = $this->usersManagement->loadFullUserData($user->id);
        $dateFormat = $this->dateFormatExtended();

        $registerTime = (int) ($data->register_time ?? 0);
        $onlineTime = (int) ($data->onlinetime ?? 0);

        return view('admin.users_information', [
            'user' => $user,
            'data' => $data,
            'planets' => $this->usersManagement->getPlanets($user->id),
            'alliances' => app(PlayerChoices::class)->alliances((int) ($data->ally_id ?? 0)),
            'register_time' => ($registerTime === 0) ? '-' : date($dateFormat, $registerTime),
            'online_status' => $this->onlineStatus($onlineTime),
            'user_roles' => $this->buildUserRolesList($user),
            'ban' => $this->usersManagement->loadBan($user->id),
            'shortcuts' => $this->usersManagement->parseShortcuts((string) ($data->fleet_shortcuts ?? '')),
        ]);
    }

    /** @SuppressWarnings("PHPMD.StaticAccess") */
    public function updateInfo(UserInfoRequest $request, User $user): RedirectResponse
    {
        /** @var array{username: string, email: string, authlevel: int|string, home_planet_id: int|string, current_planet: int|string, ally_id: int|string, password?: string} $validated */
        $validated = $request->validated();

        $actor = self::actor();
        $isSelf = $actor->id === $user->id;
        // form values arrive as strings
        $newLevel = (int) $validated['authlevel'];

        if ($isSelf || !StaffRanks::mayGrant($actor, $newLevel) || !StaffRanks::mayChange($actor, $user)) {
            session()->flash('danger', __('admin/users.us_error_authlevel'));
            return redirect()->route('admin.users.info', $user->id);
        }

        // compared with the stored id as int: as a string every save counted
        // as joining the alliance (rank back to newcomer, new join date)
        $newAllyId = (int) $validated['ally_id'];
        $allyChanged = (int) $user->ally_id !== $newAllyId;

        // an alliance needs its founder: the alliance editor names another
        if ($allyChanged && Alliance::where('alliance_id', $user->ally_id)->where('alliance_owner', $user->id)->exists()) {
            session()->flash('danger', __('admin/users.us_error_alliance_founder'));

            return redirect()->route('admin.users.info', $user->id);
        }

        $updateData = [
            'name' => $validated['username'],
            'email' => $validated['email'],
            'current_planet' => $validated['current_planet'],
        ] + self::homeUpdates((int) $validated['home_planet_id']) + ($allyChanged ? self::allianceUpdates($newAllyId) : []);

        // the model's password mutator hashes it (hashing here as well made
        // the new password unusable)
        if (!empty($validated['password'])) {
            $updateData['password'] = $validated['password'];
        }

        self::confirmNewEmail($user, $validated['email']);
        $user->fill($updateData);
        $user->authlevel = $newLevel;
        $user->save();

        if ($actor->id !== $user->id) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.info', $user->id);
    }

    public function showSettings(User $user): View
    {
        $prefs = DB::table('preferences')->where('preference_user_id', $user->id)->first();
        $dateFormat = $this->dateFormatExtended();

        return view('admin.users_settings', [
            'user' => $user,
            'prefs' => $prefs,
            'planet_sort_options' => $this->planetSortOptions(),
            'planet_sort_sequence_options' => $this->planetSortSequenceOptions(),
            'vacation_until' => ($prefs && $prefs->preference_vacation_mode > 0)
                ? date($dateFormat, (int) $prefs->preference_vacation_mode + VACATION_TIME_FORCED * ONE_DAY)
                : null,
        ]);
    }

    /** @SuppressWarnings("PHPMD.StaticAccess") */
    public function updateSettings(UserSettingsRequest $request, User $user): RedirectResponse
    {
        if (!StaffRanks::mayChange(self::actor(), $user)) {
            session()->flash('danger', __('admin/users.us_error_authlevel'));

            return redirect()->route('admin.users.settings', $user->id);
        }

        $vacationOn = $request->input('preference_vacations_status') === 'on';
        $deleteOn = $request->input('preference_delete_mode') === 'on';
        $currentPrefs = DB::table('preferences')->where('preference_user_id', $user->id)->first();
        // each keeps the time it was switched on: the vacation can end two
        // days, the account is deleted seven days after it
        $vacationSince = (int) ($currentPrefs->preference_vacation_mode ?? 0);
        $deletionSince = (int) ($currentPrefs->preference_delete_mode ?? 0);
        $wasOnVacation = $vacationSince > 0;

        DB::table('preferences')->where('preference_user_id', $user->id)->update([
            'preference_spy_probes' => $request->integer('preference_spy_probes', 0),
            'preference_planet_sort' => $request->integer('preference_planet_sort', 0),
            'preference_planet_sort_sequence' => $request->integer('preference_planet_sort_sequence', 0),
            'preference_vacation_mode' => $vacationOn ? ($vacationSince ?: time()) : null,
            'preference_delete_mode' => $deleteOn ? ($deletionSince ?: time()) : null,
        ]);

        if ($wasOnVacation && !$vacationOn) {
            DB::table('planets')->where('planet_user_id', $user->id)
                ->update($this->vacationMode->producerPercents(10) + ['planet_last_update' => time()]);
        } elseif (!$wasOnVacation && $vacationOn) {
            DB::table('planets')->where('planet_user_id', $user->id)->update($this->vacationMode->producerPercents(0));
        }

        session()->flash('success', __('admin/users.us_all_ok_message'));

        return redirect()->route('admin.users.settings', $user->id);
    }

    /** @SuppressWarnings("PHPMD.StaticAccess") */
    public function destroy(User $user): RedirectResponse
    {
        if ((int) $user->authlevel === UserRanks::ADMIN) {
            session()->flash('danger', __('admin/users.us_cannot_delete_admin'));
            return redirect()->route('admin.users');
        }

        if (!StaffRanks::mayChange(self::actor(), $user)) {
            session()->flash('danger', __('admin/users.us_error_authlevel'));

            return redirect()->route('admin.users');
        }

        app(AccountEraser::class)->erase($user->id);
        session()->flash('success', __('admin/users.us_user_deleted'));

        return redirect()->route('admin.users');
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * The home planet with its coordinates: the messages and lists of
     * members show those of the account.
     *
     * @return array<string, mixed>
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private static function homeUpdates(int $planetId): array
    {
        $home = DB::table('planets')->where('planet_id', $planetId)->first(['planet_galaxy', 'planet_system', 'planet_planet']);

        return ['home_planet_id' => $planetId] + ($home === null ? [] : [
            'galaxy' => $home->planet_galaxy,
            'system' => $home->planet_system,
            'planet' => $home->planet_planet,
        ]);
    }

    /**
     * A newcomer of the alliance, or in none (0).
     *
     * @return array<string, mixed>
     */
    private static function allianceUpdates(int $allianceId): array
    {
        return [
            'ally_id' => $allianceId,
            'ally_rank_id' => $allianceId > 0 ? 1 : 0,
            'ally_register_time' => $allianceId > 0 ? time() : 0,
            'ally_request' => 0,
            'ally_request_text' => '',
        ];
    }

    /**
     * @return array<int, array{role_id: int, selected: bool, role_name: string, disabled: bool}>
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function buildUserRolesList(User $user): array
    {
        $actor = self::actor();
        $actorLevel = $actor->authlevel;
        $targetLevel = $user->authlevel;
        $isSelf = $actor->id === $user->id;

        /** @var array<int, string> $roleNames */
        $roleNames = __('admin/global.user_level');

        return array_map(
            fn (int $role) => [
                'role_id' => $role,
                'selected' => $role === $targetLevel,
                'role_name' => $roleNames[$role],
                'disabled' => $isSelf || $role > $actorLevel,
            ],
            [UserRanks::PLAYER, UserRanks::GO, UserRanks::SGO, UserRanks::ADMIN]
        );
    }

    /**
     * @return array<int, string>
     */
    private function planetSortOptions(): array
    {
        return [
            0 => (string) __('admin/users.us_user_preference_planet_sort_op1'),
            1 => (string) __('admin/users.us_user_preference_planet_sort_op2'),
            2 => (string) __('admin/users.us_user_preference_planet_sort_op3'),
            3 => (string) __('admin/users.us_user_preference_planet_sort_op4'),
            4 => (string) __('admin/users.us_user_preference_planet_sort_op5'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function planetSortSequenceOptions(): array
    {
        return [
            0 => (string) __('admin/users.us_user_preference_planet_sort_sequence_op1'),
            1 => (string) __('admin/users.us_user_preference_planet_sort_sequence_op2'),
        ];
    }

    private function onlineStatus(int $time): string
    {
        return match (true) {
            $time + 600 >= time() => 'online',
            $time + 900 >= time() => 'away',
            default => 'offline',
        };
    }

    private function dateFormatExtended(): string
    {
        return $this->settings->getString('date_format_extended') ?: 'Y-m-d H:i:s';
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private static function actor(): User
    {
        /** @var User $actor */
        $actor = Auth::user();

        return $actor;
    }

    /**
     * An address the admin set counts as confirmed.
     */
    private static function confirmNewEmail(User $user, string $email): void
    {
        if ($email !== $user->email) {
            $user->email_verified_at = now();
        }
    }
}
