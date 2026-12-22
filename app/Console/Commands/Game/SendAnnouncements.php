<?php

declare(strict_types=1);

namespace App\Console\Commands\Game;

use App\Services\Admin\MailAnnouncements;
use App\Services\Instances\Instance;
use App\Services\Instances\InstanceContext;
use App\Services\Instances\InstanceRegistry;
use App\Services\Instances\Versions;
use Illuminate\Console\Command;
use Throwable;

/**
 * The next mails of the announcements in every universe, closed ones too
 * (the end of a season is announced); the scheduler runs it every minute.
 */
class SendAnnouncements extends Command
{
    private const SECONDS = 45;

    /** @var string */
    protected $signature = 'xgp:announcements:send {slug? : only this universe}';

    /** @var string */
    protected $description = 'Send the next mails of the announcements to all players';

    public function handle(InstanceRegistry $registry, InstanceContext $context, Versions $versions): int
    {
        if (!$registry->enabled()) {
            $this->info(self::work());

            return self::SUCCESS;
        }

        $failed = false;
        $slug = $this->argument('slug');

        foreach ($registry->withDatabase() as $instance) {
            if ((is_string($slug) && $slug !== $instance->slug) || !self::knows($instance, $versions)) {
                continue;
            }

            try {
                $this->info($instance->slug . ': ' . trim($versions->runFor($instance, 'xgp:announcements:send', [$instance->slug], static fn (): string => (string) $context->runIn($instance, static fn (): string => self::work()))));
            } catch (Throwable $e) {
                report($e);
                $this->error($instance->slug . ': ' . $e->getMessage());
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * An older version sends its announcements with the click itself.
     */
    private static function knows(Instance $instance, Versions $versions): bool
    {
        $directory = $versions->directory($instance->version);

        return $instance->runsOn($versions->current()) || ($directory !== null && is_file($directory . '/app/Console/Commands/Game/SendAnnouncements.php'));
    }

    private static function work(): string
    {
        $limit = config('mail.announcements_per_minute');
        $announcements = app(MailAnnouncements::class);
        $announcements->prune(time());

        return $announcements->send(is_int($limit) ? max(1, $limit) : 600, self::SECONDS) . ' mails';
    }
}
