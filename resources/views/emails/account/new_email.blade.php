<x-mail::message>
# {{ $gameName }}

{{ __('account/verify.vf_new_text', ['name' => $userName, 'game' => $gameName]) }}

<x-mail::button :url="$link">
{{ __('account/verify.vf_mail_button') }}
</x-mail::button>

{{ __('account/verify.vf_new_deadline', ['date' => date('Y-m-d H:i T', $deadline)]) }}

<small>{{ __('account/verify.vf_new_not_you') }}</small>
</x-mail::message>
