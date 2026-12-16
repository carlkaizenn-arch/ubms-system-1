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
        <aside class="sidebar" id="sidebar">
            <a class="brand-lockup sidebar-brand" href="{{ route('dashboard') }}">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 32 32" fill="none"><path d="M3 5h4l3.2 15.1a2 2 0 0 0 2 1.6h12.7a2 2 0 0 0 1.9-1.4L30 10H9" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="13" cy="27" r="2" fill="currentColor"/><circle cx="24" cy="27" r="2" fill="currentColor"/></svg>
                </span>
                <span><strong>{{ $companyProfile['company_name'] }}</strong><small>UBMS · v1.0</small></span>
            </a>
            <div class="sidebar-caption">WORKSPACE</div>
            <nav class="side-nav" aria-label="Main navigation">
                <a class="side-link {{ request()->routeIs('dashboard') ? 'is-active' : '' }}" href="{{ route('dashboard') }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">▦</span><span class="side-link-label">Dashboard</span></a>
                @if (auth()->user()->hasPermission('inventory.view'))
                    <details class="finance-nav-group inventory-nav-group" @if (request()->routeIs('inventory.*')) open @endif>
                        <summary class="side-link {{ request()->routeIs('inventory.*') ? 'is-active' : '' }}">
                            <span class="nav-icon" aria-hidden="true">⬡</span><span class="side-link-label">Inventory</span><span class="finance-nav-chevron" aria-hidden="true"></span>
                        </summary>
                        <nav class="finance-subnav" aria-label="Inventory navigation">
                            <a class="side-sublink {{ request()->routeIs('inventory.products.*') ? 'is-active' : '' }}" href="{{ route('inventory.products.index') }}" @if (request()->routeIs('inventory.products.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">▦</span><span class="finance-subnav-label">Products</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.categories.*') ? 'is-active' : '' }}" href="{{ route('inventory.categories.index') }}" @if (request()->routeIs('inventory.categories.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">▤</span><span class="finance-subnav-label">Categories</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.units.*') ? 'is-active' : '' }}" href="{{ route('inventory.units.index') }}" @if (request()->routeIs('inventory.units.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">↔</span><span class="finance-subnav-label">Units of Measurement</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.warehouses.*') ? 'is-active' : '' }}" href="{{ route('inventory.warehouses.index') }}" @if (request()->routeIs('inventory.warehouses.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">▥</span><span class="finance-subnav-label">Warehouses</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.warehouse-inventory.*') ? 'is-active' : '' }}" href="{{ route('inventory.warehouse-inventory.index') }}" @if (request()->routeIs('inventory.warehouse-inventory.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">▣</span><span class="finance-subnav-label">Warehouse Inventory</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.store-inventory.*') ? 'is-active' : '' }}" href="{{ route('inventory.store-inventory.index') }}" @if (request()->routeIs('inventory.store-inventory.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">⌂</span><span class="finance-subnav-label">Store Inventory</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.transfers.*') ? 'is-active' : '' }}" href="{{ route('inventory.transfers.index') }}" @if (request()->routeIs('inventory.transfers.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">⇄</span><span class="finance-subnav-label">Stock Transfers</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.adjustments.*') ? 'is-active' : '' }}" href="{{ route('inventory.adjustments.index') }}" @if (request()->routeIs('inventory.adjustments.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">±</span><span class="finance-subnav-label">Stock Adjustments</span></a>
                            <a class="side-sublink {{ request()->routeIs('inventory.movements.*') ? 'is-active' : '' }}" href="{{ route('inventory.movements.index') }}" @if (request()->routeIs('inventory.movements.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">↕</span><span class="finance-subnav-label">Stock Movement History</span></a>
                        </nav>
                    </details>
                @endif
                @if (auth()->user()->hasPermission('purchasing.view'))
                    <a class="side-link {{ request()->routeIs('purchasing.*') ? 'is-active' : '' }}" href="{{ route('purchasing.orders.index') }}" @if (request()->routeIs('purchasing.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">▣</span><span class="side-link-label">Purchasing</span></a>
                @endif
                @if (auth()->user()->hasPermission('sales.view'))
                    <a class="side-link {{ request()->routeIs('sales.*') ? 'is-active' : '' }}" href="{{ route('sales.index') }}" @if (request()->routeIs('sales.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">🛒</span><span class="side-link-label">Sales &amp; POS</span></a>
                @endif
                @if (auth()->user()->hasPermission('services.view'))
                    <a class="side-link {{ request()->routeIs('services.*') ? 'is-active' : '' }}" href="{{ route('services.index') }}" @if (request()->routeIs('services.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">⚙</span><span class="side-link-label">Service jobs</span></a>
                @endif
                @if (auth()->user()->hasPermission('customers.manage') && auth()->user()->hasPermission('users.manage'))
                    <a class="side-link {{ request()->routeIs('customers.*') ? 'is-active' : '' }}" href="{{ route('customers.index') }}" @if (request()->routeIs('customers.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">♧</span><span class="side-link-label">Customers</span></a>
                @endif
                @if (auth()->user()->hasPermission('employees.view'))
                    <a class="side-link {{ request()->routeIs('employees.*') ? 'is-active' : '' }}" href="{{ route('employees.index') }}" @if (request()->routeIs('employees.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">♙</span><span class="side-link-label">Employees &amp; HR</span></a>
                @endif
                @if (auth()->user()->hasPermission('attendance.view'))
                    <a class="side-link {{ request()->routeIs('attendance.*') ? 'is-active' : '' }}" href="{{ route('attendance.index') }}" @if (request()->routeIs('attendance.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">◷</span><span class="side-link-label">Attendance</span></a>
                @endif
                @if (auth()->user()->hasPermission('payroll.view'))
                    <a class="side-link {{ request()->routeIs('payroll.*') ? 'is-active' : '' }}" href="{{ route('payroll.index') }}" @if (request()->routeIs('payroll.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">₱</span><span class="side-link-label">Payroll</span></a>
                @endif
                @if (auth()->user()->hasPermission('leave.request') || auth()->user()->hasPermission('leave.manage') || auth()->user()->managedEmployees()->exists())
                    <a class="side-link {{ request()->routeIs('leave.*') ? 'is-active' : '' }}" href="{{ route('leave.index') }}" @if (request()->routeIs('leave.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">▣</span><span class="side-link-label">Leave</span></a>
                @endif
                @if (auth()->user()->hasPermission('reports.view'))
                    <a class="side-link {{ request()->routeIs('reports.*') ? 'is-active' : '' }}" href="{{ route('reports.sales') }}" @if (request()->routeIs('reports.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">▤</span><span class="side-link-label">Sales report</span></a>
                @endif
                @if (auth()->user()->hasPermission('finance.view'))
                    <details class="finance-nav-group" @if (request()->routeIs('finance.*')) open @endif>
                        <summary class="side-link {{ request()->routeIs('finance.*') ? 'is-active' : '' }}">
                            <span class="nav-icon" aria-hidden="true">₱</span><span class="side-link-label">Finance</span><span class="finance-nav-chevron" aria-hidden="true"></span>
                        </summary>
                        <nav class="finance-subnav" aria-label="Finance navigation">
                            <a class="side-sublink {{ request()->routeIs('finance.overview') ? 'is-active' : '' }}" href="{{ route('finance.overview') }}" @if (request()->routeIs('finance.overview')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">◈</span><span class="finance-subnav-label">Overview</span></a>
                            <a class="side-sublink {{ request()->routeIs('finance.sales-revenue') ? 'is-active' : '' }}" href="{{ route('finance.sales-revenue') }}" @if (request()->routeIs('finance.sales-revenue')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">↗</span><span class="finance-subnav-label">Sales Revenue</span></a>
                            <a class="side-sublink {{ request()->routeIs('finance.purchases-payables') ? 'is-active' : '' }}" href="{{ route('finance.purchases-payables') }}" @if (request()->routeIs('finance.purchases-payables')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">▤</span><span class="finance-subnav-label">Purchases &amp; Supplier Payables</span></a>
                            <a class="side-sublink {{ request()->routeIs('finance.expenses*') ? 'is-active' : '' }}" href="{{ route('finance.expenses') }}" @if (request()->routeIs('finance.expenses*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">−</span><span class="finance-subnav-label">Expenses</span></a>
                            @if (auth()->user()->hasPermission('cash_advances.view'))
                                <a class="side-sublink {{ request()->routeIs('finance.cash-advances.*') ? 'is-active' : '' }}" href="{{ route('finance.cash-advances.index') }}" @if (request()->routeIs('finance.cash-advances.*')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">↔</span><span class="finance-subnav-label">Cash Advances</span></a>
                            @endif
                            <a class="side-sublink {{ request()->routeIs('finance.refunds') ? 'is-active' : '' }}" href="{{ route('finance.refunds') }}" @if (request()->routeIs('finance.refunds')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">↩</span><span class="finance-subnav-label">Refunds</span></a>
                            <a class="side-sublink {{ request()->routeIs('finance.payments') ? 'is-active' : '' }}" href="{{ route('finance.payments') }}" @if (request()->routeIs('finance.payments')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">⇄</span><span class="finance-subnav-label">Payments</span></a>
                            <a class="side-sublink {{ request()->routeIs('finance.reports') ? 'is-active' : '' }}" href="{{ route('finance.reports') }}" @if (request()->routeIs('finance.reports')) aria-current="page" @endif><span class="finance-subnav-icon" aria-hidden="true">▥</span><span class="finance-subnav-label">Reports</span></a>
                        </nav>
                    </details>
                @endif
                @if (app(\App\Services\Analytics\PredictionReader::class)->modules(auth()->user()) !== [])
                    <a class="side-link {{ request()->routeIs('analytics.*') ? 'is-active' : '' }}" href="{{ route('analytics.index') }}" @if (request()->routeIs('analytics.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">↗</span><span class="side-link-label">Predictive Analytics</span></a>
                @endif
                @if (auth()->user()->hasPermission('users.manage'))
                    <a class="side-link {{ request()->routeIs('admin.users.*') ? 'is-active' : '' }}" href="{{ route('admin.users.index') }}" @if (request()->routeIs('admin.users.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">♙</span><span class="side-link-label">User administration</span></a>
                @endif
                @if (auth()->user()->hasPermission('settings.manage'))
                    <a class="side-link {{ request()->routeIs('admin.settings.*') ? 'is-active' : '' }}" href="{{ route('admin.settings.index') }}" @if (request()->routeIs('admin.settings.*')) aria-current="page" @endif><span class="nav-icon" aria-hidden="true">⚙</span><span class="side-link-label">System settings</span></a>
                @endif
            </nav>
            <div class="sidebar-bottom">
                <div class="account-chip">
                    <span class="avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                    <span class="account-meta"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->roles->first()?->label ?? 'User' }}</small></span>
                    <span class="online-dot" title="Signed in"></span>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="side-link logout-link" type="submit"><span class="nav-icon" aria-hidden="true">↪</span><span class="side-link-label">Sign out</span></button>
                </form>
                <small class="sidebar-version">High-End Retail © {{ now()->year }}</small>
            </div>
        </aside>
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
    <script>
        const menuButton = document.querySelector('.mobile-menu');
        const sidebar = document.querySelector('.sidebar');
        const sidebarBackdrop = document.querySelector('.sidebar-backdrop');

        const mobileNavigation = window.matchMedia('(max-width: 760px)');
        const setSidebarOpen = (open) => {
            sidebar.classList.toggle('is-open', open);
            menuButton.setAttribute('aria-expanded', String(open));
            menuButton.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
        };

        menuButton.addEventListener('click', () => setSidebarOpen(!sidebar.classList.contains('is-open')));
        sidebarBackdrop.addEventListener('click', () => {
            setSidebarOpen(false);
            menuButton.focus();
        });

        mobileNavigation.addEventListener('change', () => setSidebarOpen(false));
        sidebar.querySelectorAll('.side-link').forEach((link) => {
            link.title = link.querySelector('.side-link-label').textContent;
        });
        sidebar.querySelectorAll('summary').forEach((summary) => {
            summary.addEventListener('click', (event) => {
                if (!mobileNavigation.matches && !sidebar.classList.contains('is-open')) {
                    event.preventDefault();
                    setSidebarOpen(true);
                    summary.parentElement.open = true;
                }
            });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && sidebar.classList.contains('is-open')) {
                setSidebarOpen(false);
                menuButton.focus();
            }
        });
    </script>
</body>
</html>
