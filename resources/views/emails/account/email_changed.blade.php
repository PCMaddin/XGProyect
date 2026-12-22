<x-mail::message>
# {{ $gameName }}

{{ __('account/verify.vf_changed_text', ['name' => $userName, 'game' => $gameName, 'contact' => $contact]) }}
</x-mail::message>
