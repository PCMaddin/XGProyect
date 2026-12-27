<?php

declare(strict_types=1);

namespace App\Console\Commands\Premium;

use App\Services\Instances\InstanceContext;
use App\Services\Instances\InstanceRegistry;
use App\Services\Premium\OrdersCsv;
use Closure;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The orders of a universe for the books. The admin area has the same file,
 * but nobody gets in there once the universe is closed, while refunds and
 * chargebacks still arrive for months.
 */
class ExportOrders extends Command
{
    /** @var string */
    protected $signature = 'xgp:orders:export
        {universe? : its slug (not on a server with a single game)}
        {--file= : a new .csv file instead of the output}';

    /** @var string */
    protected $description = 'Write the paid, refunded and disputed orders of a universe as CSV, also of a closed one';

    public function handle(InstanceRegistry $registry, InstanceContext $context, OrdersCsv $csv): int
    {
        $slug = $this->argument('universe');
        $instance = is_string($slug) ? $registry->find($slug) : null;
        $refusal = match (true) {
            $instance === null && (is_string($slug) || $registry->enabled()) => 'Name one of the universes (xgp:instance:list).',
            $instance !== null && !$instance->hasDatabase() => $instance->slug . ' is archived: bring it back first (xgp:instance:unarchive).',
            default => null,
        };

        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $write =
            /** @param resource $out */
            static fn ($out): int => $instance === null ? $csv->write($out) : $context->runIn($instance, static fn (): int => $csv->write($out));
        $file = $this->option('file');

        return is_string($file) && $file !== '' ? $this->toFile($file, $write) : $this->toOutput($write);
    }

    /**
     * Never over a file that is there.
     *
     * @param Closure(resource): int $write
     */
    private function toFile(string $file, Closure $write): int
    {
        $out = file_exists($file) || !is_writable(dirname($file)) ? false : fopen($file, 'x');

        if ($out === false) {
            $this->error('Cannot create ' . $file . ' (is it there already?).');

            return self::FAILURE;
        }

        $written = $write($out);
        fclose($out);
        $this->info($written . ' orders written to ' . $file . '.');

        return self::SUCCESS;
    }

    /**
     * @param Closure(resource): int $write
     */
    private function toOutput(Closure $write): int
    {
        $out = fopen('php://temp', 'w+');

        if ($out === false) {
            return self::FAILURE;
        }

        $write($out);
        rewind($out);
        $this->output->write((string) stream_get_contents($out), false, OutputInterface::OUTPUT_RAW);
        fclose($out);

        return self::SUCCESS;
    }
}
