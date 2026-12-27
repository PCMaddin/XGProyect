<?php

declare(strict_types=1);

namespace App\Services\Instances;

use App\Services\Admin\BotService;
use App\Services\Premium\DarkMatterShop;
use Illuminate\Contracts\Console\Kernel as Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Sets up universes: the registry table, a database of their own with the
 * game's tables, options and an administrator, and the update migrations of
 * every universe.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.StaticAccess")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class InstanceProvisioner
{
    /** slugs end up in cookies, cache prefixes and database names */
    public const SLUG = '/^[a-z0-9][a-z0-9-]{0,31}$/';

    private const DATABASE = '/^[A-Za-z0-9_]{1,64}$/';

    /** marks in season_results where otherwise a slug stands */
    private const RESERVED = [SeasonPayouts::RESERVED, SeasonPayouts::PAID];

    /** in the base database, by universe: '' while there was only one game */
    private const BY_UNIVERSE = ['wax_links', 'bug_reports', 'season_results'];

    /** what the installer runs, without wiping anything */
    public const INSTALL = [
        ['migrate:install', []],
        ['migrate', ['--path' => 'database/migrations/install', '--force' => true]],
        ['xgp:mark-installed-updates', ['--all' => true]],
        ['db:seed', ['--class' => 'ChangelogTableSeeder', '--force' => true]],
        ['db:seed', ['--class' => 'LanguagesTableSeeder', '--force' => true]],
        ['db:seed', ['--class' => 'OptionsTableSeeder', '--force' => true]],
    ];

    /** options a new universe takes from the base game */
    private const INHERITED = ['lang', 'date_time_zone'];

    public function __construct(
        private Artisan $artisan,
        private InstanceContext $context,
        private InstanceRegistry $registry,
        private AdminAccount $admins,
        private SeasonResults $results,
    ) {
    }

    /**
     * The table of the universes in the base database.
     */
    public function prepareRegistry(): void
    {
        $this->run('migrate', ['--database' => InstanceRegistry::CONNECTION, '--path' => 'database/migrations/central', '--force' => true]);
        $this->registry->refresh();
    }

    /**
     * The database a new universe gets when none is named: xgp_uni_<slug>.
     */
    public function databaseFor(string $slug): string
    {
        return 'xgp_uni_' . str_replace('-', '_', $slug);
    }

    /**
     * A new universe in a database of its own: created if missing, which
     * must hold no game yet; registered once it is installed.
     *
     * @param array<string, string> $options more options of the universe, by name
     * @param int                   $bots    AI opponents spread over the galaxies
     */
    public function create(Instance $instance, string $adminName, string $adminEmail, string $adminPassword, array $options = [], int $bots = 0): void
    {
        $this->validate($instance);
        $this->refuseReserved($instance);
        $this->prepareRegistry();

        if ($this->registry->find($instance->slug) !== null) {
            throw new InvalidArgumentException('The universe ' . $instance->slug . ' exists already.');
        }

        foreach ($this->registry->all() as $other) {
            if ($other->database === $instance->database) {
                throw new InvalidArgumentException('The database ' . $instance->database . ' belongs to the universe ' . $other->slug . '.');
            }
        }

        $this->refuseBesidePlayers();
        $isNew = $this->createDatabase($instance->database);
        $options += $this->inheritedOptions();

        try {
            $this->install($instance, [$adminName, $adminEmail, $adminPassword], $options, $bots);
        } catch (Throwable $e) {
            // a half game would refuse every other try ("holds a game already")
            if ($isNew) {
                DB::connection(InstanceRegistry::CONNECTION)->statement('DROP DATABASE IF EXISTS `' . $instance->database . '`');
            }

            throw $e;
        }

        $this->registry->register($instance);
        $this->registry->setRewardPlan($instance->slug, RewardPlan::configured());
        app(Versions::class)->writeMap();
    }

    /**
     * @param array{0: string, 1: string, 2: string} $admin   name, e-mail and password
     * @param array<string, string>                  $options
     */
    private function install(Instance $instance, array $admin, array $options, int $bots): void
    {
        $this->context->runIn($instance, function () use ($instance, $admin, $options, $bots): void {
            if (DB::connection()->getSchemaBuilder()->hasTable('migrations')) {
                throw new RuntimeException('The database ' . $instance->database . ' holds a game already.');
            }

            foreach (self::INSTALL as [$command, $parameters]) {
                $this->run($command, $parameters);
            }

            // the options were read before the seeders wrote them
            $this->context->activate($instance);

            $this->admins->create(...$admin);
            $this->writeOptions(['game_name' => $instance->name, 'premium_mode' => $instance->mode] + $options);

            if ($bots > 0) {
                // resolved here: it reads the options of the new universe
                app(BotService::class)->createBots($bots, 1, MAX_GALAXY_IN_WORLD);
            }
        });
    }

    /**
     * With the first universe the lobby takes over, and the base database
     * is played only as a universe of its own. A single game with players
     * would be gone for all of them, a test universe on the side included.
     */
    private function refuseBesidePlayers(): void
    {
        $base = DB::connection(InstanceRegistry::CONNECTION);

        if ($this->registry->all() !== [] || !$base->getSchemaBuilder()->hasTable('users')) {
            return;
        }

        $players = $base->table('users')->where('authlevel', 0);

        if ($base->getSchemaBuilder()->hasColumn('users', 'user_is_bot')) {
            $players->where('user_is_bot', 0);
        }

        if ($players->exists()) {
            throw new RuntimeException('Players play in the base game already; with a universe beside it only the universes of the lobby are open. Make it one first: php artisan xgp:instance:adopt <slug> --name=<name>.');
        }
    }

    /**
     * The base database becomes a universe of the lobby, as it is.
     */
    public function adopt(Instance $instance): void
    {
        $this->validate($instance);
        $this->refuseReserved($instance);
        $this->prepareRegistry();

        if ($this->registry->find($instance->slug) !== null) {
            throw new InvalidArgumentException('The universe ' . $instance->slug . ' exists already.');
        }

        $this->context->runIn($instance, fn () => $this->writeOptions(['premium_mode' => $instance->mode]));
        $this->registry->register($instance);
        $this->registry->setRewardPlan($instance->slug, RewardPlan::configured());
        $this->renameInBaseDatabase($instance->slug);
        app(Versions::class)->writeMap();
    }

    /**
     * What the single game kept in the base database gets the universe's
     * name: otherwise linked WAX accounts were lost, and neither the data
     * export nor the deletion of an account found these rows.
     */
    private function renameInBaseDatabase(string $slug): void
    {
        $base = DB::connection(InstanceRegistry::CONNECTION);

        foreach (self::BY_UNIVERSE as $table) {
            $base->table($table)->where('universe', '')->update(['universe' => $slug]);
        }

        $base->table('wax_transfers')->whereNull('universe')->whereNotNull('order_id')->update(['universe' => $slug]);
    }

    private function refuseReserved(Instance $instance): void
    {
        if (in_array($instance->slug, self::RESERVED, true)) {
            throw new InvalidArgumentException('The slug ' . $instance->slug . ' is taken by the season prizes; choose another one.');
        }
    }

    /**
     * New rewards or shares for the season (null keeps them).
     */
    public function changeRewards(Instance $instance, ?string $rewards, ?string $shares): RewardPlan
    {
        $current = $this->registry->rewardPlan($instance->slug) ?? RewardPlan::configured();
        $pools = [];

        foreach ($current->pools as $category => $amount) {
            $pools[] = $category . '=' . $amount;
        }

        $plan = RewardPlan::parse($rewards ?? implode(',', $pools), $shares ?? implode(',', $current->shares));
        $this->registry->setRewardPlan($instance->slug, $plan);

        return $plan;
    }

    /**
     * Changes name, mode or status; the mode is an option of the universe too.
     *
     * @param array{name?: string, mode?: string, status?: string, payments?: string, ends_at?: int|null} $changes
     */
    public function change(Instance $instance, array $changes): Instance
    {
        if (!$instance->hasDatabase()) {
            throw new InvalidArgumentException('The universe ' . $instance->slug . ' is archived: bring it back first (xgp:instance:unarchive).');
        }

        $payments = isset($changes['payments']) ? $this->paymentMethods($changes['payments']) : null;

        $changed = new Instance(
            $instance->slug,
            $changes['name'] ?? $instance->name,
            $instance->database,
            $changes['mode'] ?? $instance->mode,
            $changes['status'] ?? $instance->status,
            $instance->openedAt,
            array_key_exists('ends_at', $changes) ? $changes['ends_at'] : $instance->endsAt,
        );
        $this->validate($changed);

        // the season is over: keep its rankings before nobody gets in any more
        if ($instance->status === Instance::OPEN && $changed->status === Instance::CLOSED) {
            $this->results->freeze($instance, time());
        }

        $options = array_filter(['premium_mode' => $changed->mode !== $instance->mode ? $changed->mode : null, 'payment_methods' => $payments], static fn (?string $value): bool => $value !== null);

        if ($options !== []) {
            $this->context->runIn($changed, fn () => $this->writeOptions($options));
        }

        $this->registry->update($instance->slug, ['name' => $changed->name, 'mode' => $changed->mode, 'status' => $changed->status, 'ends_at' => $changed->endsAt]
            + $changed->closedAtSince($instance, time()));

        return $changed;
    }

    /**
     * The season is over: nobody plays in the universe any more.
     */
    public function close(Instance $instance): Instance
    {
        return $this->change($instance, ['status' => Instance::CLOSED]);
    }

    /**
     * The update migrations of a universe; returns what they printed.
     */
    public function migrate(Instance $instance): string
    {
        return $this->context->runIn($instance, fn (): string => $this->run('migrate', ['--path' => 'database/migrations/400', '--force' => true]));
    }

    /**
     * The ways to pay of a universe, checked: "stripe", "wax", "stripe,wax"
     * or "" (none).
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function paymentMethods(string $list): string
    {
        $named = array_filter(array_map('trim', explode(',', strtolower($list))), static fn (string $method): bool => $method !== '');
        $known = DarkMatterShop::parseMethods($list);

        if (count($known) !== count(array_unique($named))) {
            throw new InvalidArgumentException('The ways to pay are ' . implode(', ', DarkMatterShop::METHODS) . '.');
        }

        return implode(',', $known);
    }

    public function validate(Instance $instance): void
    {
        $errors = array_filter([
            preg_match(self::SLUG, $instance->slug) === 1 ? null : 'The slug may hold lower-case letters, digits and dashes (up to 32).',
            preg_match(self::DATABASE, $instance->database) === 1 ? null : 'The database name may hold letters, digits and underscores (up to 64).',
            in_array($instance->mode, [Instance::PAY2WIN, Instance::PLAY2WIN], true) ? null : 'The mode is pay2win or play2win.',
            in_array($instance->status, [Instance::OPEN, Instance::CLOSED], true) ? null : 'The status is open or closed.',
            trim($instance->name) !== '' && mb_strlen($instance->name) <= 64 ? null : 'The name holds 1 to 64 characters.',
            $instance->endsAt === null || $instance->endsAt > $instance->openedAt ? null : 'The season must end after it starts.',
        ]);

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }
    }

    /**
     * Language and time zone of the base game, for universes that name none.
     *
     * @return array<string, string>
     */
    private function inheritedOptions(): array
    {
        try {
            $values = DB::connection(InstanceRegistry::CONNECTION)->table('options')->whereIn('name', self::INHERITED)->pluck('value', 'name')->all();
        } catch (Throwable) {
            // the base database holds no game
            return [];
        }

        return array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== '');
    }

    /**
     * @return bool whether it was not there before
     */
    private function createDatabase(string $database): bool
    {
        $connection = DB::connection(InstanceRegistry::CONNECTION);

        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Universes need a MySQL or MariaDB server.');
        }

        // raw: the table prefix must not reach information_schema
        $isNew = $connection->select('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', [$database]) === [];
        // the name is checked against self::DATABASE: nothing to escape
        $connection->statement('CREATE DATABASE IF NOT EXISTS `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        return $isNew;
    }

    /**
     * @param array<string, string> $options
     */
    private function writeOptions(array $options): void
    {
        foreach ($options as $name => $value) {
            $exists = DB::table('options')->where('name', $name)->exists();

            $exists
                ? DB::table('options')->where('name', $name)->update(['value' => $value])
                : DB::table('options')->insert(['name' => $name, 'value' => $value, 'type' => is_numeric($value) ? 'int' : 'string']);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function run(string $command, array $parameters): string
    {
        $exitCode = $this->artisan->call($command, $parameters);
        $output = $this->artisan->output();

        if ($exitCode !== 0) {
            throw new RuntimeException($command . ' failed: ' . $output);
        }

        return $output;
    }
}
