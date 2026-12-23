<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · {{ $companyProfile['company_name'] }} UBMS</title>
    <link rel="stylesheet" href="{{ asset('css/ubms.css').'?v='.filemtime(public_path('css/ubms.css')) }}">
    <script defer src="{{ asset('js/workspace.js').'?v='.filemtime(public_path('js/workspace.js')) }}"></script>
</head>
<body class="app-page">
    <div class="app-frame">
        <x-sidebar :company-profile="$companyProfile" />
        <button class="sidebar-backdrop" type="button" aria-label="Close navigation"></button>

        <div class="main-column">
            <header class="topbar">
                <button class="mobile-menu" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar">☰</button>
                <div class="topbar-context">
                    <span class="topbar-company">{{ $companyProfile['company_name'] }}</span>
                    <span class="topbar-context-divider" aria-hidden="true">/</span>
                    <strong>@yield('title', 'Dashboard')</strong>
                </div>
                <div class="topbar-right">
                    @unless (request()->routeIs('dashboard'))
                        <span class="date-label">{{ now()->format('D, M j, Y') }}</span>
                    @endunless
                    <div class="notification-center" data-notification-center data-notifications-url="{{ route('notifications.index') }}" data-read-all-url="{{ route('notifications.read-all') }}">
                        <button class="notification-bell" type="button" data-notifications-toggle aria-expanded="false" aria-controls="notification-panel" aria-label="Notifications">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" /></svg>
                            <span class="notification-count" data-notification-count hidden>0</span>
                        </button>
                        <section class="notification-panel" id="notification-panel" data-notification-panel aria-label="Notifications" hidden>
                            <header class="notification-panel-header"><div><span class="panel-kicker">UPDATES</span><h2>Notifications</h2></div><button class="notification-mark-all" type="button" data-notifications-read-all>Mark all as read</button></header>
                            <nav class="notification-filters" aria-label="Notification filters">
                                <button type="button" data-notification-filter="all" aria-pressed="true">All</button>
                                <button type="button" data-notification-filter="unread" aria-pressed="false">Unread</button>
                                <button type="button" data-notification-filter="alerts" aria-pressed="false">Alerts</button>
                            </nav>
                            <div class="notification-list" data-notification-list aria-live="polite"><p class="notification-empty">Loading notifications…</p></div>
                        </section>
                    </div>
                    <span class="topbar-user">{{ auth()->user()->name }}</span>
                    <span class="avatar avatar-small">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                </div>
            </header>

            <main class="page-content {{ request()->routeIs('services.*') ? 'service-page' : '' }}">
                @yield('content')
            </main>
        </div>
    </div>
</body>
</html>
