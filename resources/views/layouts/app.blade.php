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
