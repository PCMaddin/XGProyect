<?php

declare(strict_types=1);

namespace Tests\Unit\App\Console\Commands;

use App\Console\Commands\Premium\ExportOrders;
use App\Services\Premium\OrdersCsv;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\DatabaseTestCase;

/**
 * The orders for the books on the command line: also of a closed universe,
 * whose admin area nobody can open any more.
 */
#[CoversClass(ExportOrders::class)]
#[CoversClass(OrdersCsv::class)]
class ExportOrdersTest extends DatabaseTestCase
{
    private const HEAD = 'order,status,created_at,paid_at,refunded_at,user_id,package,dark_matter,amount,currency,tax,country,provider,provider_session,provider_payment,provider_amount,provider_currency,withdrawal_waived_at';

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
        $this->file = storage_path('framework/testing/orders-' . getmypid() . '.csv');
        File::ensureDirectoryExists(dirname($this->file));

        $common = ['user_id' => 7, 'package' => 'dm_10k', 'dark_matter' => 10_000, 'amount' => 199, 'currency' => 'eur', 'status' => 'paid', 'created_at' => 0, 'paid_at' => 60, 'tax' => null, 'country' => null, 'provider_amount' => null, 'provider_currency' => null];
        DB::table('dark_matter_orders')->insert([
            ['id' => 1, 'provider' => 'stripe', 'provider_session' => 'cs_1', 'provider_payment' => 'pi_1', 'tax' => 32, 'country' => 'DE'] + $common,
            ['id' => 2, 'provider' => 'wax', 'provider_session' => 'xgp:2', 'provider_payment' => 'trx', 'provider_amount' => 46_676_000_000, 'provider_currency' => 'WAX'] + $common,
        ]);
    }

    protected function tearDown(): void
    {
        File::delete($this->file);

        parent::tearDown();
    }

    public function testEveryOrderIsALineWithItsAmounts(): void
    {
        $this->assertSame(0, Artisan::call('xgp:orders:export'));

        $this->assertSame([
            self::HEAD,
            '1,paid,"1970-01-01 00:00:00","1970-01-01 00:01:00",,7,dm_10k,10000,1.99,EUR,0.32,DE,stripe,cs_1,pi_1,,,',
            '2,paid,"1970-01-01 00:00:00","1970-01-01 00:01:00",,7,dm_10k,10000,1.99,EUR,,,wax,xgp:2,trx,"466.76 WAX",WAX,',
        ], explode("\n", trim(Artisan::output())));
    }

    public function testAFileIsNeverWrittenOver(): void
    {
        $this->assertSame(0, Artisan::call('xgp:orders:export', ['--file' => $this->file]));
        $before = File::get($this->file);
        $this->assertStringStartsWith(self::HEAD, $before);

        DB::table('dark_matter_orders')->delete();
        $this->assertSame(1, Artisan::call('xgp:orders:export', ['--file' => $this->file]));
        $this->assertSame($before, File::get($this->file));
    }

    public function testAnUnknownUniverseIsRefused(): void
    {
        $this->assertSame(1, Artisan::call('xgp:orders:export', ['universe' => 'nowhere']));
        $this->assertStringContainsString('xgp:instance:list', Artisan::output());
    }
}
