<?php

declare(strict_types=1);

return [
    'vf_mail_subject' => ':game – please confirm your email address',
    'vf_mail_title' => 'Welcome to :game',
    'vf_mail_text' => 'Hello :name, please confirm with one click that this email address is yours. Until then the shop is closed to you.',
    'vf_mail_button' => 'Confirm email address',
    'vf_mail_deadline' => 'The link is valid until :date. An account whose address is not confirmed by then is deleted.',
    'vf_mail_not_you' => 'You did not sign up? Then ignore this email; the account will be deleted.',
    'vf_done_title' => 'Email address confirmed',
    'vf_done_text' => 'Thank you! Your email address is confirmed.',
    'vf_to_game' => 'To the game',
    'vf_banner' => 'Please confirm your email address with the link we sent to :email. Without confirmation the account is deleted on :date.',
    'vf_resend' => 'Send the link again',
    'vf_resent' => 'The link is on its way. Check your spam folder too.',
    'vf_resend_failed' => 'The email could not be sent. Please try again later.',
    // a new address of a player who confirmed the one before
    'vf_new_subject' => ':game – please confirm your new email address',
    'vf_new_text' => 'Hello :name, you entered this address in :game. Please confirm it with one click; until then your old address stays.',
    'vf_new_deadline' => 'The link is valid until :date.',
    'vf_new_not_you' => 'You did not do that? Then ignore this email; nothing changes.',
    'vf_changed_subject' => ':game – your email address was changed',
    'vf_changed_text' => 'Hello :name, the email address of your account in :game was changed. This one is no longer used. Was it not you? Then write to :contact at once.',
    'vf_requested_subject' => ':game – a new email address was requested',
    'vf_requested_text' => 'Hello :name, a new email address was entered for your account in :game. It counts once it is confirmed. Was it not you? Then change your password at once, which cancels the change, or write to :contact.',
];
