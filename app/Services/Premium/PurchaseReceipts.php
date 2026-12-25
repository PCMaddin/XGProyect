<?php

declare(strict_types=1);

namespace App\Services\Premium;

use App\Mail\PurchaseReceipt;
use App\Models\DarkMatterOrder;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The confirmation of a paid order by mail, in the universe's language:
 * what was bought, for how much, and that the player asked for it at once
 * and gave up the right of withdrawal (to be confirmed on a durable medium).
 * Sent once the dark matter is credited; a mail server that cannot be
 * reached never undoes a payment.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class PurchaseReceipts
{
    public function __construct(private DarkMatterShop $shop, private SettingsService $settings)
    {
    }

    public function send(int $orderId): void
    {
        try {
            $order = DarkMatterOrder::find($orderId);
            $email = $order === null ? null : DB::table('users')->where('id', $order->user_id)->value('email');

            if ($order === null || !is_string($email) || $email === '') {
                return;
            }

            $receipt = new PurchaseReceipt(
                orderId: $order->id,
                darkMatter: $order->dark_matter,
                price: $this->shop->formatPrice($order->amount, $order->currency),
                method: $order->provider,
                paidAt: $order->paid_at ?? time(),
                waivedAt: $order->withdrawal_waived_at ?? $order->created_at,
                tax: $order->tax === null ? null : $this->shop->formatPrice($order->tax, $order->currency),
                paidAmount: $order->provider_amount === null ? null : self::transferred($order->provider_amount, (string) $order->provider_currency),
                paidSymbol: (string) $order->provider_currency,
            );

            if ($this->shop->paysForTest()) {
                $receipt->markAsTest();
            }

            Mail::to($email)->locale($this->settings->getString('lang'))->send($receipt);

            // a universe on an older version of the code has no such column
            if (Schema::hasColumn('dark_matter_orders', 'receipt_sent_at')) {
                DarkMatterOrder::whereKey($orderId)->update(['receipt_sent_at' => time()]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The confirmations that did not go out (the mail server was away): the
     * law wants the player to have them. For a week, then it is no use.
     *
     * @return int how many were due
     */
    public function resend(int $now): int
    {
        $due = DarkMatterOrder::where('status', DarkMatterOrder::PAID)
            ->whereNull('receipt_sent_at')
            ->whereBetween('paid_at', [$now - 7 * 86400, $now - 600])
            ->orderBy('id')
            ->limit(50)
            ->get(['id']);

        foreach ($due as $order) {
            $this->send($order->id);
        }

        return $due->count();
    }

    private static function transferred(int $units, string $symbol): string
    {
        $token = TokenSpec::game();

        return $token !== null && $token->symbol === $symbol ? $token->format($units) : WaxRates::format($units);
    }
}
