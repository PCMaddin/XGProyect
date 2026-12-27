<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Mail\EmailChanged;
use App\Mail\NewEmail;
use App\Models\User;
use App\Services\Instances\InstanceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * A new address of a player who confirmed the one before: it counts once
 * the link sent to it is opened. Otherwise a confirmed account took any
 * address (someone else's, a throwaway one) and stayed "confirmed". The
 * address before gets a note, so nobody loses an account unnoticed.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class EmailChange
{
    private const HOURS = 24;

    /** links a player may ask for in an hour: the mails go to any address */
    private const TRIES = 3;

    public function __construct(private EmailVerification $verification, private InstanceContext $context)
    {
    }

    /**
     * Whether a new address waits for its link; before the first
     * confirmation, and where none is asked for, it counts at once.
     */
    public function needsConfirmation(User $user): bool
    {
        return $user->email_verified_at !== null && $this->verification->required();
    }

    /**
     * Counts one change of the address: every one mails somebody, also
     * without a link, and the addresses are the player's choice.
     */
    public function allowed(User $user): bool
    {
        $key = 'email-change:' . ($this->context->current()->slug ?? '') . ':' . $user->id;

        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            return false;
        }

        RateLimiter::hit($key, 3600);

        return true;
    }

    /**
     * Mails the link to the new address; false when that failed or the
     * player asked too often.
     */
    public function request(User $user, string $email, int $now): bool
    {
        if (!$this->allowed($user)) {
            return false;
        }

        $until = $now + self::HOURS * 3600;

        if (!$this->mail($email, new NewEmail($user->name, $this->link($user, $email, $until), $until))) {
            return false;
        }

        // told now, while a new password still stops it
        $this->mail($user->email, new EmailChanged($user->name, true));

        return true;
    }

    /**
     * On the address of APP_URL and with the universe, as the link of the
     * registration (EmailVerification::link). The new address travels
     * encrypted: links end up in the logs of web servers.
     */
    public function link(User $user, string $email, int $until): string
    {
        $token = Crypt::encryptString((string) json_encode(['id' => $user->id, 'from' => EmailVerification::hash($user->email), 'key' => self::fingerprint($user), 'to' => $email]));
        $parameters = ['token' => rtrim(strtr($token, '+/', '-_'), '=')];
        $universe = $this->context->current()->slug ?? null;

        if ($universe !== null) {
            $parameters[InstanceContext::QUERY] = $universe;
        }

        $base = config('app.url');

        return rtrim(is_string($base) ? $base : '', '/')
            . URL::temporarySignedRoute('account.email', Carbon::createFromTimestamp($until), $parameters, false);
    }

    /**
     * The link was opened: false when it is not ours, the address changed
     * since, or somebody else has the new one by now. A second click is fine.
     */
    public function confirm(string $token): bool
    {
        try {
            $data = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true);
        } catch (DecryptException) {
            return false;
        }

        if (!is_array($data) || !is_int($data['id'] ?? null) || !is_string($data['from'] ?? null) || !is_string($data['key'] ?? null) || !is_string($data['to'] ?? null)) {
            return false;
        }

        $user = User::find($data['id']);

        if ($user === null) {
            return false;
        }

        if ($user->email === $data['to']) {
            return true;
        }

        if (!$this->stillValid($user, $data['from'], $data['key']) || User::where('email', $data['to'])->exists()) {
            return false;
        }

        $before = $user->email;
        $user->forceFill(['email' => $data['to'], 'email_verified_at' => Carbon::now()])->save();
        $this->tellTheOldAddress($user, $before);

        return true;
    }

    /**
     * The address and the password are those of the moment the link was
     * asked for: a new password takes it back (whoever got into the account
     * could still take it over a day later).
     */
    private function stillValid(User $user, string $from, string $key): bool
    {
        return hash_equals(EmailVerification::hash($user->email), $from) && hash_equals(self::fingerprint($user), $key);
    }

    private static function fingerprint(User $user): string
    {
        return hash('sha256', 'email-change|' . $user->password);
    }

    /**
     * Changed without a link: an address never confirmed gets the link of
     * the registration, for the new one.
     */
    public function changedAtOnce(User $user, string $before): void
    {
        $this->tellTheOldAddress($user, $before);

        if ($this->verification->pending($user)) {
            $this->verification->send($user);
        }
    }

    private function tellTheOldAddress(User $user, string $before): void
    {
        $this->mail($before, new EmailChanged($user->name));
    }

    private function mail(string $address, NewEmail | EmailChanged $mail): bool
    {
        try {
            Mail::to($address)->send($mail);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }
}
