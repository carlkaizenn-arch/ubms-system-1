@php
    $linkClass = $nested ? 'side-sublink' : 'side-link';
    $labelClass = $nested ? 'finance-subnav-label' : 'side-link-label';
    $iconClass = $nested ? 'finance-subnav-icon' : 'nav-icon';
@endphp

@if ($item['route'])
    <a @class([$linkClass, 'is-active' => $item['selected']]) href="{{ route($item['route'], $item['query']) }}" title="{{ $item['label'] }}" @if ($item['selected']) aria-current="page" @endif>
        <x-sidebar-icon :icon="$item['icon']" :class="$iconClass" />
        <span class="{{ $labelClass }}">{{ $item['label'] }}</span>
    </a>
@else
    <span class="{{ $linkClass }} sidebar-unavailable" aria-disabled="true" title="{{ $item['label'] }}">
        <x-sidebar-icon :icon="$item['icon']" :class="$iconClass" />
        <span class="{{ $labelClass }}">{{ $item['label'] }} <small>Unavailable</small></span>
    </span>
@endif
