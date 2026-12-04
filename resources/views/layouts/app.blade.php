<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ config('app.name') }}</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
        <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
        <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
        <script>
            (() => {
                const storageKey = 'portal-theme';
                const savedTheme = localStorage.getItem(storageKey);
                const preferredTheme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                document.documentElement.dataset.theme = savedTheme ?? preferredTheme;
            })();
        </script>
        @vite(['resources/css/app.css'])
    </head>
    @php
        $sessionUser = $authStatus['user'] ?? null;
        $displayName = $sessionUser['name'] ?? null;
        $displayRole = $sessionUser['user_role'] ?? null;
        $email = strtolower(trim((string) ($sessionUser['email'] ?? '')));
        $gravatarUrl = $email !== '' ? 'https://www.gravatar.com/avatar/'.md5($email).'?d=404&s=96' : null;
        $footerLogo = file_get_contents(resource_path('assets/next-gen-logo-small.svg'));
        $initials = collect(explode(' ', (string) $displayName))
            ->filter()
            ->map(fn ($part) => strtoupper(substr($part, 0, 1)))
            ->take(2)
            ->implode('');
        $initials = $initials !== '' ? $initials : 'AU';
    @endphp
    <body class="portal-body min-h-screen antialiased">
        <div class="flex min-h-screen flex-col">
            @if ($sessionUser)
                <header class="portal-header relative z-30 flex h-16 items-center justify-between gap-4 border-b px-5 lg:px-8">
                    <details class="relative z-40 ml-auto"><summary class="flex cursor-pointer list-none items-center gap-3">
                        <div class="portal-avatar relative flex h-11 w-11 items-center justify-center overflow-hidden rounded-full text-sm font-bold">
                            @if ($gravatarUrl)
                                <img
                                    alt="{{ $displayName ?: 'User avatar' }}"
                                    class="h-full w-full object-cover"
                                    src="{{ $gravatarUrl }}"
                                    onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
                                >
                            @endif
                            <span class="absolute inset-0 {{ $gravatarUrl ? 'hidden' : 'flex' }} items-center justify-center">{{ $initials }}</span>
                        </div>
                        <div class="hidden text-sm lg:block">
                            <div class="portal-header-title font-semibold">{{ $displayName ?: 'Authenticated user' }}</div>
                            <div class="portal-header-subtitle">{{ $displayRole ?: 'Signed in' }}</div>
                        </div>
                    </summary><div class="portal-card absolute right-0 z-50 mt-3 w-52 rounded-xl border p-3 shadow-lg"><button aria-label="Toggle dark mode" class="theme-toggle flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left font-semibold" type="button"><span class="theme-toggle__icon" aria-hidden="true"></span><span class="theme-toggle__label">Dark mode</span></button><a class="block w-full rounded-lg px-3 py-2 font-semibold" href="{{ route('portal.profile') }}">Edit profile</a><a class="block w-full rounded-lg px-3 py-2 font-semibold" href="{{ route('portal.logout') }}">Sign out</a></div></details>
                </header>
            @endif

            <div class="relative {{ $sessionUser ? 'flex-1' : 'flex flex-1 items-center' }}">
                @unless ($sessionUser)
                    <div class="absolute right-5 top-5 z-10 lg:right-8 lg:top-8">
                        <button
                            aria-label="Toggle dark mode"
                            class="theme-toggle inline-flex items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold transition"
                            type="button"
                        >
                            <span class="theme-toggle__icon" aria-hidden="true"></span>
                            <span class="theme-toggle__label">Dark mode</span>
                        </button>
                    </div>
                @endunless
                @yield('content')
            </div>

            @if (config('sso.help_url'))
                <a class="portal-help-button" href="{{ config('sso.help_url') }}" target="_blank" rel="noopener noreferrer" aria-label="Open help guide (opens in a new tab)">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 0 1 5 .5c0 1.5-2.5 2-2.5 3.5M12 16h.01"/></svg>
                    <span>Help</span>
                </a>
            @endif

            @if (config('sso.staging'))
                <div class="portal-staging-badge" aria-label="Staging environment">staging</div>
            @endif

            <footer class="flex flex-col items-center justify-center gap-4 px-6 pb-8 pt-4 text-center lg:pb-10">
                <div aria-label="Next Gen Backstage" class="portal-footer-logo h-auto w-[132px] opacity-90">
                    {!! $footerLogo !!}
                </div>

                <div class="portal-copy portal-footer-copy">
                    <p>RSL Group is a trading name of RSL Group Holdings Ltd, registered in England and Wales, company number 16056184. Registered office: Harlequin House, 7 High Street, Teddington, London, England, TW11 8EE.</p>
                    @if (config('sso.privacy_policy_url') || config('sso.terms_url'))
                        <nav aria-label="Legal" class="mt-2 flex flex-wrap justify-center gap-x-3 gap-y-1">
                            @if (config('sso.privacy_policy_url'))
                                <a class="underline underline-offset-2" href="{{ config('sso.privacy_policy_url') }}" target="_blank" rel="noopener noreferrer">Privacy Policy</a>
                            @endif
                            @if (config('sso.terms_url'))
                                <a class="underline underline-offset-2" href="{{ config('sso.terms_url') }}" target="_blank" rel="noopener noreferrer">Terms and Conditions</a>
                            @endif
                        </nav>
                    @endif
                </div>
            </footer>
        </div>
        <script>
            (() => {
                const storageKey = 'portal-theme';
                const root = document.documentElement;
                const buttons = document.querySelectorAll('.theme-toggle');

                const applyTheme = (theme) => {
                    root.dataset.theme = theme;
                    localStorage.setItem(storageKey, theme);

                    buttons.forEach((button) => {
                        button.setAttribute('aria-pressed', String(theme === 'dark'));
                        const label = button.querySelector('.theme-toggle__label');
                        if (label) label.textContent = theme === 'dark' ? 'Light mode' : 'Dark mode';
                    });
                };

                buttons.forEach((button) => {
                    button.addEventListener('click', () => {
                        applyTheme(root.dataset.theme === 'dark' ? 'light' : 'dark');
                    });
                });

                applyTheme(root.dataset.theme === 'dark' ? 'dark' : 'light');
            })();
        </script>
        <script>
            (() => {
                const authOptions = document.querySelector('[data-auth-options]');

                if (!authOptions) {
                    return;
                }

                const mobileQuery = window.matchMedia('(max-width: 767px)');
                const tabs = [...authOptions.querySelectorAll('[data-auth-tab]')];
                const panels = [...authOptions.querySelectorAll('[data-auth-panel]')];

                const selectPanel = (name, updateUrl = false) => {
                    authOptions.dataset.activePanel = name;

                    tabs.forEach((tab) => {
                        const isActive = tab.dataset.authTab === name;
                        tab.setAttribute('aria-selected', String(isActive));
                        tab.tabIndex = isActive ? 0 : -1;
                    });

                    panels.forEach((panel) => {
                        const isActive = panel.dataset.authPanel === name;
                        panel.hidden = mobileQuery.matches && !isActive;

                        if (mobileQuery.matches) {
                            panel.setAttribute('aria-hidden', String(!isActive));
                        } else {
                            panel.removeAttribute('aria-hidden');
                        }
                    });

                    if (updateUrl) {
                        const activeTab = tabs.find((tab) => tab.dataset.authTab === name);

                        if (activeTab?.dataset.url) {
                            window.history.replaceState({}, '', activeTab.dataset.url);
                        }
                    }
                };

                tabs.forEach((tab, index) => {
                    tab.addEventListener('click', () => selectPanel(tab.dataset.authTab, true));
                    tab.addEventListener('keydown', (event) => {
                        if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) {
                            return;
                        }

                        event.preventDefault();
                        const direction = event.key === 'ArrowRight' ? 1 : -1;
                        const nextTab = tabs[(index + direction + tabs.length) % tabs.length];
                        selectPanel(nextTab.dataset.authTab, true);
                        nextTab.focus();
                    });
                });

                mobileQuery.addEventListener('change', () => selectPanel(authOptions.dataset.activePanel));
                selectPanel(authOptions.dataset.activePanel);
            })();
        </script>
    </body>
</html>
