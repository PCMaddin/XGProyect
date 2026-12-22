<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\BanRequest;
use App\Models\Ban;
use App\Models\User;
use App\Services\Admin\Bans;
use App\Services\Admin\PlayerChoices;
use App\Services\Admin\StaffRanks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class BanController extends BaseController
{
    public function index(): View
    {
        /** @var User $adminUser */
        $adminUser = Auth::user();

        $choices = app(PlayerChoices::class)->choose(static function ($query) use ($adminUser): void {
            $query->leftJoin('bans', 'bans.user_id', '=', 'users.id')->whereNull('bans.user_id');

            if ((int) $adminUser->authlevel !== 3) {
                $query->where('users.authlevel', '<', $adminUser->authlevel);
            }
        });

        $bannedUsers = Ban::query()
            ->select('users.id', 'users.name', 'bans.until')
            ->join('users', 'users.id', '=', 'bans.user_id')
            ->orderBy('users.name')
            ->get();

        return view('admin.ban', [
            'users' => $choices['players'],
            'player_find' => $choices,
            'banned_users' => $bannedUsers,
        ]);
    }

    public function ban(BanRequest $request): View
    {
        $targetUser = self::target((string) $request->string('ban_name'));

        return view('admin.ban_result', [
            'target_user' => $targetUser,
            'existing_ban' => $this->getBanWithPreferences($targetUser->id),
        ]);
    }

    public function storeBan(BanRequest $request): RedirectResponse
    {
        $targetUser = self::target((string) $request->string('ban_name'));

        // a new ban of no length was over at once, and left all mines at 0 %
        if ($request->integer('days') + $request->integer('hour') < 1 && Ban::where('user_id', $targetUser->id)->doesntExist()) {
            session()->flash('warning', __('validation.min.numeric', ['attribute' => __('admin/ban.bn_time_hours'), 'min' => 1]));

            return redirect()->route('admin.ban.form', ['ban_name' => $targetUser->name]);
        }

        return $this->applyBan($request, $targetUser);
    }

    public function unban(Request $request): RedirectResponse
    {
        $username = (string) $request->string('unban_name');
        $user = User::where('name', $username)->first();

        if (!$user) {
            session()->flash('danger', __('admin/ban.bn_user_not_found'));

            return redirect()->route('admin.ban');
        }

        self::allowed($user);
        app(Bans::class)->lift($user->id);
        session()->flash('success', __('admin/ban.bn_lift_ban_success', ['user' => $username]));

        return redirect()->route('admin.ban');
    }

    /**
     * The player to suspend: nobody of the own rank or above. The list only
     * left them out, the form took any name.
     */
    private static function target(string $name): User
    {
        /** @var User $user */
        $user = User::where('name', $name)->firstOrFail();
        self::allowed($user);

        return $user;
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private static function allowed(User $user): void
    {
        /** @var User $actor */
        $actor = Auth::user();

        abort_unless(StaffRanks::mayChange($actor, $user), 403);
    }

    private function applyBan(BanRequest $request, User $targetUser): RedirectResponse
    {
        app(Bans::class)->set(
            $targetUser->id,
            (int) Auth::id(),
            (string) $request->string('text'),
            24 * $request->integer('days') + $request->integer('hour'),
            $request->filled('vacat'),
        );

        session()->flash('success', __('admin/ban.bn_ban_success', ['user' => $targetUser->name]));

        return redirect()->route('admin.ban.form', ['ban_name' => $targetUser->name]);
    }

    private function getBanWithPreferences(int $userId): ?\stdClass
    {
        return DB::table('bans')
            ->select('bans.*', 'preferences.preference_user_id', 'preferences.preference_vacation_mode')
            ->join('preferences', 'preferences.preference_user_id', '=', 'bans.user_id')
            ->where('bans.user_id', $userId)
            ->first();
    }
}
