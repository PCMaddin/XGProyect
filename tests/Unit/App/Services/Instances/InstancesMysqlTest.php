<?php

declare(strict_types=1);

namespace Tests\Unit\App\Services\Instances;

use ReflectionMethod;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use App\Services\Instances\SeasonPayouts;
use App\Services\Admin\BackupService;
use App\Http\Middleware\SelectInstance;
use App\Mail\Recover;
use App\Libraries\BattleEngine\Utils\DebrisFactor;
use App\Libraries\UpdatesLibrary;
use App\Libraries\Users;
use App\Services\SettingsService;
use App\Services\Instances\Instance;
use App\Services\Instances\InstanceContext;
use App\Services\Instances\InstanceProvisioner;
use App\Services\Instances\InstanceRegistry;
use App\Services\Instances\SeasonResults;
use App\Services\Premium\WaxLinks;
use App\Services\RegistrationService;
use App\Models\User;
use Database\Seeders\LanguagesTableSeeder;
use Database\Seeders\OptionsTableSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Tests\MysqlTestCase;

/**
 * Universes in databases of their own: created, changed and migrated by
 * command, chosen in the lobby; a request plays in the chosen universe's
 * database only.
 */
#[CoversClass(InstanceProvisioner::class)]
#[CoversClass(InstanceContext::class)]
#[CoversClass(InstanceRegistry::class)]
#[CoversClass(SelectInstance::class)]
class InstancesMysqlTest extends MysqlTestCase
{
    private const DATABASES = ['xgp_test_u1', 'xgp_test_u2', 'xgp_uni_zz_test_2030_05', 'xgp_uni_zz_test_2030_06', 'xgp_uni_zz_test_1'];

    /** skipped without MariaDB: nothing to clean up */
    private bool $prepared = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'INSTALLED' => 'true',
            'SECRETWORD' => 'test-secret',
            'version.files' => '4.0.0',
            'database.connections.central' => config('database.connections.mysql_test'),
        ]);
        DB::purge('central');
        $this->seed([OptionsTableSeeder::class, LanguagesTableSeeder::class]);
        $this->dropDatabases();
        $this->prepared = true;
    }

    protected function tearDown(): void
    {
        if ($this->prepared) {
            app(InstanceContext::class)->reset();
            $this->dropDatabases();
        }

        parent::tearDown();
    }

    public function testWithoutUniversesTheGameIsASingleUniverse(): void
    {
        $this->get('/')->assertOk();
        $this->get('/universes')->assertRedirect(route('home.index'));
        $this->command('xgp:instance:list')->expectsOutputToContain('single universe')->assertSuccessful();
    }

    public function testAUniverseGetsADatabaseWithTheGameAndAnAdministrator(): void
    {
        DB::table('options')->where('name', 'lang')->update(['value' => 'de']);
        $this->createUniverse('u1', 'xgp_test_u1', Instance::PAY2WIN)->assertSuccessful();

        $universe = app(InstanceRegistry::class)->find('u1');
        $this->assertNotNull($universe);
        $this->assertSame('xgp_test_u1', $universe->database);
        $this->assertSame(Instance::PAY2WIN, $universe->mode);

        // the base database holds no player, the universe its administrator
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(['Admin1', '3'], $this->inUniverse('xgp_test_u1', 'SELECT name, authlevel FROM xgp_users'));
        $this->assertSame(['pay2win'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'premium_mode'"));
        $this->assertSame(['stripe,wax'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'payment_methods'"));
        $this->assertSame(['Universe One'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'game_name'"));
        $this->assertSame(['5000'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'game_speed'"));
        // the language of the base game, unless one is given
        $this->assertSame(['de'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'lang'"));
        $this->assertSame(['1'], $this->inUniverse('xgp_test_u1', 'SELECT COUNT(*) FROM xgp_planets WHERE planet_galaxy = 1 AND planet_system = 1 AND planet_planet = 1'));

        // the update migrations count as run: nothing is left to migrate
        $this->command('xgp:instance:migrate', ['slug' => 'u1'])->expectsOutputToContain('Nothing to migrate')->assertSuccessful();
    }

    public function testAUniverseIsNotCreatedTwiceNorOverAGame(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();

        $this->createUniverse('u1', 'xgp_test_u2')->expectsOutputToContain('exists already')->assertFailed();
        $this->createUniverse('u2', 'xgp_test_u1')->expectsOutputToContain('belongs to the universe u1')->assertFailed();
        $this->createUniverse('Bad Slug', 'xgp_test_u2')->expectsOutputToContain('slug')->assertFailed();

        // a database with a game that is not registered stays untouched
        DB::connection('central')->statement('CREATE DATABASE xgp_test_u2');
        DB::connection('central')->statement('CREATE TABLE xgp_test_u2.xgp_migrations (id INT)');
        $this->createUniverse('u2', 'xgp_test_u2')->expectsOutputToContain('holds a game already')->assertFailed();
        $this->assertNull(app(InstanceRegistry::class)->find('u2'));
    }

    public function testTheModeIsChangedInTheRegistryAndTheUniverse(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1', Instance::PAY2WIN)->assertSuccessful();

        $this->command('xgp:instance:update', ['slug' => 'u1', '--mode' => 'play2win', '--name' => 'Renamed'])->assertSuccessful();

        $universe = app(InstanceRegistry::class)->find('u1');
        $this->assertNotNull($universe);
        $this->assertSame(Instance::PLAY2WIN, $universe->mode);
        $this->assertSame('Renamed', $universe->name);
        $this->assertSame(['play2win'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'premium_mode'"));
        $this->command('xgp:instance:update', ['slug' => 'u1', '--mode' => 'free'])->assertFailed();

        $this->command('xgp:instance:update', ['slug' => 'u1', '--payments' => 'none'])->assertSuccessful();
        $this->assertSame([''], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'payment_methods'"));
        $this->command('xgp:instance:update', ['slug' => 'u1', '--payments' => 'wax'])->assertSuccessful();
        $this->assertSame(['wax'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'payment_methods'"));
        $this->command('xgp:instance:update', ['slug' => 'u1', '--payments' => 'paypal'])->expectsOutputToContain('ways to pay')->assertFailed();
        $this->assertSame(['wax'], $this->inUniverse('xgp_test_u1', "SELECT value FROM xgp_options WHERE name = 'payment_methods'"));
    }

    public function testTheLobbySendsPlayersToTheChosenUniverse(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $this->createUniverse('u2', 'xgp_test_u2', Instance::PAY2WIN)->assertSuccessful();
        // newest first: u2 opened a day after u1
        app(InstanceRegistry::class)->update('u1', ['opened_at' => time() - 86400]);
        config(['premium.wax.account' => 'xgpshop', 'premium.stripe.secret' => '', 'premium.stripe.webhook_secret' => '']);

        // without a choice every page leads to the lobby
        $this->get('/')->assertRedirect(route('lobby.index'));
        // how dark matter is paid: only in Pay2Win, only the ways set up on the server
        $u2 = app(InstanceRegistry::class)->find('u2');
        $this->assertInstanceOf(Instance::class, $u2);
        app(InstanceContext::class)->runIn($u2, static fn (): bool => DB::table('users')->insert(['name' => 'Second', 'email' => 'second@example.com', 'home_planet_id' => 900, 'current_planet' => 900]));
        // each universe counts its own players
        $this->get('/universes')->assertOk()->assertSeeInOrder(['Universe Two', 'Players: 2', 'Payment: WAX', 'Universe One', 'Players: 1'])->assertDontSee('card');
        app(InstanceContext::class)->runIn($u2, static fn (): int => DB::table('users')->where('name', 'Second')->delete());

        // an alpha: u1 only with an invitation, u2 full at one player; WAX on the test network
        $u1 = app(InstanceRegistry::class)->find('u1');
        $this->assertInstanceOf(Instance::class, $u1);
        app(InstanceContext::class)->runIn($u1, static fn (): bool => app(SettingsService::class)->write('reg_invite_only', 1));
        app(InstanceContext::class)->runIn($u2, static fn (): bool => app(SettingsService::class)->write('reg_max_players', 1));
        config(['premium.wax.network' => 'testnet']);
        Cache::flush();
        $this->get('/universes')->assertOk()->assertSeeInOrder(['Universe Two', 'full', 'test payments, no real money', 'Universe One', 'invitation only']);
        config(['premium.wax.network' => 'mainnet']);

        $backupName = config('backup.backup.name');
        $this->assertIsString($backupName);
        $choice = $this->post('/universes/u1');
        $choice->assertRedirect(route('home.index'))->assertPlainCookie(SelectInstance::COOKIE, 'u1');

        $this->withUnencryptedCookie(SelectInstance::COOKIE, 'u1')->get('/')->assertOk()->assertSee('Universe One');
        $this->assertSame('u1', app(InstanceContext::class)->current()?->slug);
        $this->assertSame('xgp_test_u1', DB::connection()->getDatabaseName());
        $this->assertSame(1, DB::table('users')->count());
        // cache and backups of their own
        $cachePrefix = config('cache.prefix');
        $this->assertIsString($cachePrefix);
        $this->assertStringEndsWith('_u1:', $cachePrefix);
        $this->assertStringEndsWith('_u1', self::str(config('cache.stores.file.path')));
        $this->assertSame($backupName . '_u1', config('backup.backup.name'));
        $this->assertStringEndsWith('_u1', self::str(config('backup.backup.temporary_directory')));
        $this->assertSame(storage_path('logs/xgproyect-u1.log'), config('logging.channels.single.path'));

        // an unknown or closed universe is not played
        $this->withUnencryptedCookie(SelectInstance::COOKIE, 'nope')->get('/')->assertRedirect(route('lobby.index'));
        app(InstanceContext::class)->reset();
        $this->assertSame($backupName, config('backup.backup.name'));
        $this->assertSame(storage_path('logs/xgproyect.log'), config('logging.channels.single.path'));
        $this->command('xgp:instance:update', ['slug' => 'u1', '--status' => 'closed'])->assertSuccessful();
        $this->post('/universes/u1')->assertRedirect(route('lobby.index'));
    }

    /**
     * A deployment kills the scheduler: the lock of a tick must go with its
     * process, not wait out a time in the cache.
     */
    public function testAKilledTickFreesItsUniverseAtOnce(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $setting = static fn (string $key): string => is_string($value = config('database.connections.central.' . $key)) ? $value : '';
        $other = new \PDO('mysql:host=' . $setting('host') . ';port=' . $setting('port') . ';dbname=' . $setting('database'), $setting('username'), $setting('password'));
        $lock = $other->query("SELECT GET_LOCK('xgp_tick_" . md5($setting('database') . '|xgp_tick_u1') . "', 0)");
        $this->assertNotFalse($lock);
        $this->assertEquals(1, $lock->fetchColumn());

        $this->command('xgp:tick')->expectsOutputToContain('u1: busy')->assertSuccessful();

        // the other process dies without a word
        unset($lock, $other);
        $this->command('xgp:tick')->expectsOutputToContain('u1: ok')->assertSuccessful();
        // and this one gave it back: the next minute ticks again
        $this->command('xgp:tick')->expectsOutputToContain('u1: ok')->assertSuccessful();
    }

    public function testTheSchedulerTicksEveryOpenUniverseWithItsOwnOptions(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $this->createUniverse('u2', 'xgp_test_u2')->assertSuccessful();
        $context = app(InstanceContext::class);
        $registry = app(InstanceRegistry::class);
        $u1 = $registry->find('u1');
        $u2 = $registry->find('u2');
        $this->assertInstanceOf(Instance::class, $u1);
        $this->assertInstanceOf(Instance::class, $u2);
        $context->runIn($u1, static fn (): bool => app(SettingsService::class)->write('fleet_cdr', 30));
        $context->runIn($u2, static fn (): bool => app(SettingsService::class)->write('fleet_cdr', 70));

        $this->command('xgp:tick')->assertSuccessful();

        foreach ([$u1, $u2] as $universe) {
            $heartbeat = $context->runIn($universe, static fn (): mixed => DB::table('options')->where('name', UpdatesLibrary::HEARTBEAT)->value('value'));
            $this->assertIsNumeric($heartbeat);
            $this->assertEqualsWithDelta(time(), (int) $heartbeat, 5);
        }

        // the debris of a battle: the shares of the universe it is fought in, not the first one's
        $this->assertSame(0.3, $context->runIn($u1, static fn (): float => DebrisFactor::share('ship')));
        $this->assertSame(0.7, $context->runIn($u2, static fn (): float => DebrisFactor::share('ship')));

        // a closed universe is not ticked
        $context->runIn($u2, static fn (): int => DB::table('options')->where('name', UpdatesLibrary::HEARTBEAT)->delete());
        $this->command('xgp:instance:update', ['slug' => 'u2', '--status' => 'closed'])->assertSuccessful();
        $this->command('xgp:tick')->assertSuccessful();
        $this->assertFalse($context->runIn($u2, static fn (): bool => DB::table('options')->where('name', UpdatesLibrary::HEARTBEAT)->exists()));
    }

    /**
     * The cache in files knows no prefix: each universe gets a folder of its
     * own. Before, the lobby showed one universe's player count for all, and
     * the two-factor lock of player 5 counted in every universe.
     */
    public function testInFilesEveryUniverseKeepsItsOwnCache(): void
    {
        $path = storage_path('framework/testing/cache-universes');
        config(['cache.default' => 'file', 'cache.stores.file.path' => $path]);
        app('cache')->forgetDriver('file');
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $this->createUniverse('u2', 'xgp_test_u2')->assertSuccessful();
        app(InstanceRegistry::class)->update('u1', ['opened_at' => time() - 86400]);
        $context = app(InstanceContext::class);
        $u1 = app(InstanceRegistry::class)->find('u1');
        $u2 = app(InstanceRegistry::class)->find('u2');
        $this->assertInstanceOf(Instance::class, $u1);
        $this->assertInstanceOf(Instance::class, $u2);

        try {
            $context->runIn($u2, static fn (): bool => DB::table('users')->insert(['name' => 'Second', 'email' => 'second@example.com', 'home_planet_id' => 900, 'current_planet' => 900]));
            $lobby = $this->get('/universes')->assertOk()->assertSeeInOrder(['Universe Two', 'Players: 2', 'Universe One', 'Players: 1']);
            // the lobby looked into both universes: its own session stays, with the token of its forms
            $this->assertMatchesRegularExpression('/name="_token" value="' . preg_quote(self::str(session()->token()), '/') . '"/', (string) $lobby->getContent());
            $this->assertSame(40, strlen(self::str(session()->token())));

            $context->runIn($u1, static fn (): bool => Cache::put('greeting', 'one'));
            $this->assertNull($context->runIn($u2, static fn (): mixed => Cache::get('greeting')));
            $this->assertSame('one', $context->runIn($u1, static fn (): mixed => Cache::get('greeting')));
        } finally {
            foreach ([$path, $path . '_u1', $path . '_u2'] as $folder) {
                File::deleteDirectory($folder);
            }
        }
    }

    /**
     * On Redis all universes share one store: the sessions and the cache of
     * each are kept under its own prefix. A session of one universe is
     * unknown in the others, where player 1 is someone else.
     */
    public function testOnRedisEveryUniverseKeepsItsOwnSessionsAndCache(): void
    {
        $this->useRedis();
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $this->createUniverse('u2', 'xgp_test_u2')->assertSuccessful();
        $cookie = self::str(config('session.cookie'));

        $login = $this->withUnencryptedCookie(SelectInstance::COOKIE, 'u1')->post('/login', ['username' => 'admin@example.com', 'password' => 'secret-password']);
        $login->assertRedirect();
        $session = $login->getCookie($cookie, false)?->getValue();
        $this->assertIsString($session);

        $this->assertSame(200, $this->asSession('u1', $cookie, $session)->get('/game.php?page=overview')->getStatusCode());
        $this->asSession('u1', $cookie, $session)->get('/account/security')->assertOk();
        // the same browser in the other universe: not logged in there, also
        // not on the pages behind Laravel's login alone (two-factor, WAX)
        $this->asSession('u2', $cookie, $session)->get('/account/security')->assertRedirect(route('home.index'));
        $this->asSession('u2', $cookie, $session)->get('/game.php?page=overview')->assertRedirect(route('home.index'));
        $this->assertSame(200, $this->asSession('u1', $cookie, $session)->get('/game.php?page=overview')->getStatusCode());

        $keys = Redis::connection('session')->keys('*');
        $this->assertNotSame([], $keys);
        $this->assertSame([], array_filter($keys, static fn (string $key): bool => !str_contains($key, '_u1:') && !str_contains($key, '_u2:')));
        // nothing of the sessions in the cache's database
        $this->assertSame([], array_filter(Redis::connection('cache')->keys('*'), static fn (string $key): bool => strlen((string) strrchr($key, ':')) === 41));

        $context = app(InstanceContext::class);
        $u1 = app(InstanceRegistry::class)->find('u1');
        $u2 = app(InstanceRegistry::class)->find('u2');
        $this->assertInstanceOf(Instance::class, $u1);
        $this->assertInstanceOf(Instance::class, $u2);
        // also when the game's cache is elsewhere and only the sessions are on Redis
        $context->runIn($u1, static fn (): bool => Cache::store('redis')->put('greeting', 'one'));
        $this->assertNull($context->runIn($u2, static fn (): mixed => Cache::store('redis')->get('greeting')));
        $this->assertSame('one', $context->runIn($u1, static fn (): mixed => Cache::store('redis')->get('greeting')));
    }

    public function testAMailLinkNamesTheUniverse(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        Mail::fake();

        // a browser that never chose in the lobby: the link chooses, and is remembered
        $this->get('/?universe=u1')->assertOk()->assertPlainCookie(SelectInstance::COOKIE, 'u1');
        $this->assertSame('u1', app(InstanceContext::class)->current()?->slug);

        $this->withUnencryptedCookie(SelectInstance::COOKIE, 'u1')->post('/account/recover', ['email' => 'admin@example.com'])->assertRedirect();
        Mail::assertSent(Recover::class, static fn (Recover $mail): bool => str_contains($mail->resetUrl, '/reset/') && str_ends_with($mail->resetUrl, '&universe=u1'));

        app(InstanceContext::class)->reset();
        $this->get('/?universe=nope')->assertRedirect(route('lobby.index'));
    }

    public function testASeasonEndsAndTheUniverseCloses(): void
    {
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $this->command('xgp:instance:update', ['slug' => 'u1', '--ends' => '+1 day'])->assertSuccessful();

        $universe = app(InstanceRegistry::class)->find('u1');
        $this->assertNotNull($universe);
        $this->assertEqualsWithDelta(time() + 86400, $universe->endsAt, 5);
        $this->get('/universes')->assertOk()->assertSee('Ends on ' . date('d.m.Y', time() + 86400));
        $this->withUnencryptedCookie(SelectInstance::COOKIE, 'u1')->get('/')->assertOk()->assertSee('Ends on');
        app(InstanceContext::class)->reset();

        // the end must follow the start
        $this->command('xgp:instance:update', ['slug' => 'u1', '--ends' => '-1 year'])->expectsOutputToContain('must end after')->assertFailed();

        // once the season is over nobody gets in, and the scheduler closes it
        app(InstanceRegistry::class)->update('u1', ['opened_at' => time() - 7200, 'ends_at' => time() - 60]);
        $this->withUnencryptedCookie(SelectInstance::COOKIE, 'u1')->get('/')->assertRedirect(route('lobby.index'));
        $this->command('xgp:instance:close-ended')->expectsOutput('Closed u1.')->assertSuccessful();
        $this->assertSame(Instance::CLOSED, app(InstanceRegistry::class)->find('u1')?->status);
        $this->command('xgp:instance:close-ended')->doesntExpectOutput('Closed u1.')->assertSuccessful();

        $this->command('xgp:instance:update', ['slug' => 'u1', '--ends' => 'none', '--status' => 'open'])->assertSuccessful();
        $this->assertNull(app(InstanceRegistry::class)->find('u1')->endsAt);
    }

    public function testTheRankingsAreKeptWhenTheSeasonEnds(): void
    {
        $this->command('xgp:instance:create', [
            'slug' => 'u1', '--name' => 'Universe One', '--database' => 'xgp_test_u1', '--bots' => 2,
            '--admin-name' => 'Admin1', '--admin-email' => 'admin@example.com', '--admin-password' => 'secret-password',
        ])->assertSuccessful();
        $universe = app(InstanceRegistry::class)->find('u1');
        $this->assertNotNull($universe);

        // two players: Beta has built more than Alpha; bots and the admin do not count
        app(InstanceContext::class)->runIn($universe, function (): void {
            foreach (['Alpha' => 3, 'Beta' => 12] as $name => $mine) {
                $player = app(RegistrationService::class)->register(['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-password']);
                $this->assertInstanceOf(User::class, $player);
                $planet = DB::table('planets')->where('planet_user_id', $player->id)->value('planet_id');
                DB::table('buildings')->where('building_planet_id', $planet)->update(['building_metal_mine' => $mine, 'building_crystal_mine' => $mine]);

                // Beta links a WAX account for the prizes
                if ($name === 'Beta') {
                    $links = app(WaxLinks::class);
                    $links->link(WaxLinks::MEMO_PREFIX . $links->code('u1', $player->id, time()), 'beta.wam', time());
                }
            }
        });

        // the configured prizes, then this universe's own
        $this->assertSame(100_000, app(InstanceRegistry::class)->rewardPlan('u1')?->pools['total']);
        $this->command('xgp:instance:update', ['slug' => 'u1', '--rewards' => 'total=1000,buildings=500', '--shares' => '60,40'])->assertSuccessful();
        $this->command('xgp:instance:update', ['slug' => 'u1', '--shares' => '70,40'])->assertFailed();
        $this->get('/universes')->assertOk()->assertSee('Season prizes: 1.500 dark matter for the top ten');

        // a third player the admin excluded for cheating
        app(InstanceContext::class)->runIn($universe, function (): void {
            $cheat = app(RegistrationService::class)->register(['name' => 'Cheat', 'email' => 'cheat@example.com', 'password' => 'secret-password']);
            $this->assertInstanceOf(User::class, $cheat);
            $planet = DB::table('planets')->where('planet_user_id', $cheat->id)->value('planet_id');
            DB::table('buildings')->where('building_planet_id', $planet)->update(['building_metal_mine' => 20]);
            DB::table('suspicions')->insert(['user_id' => $cheat->id, 'kind' => 'shared_device', 'other_user' => 0, 'score' => 80, 'detail' => '{}', 'status' => 'excluded', 'created_at' => time(), 'updated_at' => time()]);
        });

        $this->command('xgp:instance:update', ['slug' => 'u1', '--status' => 'closed'])->assertSuccessful();

        $total = app(SeasonResults::class)->forUniverse('u1')['total'] ?? [];
        $this->assertSame([600, 400], array_column($total, 'reward'));
        // the prizes go to the linked WAX account; Alpha has none
        $this->assertSame(['beta.wam', null], array_column($total, 'wax_account'));
        $this->assertSame([300, 200], array_column(app(SeasonResults::class)->forUniverse('u1')['buildings'] ?? [], 'reward'));
        // a ranking without a prize pays nothing
        $this->assertSame([], array_filter(array_column(app(SeasonResults::class)->forUniverse('u1')['ships'] ?? [], 'reward')));
        $this->assertSame(['Beta', 'Alpha'], array_column($total, 'name'));
        $this->assertSame([1, 2], array_column($total, 'rank'));
        $this->assertGreaterThan($total[1]['points'], $total[0]['points']);
        $this->assertSame(['Beta', 'Alpha'], array_column(app(SeasonResults::class)->forUniverse('u1')['buildings'] ?? [], 'name'));

        $this->get('/universes')->assertOk()->assertSee('Hall of fame')->assertSeeInOrder(['Total', 'Beta', '+600 DM', 'Alpha', '+400 DM']);

        // opened once more and closed again: without a prize handed out the
        // rankings are new, afterwards they stay (each prize was paid twice)
        $results = fn () => DB::connection('central')->table('season_results')->where('universe', 'u1');
        $results()->update(['frozen_at' => 1]);
        app(SeasonResults::class)->freeze($universe, 2);
        $this->assertSame(0, $results()->where('frozen_at', 1)->count());

        $results()->where('category', 'total')->where('rank', 1)->update(['claimed_at' => 3]);
        app(SeasonResults::class)->freeze($universe, 4);
        $this->assertSame([0, 1], [$results()->where('frozen_at', 4)->count(), $results()->whereNotNull('claimed_at')->count()]);
    }

    public function testTheInstalledGameIsAdopted(): void
    {
        $this->command('xgp:instance:adopt', ['slug' => 'classic', '--mode' => 'pay2win'])->assertSuccessful();

        $universe = app(InstanceRegistry::class)->find('classic');
        $this->assertSame('xgp_test', $universe?->database);
        $this->assertSame('XG Proyect', $universe->name);
        $this->assertSame('pay2win', DB::table('options')->where('name', 'premium_mode')->value('value'));
    }

    /**
     * Regression: what the single game kept in the base database stayed
     * without a universe: linked WAX accounts were lost, and neither the
     * export nor the deletion of an account found the rows.
     */
    public function testAnAdoptedGameKeepsItsRowsInTheBaseDatabase(): void
    {
        Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
        DB::table('wax_links')->insert(['universe' => '', 'user_id' => 7, 'code' => 'code', 'wax_account' => 'leaverwax123', 'created_at' => time(), 'linked_at' => time()]);

        // marks of the season prizes, no names
        $this->command('xgp:instance:adopt', ['slug' => SeasonPayouts::RESERVED, '--mode' => 'pay2win'])->assertFailed();
        $this->command('xgp:instance:adopt', ['slug' => 'classic', '--mode' => 'pay2win'])->assertSuccessful();

        $this->assertSame('classic', DB::table('wax_links')->value('universe'));
        $this->assertSame('classic', app(InstanceRegistry::class)->inBaseDatabase()?->slug);
    }

    /**
     * Regression: the admin's own backup of a universe in the base database
     * held the operators' accounts and the payments of all universes.
     */
    public function testTheBackupOfOneUniverseHoldsNoOperators(): void
    {
        $exclude = 'database.connections.' . DB::getDefaultConnection() . '.dump.exclude_tables';
        $leaveOut = new ReflectionMethod(BackupService::class, 'leaveOutTheOperators');
        $leaveOut->invoke(app(BackupService::class));
        $this->assertNull(config($exclude));

        $this->command('xgp:instance:adopt', ['slug' => 'classic', '--mode' => 'pay2win'])->assertSuccessful();
        $leaveOut->invoke(app(BackupService::class));
        $this->assertContains(DB::getTablePrefix() . 'operators', (array) config($exclude));

        foreach (InstanceRegistry::BASE_TABLES as $table) {
            $this->assertTrue(Schema::connection('central')->hasTable($table), $table);
        }
    }

    public function testEveryMonthANewUniverseOpensAndTheOldOnesClose(): void
    {
        config(['instances.monthly' => [
            'enabled' => true,
            'slug' => 'zz-test-:year-:month',
            'name' => 'Universe :number',
            'mode' => 'pay2win',
            'options' => 'game_speed=5000, fleet_speed=7000',
            'keep_open' => 1,
            'bots' => 3,
            'duration' => '1 month',
            'admin' => ['name' => 'Monthly', 'email' => 'monthly@example.com', 'password' => 'secret-password'],
        ]]);

        $this->command('xgp:instance:monthly', ['--date' => '2030-05-01'])->assertSuccessful();
        $this->command('xgp:instance:monthly', ['--date' => '2030-05-20'])->expectsOutputToContain('exists already')->assertSuccessful();
        $this->command('xgp:instance:monthly', ['--date' => '2030-06-01'])->expectsOutputToContain('Closed zz-test-2030-05')->assertSuccessful();

        $registry = app(InstanceRegistry::class);
        $this->assertSame('Universe 1', $registry->find('zz-test-2030-05')?->name);
        // the season runs until the next one opens
        $this->assertSame(strtotime('+1 month', (int) strtotime('2030-05-01')), $registry->find('zz-test-2030-05')->endsAt);
        $this->assertSame(Instance::CLOSED, $registry->find('zz-test-2030-05')->status);
        $this->assertSame('Universe 2', $registry->find('zz-test-2030-06')?->name);
        $this->assertSame(Instance::OPEN, $registry->find('zz-test-2030-06')->status);
        $this->assertSame(['7000'], $this->inUniverse('xgp_uni_zz_test_2030_06', "SELECT value FROM xgp_options WHERE name = 'fleet_speed'"));
        $this->assertSame(['Monthly'], $this->inUniverse('xgp_uni_zz_test_2030_06', 'SELECT name FROM xgp_users WHERE user_is_bot = 0'));
        // with AI opponents, each on a home planet
        $this->assertSame(['3', '3'], $this->inUniverse('xgp_uni_zz_test_2030_06', 'SELECT COUNT(*), (SELECT COUNT(*) FROM xgp_planets p JOIN xgp_users u ON u.id = p.planet_user_id WHERE u.user_is_bot = 1) FROM xgp_users WHERE user_is_bot = 1'));
    }

    /**
     * Regression: without XGP_MONTHLY_ADMIN_* the universe of the month
     * opened with nobody to run it, and the older ones that could not be
     * closed stayed open for good.
     */
    public function testNoMonthlyUniverseWithoutAnAdminAndClosingIsTriedAgain(): void
    {
        config(['instances.monthly' => [
            'enabled' => true, 'slug' => 'zz-test-:year-:month', 'name' => 'Universe :number', 'mode' => 'pay2win', 'options' => '', 'keep_open' => 1, 'bots' => 0, 'duration' => '',
            'admin' => ['name' => '', 'email' => '', 'password' => ''],
        ]]);
        $registry = app(InstanceRegistry::class);

        $this->command('xgp:instance:monthly', ['--date' => '2030-05-01'])->expectsOutputToContain('XGP_MONTHLY_ADMIN_NAME')->assertFailed();
        $this->assertNull($registry->find('zz-test-2030-05'));

        config(['instances.monthly.admin' => ['name' => 'Monthly', 'email' => 'monthly@example.com', 'password' => 'secret-password']]);
        $this->command('xgp:instance:monthly', ['--date' => '2030-05-01'])->assertSuccessful();
        $this->command('xgp:instance:monthly', ['--date' => '2030-06-01'])->assertSuccessful();
        // the closing of last time did not go through
        DB::connection('central')->table('instances')->where('slug', 'zz-test-2030-05')->update(['status' => Instance::OPEN]);
        $registry->refresh();

        $this->command('xgp:instance:monthly', ['--date' => '2030-06-02'])->expectsOutputToContain('Closed zz-test-2030-05')->assertSuccessful();
    }

    private function useRedis(): void
    {
        $host = getenv('REDIS_TEST_HOST');

        if (!is_string($host) || $host === '') {
            $this->markTestSkipped('REDIS_TEST_HOST is not set.');
        }

        $settings = ['database.redis.client' => 'phpredis', 'database.redis.options.prefix' => 'xgp_test:', 'cache.default' => 'array', 'session.driver' => 'redis', 'session.connection' => 'session'];

        foreach (['default' => 13, 'cache' => 14, 'session' => 15] as $connection => $database) {
            $settings['database.redis.' . $connection] = ['host' => $host, 'port' => getenv('REDIS_TEST_PORT') ?: '6379', 'database' => $database];
        }

        config($settings);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        app('cache')->forgetDriver('redis');

        foreach (['default', 'cache', 'session'] as $connection) {
            Redis::connection($connection)->flushdb();
        }
    }

    /**
     * A request in a universe with the session cookie as the browser sends it.
     */
    private function asSession(string $universe, string $cookie, string $session): static
    {
        // as in a new worker: the legacy pages keep the player in a static,
        // the guard keeps the user of the last request
        (new ReflectionProperty(Users::class, 'instance'))->setValue(null, null);
        app('auth')->forgetGuards();

        return $this->withUnencryptedCookies([SelectInstance::COOKIE => $universe, $cookie => $session]);
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function createUniverse(string $slug, string $database, string $mode = Instance::PLAY2WIN): PendingCommand
    {
        return $this->command('xgp:instance:create', [
            'slug' => $slug,
            '--name' => $slug === 'u1' ? 'Universe One' : 'Universe Two',
            '--database' => $database,
            '--mode' => $mode,
            '--admin-name' => 'Admin1',
            '--admin-email' => 'admin@example.com',
            '--admin-password' => 'secret-password',
            '--option' => ['game_speed=5000'],
            '--payments' => 'wax,stripe',
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function command(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * The first row of a query in another database, as strings.
     *
     * @return list<string>
     */
    private function inUniverse(string $database, string $sql): array
    {
        $row = DB::connection('central')->selectOne(str_replace('xgp_', $database . '.xgp_', $sql));

        return array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', array_values((array) $row));
    }

    private function dropDatabases(): void
    {
        foreach (self::DATABASES as $database) {
            DB::connection('central')->statement('DROP DATABASE IF EXISTS `' . $database . '`');
        }
    }

    /**
     * Regression: a test universe beside a single game sent every player
     * to a lobby where their game was not listed.
     */
    public function testNoUniverseIsPutBesideASingleGameWithPlayers(): void
    {
        $user = new User(['name' => 'Resident', 'email' => 'resident@example.com', 'password' => 'secret-password', 'home_planet_id' => 1, 'current_planet' => 1]);
        $user->save();

        try {
            $this->createUniverse('u1', 'xgp_test_u1')->expectsOutputToContain('xgp:instance:adopt')->assertFailed();
            $this->assertFalse(app(InstanceRegistry::class)->enabled());

            // bots and the staff are no players
            $user->forceFill(['user_is_bot' => 1])->save();
            $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        } finally {
            User::whereKey($user->id)->delete();
        }
    }

    public function testAFailedCreationLeavesNothingInTheWay(): void
    {
        $this->command('xgp:instance:create', [
            'slug' => 'u1', '--name' => 'Universe One', '--database' => 'xgp_test_u1',
            '--admin-name' => 'Admin1', '--admin-email' => str_repeat('a', 300) . '@example.com', '--admin-password' => 'secret-password',
        ])->assertFailed();

        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
    }

    public function testAMonthlyNumberCountsUpOnceAMonth(): void
    {
        config(['instances.monthly' => ['slug' => 'zz-test-:number', 'name' => 'Universe :number', 'mode' => 'play2win', 'payments' => '', 'options' => '', 'keep_open' => 0, 'duration' => '', 'bots' => 0,
            'admin' => ['name' => 'Monthly', 'email' => 'monthly@example.com', 'password' => 'secret-password']]]);

        $this->command('xgp:instance:monthly', ['--date' => '2030-05-01'])->expectsOutputToContain('zz-test-1')->assertSuccessful();
        $this->command('xgp:instance:monthly', ['--date' => '2030-05-02'])->expectsOutputToContain('zz-test-1 exists already')->assertSuccessful();
        $this->assertCount(1, app(InstanceRegistry::class)->all());
    }

    public function testInFilesEveryUniverseKeepsItsOwnSessions(): void
    {
        $folder = sys_get_temp_dir() . '/xgp-sessions-' . getmypid();
        config(['session.driver' => 'file', 'session.files' => $folder]);
        $this->createUniverse('u1', 'xgp_test_u1')->assertSuccessful();
        $universe = app(InstanceRegistry::class)->find('u1');
        $this->assertNotNull($universe);

        app(InstanceContext::class)->runIn($universe, function () use ($folder): void {
            $this->assertSame($folder . '_u1', config('session.files'));
            $this->assertDirectoryExists($folder . '_u1');
        });
        $this->assertSame($folder, config('session.files'));
        rmdir($folder . '_u1');
    }
}
