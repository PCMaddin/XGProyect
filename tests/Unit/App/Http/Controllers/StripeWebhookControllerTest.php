<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers;

use App\Http\Controllers\StripeWebhookController;
use App\Mail\PurchaseReceipt;
use App\Models\DarkMatterOrder;
use App\Services\Legal\LegalPages;
use App\Services\Premium\DarkMatterOrders;
use App\Services\Premium\StripeSignature;
use App\Services\Premium\StripeWebhookHandler;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;

/**
 * Stripe's webhook is what credits bought dark matter. It must only act on
 * signed calls, credit an order exactly once (Stripe sends events again),
 * only for the session, amount and currency the order was opened with, and
 * never touch an order of a session that expired or was refunded otherwise.
 */
#[CoversClass(StripeWebhookController::class)]
#[CoversClass(StripeWebhookHandler::class)]
#[CoversClass(DarkMatterOrders::class)]
#[CoversClass(\App\Services\Premium\PurchaseReceipts::class)]
#[CoversClass(PurchaseReceipt::class)]
class StripeWebhookControllerTest extends DatabaseTestCase
{
    private const SECRET = 'whsec_test_webhook';

    private const PLAYER = 7;

    protected function setUp(): void
    {
        parent::setUp();

        config(['premium.stripe.secret' => 'sk_test_key', 'premium.stripe.webhook_secret' => self::SECRET]);
        DB::table('premium')->insert(['premium_user_id' => self::PLAYER, 'premium_dark_matter' => 500]);
    }

    public function testTheRouteHasNoSessionAndNoGameMiddleware(): void
    {
        $route = Route::getRoutes()->getByName('stripe.webhook');
        $this->assertNotNull($route);

        $middleware = Route::gatherRouteMiddleware($route);

        $this->assertNotContains(StartSession::class, $middleware);
        $this->assertNotContains(\App\Http\Middleware\VerifyCsrfToken::class, $middleware);
        $this->assertNotContains(\App\Http\Middleware\Authenticate::class, $middleware);
        $this->assertSame('stripe/webhook', $route->uri());
    }

    public function testAPaidSessionIsCreditedOnceEvenWhenSentAgain(): void
    {
        $order = $this->order();
        $event = $this->completed($order);

        $this->webhook($event)->assertOk()->assertJson(['result' => 'credited']);
        $this->webhook($event)->assertOk()->assertJson(['result' => 'already credited']);
        // Stripe resends with a fresh signature and another event id
        $event['id'] = 'evt_again';
        $this->webhook($event)->assertOk();

        $this->assertSame(10_500, $this->darkMatter());
        $order->refresh();
        $this->assertSame(DarkMatterOrder::PAID, $order->status);
        $this->assertSame('pi_test_1', $order->provider_payment);
        $this->assertNotNull($order->paid_at);
    }

    public function testThePlayerGetsOneConfirmationWithTheWaiverOfWithdrawal(): void
    {
        $this->seed(OptionsTableSeeder::class);
        Mail::fake();
        DB::table('users')->insert(['id' => self::PLAYER, 'name' => 'buyer', 'email' => 'buyer@example.com', 'password' => 'x', 'home_planet_id' => 1, 'current_planet' => 1]);
        $order = $this->order();
        $order->forceFill(['withdrawal_waived_at' => 1_700_000_000])->save();
        $event = $this->completed($order);

        $this->webhook($event)->assertJson(['result' => 'credited']);
        $this->webhook($event)->assertJson(['result' => 'already credited']);

        Mail::assertSent(PurchaseReceipt::class, 1);
        Mail::assertSent(PurchaseReceipt::class, function (PurchaseReceipt $mail) use ($order): bool {
            return $mail->hasTo('buyer@example.com') && $mail->orderId === $order->id && $mail->darkMatter === 10_000 &&
                $mail->method === 'stripe' && $mail->waivedAt === 1_700_000_000 && str_contains($mail->price, '1');
        });
    }

    public function testTheConfirmationNamesWhatWasBoughtAndTheWaiver(): void
    {
        $this->seed(OptionsTableSeeder::class);
        $mail = (new PurchaseReceipt(orderId: 42, darkMatter: 120_000, price: '19,99 €', method: 'wax', paidAt: 1_700_000_000, waivedAt: 1_699_999_000))->locale('de');

        $html = $mail->render();

        $this->assertStringContainsString('120.000', $html);
        $this->assertStringContainsString('19,99 €', $html);
        $this->assertStringContainsString(__('emails/receipt.rc_method_wax', [], 'de'), $html);
        $this->assertStringContainsString('Widerrufsrecht verlierst', $html);
        $this->assertStringNotContainsString('davon Umsatzsteuer', $html);
        $mail->assertHasSubject(__('emails/receipt.rc_subject', ['game' => 'XG Proyect', 'order' => 42], 'de'));
    }

    public function testTheTaxAndTheCountryStayWithThePaidOrderAndTheConfirmationNamesTheTax(): void
    {
        $this->seed(OptionsTableSeeder::class);
        Mail::fake();
        DB::table('users')->insert(['id' => self::PLAYER, 'name' => 'buyer', 'email' => 'buyer@example.com', 'password' => 'x', 'home_planet_id' => 1, 'current_planet' => 1]);
        $order = $this->order();

        // what Stripe adds to the session with Stripe Tax on
        $this->webhook($this->completed($order, [
            'customer_details' => ['email' => 'buyer@example.com', 'address' => ['country' => 'de', 'postal_code' => '10115']],
            'total_details' => ['amount_tax' => 32, 'amount_discount' => 0],
        ]))->assertJson(['result' => 'credited']);

        $paid = $order->refresh();
        $this->assertSame(['DE', 32], [$paid->country, $paid->tax]);
        Mail::assertSent(PurchaseReceipt::class, fn (PurchaseReceipt $mail): bool => $mail->tax === '0.32 €');

        $html = (new PurchaseReceipt(orderId: 42, darkMatter: 10_000, price: '1,99 €', method: 'stripe', paidAt: 1_700_000_000, waivedAt: 1_699_999_000, tax: '0,32 €'))->locale('de')->render();
        $this->assertStringContainsString('davon Umsatzsteuer', $html);
        $this->assertStringContainsString('0,32 €', $html);
    }

    public function testWithoutStripeTaxTheOrderKeepsNoTaxAndNoCountry(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order))->assertJson(['result' => 'credited']);

        $paid = $order->refresh();
        $this->assertSame([null, null], [$paid->country, $paid->tax]);
    }

    public function testAnOrderOfAUniverseOnAnOlderVersionIsCreditedWithoutTheBookColumns(): void
    {
        // the WAX check credits every universe with the newest code; one on
        // an older version has no country and tax yet
        \Illuminate\Support\Facades\Schema::table('dark_matter_orders', static function ($table): void {
            $table->dropColumn(['country', 'tax']);
        });
        $order = $this->order();

        $this->assertTrue(app(DarkMatterOrders::class)->credit($order->id, 'cs_test_1', 199, 'eur', 'tx_1', time()));
        $this->assertSame(10_500, $this->darkMatter());
    }

    public function testTheConfirmationLinksTheImprintOnTheConfiguredUrl(): void
    {
        $this->seed(OptionsTableSeeder::class);
        Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
        app(LegalPages::class)->save('imprint', 'de', '# Impressum', 'ops@example.com', 100);
        config(['app.url' => 'https://game.example.org']);

        $html = (new PurchaseReceipt(orderId: 42, darkMatter: 10_000, price: '1,99 €', method: 'stripe', paidAt: 1_700_000_000, waivedAt: 1_699_999_000))->locale('de')->render();

        $this->assertStringContainsString('https://game.example.org/legal/imprint?lang=de', $html);
        $this->assertStringContainsString('href="https://game.example.org/"', $html);
    }

    public function testAMailServerThatFailsDoesNotUndoThePayment(): void
    {
        DB::table('users')->insert(['id' => self::PLAYER, 'name' => 'buyer', 'email' => 'buyer@example.com', 'password' => 'x', 'home_planet_id' => 1, 'current_planet' => 1]);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $order = $this->order();

        $this->webhook($this->completed($order))->assertOk()->assertJson(['result' => 'credited']);
        $this->assertSame(10_500, $this->darkMatter());
    }

    public function testAWrongAmountIsNotCredited(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order, ['amount_total' => 1]))->assertOk()->assertJson(['result' => 'not credited']);

        $this->assertSame(500, $this->darkMatter());
        $this->assertSame(DarkMatterOrder::PENDING, $order->refresh()->status);
    }

    public function testAWrongCurrencyIsNotCredited(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order, ['currency' => 'usd']))->assertOk();

        $this->assertSame(500, $this->darkMatter());
        $this->assertSame(DarkMatterOrder::PENDING, $order->refresh()->status);
    }

    public function testAnotherSessionDoesNotCreditTheOrder(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order, ['id' => 'cs_test_other']))->assertOk();

        $this->assertSame(500, $this->darkMatter());
    }

    public function testAnUnpaidSessionWaitsForTheAsyncPayment(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order, ['payment_status' => 'unpaid']))->assertOk()->assertJson(['result' => 'not paid yet']);
        $this->assertSame(500, $this->darkMatter());

        $event = $this->completed($order);
        $event['type'] = 'checkout.session.async_payment_succeeded';
        $this->webhook($event)->assertOk()->assertJson(['result' => 'credited']);
        $this->assertSame(10_500, $this->darkMatter());
    }

    public function testAnExpiredSessionExpiresThePendingOrderOnly(): void
    {
        $order = $this->order();
        $expired = $this->completed($order, ['payment_status' => 'unpaid', 'status' => 'expired']);
        $expired['type'] = 'checkout.session.expired';

        $this->webhook($expired)->assertOk()->assertJson(['result' => 'expired']);
        $this->assertSame(DarkMatterOrder::EXPIRED, $order->refresh()->status);

        // a late "completed" does not revive it
        $this->webhook($this->completed($order))->assertOk();
        $this->assertSame(500, $this->darkMatter());

        $paid = $this->order('cs_test_2');
        $this->webhook($this->completed($paid))->assertOk();
        $late = $this->completed($paid, ['status' => 'expired']);
        $late['type'] = 'checkout.session.expired';
        $this->webhook($late)->assertOk()->assertJson(['result' => 'ignored']);
        $this->assertSame(DarkMatterOrder::PAID, $paid->refresh()->status);
    }

    public function testAFullRefundTakesBackWhatIsLeft(): void
    {
        $order = $this->order();
        $this->webhook($this->completed($order))->assertOk();
        // the player spent most of it already
        DB::table('premium')->update(['premium_dark_matter' => 3_000]);

        $partial = $this->refunded(false);
        $this->webhook($partial)->assertOk()->assertJson(['result' => 'partial refund reported']);
        $this->assertSame(3_000, $this->darkMatter());

        $this->webhook($this->refunded(true))->assertOk()->assertJson(['result' => 'refunded']);
        $this->webhook($this->refunded(true))->assertOk()->assertJson(['result' => 'already taken back']);

        $this->assertSame(0, $this->darkMatter());
        $this->assertSame(DarkMatterOrder::REFUNDED, $order->refresh()->status);
    }

    public function testAChargebackTakesTheDarkMatterBack(): void
    {
        $order = $this->order();
        $this->webhook($this->completed($order))->assertOk();
        DB::table('premium')->update(['premium_dark_matter' => 15_000]);

        $dispute = [
            'id' => 'evt_dispute', 'type' => 'charge.dispute.created',
            'data' => ['object' => ['id' => 'dp_test_1', 'object' => 'dispute', 'amount' => 199, 'charge' => 'ch_test_1', 'payment_intent' => 'pi_test_1', 'reason' => 'fraudulent', 'metadata' => []]],
        ];
        $this->webhook($dispute)->assertOk()->assertJson(['result' => 'disputed']);
        $this->webhook($dispute)->assertOk()->assertJson(['result' => 'already taken back']);
        // a refund after the chargeback takes nothing twice
        $this->webhook($this->refunded(true))->assertOk()->assertJson(['result' => 'already taken back']);

        $this->assertSame(5_000, $this->darkMatter());
        $this->assertSame(DarkMatterOrder::DISPUTED, $order->refresh()->status);
    }

    public function testABadSignatureIsRefused(): void
    {
        $order = $this->order();
        $payload = (string) json_encode($this->completed($order));

        $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't=' . time() . ',v1=' . str_repeat('a', 64), 'CONTENT_TYPE' => 'application/json'], $payload)
            ->assertStatus(400);
        $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $payload)
            ->assertStatus(400);
        // signed, then changed
        $header = (new StripeSignature())->sign($payload, self::SECRET, time());
        $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $header, 'CONTENT_TYPE' => 'application/json'], str_replace('"amount_total":199', '"amount_total":19900', $payload))
            ->assertStatus(400);

        $this->assertSame(500, $this->darkMatter());
    }

    public function testAnOldSignatureIsRefused(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order), time() - 600)->assertStatus(400);

        $this->assertSame(500, $this->darkMatter());
    }

    public function testWithoutAWebhookSecretNothingIsAccepted(): void
    {
        $order = $this->order();
        $event = $this->completed($order);
        config(['premium.stripe.webhook_secret' => '']);

        $this->webhook($event)->assertStatus(400);

        $this->assertSame(500, $this->darkMatter());
    }

    public function testAnUnknownUniverseIsRefused(): void
    {
        $order = $this->order();

        $this->webhook($this->completed($order, ['metadata' => ['order_id' => (string) $order->id, 'user_id' => (string) self::PLAYER, 'universe' => 'nowhere']]))
            ->assertStatus(400);

        $this->assertSame(500, $this->darkMatter());
    }

    public function testOtherEventsAreAcknowledged(): void
    {
        $this->webhook(['id' => 'evt_x', 'type' => 'customer.created', 'data' => ['object' => []]])->assertOk()->assertJson(['result' => 'ignored']);
    }

    private function order(string $session = 'cs_test_1'): DarkMatterOrder
    {
        return DarkMatterOrder::create([
            'user_id' => self::PLAYER,
            'package' => 'dm_10k',
            'dark_matter' => 10_000,
            'amount' => 199,
            'currency' => 'eur',
            'provider' => 'stripe',
            'provider_session' => $session,
            'status' => DarkMatterOrder::PENDING,
            'created_at' => time(),
        ]);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function completed(DarkMatterOrder $order, array $changes = []): array
    {
        return [
            'id' => 'evt_test_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => array_merge([
                'id' => $order->provider_session,
                'object' => 'checkout.session',
                'amount_total' => 199,
                'currency' => 'eur',
                'client_reference_id' => (string) $order->id,
                'metadata' => ['order_id' => (string) $order->id, 'user_id' => (string) self::PLAYER, 'universe' => ''],
                'payment_intent' => 'pi_test_1',
                'payment_status' => 'paid',
                'status' => 'complete',
            ], $changes)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refunded(bool $full): array
    {
        return [
            'id' => 'evt_refund',
            'type' => 'charge.refunded',
            'data' => ['object' => [
                'id' => 'ch_test_1',
                'object' => 'charge',
                'amount' => 199,
                'amount_refunded' => $full ? 199 : 50,
                'payment_intent' => 'pi_test_1',
                'refunded' => $full,
                'metadata' => [],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function webhook(array $event, ?int $signedAt = null): TestResponse
    {
        $payload = (string) json_encode($event);
        $header = (new StripeSignature())->sign($payload, self::SECRET, $signedAt ?? time());

        return $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $header, 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    private function darkMatter(): int
    {
        $value = DB::table('premium')->where('premium_user_id', self::PLAYER)->value('premium_dark_matter');

        return is_numeric($value) ? (int) $value : -1;
    }

    /**
     * A bank that only asks has taken no money; a chargeback the shop wins
     * brings it back, and with it exactly what was taken from the player.
     */
    public function testAnInquiryTakesNothingAndAWonChargebackGivesBack(): void
    {
        $order = $this->order();
        $this->webhook($this->completed($order))->assertOk();
        DB::table('premium')->update(['premium_dark_matter' => 4_000]);

        $this->webhook($this->dispute('created', 'warning_needs_response'))->assertOk()->assertJson(['result' => 'inquiry']);
        $this->webhook($this->dispute('closed', 'warning_closed'))->assertOk()->assertJson(['result' => 'ignored']);
        $this->assertSame([4_000, DarkMatterOrder::PAID], [$this->darkMatter(), $order->refresh()->status]);

        // the inquiry became a chargeback: only what was left is taken
        $this->webhook($this->dispute('funds_withdrawn', 'needs_response'))->assertOk()->assertJson(['result' => 'disputed']);
        $this->assertSame([0, 4_000], [$this->darkMatter(), $order->refresh()->taken_back]);

        $this->webhook($this->dispute('closed', 'lost'))->assertOk()->assertJson(['result' => 'ignored']);
        $this->assertSame(0, $this->darkMatter());

        // both events tell of the same: given back once
        $this->webhook($this->dispute('closed', 'won'))->assertOk()->assertJson(['result' => 'reinstated']);
        $this->webhook($this->dispute('funds_reinstated', 'won'))->assertOk()->assertJson(['result' => 'ignored']);
        $this->assertSame([4_000, DarkMatterOrder::PAID], [$this->darkMatter(), $order->refresh()->status]);
    }

    public function testOnAnOlderVersionTheOperatorsAreToldToGiveBack(): void
    {
        $order = $this->order();
        $this->webhook($this->completed($order))->assertOk();
        \Illuminate\Support\Facades\Schema::table('dark_matter_orders', static function ($table): void {
            $table->dropColumn('taken_back');
        });
        \Illuminate\Support\Facades\Exceptions::fake();

        $this->webhook($this->dispute('created', 'needs_response'))->assertOk()->assertJson(['result' => 'disputed']);
        $this->webhook($this->dispute('closed', 'won'))->assertOk()->assertJson(['result' => 'reinstated']);

        \Illuminate\Support\Facades\Exceptions::assertReported(static fn (\App\Services\Premium\PaymentProblemException $e): bool => str_contains($e->getMessage(), 'was won'));
        $this->assertSame(DarkMatterOrder::PAID, $order->refresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispute(string $event, string $status): array
    {
        return [
            'id' => 'evt_' . $event, 'type' => 'charge.dispute.' . $event,
            'data' => ['object' => ['id' => 'dp_test_1', 'object' => 'dispute', 'amount' => 199, 'charge' => 'ch_test_1', 'payment_intent' => 'pi_test_1', 'status' => $status, 'metadata' => []]],
        ];
    }

    /**
     * Regression: a refund or chargeback told before the payment was
     * ignored, and the payment credited afterwards.
     */
    public function testARefundBeforeThePaymentLeavesNothingToCredit(): void
    {
        $order = $this->order();
        $metadata = ['order_id' => (string) $order->id, 'user_id' => (string) self::PLAYER, 'universe' => ''];

        $this->webhook(['id' => 'evt_r', 'type' => 'charge.refunded', 'data' => ['object' => ['id' => 'ch_1', 'refunded' => true, 'payment_intent' => 'pi_test_1', 'metadata' => $metadata]]])
            ->assertOk()->assertJson(['result' => 'refunded']);
        $this->webhook($this->completed($order))->assertOk()->assertJson(['result' => 'already taken back']);

        $this->assertSame(500, $this->darkMatter());
        $this->assertSame([DarkMatterOrder::REFUNDED, 'pi_test_1'], [$order->refresh()->status, $order->provider_payment]);
    }

    public function testAConfirmationThatDidNotGoOutIsSentAgain(): void
    {
        $this->seed(OptionsTableSeeder::class);
        DB::table('users')->insert(['id' => self::PLAYER, 'name' => 'buyer', 'email' => 'buyer@example.com', 'password' => 'x', 'home_planet_id' => 1, 'current_planet' => 1]);
        $order = $this->order();
        $order->forceFill(['status' => DarkMatterOrder::PAID, 'paid_at' => time() - 3600])->save();
        Mail::fake();
        $receipts = app(\App\Services\Premium\PurchaseReceipts::class);

        $this->assertSame(1, $receipts->resend(time()));
        $this->assertSame(0, $receipts->resend(time()));

        Mail::assertSent(PurchaseReceipt::class, 1);
        $this->assertNotNull($order->refresh()->receipt_sent_at);
    }
}
