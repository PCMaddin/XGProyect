<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Operators;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use App\Services\Operators\DumpShell;
use App\Console\Commands\Operators\RestoreBackup;
use App\Console\Commands\Operators\RunBackup;
use App\Services\Operators\OffsiteBackup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\MysqlTestCase;

/**
 * The restore drill as a test: the base database goes into a restic
 * repository, gets damaged, and comes back into a new database with every
 * table as it was; a restore never overwrites a database, and a wrong
 * password fails the run (recorded). Needs restic and mariadb-dump.
 */
#[CoversClass(OffsiteBackup::class)]
#[CoversClass(DumpShell::class)]
#[CoversClass(RunBackup::class)]
#[CoversClass(RestoreBackup::class)]
class OffsiteBackupMysqlTest extends MysqlTestCase
{
    private const RESTORED = 'xgp_test_restored';

    private string $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $finder = new ExecutableFinder();

        if ($finder->find('restic') === null || $finder->find('mariadb-dump') === null) {
            $this->markTestSkipped('restic and mariadb-dump are needed.');
        }

        $this->repository = sys_get_temp_dir() . '/xgp-restic-' . getmypid();
        File::deleteDirectory($this->repository);
        config([
            'database.connections.central' => config('database.connections.mysql_test'),
            'offsite.repository' => $this->repository,
            'offsite.password' => 'test-password',
        ]);
        DB::purge('central');
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `' . self::RESTORED . '`');
        Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
        DB::table('users')->insert([
            ['name' => 'First', 'email' => 'first@example.com', 'password' => 'x', 'home_planet_id' => 1, 'current_planet' => 1],
            ['name' => 'Second', 'email' => 'second@example.com', 'password' => 'x', 'home_planet_id' => 2, 'current_planet' => 2],
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->repository)) {
            DB::connection('central')->statement('DROP DATABASE IF EXISTS `' . self::RESTORED . '`');
            File::deleteDirectory($this->repository);
        }

        parent::tearDown();
    }

    public function testADamagedDatabaseComesBackIntoANewOne(): void
    {
        $database = config('database.connections.mysql_test.database');
        $this->assertIsString($database);
        $before = $this->checksums($database);

        $this->assertSame(0, Artisan::call('xgp:backup:run'));
        $this->assertSame('ok', DB::connection('central')->table('backup_runs')->value('status'));
        $this->assertContains($database, array_column(app(OffsiteBackup::class)->snapshots(), 'database'));

        DB::table('users')->delete();

        $this->assertSame(0, Artisan::call('xgp:backup:restore', ['database' => $database, '--into' => self::RESTORED]));
        $this->assertSame($before, $this->checksums(self::RESTORED));
        $this->assertSame(['First', 'Second'], array_column(DB::connection('central')->select('SELECT name FROM `' . self::RESTORED . '`.xgp_users ORDER BY id'), 'name'));

        // never over an existing database
        $this->assertSame(1, Artisan::call('xgp:backup:restore', ['database' => $database, '--into' => self::RESTORED]));
        $this->assertStringContainsString('exists already', Artisan::output());
    }

    public function testAWrongPasswordFailsTheRunAndSaysSo(): void
    {
        app(OffsiteBackup::class)->run(time());
        config(['offsite.password' => 'wrong']);

        try {
            app(OffsiteBackup::class)->run(time());
            $this->fail('The run went through with a wrong password.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('wrong password', $e->getMessage());
        }

        $last = DB::connection('central')->table('backup_runs')->orderByDesc('id')->first();
        $this->assertNotNull($last);
        $this->assertSame('failed', $last->status);
        $this->assertStringContainsString('wrong password', $last->message);
    }

    /**
     * @return array<string, string>
     */
    private function checksums(string $database): array
    {
        $sums = [];

        // the run itself is in the dump, as running
        foreach (DB::connection('central')->select("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = ? AND table_name <> 'xgp_backup_runs' ORDER BY table_name", [$database]) as $table) {
            $row = (array) DB::connection('central')->selectOne('CHECKSUM TABLE `' . $database . '`.`' . $table->name . '`');
            $sums[(string) $table->name] = is_scalar($row['Checksum'] ?? null) ? (string) $row['Checksum'] : '';
        }

        return $sums;
    }

    /**
     * Regression: a backup ended by a restart left its lock in the
     * repository, and no later one ran.
     */
    public function testABackupThatBrokeOffDoesNotBlockTheNext(): void
    {
        $this->assertSame(0, Artisan::call('xgp:backup:run'));
        DB::connection('central')->table('backup_runs')->insert(['started_at' => time() - 86400, 'status' => 'running', 'databases' => '', 'message' => '']);

        // what a killed restic leaves: a lock of a process that is gone
        $env = ['RESTIC_REPOSITORY' => $this->repository, 'RESTIC_PASSWORD' => 'test-password'];
        $restic = new Process(['restic', 'backup', '--stdin', '--stdin-filename', 'slow.sql'], null, $env, new InputStream());
        $restic->start();

        for ($try = 0; $try < 100 && (glob($this->repository . '/locks/*') ?: []) === []; $try++) {
            usleep(100_000);
        }

        $restic->signal(SIGKILL);
        $restic->wait();
        $this->assertNotSame([], glob($this->repository . '/locks/*') ?: []);

        $this->assertSame(0, Artisan::call('xgp:backup:run'), Artisan::output());
        $this->assertSame([], glob($this->repository . '/locks/*') ?: []);
        $this->assertSame(['ok', 'failed', 'ok'], DB::connection('central')->table('backup_runs')->orderBy('id')->pluck('status')->all());
    }

    public function testResticGetsTheKeysOfTheStorageFromTheConfiguration(): void
    {
        config(['offsite.credentials' => ['AWS_ACCESS_KEY_ID' => 'who', 'B2_ACCOUNT_ID' => '']]);

        $this->assertSame('who-unset', app(DumpShell::class)->run('printf %s "$AWS_ACCESS_KEY_ID-${B2_ACCOUNT_ID-unset}"'));
    }

    /**
     * Regression: the first database that could not be dumped ended the
     * run, and those after it had no backup; what had arrived of it stayed
     * as its latest snapshot.
     */
    public function testOneBrokenDatabaseLeavesTheOthersTheirBackup(): void
    {
        $base = config('database.connections.mysql_test.database');
        $this->assertIsString($base);
        DB::connection('central')->table('instances')->insert(['slug' => 'gone', 'name' => 'Gone', 'database' => 'aaa_not_there', 'mode' => 'play2win', 'status' => 'open', 'opened_at' => 1]);
        DB::connection('central')->statement('CREATE DATABASE `' . self::RESTORED . '`');
        DB::connection('central')->statement('CREATE TABLE `' . self::RESTORED . '`.`xgp_t` (id INT)');
        DB::connection('central')->table('instances')->insert(['slug' => 'last', 'name' => 'Last', 'database' => self::RESTORED, 'mode' => 'play2win', 'status' => 'open', 'opened_at' => 2]);
        app(\App\Services\Instances\InstanceRegistry::class)->refresh();

        try {
            app(OffsiteBackup::class)->run(time());
            $this->fail('A database is missing, and the run says nothing.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('aaa_not_there', $e->getMessage());
        }

        $this->assertEqualsCanonicalizing([$base, self::RESTORED], array_column(app(OffsiteBackup::class)->snapshots(), 'database'));
        $env = ['RESTIC_REPOSITORY' => $this->repository, 'RESTIC_PASSWORD' => 'test-password'];
        $all = new Process(['restic', 'snapshots', '--json'], null, $env);
        $all->mustRun();
        $this->assertCount(2, (array) json_decode($all->getOutput(), true), 'the broken one is taken away');
    }

    /**
     * Regression: a night without a backup (the server was down, a
     * deployment ended it) was noticed in the next night at the earliest.
     */
    public function testAMissedBackupIsCaughtUp(): void
    {
        config(['offsite.time' => '03:00']);
        $backup = app(OffsiteBackup::class);
        $at = static fn (string $time): int => now()->setTimeFromTimeString($time)->getTimestamp();
        $ran = static fn (string $time, string $status) => DB::connection('central')->table('backup_runs')->insert(['started_at' => $at($time), 'status' => $status, 'databases' => '', 'message' => '']);

        $this->assertFalse($backup->missed($at('03:10')));
        $this->assertTrue($backup->missed($at('04:47')));
        $ran('03:00', 'failed');
        $this->assertTrue($backup->missed($at('04:47')));
        $ran('04:47', 'ok');
        $this->assertFalse($backup->missed($at('05:47')));

        // a repository that is gone is not tried every hour for good
        DB::connection('central')->table('backup_runs')->update(['status' => 'failed']);
        $ran('05:47', 'failed');
        $ran('06:47', 'failed');
        $this->assertFalse($backup->missed($at('07:47')));

        // nothing missed: nothing runs
        $this->assertSame(0, Artisan::call('xgp:backup:run', ['--missed' => true]));
        $this->assertFileDoesNotExist($this->repository);
    }
}
