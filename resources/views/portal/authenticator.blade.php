@extends('layouts.app')
@section('content')
<main class="portal-shell mx-auto w-full max-w-3xl space-y-6 px-5 py-8 lg:px-10">
    @if($enrol)
        <a class="font-semibold text-[#3da7c7]" href="{{ route('portal.logout') }}">Sign out</a>
        <p class="portal-copy">Your account requires two-step verification. Set up an authenticator app to continue.</p>
    @else
    <a class="font-semibold text-[#3da7c7]" href="{{ route('portal.profile') }}">← Edit profile</a>
    @endif
    <h1 class="portal-title text-4xl">Two-step verification</h1>
    @if(session('portal.notice'))<p role="status" class="portal-card rounded-xl border p-4">{{ session('portal.notice') }}</p>@endif
    @if($errors->any() || $error)<p role="alert" class="text-[#b56f2f]">{{ $error ?? $errors->first() }}</p>@endif
    @unless($error)
    <form method="POST" action="{{ route('portal.authenticator.update') }}" class="portal-card grid gap-4 rounded-xl border p-6">
        @csrf
        @if(!$state)
            <h2 class="portal-heading text-2xl">{{ $status['enabled'] ? 'Authenticator app is on' : 'Set up two-step verification' }}</h2>
            <p class="portal-copy">Use an app such as Microsoft Authenticator or Google Authenticator to generate codes for <strong>{{ $status['username'] }}</strong>, even when offline.</p>
            @if($status['email'])
                <p class="portal-copy">Verifying a new authenticator will replace email sign-in codes for this account. You can still receive password reset codes by email.</p>
            @endif
            @if($status['enabled'])
                <p class="portal-copy">Keep your current app until you verify the replacement. If you’ve lost access, contact support. @if($required)An authenticator app is required for your account.@else Turning this off may leave your account protected by your password alone.@endif</p>
            @else
                <p class="portal-copy">Once verified, your app will be the preferred second step for password sign-ins. Keep access to your app. Resetting your password won’t remove this step.</p>
            @endif
            <label class="portal-label">Current password
                <input class="portal-input mt-2 block w-full rounded-xl border px-4 py-3" type="password" name="current_password" required autocomplete="current-password">
            </label>
            <button class="rounded-xl bg-[#3da7c7] px-5 py-3 font-semibold text-white" name="action" value="{{ $status['enabled'] ? 'replace' : 'enable' }}">{{ $status['enabled'] ? 'Replace authenticator app' : 'Set up authenticator app' }}</button>
            @if($status['enabled'] && !$required)
                <button class="portal-copy font-semibold" name="action" value="disable">Turn off authenticator app</button>
            @endif
        @else
            <input type="hidden" name="step" value="{{ $state['id'] }}">
            @if(($state['challenge']['name'] ?? '') === 'SELECT_MFA_TYPE')
                @include('portal.partials.mfa-method', ['challenge' => $state['challenge']])
            @else
            @if($key)
                <h2 class="portal-heading text-2xl">Connect your app</h2>
                <p class="portal-copy">Add an account in your authenticator app and scan this QR code. Keep the code and setup key private.</p>
                <canvas hidden data-authenticator="{{ $uri }}" class="mx-auto" style="width:240px;max-width:100%" aria-label="Authenticator setup QR code"></canvas>
                @vite('resources/js/authenticator.js')
                <details class="portal-copy"><summary>Can’t scan? Enter the setup key manually</summary>
                    <p class="mt-3">Choose a time-based key for {{ $state['username'] }}.</p>
                    <code style="overflow-wrap:anywhere">{{ $key }}</code>
                </details>
                <p class="portal-copy">Enter the six-digit code from the new entry within five minutes.</p>
            @else
                <h2 class="portal-heading text-2xl">Confirm your identity</h2>
                <p class="portal-copy">{{ match($state['challenge']['name']) {
                    'SOFTWARE_TOKEN_MFA' => 'Enter a code from your current authenticator app.',
                    'EMAIL_OTP' => 'Enter the code we sent to your email address.',
                    default => 'Enter the code we sent to your phone.',
                } }}</p>
            @endif
            <label class="portal-label">Verification code
                <input class="portal-input mt-2 block w-full rounded-xl border px-4 py-3" name="code" required autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6">
            </label>
            @endif
            <button class="rounded-xl bg-[#3da7c7] px-5 py-3 font-semibold text-white" name="action" value="{{ $key ? 'verify' : 'challenge' }}">{{ $key ? 'Verify and enable' : ($state['action'] === 'disable' ? 'Verify and turn off' : 'Continue') }}</button>
            <button class="portal-copy font-semibold" name="action" value="cancel" formnovalidate>Cancel</button>
        @endif
    </form>
    @endunless
</main>
@endsection
