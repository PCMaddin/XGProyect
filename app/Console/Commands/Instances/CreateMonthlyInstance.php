<?php

declare(strict_types=1);

namespace App\Console\Commands\Instances;

use App\Services\Instances\Instance;
use App\Services\Instances\InstanceProvisioner;
use App\Services\Instances\InstanceRegistry;
use App\Services\Instances\Versions;
use Illuminate\Console\Command;
use Throwable;

/**
 * The universe of the month, as config/instances.php describes it. Runs
 * again without harm: a month's universe is created once. Optionally
 * closes the older universes, keeping the newest open.
 */
class CreateMonthlyInstance extends Command
{
    /** @var string */
    protected $signature = 'xgp:instance:monthly {--date= : the month to open (Y-m-d), default: now}';

    /** @var string */
    protected $description = 'Open the universe of the month';

    public function handle(InstanceProvisioner $provisioner, InstanceRegistry $registry): int
    {
        $date = $this->option('date');
        $time = is_string($date) && $date !== '' ? strtotime($date) : time();

        if ($time === false) {
            $this->error('Not a date: ' . $date);

            return self::FAILURE;
        }

        $provisioner->prepareRegistry();
        $placeholders = [':year' => date('Y', $time), ':month' => date('m', $time), ':number' => (string) (count($registry->all()) + 1)];
        $slug = strtr(self::config('slug'), $placeholders);

        $existing = $registry->find($slug) ?? $this->ofTheMonth($registry, $time);

        if ($existing !== null) {
            $this->info('The universe ' . $existing->slug . ' exists already.');

            // closing the older ones may have failed the last time
            return $this->closeOlder($provisioner, $registry) ? self::SUCCESS : self::FAILURE;
        }

        if (self::config('admin.name') === '' || self::config('admin.email') === '' || self::config('admin.password') === '') {
            $this->error('XGP_MONTHLY_ADMIN_NAME, XGP_MONTHLY_ADMIN_EMAIL and XGP_MONTHLY_ADMIN_PASSWORD must be set: the universe would have no administrator.');

            return self::FAILURE;
        }

        return $this->open($provisioner, $slug, $placeholders, $time) && $this->closeOlder($provisioner, $registry) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param array<string, string> $placeholders
     */
    private function open(InstanceProvisioner $provisioner, string $slug, array $placeholders, int $time): bool
    {
        // the season runs until the next one opens, unless configured otherwise
        $duration = self::config('duration');
        $ends = $duration === '' ? null : strtotime('+' . ltrim($duration, '+'), $time);
        $instance = new Instance($slug, strtr(self::config('name'), $placeholders), $provisioner->databaseFor($slug), self::config('mode'), Instance::OPEN, $time, $ends === false ? null : $ends);

        try {
            $options = ['payment_methods' => $provisioner->paymentMethods(self::config('payments'))] + $this->universeOptions();
            $provisioner->create($instance, self::config('admin.name'), self::config('admin.email'), self::config('admin.password'), $options, max(0, (int) self::config('bots')));
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return false;
        }

        $this->info('Universe ' . $instance->slug . ' (' . $instance->mode . ') is open.');

        return true;
    }

    /**
     * A slug with :number is another one at every try: the universe made
     * from the same pattern that opened this month counts.
     */
    private function ofTheMonth(InstanceRegistry $registry, int $time): ?Instance
    {
        $pattern = strtr(preg_quote(self::config('slug'), '/'), ['\\:year' => '\\d{4}', '\\:month' => '\\d{2}', '\\:number' => '\\d+']);

        foreach ($registry->all() as $instance) {
            if (date('Y-m', $instance->openedAt) === date('Y-m', $time) && preg_match('/^' . $pattern . '$/', $instance->slug) === 1) {
                return $instance;
            }
        }

        return null;
    }

    /**
     * All but the newest keep_open universes are closed, each by the code it
     * plays on; one that fails does not keep the others open.
     */
    private function closeOlder(InstanceProvisioner $provisioner, InstanceRegistry $registry): bool
    {
        $keep = config('instances.monthly.keep_open');

        if (!is_int($keep) || $keep < 1) {
            return true;
        }

        $done = true;

        // newest first
        foreach (array_slice($registry->open(), $keep) as $instance) {
            try {
                app(Versions::class)->runFor($instance, 'xgp:instance:update', [$instance->slug, '--status=closed'], static fn (): Instance => $provisioner->close($instance));
                $this->info('Closed ' . $instance->slug . '.');
            } catch (Throwable $e) {
                report($e);
                $this->error($instance->slug . ': ' . $e->getMessage());
                $done = false;
            }
        }

        return $done;
    }

    /**
     * @return array<string, string>
     */
    private function universeOptions(): array
    {
        $options = [];

        foreach (explode(',', self::config('options')) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');

            if ($name !== '') {
                $options[$name] = $value;
            }
        }

        return $options;
    }

    private static function config(string $key): string
    {
        $value = config('instances.monthly.' . $key);

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
