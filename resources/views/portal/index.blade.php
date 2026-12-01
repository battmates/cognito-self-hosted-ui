@extends('layouts.app')

@php
    $titles = [
        'status' => 'Your applications',
        'login' => 'Sign In',
        'register' => 'Create Account',
        'confirm-registration' => 'Confirm Account',
        'forgot-password' => 'Forgot Password',
        'reset-password' => 'Reset Password',
    ];

    $descriptions = [
        'status' => 'One account for your applications. Choose where to go next.',
        'login' => 'Use your Cognito-backed account to sign in.',
        'register' => 'Create a new account on the central sign-in portal.',
        'confirm-registration' => 'Enter the confirmation code we sent to your email.',
        'forgot-password' => 'Request a password reset code.',
        'reset-password' => 'Choose a new password and finish the reset.',
    ];

    $defaultEmail = request('email', old('email'));
    $defaultUsername = request('username', old('username'));
@endphp

@section('content')
    @php
        $isAuthenticated = (bool) ($authStatus['authenticated'] ?? false);
        $showPortalOverview = $isAuthenticated && $page === 'status';
        $showsAuthOptions = in_array($page, ['login', 'register'], true);
        $mainWidth = ($showPortalOverview || $showsAuthOptions) ? 'max-w-7xl' : 'max-w-xl';
    @endphp

    <main class="portal-shell mx-auto flex w-full {{ $mainWidth }} flex-col gap-8 px-5 {{ $isAuthenticated ? 'py-8' : 'pb-8 pt-24' }} lg:px-10">
        @if ($showPortalOverview)
            <section class="space-y-2">
                <h1 class="portal-title text-4xl tracking-tight lg:text-5xl">
                    @if (!empty($authStatus['user']['name']))
                        Hi {{ $authStatus['user']['name'] }}
                    @else
                        {{ $titles[$page] ?? 'Auth Portal' }}
                    @endif
                </h1>
                <p class="portal-copy">{{ $descriptions[$page] ?? $descriptions['status'] }}</p>
            </section>
        @endif

        @if (!empty($portalContext['application_name']) && !$showPortalOverview)
            @php
                $providerLogo = match ($portalContext['consumer'] ?? null) {
                    'cloud' => 'rsl-cloud-light.svg',
                    'backstage' => 'backstage-light.svg',
                    'greenroom' => 'greenroom-light.svg',
                    'guestlist' => 'guestlist.svg',
                    'musicteacher' => 'musicteacher.svg',
                    default => null,
                };
            @endphp
            <div class="space-y-3">
                @if ($providerLogo)
                    <h1 class="application-logo application-logo--{{ str_replace([' ', '.'], '', strtolower($portalContext['application_name'])) }} portal-provider-logo mx-auto w-full">
                        <img src="{{ asset('images/app-logos/'.$providerLogo) }}" alt="{{ $portalContext['application_name'] }} logo">
                    </h1>
                @else
                    <h1 class="portal-heading text-center text-2xl lg:text-3xl">{{ $portalContext['application_name'] }}</h1>
                @endif
                @if ($showsAuthOptions)
                    <p class="portal-copy text-center" style="font-weight: 600; font-size: 1em;">Sign in or register to continue to {{ ($portalContext['consumer'] ?? null) === 'musicteacher' ? 'MusicTeacher.com' : $portalContext['application_name'] }}</p>
                @endif
            </div>
        @endif

        @if (session('portal.notice'))
            <div class="rounded-xl border border-[#cbe7cf] bg-[#eff9f1] px-5 py-4 text-sm text-[#2f5f37]">
                {{ session('portal.notice') }}
            </div>
        @endif

        @if (session('portal.error'))
            <div class="rounded-xl border border-[#edd7b5] bg-[#fff7e8] px-5 py-4 text-sm text-[#8a6130]">
                {{ session('portal.error') }}
                @include('portal.partials.help-support')
            </div>
        @endif

        @if ($showPortalOverview)
            <section class="space-y-4" aria-labelledby="applications-heading">
                <h2 id="applications-heading" class="portal-heading text-2xl">Your applications</h2>
                <div class="grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                    @foreach ($applications as $application)
                        <a class="portal-card rounded-xl border p-6 transition hover:border-[#3da7c7] {{ empty($application['base_url']) ? 'pointer-events-none opacity-70' : '' }}" @if(!empty($application['base_url'])) href="{{ $application['base_url'] }}" target="_blank" rel="noopener noreferrer" @endif>
                            @php($logoKey = strtolower(str_replace([' ', '.'], ['', ''], $application['label'])))
                            <div class="application-logo application-logo--{{ $logoKey }}"><img src="{{ asset('images/app-logos/'.match($logoKey) { 'cloud' => 'rsl-cloud-light.svg', 'backstage' => 'backstage-light.svg', 'greenroom' => 'greenroom-light.svg', 'guestlist' => 'guestlist.svg', default => 'musicteacher.svg' }) }}" alt="{{ $application['label'] }} logo"></div>
                            <h3 class="portal-heading mt-5 text-2xl">{{ $application['label'] }}</h3>
                            <p class="portal-copy mt-5">{{ $application['description'] }}</p>
                            <span class="mt-6 inline-flex font-semibold text-[#3da7c7]">{{ empty($application['base_url']) ? 'Coming soon' : 'Open application →' }}</span>
                        </a>
                    @endforeach
                </div>
            </section>

            @if ($authStatus['user']['is_admin'] ?? false)
                <section class="space-y-4 border-t border-[var(--portal-divider)] pt-8" aria-labelledby="management-heading">
                    <div>
                        <h2 id="management-heading" class="portal-heading text-2xl">Management</h2>
                        <p class="portal-copy mt-2">Manage portal users and operational services.</p>
                    </div>
                    <div class="grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                        <a class="portal-card rounded-xl border p-6 transition hover:border-[#3da7c7]" href="{{ route('portal.admin.users') }}">
                            <h3 class="portal-heading text-2xl">User management</h3>
                            <p class="portal-copy mt-3">Search accounts and manage access.</p>
                            <span class="mt-6 inline-flex font-semibold text-[#3da7c7]">Manage users <span class="ml-3" aria-hidden="true">→</span></span>
                        </a>
                        <a class="portal-card rounded-xl border p-6 transition hover:border-[#3da7c7]" href="{{ route('portal.admin.email-tracking') }}">
                            <h3 class="portal-heading text-2xl">Email tracking</h3>
                            <p class="portal-copy mt-3">Review SES deliverability, engagement and message status.</p>
                            <span class="mt-6 inline-flex font-semibold text-[#3da7c7]">View email tracking <span class="ml-3" aria-hidden="true">→</span></span>
                        </a>
                    </div>
                </section>
            @endif
        @else
            <section class="mx-auto w-full">
                @if (in_array($page, ['login', 'register'], true))
                    @include('portal.partials.auth-options')
                @else
                    <div class="portal-card rounded-xl border p-6 shadow-[0_1px_3px_rgba(0,0,0,0.04)]">
                    @if ($page === 'challenge')
                        @include('portal.partials.challenge')
                    @elseif ($page === 'confirm-registration')
                        <form class="space-y-4" method="POST" action="{{ route('portal.register.confirm.store') }}">
                            @csrf
                            @include('portal.partials.context-fields', ['portalContext' => $portalContext])
                            <h2 class="portal-heading text-2xl">Confirm Account</h2>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Username</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="text" name="username" value="{{ $defaultUsername }}" placeholder="Username">
                                @error('username')<p class="mt-2 text-sm text-[#b56f2f]">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Email</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="email" name="email" value="{{ $defaultEmail }}" placeholder="Email">
                            </div>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Confirmation code</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="text" name="code" value="{{ old('code') }}" placeholder="Confirmation code">
                                @error('code')<p class="mt-2 text-sm text-[#b56f2f]">{{ $message }}</p>@enderror
                            </div>
                            <button class="inline-flex w-full items-center justify-center rounded-xl bg-[#3da7c7] px-5 py-3 text-base font-semibold text-white transition hover:bg-[#3094b2]" type="submit">
                                Confirm account
                            </button>
                            <a class="inline-flex items-center gap-2 text-sm font-semibold text-[#3da7c7] transition hover:text-[#2b8ca8]" href="{{ route('portal.register', array_filter($portalContext)) }}">
                                <span aria-hidden="true">←</span>
                                Back to register
                            </a>
                        </form>
                        <form class="mt-4" method="POST" action="{{ route('portal.register.resend') }}">
                            @csrf
                            @include('portal.partials.context-fields', ['portalContext' => $portalContext])
                            <input type="hidden" name="username" value="{{ $defaultUsername }}">
                            <input type="hidden" name="email" value="{{ $defaultEmail }}">
                            <button class="portal-secondary-button inline-flex w-full items-center justify-center rounded-xl border px-5 py-3 text-base font-semibold transition" type="submit">
                                Resend confirmation code
                            </button>
                        </form>
                    @elseif ($page === 'forgot-password')
                        <form class="space-y-4" method="POST" action="{{ route('portal.password.forgot.store') }}">
                            @csrf
                            @include('portal.partials.context-fields', ['portalContext' => $portalContext])
                            <h2 class="portal-heading text-2xl">Forgot Password</h2>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Email or username</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="text" name="email" value="{{ $defaultEmail }}" placeholder="Email or username">
                                @error('email')<p class="mt-2 text-sm text-[#b56f2f]">{{ $message }}</p>@enderror
                            </div>
                            <button class="inline-flex w-full items-center justify-center rounded-xl bg-[#3da7c7] px-5 py-3 text-base font-semibold text-white transition hover:bg-[#3094b2]" type="submit">
                                Send reset code
                            </button>
                            <a class="inline-flex items-center gap-2 text-sm font-semibold text-[#3da7c7] transition hover:text-[#2b8ca8]" href="{{ route('portal.login', array_filter($portalContext)) }}">
                                <span aria-hidden="true">←</span>
                                Back to sign in
                            </a>
                        </form>
                    @elseif ($page === 'reset-password')
                        <form data-reset-password data-requirements='@json($resetRequirements)' class="space-y-4" method="POST" action="{{ route('portal.password.reset.store') }}">
                            @csrf
                            @include('portal.partials.context-fields', ['portalContext' => $portalContext])
                            <h2 class="portal-heading text-2xl">Reset Password</h2>
                            <p class="portal-copy text-sm">Choose a strong password that meets all the requirements below.</p>
                            <ul class="password-requirements" data-password-requirements aria-label="New password requirements">
                                @foreach (['minimum_length' => 'At least '.$resetRequirements['minimum_length'].' characters', 'uppercase' => 'An uppercase letter', 'lowercase' => 'A lowercase letter', 'numbers' => 'A number', 'symbols' => 'A symbol'] as $key => $label)
                                    @if ($resetRequirements[$key])<li data-requirement="{{ $key }}"><span aria-hidden="true">○</span><span>{{ $label }}</span></li>@endif
                                @endforeach
                            </ul>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Email or username</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="text" name="email" value="{{ $defaultEmail }}" placeholder="Email or username" required>
                                @error('email')<p class="mt-2 text-sm text-[#b56f2f]">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Reset code</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="text" name="code" value="{{ $resetInput['code'] ?? old('code') }}" placeholder="Reset code" required>
                                @error('code')<p class="mt-2 text-sm text-[#b56f2f]">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">New password</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="password" name="password" value="{{ $resetInput['password'] ?? '' }}" placeholder="New password" autocomplete="new-password" required maxlength="256" minlength="{{ $resetRequirements['minimum_length'] }}">
                                @error('password')<p class="mt-2 text-sm text-[#b56f2f]" role="alert">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="portal-label mb-2 block text-sm font-semibold uppercase tracking-[0.14em]">Confirm new password</label>
                                <input class="portal-input w-full rounded-xl border px-4 py-3 text-base outline-none focus:border-[#3da7c7]" type="password" name="password_confirmation" value="{{ $resetInput['password_confirmation'] ?? '' }}" placeholder="Confirm new password" autocomplete="new-password" required maxlength="256">
                            </div>
                            <p class="portal-copy text-sm" data-password-match aria-live="polite"></p>
                            <button class="inline-flex w-full items-center justify-center rounded-xl bg-[#3da7c7] px-5 py-3 text-base font-semibold text-white transition hover:bg-[#3094b2]" type="submit">
                                Update password
                            </button>
                            <a class="inline-flex items-center gap-2 text-sm font-semibold text-[#3da7c7] transition hover:text-[#2b8ca8]" href="{{ route('portal.password.forgot', array_filter($portalContext)) }}">
                                <span aria-hidden="true">←</span>
                                Back to reset request
                            </a>
                        </form>
                    @endif
                    </div>
                @endif
            </section>
        @endif
    </main>
@endsection

@if ($page === 'reset-password')
    @vite('resources/js/app.js')
@endif
