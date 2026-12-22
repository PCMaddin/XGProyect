<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\SettingsService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the address a player had before: it changed. The new one is not
 * named, the reader may be a stranger by now (EmailChange).
 */
class EmailChanged extends Mailable
{
    use Queueable;

    public function __construct(public string $userName)
    {
    }

    public function envelope(): Envelope
    {
        $settings = app(SettingsService::class);

        return new Envelope(
            subject: __('account/verify.vf_changed_subject', ['game' => $settings->getString('game_name')]),
            from: new Address($settings->getString('admin_email'), $settings->getString('game_name')),
        );
    }

    public function content(): Content
    {
        $settings = app(SettingsService::class);

        return new Content(
            markdown: 'emails.account.email_changed',
            with: ['gameName' => $settings->getString('game_name'), 'contact' => $settings->getString('admin_email')],
        );
    }
}
