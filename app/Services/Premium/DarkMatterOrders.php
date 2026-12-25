<?php

declare(strict_types=1);

namespace App\Services\Premium;

use App\Models\DarkMatterOrder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The orders of the dark matter shop in the database of the current
 * universe. Crediting is idempotent: an order pays out once, only while it
 * is pending and only for the session, amount and currency it was opened
 * with, so a webhook sent again (or forged with a stolen secret but other
 * figures) credits nothing.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class DarkMatterOrders
{
    /**
     * Only once the player asked for the dark matter at once, giving up the
     * right of withdrawal: that moment is kept with the order.
     */
    public function open(int $userId, DarkMatterPackage $package, string $currency, int $now, string $provider = DarkMatterShop::STRIPE): DarkMatterOrder
    {
        return DarkMatterOrder::create([
            'withdrawal_waived_at' => $now,
            'user_id' => $userId,
            'package' => $package->id,
            'dark_matter' => $package->darkMatter,
            'amount' => $package->price,
            'currency' => $currency,
            'provider' => $provider,
            'status' => DarkMatterOrder::PENDING,
            'created_at' => $now,
        ]);
    }

    /**
     * An order paid by transfer on the WAX chain (WAX or the game's token):
     * the amount to transfer, the memo that names the order (kept as its
     * session, unique) and until when the quote holds.
     */
    public function quoteTransfer(DarkMatterOrder $order, int $units, string $symbol, string $memo, int $expiresAt): void
    {
        $order->provider_amount = $units;
        $order->provider_currency = $symbol;
        $order->provider_session = $memo;
        $order->expires_at = $expiresAt;
        $order->save();
    }

    public function attachSession(DarkMatterOrder $order, string $sessionId): void
    {
        $order->provider_session = $sessionId;
        $order->save();
    }

    /**
     * The checkout could not be opened: nothing was charged.
     */
    public function fail(DarkMatterOrder $order): void
    {
        $order->status = DarkMatterOrder::FAILED;
        $order->save();
    }

    /**
     * Unfinished orders the player opened since then (a limit against
     * opening checkout sessions in a loop).
     */
    public function pendingSince(int $userId, int $since): int
    {
        return DarkMatterOrder::where('user_id', $userId)
            ->where('status', DarkMatterOrder::PENDING)
            ->where('created_at', '>=', $since)
            ->count();
    }

    public function findForUser(int $orderId, int $userId): ?DarkMatterOrder
    {
        return DarkMatterOrder::where('id', $orderId)->where('user_id', $userId)->first();
    }

    /**
     * The payment arrived: mark the order paid and credit its dark matter,
     * together or not at all.
     *
     * @return bool whether dark matter was credited now
     */
    public function credit(int $orderId, string $sessionId, int $amount, string $currency, string $paymentId, int $now, string $country = '', ?int $tax = null): bool
    {
        return DB::transaction(function () use ($orderId, $sessionId, $amount, $currency, $paymentId, $now, $country, $tax): bool {
            $order = DarkMatterOrder::whereKey($orderId)->lockForUpdate()->first();

            if ($order === null || $order->status !== DarkMatterOrder::PENDING || $sessionId === '' || $order->provider_session !== $sessionId || $order->amount !== $amount || $order->currency !== strtolower($currency)) {
                return false;
            }

            // only the first of two concurrent calls finds the order pending
            $marked = DarkMatterOrder::whereKey($orderId)
                ->where('status', DarkMatterOrder::PENDING)
                ->update([
                    'status' => DarkMatterOrder::PAID,
                    'paid_at' => $now,
                    'provider_payment' => $paymentId === '' ? null : $paymentId,
                ] + self::bookkeeping($country, $tax));

            if ($marked !== 1) {
                return false;
            }

            $credited = DB::table('premium')
                ->where('premium_user_id', $order->user_id)
                ->increment('premium_dark_matter', $order->dark_matter);

            if ($credited !== 1) {
                // the player is gone: leave the order pending for the admin
                throw new OrderNotCreditedException('No premium row for player ' . $order->user_id);
            }

            return true;
        });
    }

    /**
     * Where the buyer is and how much was tax, for the books; only what is
     * known. The WAX check credits orders of every universe with this code,
     * and a universe on an older version of the code has no such columns:
     * an empty value must not name them.
     *
     * @return array{country?: string, tax?: int}
     */
    private static function bookkeeping(string $country, ?int $tax): array
    {
        return array_filter(
            ['country' => preg_match('/^[A-Za-z]{2}$/', $country) === 1 ? strtoupper($country) : null, 'tax' => $tax],
            static fn (string | int | null $value): bool => $value !== null,
        );
    }

    /**
     * Stripe closed the session unpaid.
     */
    public function expire(int $orderId, string $sessionId): bool
    {
        return DarkMatterOrder::whereKey($orderId)
            ->where('status', DarkMatterOrder::PENDING)
            ->where('provider_session', $sessionId)
            ->update(['status' => DarkMatterOrder::EXPIRED]) === 1;
    }

    /**
     * The payment was refunded in full, or the bank took it back (status
     * disputed): mark the order and take back the dark matter the player
     * still has (never below zero).
     *
     * @return bool whether the order was refunded now
     */
    public function refund(string $paymentId, int $now, string $status = DarkMatterOrder::REFUNDED): bool
    {
        if ($paymentId === '') {
            return false;
        }

        return DB::transaction(function () use ($paymentId, $now, $status): bool {
            $order = DarkMatterOrder::where('provider_payment', $paymentId)->lockForUpdate()->first();

            if ($order === null || $order->status !== DarkMatterOrder::PAID) {
                return false;
            }

            $premium = DB::table('premium')->where('premium_user_id', $order->user_id)->lockForUpdate()->first(['premium_dark_matter']);
            $taken = $premium === null ? 0 : min(max(0, (int) $premium->premium_dark_matter), $order->dark_matter);

            DarkMatterOrder::whereKey($order->id)->update(['status' => $status, 'refunded_at' => $now] + (self::keepsTaken() ? ['taken_back' => $taken] : []));

            if ($taken > 0) {
                DB::table('premium')->where('premium_user_id', $order->user_id)->decrement('premium_dark_matter', $taken);
            }

            return true;
        });
    }

    /**
     * The refund or chargeback of an order not credited yet (the message of
     * the payment comes later, or failed): closed, so that it never is. A
     * chargeback won afterwards gives all of it, the player had nothing.
     */
    public function refundUnpaid(int $orderId, string $paymentId, int $now, string $status): bool
    {
        return $orderId > 0 && $paymentId !== '' && DarkMatterOrder::whereKey($orderId)
            ->where('status', DarkMatterOrder::PENDING)
            ->where('provider', DarkMatterShop::STRIPE)
            ->update([
                'status' => $status,
                'provider_payment' => $paymentId,
                'paid_at' => $now,
                'refunded_at' => $now,
            ] + ($status === DarkMatterOrder::DISPUTED && self::keepsTaken() ? ['taken_back' => DB::raw('dark_matter')] : [])) === 1;
    }

    /**
     * The chargeback was decided for the shop, the money is back: the order
     * is paid again and the player gets the dark matter taken at that time.
     *
     * @return bool whether the order was disputed until now
     */
    public function reinstate(string $paymentId): bool
    {
        if ($paymentId === '') {
            return false;
        }

        return DB::transaction(function () use ($paymentId): bool {
            $order = DarkMatterOrder::where('provider_payment', $paymentId)->lockForUpdate()->first();

            if ($order === null || $order->status !== DarkMatterOrder::DISPUTED) {
                return false;
            }

            $keeps = self::keepsTaken();
            DarkMatterOrder::whereKey($order->id)->update(['status' => DarkMatterOrder::PAID, 'refunded_at' => null] + ($keeps ? ['taken_back' => null] : []));

            // disputed before this was kept: how much was taken is not known
            if (!$keeps || $order->taken_back === null) {
                report(new PaymentProblemException('The chargeback of order ' . $order->id . ' was won: give player ' . $order->user_id . ' back what was taken (at most ' . $order->dark_matter . ' dark matter).', $paymentId));

                return true;
            }

            if ($order->taken_back > 0) {
                DB::table('premium')->where('premium_user_id', $order->user_id)->increment('premium_dark_matter', $order->taken_back);
            }

            return true;
        });
    }

    public function knows(string $paymentId): bool
    {
        return $paymentId !== '' && DarkMatterOrder::where('provider_payment', $paymentId)->exists();
    }

    /**
     * A universe on an older version of the code has no such column.
     */
    private static function keepsTaken(): bool
    {
        return Schema::hasColumn('dark_matter_orders', 'taken_back');
    }

    /**
     * The latest orders with the player's name (null for a deleted player).
     *
     * @return Collection<int, DarkMatterOrder>
     */
    public function latest(int $limit): Collection
    {
        return DarkMatterOrder::query()
            ->leftJoin('users', 'users.id', '=', 'dark_matter_orders.user_id')
            ->orderByDesc('dark_matter_orders.id')
            ->limit($limit)
            ->get(['dark_matter_orders.*', 'users.name as user_name']);
    }

    /**
     * Every order that touched money or tokens (paid, refunded, disputed),
     * oldest first: what the books need.
     *
     * @return \Generator<int, DarkMatterOrder>
     */
    public function forTheBooks(): \Generator
    {
        $query = DarkMatterOrder::query()
            ->whereIn('status', [DarkMatterOrder::PAID, DarkMatterOrder::REFUNDED, DarkMatterOrder::DISPUTED])
            ->orderBy('id');

        foreach ($query->lazy(500) as $order) {
            yield $order;
        }
    }

    /**
     * Paid orders summed per currency, in cents.
     *
     * @return array<string, int>
     */
    public function revenue(): array
    {
        $revenue = [];

        // paid in the game's token: no money came in (see tokenRevenue)
        $rows = DarkMatterOrder::where('status', DarkMatterOrder::PAID)
            ->where('provider', '!=', DarkMatterShop::TOKEN)
            ->groupBy('currency')
            ->selectRaw('currency, SUM(amount) as total')
            ->get();

        foreach ($rows as $row) {
            $total = $row->getAttribute('total');
            $revenue[$row->currency] = is_numeric($total) ? (int) $total : 0;
        }

        return $revenue;
    }

    /**
     * The tokens the paid token orders brought in, in units by symbol.
     *
     * @return array<string, int>
     */
    public function tokenRevenue(): array
    {
        $revenue = [];

        $rows = DarkMatterOrder::where('status', DarkMatterOrder::PAID)
            ->where('provider', DarkMatterShop::TOKEN)
            ->groupBy('provider_currency')
            ->selectRaw('provider_currency, SUM(provider_amount) as total')
            ->get();

        foreach ($rows as $row) {
            $total = $row->getAttribute('total');
            $revenue[(string) $row->provider_currency] = is_numeric($total) ? (int) $total : 0;
        }

        return $revenue;
    }
}
