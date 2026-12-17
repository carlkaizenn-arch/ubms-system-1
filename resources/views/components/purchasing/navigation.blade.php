@props(['active'])

<nav class="purchasing-local-nav" aria-label="Purchasing pages">
    <a href="{{ route('purchasing.orders.index') }}" @class(['is-active' => $active === 'management']) @if ($active === 'management') aria-current="page" @endif>
        <span>01</span> Purchase Management
    </a>
    <a href="{{ route('purchasing.suppliers.index') }}" @class(['is-active' => $active === 'suppliers']) @if ($active === 'suppliers') aria-current="page" @endif>
        <span>02</span> Suppliers
    </a>
    <a href="{{ route('purchasing.history.index') }}" @class(['is-active' => $active === 'history']) @if ($active === 'history') aria-current="page" @endif>
        <span>03</span> Purchase History
    </a>
</nav>
