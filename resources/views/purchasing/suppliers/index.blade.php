@extends('layouts.app')

@section('title', 'Suppliers')

@section('content')
    <section class="purchasing-page" data-panel-region="purchasing-suppliers">
        <p role="status" data-panel-status hidden></p>
        <dialog class="panel panel-dialog" data-panel-loader aria-label="Supplier form"><div data-panel-content></div><p role="alert" data-panel-error hidden></p><button class="button button-secondary" type="button" data-panel-close>Close</button></dialog>
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('purchasing.orders.index') }}">Purchasing</a><span aria-hidden="true">/</span><span>Suppliers</span></nav>
        <x-purchasing.navigation active="suppliers" />
        <section class="page-heading"><div><p class="eyebrow">SUPPLY PARTNERS</p><h1>Suppliers</h1><p>Maintain vendor contacts, payment terms, balances, and purchase history.</p></div><div class="page-heading-actions">@if (auth()->user()->hasPermission('purchasing.manage'))<a class="button button-primary" data-panel-load href="{{ route('purchasing.suppliers.create') }}">＋ Add supplier</a>@endif</div></section>
        @if (session('status'))<div class="notice notice-success" role="status">{{ session('status') }}</div>@endif
        <section class="panel inventory-panel">
            <form class="inventory-filters purchasing-filters" method="GET" action="{{ route('purchasing.suppliers.index') }}">
                <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search supplier, code, contact, email, or phone"></label>
                <select name="status" aria-label="Filter supplier status"><option value="all" @selected($status === 'all')>All suppliers</option><option value="active" @selected($status === 'active')>Active</option><option value="inactive" @selected($status === 'inactive')>Inactive</option></select>
                <button class="button button-secondary" type="submit">Search</button>
                @if ($search !== '' || $status !== 'all')<a class="filter-reset" href="{{ route('purchasing.suppliers.index') }}">Reset</a>@endif
            </form>
            <div class="table-scroll"><table class="data-table supplier-table"><thead><tr><th>Supplier</th><th>Contact</th><th>Payment terms</th><th>Purchase orders</th><th>Outstanding balance</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                @forelse ($suppliers as $supplier)
                    @php($balance = ($supplierBalances[$supplier->id] ?? 0) / 100)
                    <tr><td><strong>{{ $supplier->name }}</strong><small>{{ $supplier->supplier_code }} · {{ $supplier->email ?? 'No email' }}</small></td><td>{{ $supplier->contact_person ?? '—' }}<small>{{ $supplier->phone ?? 'No phone' }}</small></td><td>{{ $supplier->payment_terms_days }} days</td><td>{{ number_format($supplier->purchase_orders_count) }}</td><td>₱{{ number_format(abs($balance), 2) }}<small>{{ $balance < 0 ? 'Supplier credit' : 'Outstanding payable' }}</small></td><td><span class="status-badge {{ $supplier->is_active ? 'status-active' : 'status-inactive' }}">{{ $supplier->is_active ? 'Active' : 'Inactive' }}</span></td><td><div class="inventory-actions"><button class="table-action" type="button" data-panel-open="supplier-preview-{{ $supplier->id }}">Quick view</button>@if (auth()->user()->hasPermission('purchasing.manage'))<a class="table-action" data-panel-load href="{{ route('purchasing.suppliers.edit', $supplier) }}">Edit</a>@endif</div></td></tr>
                @empty<tr><td class="table-empty" colspan="7">No suppliers match these filters.</td></tr>@endforelse
            </tbody></table></div>
            @foreach ($suppliers as $supplier)
                @php($balance = ($supplierBalances[$supplier->id] ?? 0) / 100)
                <dialog class="panel panel-dialog purchasing-preview-dialog" id="supplier-preview-{{ $supplier->id }}"><div class="panel-heading"><div><span class="panel-kicker">SUPPLIER PROFILE</span><h2>{{ $supplier->name }}</h2></div><button class="button button-secondary" type="button" data-panel-close>Close</button></div><dl class="movement-detail-grid"><div><dt>Supplier code</dt><dd>{{ $supplier->supplier_code }}</dd></div><div><dt>Contact</dt><dd>{{ $supplier->contact_person ?? '—' }}</dd></div><div><dt>Email / phone</dt><dd>{{ $supplier->email ?? '—' }} · {{ $supplier->phone ?? '—' }}</dd></div><div><dt>Payment terms</dt><dd>{{ $supplier->payment_terms_days }} days</dd></div><div><dt>{{ $balance < 0 ? 'Supplier credit' : 'Outstanding payable' }}</dt><dd>₱{{ number_format(abs($balance), 2) }}</dd></div><div><dt>Address</dt><dd>{{ $supplier->address ?? '—' }}</dd></div><div><dt>TIN</dt><dd>{{ $supplier->tax_id ?? '—' }}</dd></div><div><dt>VAT registered</dt><dd>{{ $supplier->vat_registered ? 'Yes' : 'No' }}</dd></div><div><dt>Default tax treatment</dt><dd>{{ str($supplier->default_tax_classification)->replace('_', ' ')->title() }} · {{ $supplier->default_pricing_mode === 'inclusive' ? 'VAT-inclusive' : 'VAT-exclusive' }}</dd></div></dl><h3>Recent purchase orders</h3><ul class="supplier-order-history">@forelse ($supplier->purchaseOrders as $order)<li><a href="{{ route('purchasing.orders.show', $order) }}">{{ $order->order_number }}</a><span>{{ str($order->status)->replace('_', ' ')->title() }} · ₱{{ number_format((float) $order->total, 2) }}</span></li>@empty<li>No purchase history yet.</li>@endforelse</ul></dialog>
            @endforeach
            @if ($suppliers->hasPages())<div class="pagination-wrap">{{ $suppliers->links() }}</div>@endif
        </section>
    </section>
    <x-analytics.module module="purchasing" />
@endsection
