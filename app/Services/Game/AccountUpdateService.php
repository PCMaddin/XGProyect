<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Models\Preferences;
use App\Models\User;
use App\Services\Account\EmailChange;
use App\Services\Account\PasswordCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The account part of the preferences form: new name, password and email,
 * each confirmed with the current password.
 */
class AccountUpdateService
{
    private const MIN_PASSWORD = 8;

    private string $notice = '';

    public function __construct(
        private PreferencesService $preferencesService,
        private EmailChange $emailChange,
        private PasswordCheck $passwords,
    ) {
    }

    /**
     * What the player must know besides "saved", after save().
     */
    public function notice(): string
    {
        return $this->notice;
    }

    /**
     * Validate the account changes of the form and save them together with
     * the preference updates.
     *
     * @param array<string, mixed> $preferenceUpdates
     *
     * @return string the first error, '' when saved
     */
    public function save(Request $request, User $user, Preferences $preferences, array $preferenceUpdates): string
    {
        /** @var Collection<string, mixed> $userUpdates */
        $userUpdates = collect();
        $preferenceChanges = collect($preferenceUpdates);

        $errors = [
            $this->validateNewUserName($request, $user, $preferences, $userUpdates, $preferenceChanges),
            $this->validateNewPassword($request, $user, $userUpdates),
            $this->validateNewEmail($request, $user, $userUpdates),
        ];

        foreach ($errors as $error) {
            if ($error !== null) {
                return $error;
            }
        }

        $emailBefore = $user->email;

        if (!$this->mayTakeEmail($user, $userUpdates)) {
            return $this->translation('account/verify.vf_resend_failed');
        }

        DB::transaction(function () use ($user, $preferences, $userUpdates, $preferenceChanges): void {
            if ($userUpdates->isNotEmpty()) {
                $userUpdates->each(fn (mixed $value, string $key) => $user->setAttribute($key, $value));
                $user->save();
            }

            if ($preferenceChanges->isNotEmpty()) {
                $preferences->fill($preferenceChanges->all());
                $preferences->save();
            }
        });

        if ($userUpdates->has('email') && $user->email !== $emailBefore) {
            $this->emailChange->changedAtOnce($user, $emailBefore);
        }

        return '';
    }

    /**
     * A confirmed address goes on until the new one is confirmed too; false
     * when the address was changed too often in this hour.
     *
     * @param Collection<string, mixed> $userUpdates
     */
    private function mayTakeEmail(User $user, Collection $userUpdates): bool
    {
        $email = $userUpdates->get('email');

        if (!is_string($email) || $email === $user->email) {
            return true;
        }

        if (!$this->emailChange->needsConfirmation($user)) {
            return $this->emailChange->allowed($user);
        }

        $userUpdates->forget('email');
        $this->notice = $this->emailChange->request($user, $email, time())
            ? strtr($this->translation('game/preferences.pr_email_link_sent'), [':email' => $email])
            : $this->translation('account/verify.vf_resend_failed');

        return true;
    }

    /**
     * Bugfix: only the length was checked here, so the preferences page let
     * through the names with markup that the nickname page rejects.
     *
     * @param Collection<string, mixed> $userUpdates
     * @param Collection<string, mixed> $preferenceUpdates
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function validateNewUserName(
        Request $request,
        User $user,
        Preferences $preferences,
        Collection $userUpdates,
        Collection $preferenceUpdates,
    ): ?string {
        $newUserName = $this->filledString($request, 'new_user_name');
        $password = $this->password($request, 'confirmation_user_password');

        if ($newUserName === null || $password === null || !$this->preferencesService->isNicknameChangeAllowed($preferences)) {
            return null;
        }

        $refusal = $this->passwords->refusal($user->id, $user->password, $password, 'game/preferences.pr_error_wrong_password');

        if ($refusal !== null) {
            return $refusal;
        }

        if (!$this->preferencesService->isValidNickname($newUserName)) {
            return strtr(
                $this->translation('game/preferences.pr_error_user_invalid_characters'),
                ['%s' => $newUserName]
            );
        }

        $nameExists = User::where('name', $newUserName)
            ->where('id', '<>', $user->id)
            ->exists();

        if ($nameExists) {
            return $this->translation('game/preferences.pr_error_nick_in_use');
        }

        $userUpdates->put('name', $newUserName);
        $preferenceUpdates->put('preference_nickname_change', time());

        return null;
    }

    /**
     * @param Collection<string, mixed> $userUpdates
     */
    private function validateNewPassword(Request $request, User $user, Collection $userUpdates): ?string
    {
        $currentPassword = $this->password($request, 'current_user_password');
        $newPassword = $this->password($request, 'new_user_password');

        if ($currentPassword === null || $newPassword === null) {
            return null;
        }

        $refusal = $this->passwords->refusal($user->id, $user->password, $currentPassword, 'game/preferences.pr_error_wrong_password');

        if ($refusal !== null) {
            return $refusal;
        }

        // as for the registration; the form alone asked for it
        if (mb_strlen($newPassword) < self::MIN_PASSWORD) {
            return strtr($this->translation('validation.min.string'), [':attribute' => $this->translation('game/preferences.pr_new_player_password'), ':min' => (string) self::MIN_PASSWORD]);
        }

        $userUpdates->put('password', $newPassword);

        return null;
    }

    /**
     * @param Collection<string, mixed> $userUpdates
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function validateNewEmail(Request $request, User $user, Collection $userUpdates): ?string
    {
        $newEmail = $this->filledString($request, 'new_user_email');
        $password = $this->password($request, 'confirmation_email_password');

        if ($newEmail === null || $password === null) {
            return null;
        }

        $refusal = $this->passwords->refusal($user->id, $user->password, $password, 'game/preferences.pr_error_wrong_password');

        if ($refusal !== null) {
            return $refusal;
        }

        $emailLength = strlen($newEmail);

        if ($emailLength <= 4 || $emailLength > 64 || filter_var($newEmail, FILTER_VALIDATE_EMAIL) === false) {
            return strtr(
                $this->translation('game/preferences.pr_error_email_invalid_characters'),
                ['%s' => $newEmail]
            );
        }

        $emailExists = User::where('email', $newEmail)
            ->where('id', '<>', $user->id)
            ->exists();

        if ($emailExists) {
            return $this->translation('game/preferences.pr_error_email_in_use');
        }

        $userUpdates->put('email', $newEmail);

        return null;
    }

    /**
     * As typed: signing in does not trim it either.
     */
    private function password(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function filledString(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function translation(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : '';
    }
}
