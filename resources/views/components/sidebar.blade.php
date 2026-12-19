@props(['companyProfile'])

@php
    $user = auth()->user();
    $sections = app(\App\Support\SidebarNavigation::class)->sections($user, request());
    $groups = collect($sections)->pluck('items')->collapse()->filter(fn ($item) => $item['visibleChildren'] !== []);
    $activeGroup = $groups->first(fn ($item) => in_array(true, array_column($item['visibleChildren'], 'selected'), true))
        ?? $groups->firstWhere('selected', true);
@endphp

<aside class="sidebar" id="sidebar">
    <a class="brand-lockup sidebar-brand" href="{{ route('dashboard') }}">
        @if ($companyProfile['logo_path'])
            <span class="brand-mark sidebar-company-logo"><img src="{{ route('company.logo') }}?v={{ substr(sha1($companyProfile['logo_path']), 0, 10) }}" alt=""></span>
        @else
            <span class="brand-mark" aria-hidden="true">
            <svg viewBox="0 0 32 32" fill="none"><path d="M3 5h4l3.2 15.1a2 2 0 0 0 2 1.6h12.8a2 2 0 0 0 2-1.6L30 10H9" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="13" cy="27" r="2" fill="currentColor"/><circle cx="24" cy="27" r="2" fill="currentColor"/></svg>
            </span>
        @endif
        <span><strong>{{ $companyProfile['company_name'] }}</strong><small>UBMS · v1.0</small></span>
    </a>
    <button class="sidebar-close" type="button" data-sidebar-close aria-label="Close navigation">×</button>
    <nav class="side-nav" aria-label="Main navigation" data-sidebar-user="{{ $user->getKey() }}">
        @foreach ($sections as $key => $section)
            <details class="sidebar-section" data-sidebar-section="{{ $key }}" @if ($section['active']) data-sidebar-active @endif open>
                <summary class="sidebar-caption">
                    {{ $section['label'] }}
                    <span class="sidebar-section-chevron" aria-hidden="true"></span>
                </summary>
                <div class="sidebar-section-items">
                    @foreach ($section['items'] as $item)
                        @if ($item['visibleChildren'] !== [])
                            @php($isActive = ($activeGroup['key'] ?? null) === $item['key'])
                            <details class="finance-nav-group" name="sidebar-submenus" data-sidebar-group="{{ $item['key'] }}" @if ($isActive) data-sidebar-active open @endif>
                                <summary @class(['side-link', 'is-active' => $isActive]) title="{{ $item['label'] }}">
                                    <x-sidebar-icon :icon="$item['icon']" class="nav-icon" />
                                    <span class="side-link-label">{{ $item['label'] }}</span>
                                    <span class="finance-nav-chevron" aria-hidden="true"></span>
                                </summary>
                                <nav class="finance-subnav" aria-label="{{ $item['label'] }} navigation">
                                    @foreach ($item['visibleChildren'] as $child)
                                        @include('components.sidebar-link', ['item' => $child, 'nested' => true])
                                    @endforeach
                                </nav>
                            </details>
                        @else
                            @include('components.sidebar-link', ['item' => $item, 'nested' => false])
                        @endif
                    @endforeach
                </div>
            </details>
        @endforeach
    </nav>
    <div class="sidebar-bottom">
        <div class="account-chip">
            <span class="avatar">{{ strtoupper(substr($user->name, 0, 1)) }}</span>
            <span class="account-meta"><strong>{{ $user->name }}</strong><small>{{ $user->roles->first()?->label ?? 'User' }}</small></span>
            <span class="online-dot" title="Signed in"></span>
        </div>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button class="side-link logout-link" type="submit" title="Sign out"><span class="nav-icon" aria-hidden="true">↪</span><span class="side-link-label">Sign out</span></button>
        </form>
        <small class="sidebar-version">High-End Retail © {{ now()->year }}</small>
    </div>
</aside>
