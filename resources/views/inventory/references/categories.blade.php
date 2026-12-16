@extends('layouts.app')

@section('title', 'Categories')

@section('content')
    <section class="warehouse-page" data-panel-region="categories">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Catalog form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><span>Categories</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · PRODUCT CLASSIFICATION</p><h1>Categories</h1><p>Browse the existing product categories and their catalog usage.</p></div><div class="page-heading-actions">@if (auth()->user()->hasPermission('inventory.manage'))<a class="button button-primary" data-panel-load href="{{ route('inventory.categories.create') }}">＋ Add category</a>@endif<a class="button button-secondary" href="{{ route('inventory.products.index') }}">Products</a></div></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        <section class="panel inventory-panel">
            <form class="inventory-filters" method="GET" action="{{ route('inventory.categories.index') }}"><label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search categories"></label><button class="button button-secondary" type="submit">Search</button>@if ($search !== '')<a class="filter-reset" href="{{ route('inventory.categories.index') }}">Reset</a>@endif</form>
            <div class="table-scroll"><table class="data-table"><thead><tr><th>Category</th><th>Parent category</th><th>Products</th>@if (auth()->user()->hasPermission('inventory.manage'))<th>Actions</th>@endif</tr></thead><tbody>
                @forelse ($categories as $category)<tr><td><strong>{{ $category->name }}</strong></td><td>{{ $category->parent?->name ?? '—' }}</td><td>{{ number_format($category->products_count) }}</td>@if (auth()->user()->hasPermission('inventory.manage'))<td><a class="button button-secondary" data-panel-load href="{{ route('inventory.categories.edit', $category) }}">Edit</a></td>@endif</tr>@empty<tr><td class="table-empty" colspan="{{ auth()->user()->hasPermission('inventory.manage') ? 4 : 3 }}">No categories found.</td></tr>@endforelse
            </tbody></table></div>
            @if ($categories->hasPages())<div class="pagination-wrap">{{ $categories->links() }}</div>@endif
        </section>
    </section>
@endsection
