@php
    // Which ways this person has to prove it is them (App\Auth\StepUp). Only a person who has a password gets the form.
    $withPassword = in_array('password', $methods, true);
@endphp
<x-layouts.auth
    :title="$withPassword ? __('Confirm your password') : __('Confirm it is you')"
    :heading="$withPassword ? __('Confirm your password') : __('Confirm it is you')"
    :lead="$withPassword ? __('This is a sensitive area. Please enter your password to continue.') : __('This account has no password to confirm. Sign in again to continue.')">
    @if ($withPassword)
        <form method="POST" action="{{ route('password.confirm.store') }}" class="form" novalidate>
            @csrf
            <x-field name="password" type="password" :label="__('Password')" autocomplete="current-password" required autofocus />
            <x-button>{{ __('Confirm') }}</x-button>
        </form>
    @endif
</x-layouts.auth>
