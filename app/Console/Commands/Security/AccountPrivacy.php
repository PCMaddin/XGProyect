<?php

declare(strict_types=1);

namespace App\Console\Commands\Security;

use App\Services\Account\AccountEraser;
use App\Services\Account\AccountExport;
use App\Services\Instances\InstanceContext;
use App\Services\Instances\InstanceRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A player's data for a request by mail: written to a file, or the account
 * deleted. For closed universes above all, where nobody can sign in and do
 * it on the page "Your data" any more.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class AccountPrivacy extends Command
{
    /** @var string */
    protected $signature = 'xgp:account:privacy
        {email : the account\'s e-mail address}
        {--universe= : the slug of the universe, open or closed}
        {--export= : write everything kept about the account to this new file (JSON)}
        {--erase : delete the account}';

    /** @var string */
    protected $description = 'Export or delete the data of a player who asked for it';

    public function handle(InstanceRegistry $registry, InstanceContext $context): int
    {
        $slug = $this->option('universe');
        $instance = is_string($slug) && $slug !== '' ? $registry->find($slug) : null;

        if ($instance === null) {
            if ($registry->enabled()) {
                $this->error('Which universe? --universe=<slug>, see xgp:instance:list.');

                return self::FAILURE;
            }

            return $this->serve();
        }

        if (!$instance->hasDatabase()) {
            $this->error($instance->slug . ' is archived: xgp:instance:unarchive ' . $instance->slug . ' first.');

            return self::FAILURE;
        }

        return (int) $context->runIn($instance, fn (): int => $this->serve());
    }

    private function serve(): int
    {
        $userId = DB::table('users')->where('email', $this->argument('email'))->value('id');
        $file = $this->option('export');

        if (!is_numeric($userId)) {
            $this->error('No account with this address.');

            return self::FAILURE;
        }

        if (is_string($file) && $file !== '' && !$this->export((int) $userId, $file)) {
            return self::FAILURE;
        }

        if ($this->option('erase') && $this->confirm('Delete account ' . $userId . ' for good?', !$this->input->isInteractive())) {
            app(AccountEraser::class)->erase((int) $userId);
            $this->info('Account ' . $userId . ' is deleted.');
        }

        return self::SUCCESS;
    }

    private function export(int $userId, string $file): bool
    {
        $json = json_encode(app(AccountExport::class)->export($userId, time()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        // x: never over a file that is there
        $handle = file_exists($file) || !is_writable(dirname($file)) ? false : fopen($file, 'x');

        if ($handle === false || $json === false) {
            $this->error('Not written: ' . $file . ' must be a new file in a folder that exists.');

            return false;
        }

        chmod($file, 0600);
        fwrite($handle, $json);
        fclose($handle);
        $this->info('Written to ' . $file . '.');

        return true;
    }
}
