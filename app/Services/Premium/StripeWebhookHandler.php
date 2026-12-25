<?php

declare(strict_types=1);

namespace App\Services\Premium;

use App\Models\DarkMatterOrder;
use App\Services\Instances\InstanceContext;
use App\Services\Instances\InstanceRegistry;
use Illuminate\Support\Facades\Log;

/**
 * What a verified Stripe event does to the orders:
 * - checkout.session.completed (paid) and
 *   checkout.session.async_payment_succeeded: credit the order once;
 * - checkout.session.expired and checkout.session.async_payment_failed:
 *   the order expires;
 * - charge.refunded (in full): the order is refunded and the dark matter
 *   the player still has is taken back (never below zero);
 * - charge.dispute.created, charge.dispute.funds_withdrawn: a chargeback,
 *   the same; a mere inquiry of the bank (status warning_…) takes nothing;
 * - charge.dispute.closed (won), charge.dispute.funds_reinstated: the
 *   money is back, and so is the dark matter that was taken.
 *
 * The universe of the order comes with the session's metadata; its
 * database is switched to before any order is read.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class StripeWebhookHandler
{
    public function __construct(
        private DarkMatterOrders $orders,
        private InstanceRegistry $registry,
        private InstanceContext $context,
        private PurchaseReceipts $receipts,
    ) {
    }

    /**
     * @param array<mixed> $event the decoded event
     *
     * @return string what was done (for the log and the answer to Stripe)
     *
     * @throws UnknownUniverseException
     */
    public function handle(array $event, int $now): string
    {
        $data = self::arr($event['data'] ?? null);
        $object = self::arr($data['object'] ?? null);

        return match (self::str($event['type'] ?? null)) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->inUniverse($object, fn (): string => $this->paid($object, $now)),
            'checkout.session.expired', 'checkout.session.async_payment_failed' => $this->inUniverse($object, fn (): string => $this->expired($object)),
            'charge.refunded' => $this->refunded($object, $now),
            // a chargeback: the money is gone, the dark matter must go too
            'charge.dispute.created', 'charge.dispute.funds_withdrawn' => $this->disputed($object, $now),
            'charge.dispute.closed', 'charge.dispute.funds_reinstated' => $this->disputeOver($object),
            default => 'ignored',
        };
    }

    /**
     * @param array<mixed> $session
     */
    private function paid(array $session, int $now): string
    {
        // card payments are paid at once; others (bank debits) arrive later
        // with checkout.session.async_payment_succeeded
        if (self::str($session['payment_status'] ?? null) !== 'paid') {
            return 'not paid yet';
        }

        $orderId = self::orderId($session);
        $sessionId = self::str($session['id'] ?? null);

        try {
            $credited = $this->orders->credit(
                $orderId,
                $sessionId,
                self::int($session['amount_total'] ?? null),
                self::str($session['currency'] ?? null),
                self::str($session['payment_intent'] ?? null),
                $now,
                self::str(self::arr(self::arr($session['customer_details'] ?? null)['address'] ?? null)['country'] ?? null),
                self::tax($session),
            );
        } catch (OrderNotCreditedException $exception) {
            // money came in and nobody got anything: the operators must see it
            report(new PaymentProblemException('Stripe: paid order ' . $orderId . ' (' . $sessionId . ') could not be credited, refund it by hand: ' . $exception->getMessage(), $sessionId, $exception));

            return 'not credited';
        }

        if ($credited) {
            Log::info('Stripe webhook: order ' . $orderId . ' paid and credited', ['universe' => $this->universe()]);
            $this->receipts->send($orderId);

            return 'credited';
        }

        $order = DarkMatterOrder::find($orderId);

        if ($order !== null && $order->status === DarkMatterOrder::PAID && $order->provider_session === $sessionId) {
            return 'already credited';
        }

        // the refund or chargeback was told before the payment: nothing to
        // credit, the order is closed as that
        if ($order !== null && $order->provider_payment !== null && $order->provider_payment === self::str($session['payment_intent'] ?? null)) {
            return 'already taken back';
        }

        report(new PaymentProblemException('Stripe: the paid session ' . $sessionId . ' does not match a pending order ' . $orderId . ' of the universe "' . $this->universe() . '": look into it by hand.', $sessionId));

        return 'not credited';
    }

    /**
     * The tax within the amount, when Stripe worked it out (automatic tax).
     *
     * @param array<mixed> $session
     */
    private static function tax(array $session): ?int
    {
        $details = self::arr($session['total_details'] ?? null);

        return is_numeric($details['amount_tax'] ?? null) ? self::int($details['amount_tax']) : null;
    }

    /**
     * @param array<mixed> $session
     */
    private function expired(array $session): string
    {
        return $this->orders->expire(self::orderId($session), self::str($session['id'] ?? null)) ? 'expired' : 'ignored';
    }

    /**
     * @param array<mixed> $charge
     */
    private function refunded(array $charge, int $now): string
    {
        $payment = self::str($charge['payment_intent'] ?? null);
        $metadata = self::arr($charge['metadata'] ?? null);

        // a partial refund leaves the dark matter (the admin decides), and
        // the order its full amount: the books need a hand
        if (($charge['refunded'] ?? false) !== true) {
            return $this->wherePaid($metadata, function () use ($payment, $charge): string {
                if (!$this->orders->knows($payment)) {
                    return 'ignored';
                }

                $refunded = self::int($charge['amount_refunded'] ?? null);
                report(new PaymentProblemException('Stripe: payment ' . $payment . ' was refunded in part (' . number_format($refunded / 100, 2, '.', '') . ' ' . strtoupper(self::str($charge['currency'] ?? null)) . ' so far). The player keeps the dark matter, and the order its full amount: correct the books.', $payment . ':' . $refunded));

                return 'partial refund reported';
            });
        }

        return $this->reversed($payment, $metadata, $now, DarkMatterOrder::REFUNDED);
    }

    /**
     * @param array<mixed> $dispute
     */
    private function disputed(array $dispute, int $now): string
    {
        $payment = self::str($dispute['payment_intent'] ?? null);

        // the bank only asks: no money has moved, the dark matter stays
        if (str_starts_with(self::str($dispute['status'] ?? null), 'warning_')) {
            Log::warning('Stripe webhook: the bank asks about a payment, answer in the dashboard', ['payment' => $payment]);

            return 'inquiry';
        }

        return $this->reversed($payment, self::arr($dispute['metadata'] ?? null), $now, DarkMatterOrder::DISPUTED);
    }

    /**
     * @param array<mixed> $dispute
     */
    private function disputeOver(array $dispute): string
    {
        if (self::str($dispute['status'] ?? null) !== 'won') {
            return 'ignored';
        }

        $payment = self::str($dispute['payment_intent'] ?? null);

        return $this->wherePaid(self::arr($dispute['metadata'] ?? null), fn (): string => $this->orders->reinstate($payment) ? 'reinstated' : 'ignored');
    }

    /**
     * Takes a payment back (refund or chargeback) in the universe that knows it.
     *
     * @param array<mixed> $metadata
     *
     * @throws UnknownUniverseException
     */
    private function reversed(string $paymentId, array $metadata, int $now, string $status): string
    {
        $result = $this->wherePaid($metadata, fn (): string => match (true) {
            $this->orders->refund($paymentId, $now, $status) => $status,
            // Stripe keeps no order: told before the payment, it was ignored
            // and the payment credited afterwards
            $this->orders->refundUnpaid(self::orderId(['metadata' => $metadata]), $paymentId, $now, $status) => $status,
            // Stripe tells of a chargeback more than once
            $this->orders->knows($paymentId) => 'already taken back',
            default => 'ignored',
        });

        if ($result !== 'ignored') {
            Log::warning('Stripe webhook: payment ' . $result, ['payment' => $paymentId]);

            return $result;
        }

        // no universe knows the payment (an archived one?): a chargeback is
        // money gone, so the operators see it among the errors
        if ($status === DarkMatterOrder::DISPUTED) {
            report(new PaymentProblemException('Stripe chargeback for a payment no universe knows: ' . $paymentId . ' (archived? xgp:instance:unarchive).', $paymentId));
        }

        return 'ignored';
    }

    /**
     * Runs the work in the universe the payment belongs to: the one the
     * metadata names, else (the charge may not carry the session's
     * metadata) the first that does anything with it.
     *
     * @param array<mixed>       $metadata
     * @param callable(): string $work     'ignored' when it does not know the payment
     *
     * @throws UnknownUniverseException
     */
    private function wherePaid(array $metadata, callable $work): string
    {
        if (self::str($metadata['universe'] ?? null) !== '' || !$this->registry->enabled()) {
            return $this->inUniverse(['metadata' => $metadata], $work);
        }

        foreach ($this->registry->withDatabase() as $instance) {
            $result = $this->context->runIn($instance, $work);

            if ($result !== 'ignored') {
                return $result;
            }
        }

        return 'ignored';
    }

    /**
     * @param array<mixed> $object a session or charge with metadata.universe
     * @param callable(): string $work
     *
     * @throws UnknownUniverseException
     */
    private function inUniverse(array $object, callable $work): string
    {
        $slug = self::str(self::arr($object['metadata'] ?? null)['universe'] ?? null);

        if ($slug === '') {
            return $work();
        }

        $instance = $this->registry->find($slug);

        if ($instance === null) {
            throw new UnknownUniverseException('Unknown universe ' . $slug);
        }

        // its database is in the archive: nothing to credit or take back here;
        // reported, so the operators see it (and Stripe stops sending it again)
        if (!$instance->hasDatabase()) {
            report(new PaymentProblemException('Stripe webhook for the archived universe ' . $slug . ': handle it by hand (xgp:instance:unarchive).', self::str($object['id'] ?? null)));

            return 'universe archived';
        }

        return $this->context->runIn($instance, $work);
    }

    private function universe(): string
    {
        return $this->context->current()->slug ?? '';
    }

    /**
     * @param array<mixed> $session
     */
    private static function orderId(array $session): int
    {
        $metadata = self::arr($session['metadata'] ?? null);
        $orderId = self::str($metadata['order_id'] ?? null);

        if ($orderId === '') {
            $orderId = self::str($session['client_reference_id'] ?? null);
        }

        return ctype_digit($orderId) ? (int) $orderId : 0;
    }

    /**
     * @return array<mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : -1;
    }
}
