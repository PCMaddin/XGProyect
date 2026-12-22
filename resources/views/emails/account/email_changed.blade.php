<x-mail::message>
# {{ $gameName }}

{{ __('account/verify.' . ($requested ? 'vf_requested_text' : 'vf_changed_text'), ['name' => $userName, 'game' => $gameName, 'contact' => $contact]) }}
</x-mail::message>
