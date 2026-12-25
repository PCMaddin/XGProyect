<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use Illuminate\Mail\MailManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

/**
 * Regression: Laravel no longer reads MAIL_ENCRYPTION, so mails could go
 * out unencrypted although .env asked for TLS.
 */
#[CoversNothing]
class MailEncryptionTest extends TestCase
{
    #[DataProvider('settings')]
    public function testTheSettingReachesTheMailServer(?string $value, bool $fromTheStart, bool $required): void
    {
        $before = $_SERVER['MAIL_ENCRYPTION'] ?? null;
        $_SERVER['MAIL_ENCRYPTION'] = $value ?? 'null';
        $config = require config_path('mail.php');
        $_SERVER['MAIL_ENCRYPTION'] = $before ?? 'null';
        $this->assertIsArray($config);

        $transport = app(MailManager::class)->createSymfonyTransport(['port' => 587, 'host' => 'mail.example.com'] + (array) data_get($config, 'mailers.smtp'));

        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $stream = $transport->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);
        $this->assertSame([$fromTheStart, $required], [$stream->isTLS(), $transport->isTlsRequired()]);
    }

    /**
     * @return array<string, array{0: string|null, 1: bool, 2: bool}>
     */
    public static function settings(): array
    {
        return ['none' => [null, false, false], 'tls' => ['tls', false, true], 'ssl' => ['ssl', true, false]];
    }
}
