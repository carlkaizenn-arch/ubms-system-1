@extends('layouts.app')

@section('title', 'Units of Measurement')

@section('content')
    <section class="warehouse-page" data-panel-region="units">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Catalog form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Units of Measurement</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · MEASUREMENT</p><h1>Units of Measurement</h1><p>Browse the units used by the shared product catalog.</p></div><div class="page-heading-actions">@if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load href="{{ route('inventory.units.create') }}">＋ Add unit</a>@endif<a class="button button-secondary" href="{{ route('inventory.products.index') }}">Products</a></div></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        <section class="panel inventory-panel">
            <form class="inventory-filters" method="GET" action="{{ route('inventory.units.index') }}"><label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search unit name or abbreviation"></label><button class="button button-secondary" type="submit">Search</button>@if ($search !== '')<a class="filter-reset" href="{{ route('inventory.units.index') }}">Reset</a>@endif</form>
            <div class="table-scroll"><table class="data-table"><thead><tr><th>Unit</th><th>Abbreviation</th><th>Products</th>@if (auth()->user()->hasPermission('inventory.manage'))<th>Actions</th>@endif</tr></thead><tbody>
                @forelse ($units as $unit)<tr><td><strong>{{ $unit->name }}</strong></td><td>{{ $unit->abbreviation }}</td><td>{{ number_format($unit->products_count) }}</td>@if (auth()->user()->hasPermission('inventory.manage'))<td><a class="button button-secondary" data-panel-load href="{{ route('inventory.units.edit', $unit) }}">Edit</a></td>@endif</tr>@empty<tr><td class="table-empty" colspan="{{ auth()->user()->hasPermission('inventory.manage') ? 4 : 3 }}">No units found.</td></tr>@endforelse
            </tbody></table></div>
            @if ($units->hasPages())<div class="pagination-wrap">{{ $units->links() }}</div>@endif
        </section>
    </section>
@endsection
