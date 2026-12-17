@props(['icon'])

<span {{ $attributes }} aria-hidden="true">
    @if (in_array($icon, ['book', 'calendar', 'warehouse'], true))
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round">
            @if ($icon === 'book')
                <path d="M5 4h13a1 1 0 0 1 1 1v15H6a2 2 0 0 1 0-4h13M5 4a1 1 0 0 0-1 1v13M8 7h7m-7 4h7"/>
            @elseif ($icon === 'warehouse')
                <path d="m3 10 9-6 9 6v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/><path d="M3 10h18M7 14h3v3H7zm7 0h3v3h-3z"/>
            @else
                <rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2m3 0h2"/>
            @endif
        </svg>
    @else
        {{ $icon }}
    @endif
</span>
