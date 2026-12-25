<?php

declare(strict_types=1);

namespace App\Services\Instances;

use App\Support\Concerns\ReadsMixedValues;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The universes of the server, in the table `instances` of the base
 * database (connection `central`, the database of config/xgp-db-config.php).
 * Without the table or without a registered universe the server is a single
 * universe, as before.
 */
class InstanceRegistry
{
    use ReadsMixedValues;

    public const CONNECTION = 'central';

    /** what lies in the base database only (database/migrations/central) */
    public const BASE_TABLES = [
        'instances', 'season_results', 'wax_transfers', 'wax_links', 'operators', 'operator_events', 'legal_pages', 'bug_reports',
        'error_groups', 'backup_runs',
    ];

    private ?bool $enabled = null;

    /**
     * Whether universes are registered: then players choose one in the lobby.
     */
    public function enabled(): bool
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        try {
            return $this->enabled = Schema::connection(self::CONNECTION)->hasTable('instances') && $this->table()->exists();
        } catch (Throwable) {
            // not installed yet, or no database server: a single universe
            return $this->enabled = false;
        }
    }

    /**
     * Reads again whether universes are registered.
     */
    public function refresh(): void
    {
        $this->enabled = null;
    }

    /**
     * @return list<Instance>
     */
    public function all(): array
    {
        return $this->enabled()
            ? array_values($this->table()->orderByDesc('opened_at')->orderBy('slug')->get()->map(fn (object $row): Instance => $this->instance($row))->all())
            : [];
    }

    /**
     * @return list<Instance>
     */
    public function open(): array
    {
        return array_values(array_filter($this->all(), static fn (Instance $instance): bool => $instance->isOpen()));
    }

    /**
     * The universes whose database is there: all but the archived ones.
     *
     * @return list<Instance>
     */
    public function withDatabase(): array
    {
        return array_values(array_filter($this->all(), static fn (Instance $instance): bool => $instance->hasDatabase()));
    }

    public function find(string $slug): ?Instance
    {
        if (!$this->enabled()) {
            return null;
        }

        $row = $this->table()->where('slug', $slug)->first();

        return $row === null ? null : $this->instance($row);
    }

    /**
     * The universe that plays in the base database: the single game from
     * before, adopted.
     */
    public function inBaseDatabase(): ?Instance
    {
        $base = self::asString(config('database.connections.' . self::CONNECTION . '.database'));

        foreach ($this->withDatabase() as $instance) {
            if (strcasecmp($instance->database, $base) === 0) {
                return $instance;
            }
        }

        return null;
    }

    public function register(Instance $instance): void
    {
        $this->table()->insert([
            'slug' => $instance->slug,
            'name' => $instance->name,
            'database' => $instance->database,
            'mode' => $instance->mode,
            'status' => $instance->status,
            'opened_at' => $instance->openedAt,
            'ends_at' => $instance->endsAt,
            'version' => $instance->version !== '' ? $instance->version : self::asString(config('version.files')),
        ]);
        $this->enabled = true;
    }

    /**
     * @param array<string, string|int|null> $changes name, mode, status, ends_at, closed_at, archived_at, archive, version
     */
    public function update(string $slug, array $changes): void
    {
        $this->table()->where('slug', $slug)->update($changes);
    }

    /**
     * The reward plan the universe's season was started with.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function rewardPlan(string $slug): ?RewardPlan
    {
        $json = $this->enabled() ? $this->table()->where('slug', $slug)->value('reward_plan') : null;

        return is_string($json) ? RewardPlan::fromJson($json) : null;
    }

    public function setRewardPlan(string $slug, RewardPlan $plan): void
    {
        $this->table()->where('slug', $slug)->update(['reward_plan' => $plan->toJson()]);
    }

    private function table(): Builder
    {
        return DB::connection(self::CONNECTION)->table('instances');
    }

    private function instance(object $row): Instance
    {
        $values = get_object_vars($row);

        return new Instance(
            self::asString($values['slug'] ?? ''),
            self::asString($values['name'] ?? ''),
            self::asString($values['database'] ?? ''),
            self::asString($values['mode'] ?? Instance::PLAY2WIN),
            self::asString($values['status'] ?? Instance::OPEN),
            self::asInt($values['opened_at'] ?? 0),
            is_numeric($values['ends_at'] ?? null) ? (int) $values['ends_at'] : null,
            is_numeric($values['closed_at'] ?? null) ? (int) $values['closed_at'] : null,
            self::asString($values['archive'] ?? ''),
            self::asString($values['version'] ?? ''),
        );
    }
}
