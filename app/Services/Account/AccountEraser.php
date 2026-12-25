<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Core\Enumerators\UserRanksEnumerator;
use App\Libraries\Users;
use App\Models\DarkMatterOrder;
use App\Services\Instances\InstanceContext;
use App\Services\Instances\InstanceRegistry;
use App\Services\Instances\SeasonPayouts;
use App\Services\Premium\DarkMatterShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Deletes an account of the current universe with everything that names
 * it: planets, messages, the alliance seat (Users), and the traces kept for
 * security (sign-ins with IP address and browser, sessions, activity, spy
 * log, suspicions). The admin, the delayed deletion and the player's own
 * deletion all go through here.
 *
 * Kept, without anything that leads back to a person: paid orders (the
 * law asks to keep them for years), the transfers between players (pruned
 * with the other traces), the season results and the problems reported,
 * both with the name removed.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class AccountEraser
{
    /** tables without a foreign key to the account, by the column naming it */
    private const BY_USER = [
        'login_events' => 'user_id',
        'sessions' => 'user_id',
        'activity_hours' => 'user_id',
        'espionage_log' => 'user_id',
        'wreck_fields' => 'user_id',
        'bans' => 'user_id',
    ];

    public function __construct(private Users $users, private InstanceContext $context)
    {
    }

    public function erase(int $userId): void
    {
        $email = DB::table('users')->where('id', $userId)->value('email');

        DB::transaction(function () use ($userId, $email): void {
            foreach (self::BY_USER as $table => $column) {
                DB::table($table)->where($column, $userId)->delete();
            }

            DB::table('suspicions')->where('user_id', $userId)->orWhere('other_user', $userId)->delete();

            // the attack groups the player started end with them
            $groups = DB::table('acs')->where('acs_owner', $userId)->pluck('acs_id')->all();
            DB::table('acs_members')->whereIn('acs_group_id', $groups)->orWhere('acs_user_id', $userId)->delete();
            DB::table('acs')->whereIn('acs_id', $groups)->delete();

            if (is_string($email)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
            }

            // orders nothing was paid for are no books to keep
            DB::table('dark_matter_orders')->where('user_id', $userId)
                ->where(static fn ($unpaid) => $unpaid->whereIn('status', [DarkMatterOrder::EXPIRED, DarkMatterOrder::FAILED])
                    // a transfer that never came stays "pending"
                    ->orWhere(static fn ($never) => $never->where('status', DarkMatterOrder::PENDING)->whereIn('provider', [DarkMatterShop::WAX, DarkMatterShop::TOKEN])->where('expires_at', '<', time())))
                ->delete();

            $this->handBansOver($userId);
            $this->users->deleteUser($userId);

            // never tell a player the account is gone while it is not
            if (DB::table('users')->where('id', $userId)->exists()) {
                throw new RuntimeException('The account ' . $userId . ' is still there after deleting it.');
            }

            // last and inside: if it fails the account stays, and deleting
            // it can be tried again
            $this->eraseInBaseDatabase($userId);
        });
    }

    /**
     * The bans a member of staff set go to the first admin: the database
     * keeps an account that others' bans name.
     */
    private function handBansOver(int $userId): void
    {
        $heir = DB::table('users')->where('authlevel', UserRanksEnumerator::ADMIN)->where('id', '<>', $userId)->orderBy('id')->value('id');

        if (is_numeric($heir)) {
            DB::table('bans')->where('admin_id', $userId)->update(['admin_id' => (int) $heir]);
        }
    }

    /**
     * The WAX account linked in this universe, and the name in its hall of
     * fame (the places and paid prizes stay).
     */
    private function eraseInBaseDatabase(int $userId): void
    {
        $base = DB::connection(InstanceRegistry::CONNECTION);
        $universe = $this->context->current()->slug ?? '';

        if (Schema::connection(InstanceRegistry::CONNECTION)->hasTable('wax_links')) {
            $base->table('wax_links')->where('universe', $universe)->where('user_id', $userId)->delete();
        }

        if (Schema::connection(InstanceRegistry::CONNECTION)->hasTable('season_results')) {
            $base->table('season_results')->where('universe', $universe)->where('user_id', $userId)->update(['name' => '-', 'user_id' => 0]);
            // an account on the chain names a person as well; a prize still
            // open or on its way needs it
            $results = $base->table('season_results')->where('universe', $universe)->where('name', '-')->where('user_id', 0)->whereNotNull('claimed_at');
            $results->where('claimed_universe', '!=', SeasonPayouts::RESERVED)->update(['wax_account' => null]);
        }

        // the problems reported stay, without who reported them
        if (Schema::connection(InstanceRegistry::CONNECTION)->hasTable('bug_reports')) {
            $base->table('bug_reports')->where('universe', $universe)->where('user_id', $userId)->update(['user_id' => 0, 'user_name' => '-', 'user_agent' => '']);
        }
    }
}
