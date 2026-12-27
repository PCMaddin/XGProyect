<?php

declare(strict_types=1);

namespace App\Services\Premium;

use App\Models\DarkMatterOrder;

/**
 * The orders of a universe for the books, one line each: amounts in the
 * currency (not cents), tax and country as Stripe reported them.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class OrdersCsv
{
    private const HEAD = [
        'order', 'status', 'created_at', 'paid_at', 'refunded_at', 'user_id', 'package', 'dark_matter', 'amount', 'currency', 'tax', 'country',
        'provider', 'provider_session', 'provider_payment', 'provider_amount', 'provider_currency', 'withdrawal_waived_at',
    ];

    public function __construct(private DarkMatterOrders $orders)
    {
    }

    /**
     * @param resource $out
     *
     * @return int the orders written
     */
    public function write($out): int
    {
        $written = 0;
        fputcsv($out, self::HEAD, ',', '"', '');

        foreach ($this->orders->forTheBooks() as $order) {
            fputcsv($out, self::line($order), ',', '"', '');
            $written++;
        }

        return $written;
    }

    /**
     * @return list<string|int>
     */
    private static function line(DarkMatterOrder $order): array
    {
        // a token order costs tokens, never money
        $inTokens = $order->provider === DarkMatterShop::TOKEN;

        return [
            $order->id,
            $order->status,
            self::time($order->created_at),
            self::time($order->paid_at),
            self::time($order->refunded_at),
            $order->user_id,
            $order->package,
            $order->dark_matter,
            $inTokens ? '' : self::cents($order->amount),
            $inTokens ? '' : strtoupper($order->currency),
            self::cents($order->tax),
            (string) $order->country,
            $order->provider,
            (string) $order->provider_session,
            (string) $order->provider_payment,
            self::paidOnChain($order),
            (string) $order->provider_currency,
            self::time($order->withdrawal_waived_at),
        ];
    }

    /**
     * Tokens as exactly as they were paid, WAX as it was asked for.
     */
    private static function paidOnChain(DarkMatterOrder $order): string
    {
        if ($order->provider_amount === null) {
            return '';
        }

        return $order->provider === DarkMatterShop::TOKEN
            ? TokenSpec::bySymbol((string) $order->provider_currency)->quantity($order->provider_amount)
            : WaxRates::format($order->provider_amount);
    }

    private static function cents(?int $cents): string
    {
        return $cents === null ? '' : number_format($cents / 100, 2, '.', '');
    }

    private static function time(?int $time): string
    {
        return $time === null ? '' : gmdate('Y-m-d H:i:s', $time);
    }
}
