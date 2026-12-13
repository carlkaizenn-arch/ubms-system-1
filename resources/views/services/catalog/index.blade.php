@extends('layouts.app')

@section('title', 'Service catalog')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">SERVICE CONFIGURATION</p>
            <h1>Service categories &amp; rates</h1>
            <p>Configure repair and installation categories, customer rates, and estimated durations.</p>
        </div>
        <a class="button button-secondary" href="{{ route('services.index') }}">Back to service jobs</a>
    </section>

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Service catalog changes could not be saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="panel form-panel service-catalog-entry">
        <h2>Add service category</h2>
        <form method="POST" action="{{ route('services.catalog.store') }}" class="service-form-grid service-catalog-form">
            @csrf
            <label class="form-field"><span>Service code</span><input name="service_code" value="{{ old('service_code') }}" maxlength="60" required></label>
            <label class="form-field"><span>Service name</span><input name="name" value="{{ old('name') }}" maxlength="255" required></label>
            <label class="form-field"><span>Category</span><input name="category" value="{{ old('category') }}" maxlength="80" placeholder="Solar, TV box, cellphone" required></label>
            <label class="form-field"><span>Job type</span>
                <select name="job_type" required>
                    <option value="repair" @selected(old('job_type', 'repair') === 'repair')>In-store repair</option>
                    <option value="installation" @selected(old('job_type') === 'installation')>Field installation</option>
                </select>
            </label>
            <label class="form-field"><span>Customer rate (₱)</span><input name="default_price" type="number" min="0" max="999999999999.99" step="0.01" value="{{ old('default_price', '0.00') }}" required></label>
            <label class="form-field"><span>Estimated minutes</span><input name="estimated_minutes" type="number" min="1" max="10080" value="{{ old('estimated_minutes') }}"></label>
            <label class="form-field service-full-field"><span>Description</span><textarea name="description" rows="2" maxlength="2000">{{ old('description') }}</textarea></label>
            <input type="hidden" name="is_active" value="1">
            <button class="button button-primary" type="submit">Add service category</button>
        </form>
    </section>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('services.catalog.index') }}">
            <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search category, name, or code"></label>
            <select name="job_type" aria-label="Filter by service type">
                @foreach (['all' => 'All service types', 'repair' => 'In-store repair', 'installation' => 'Field installation'] as $value => $label)
                    <option value="{{ $value }}" @selected($jobType === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="button button-secondary" type="submit">Apply</button>
        </form>
        <div class="table-scroll">
            <table class="data-table service-catalog-table">
                <thead><tr><th>Code / service</th><th>Category</th><th>Type</th><th>Rate</th><th>Duration</th><th>Availability</th><th>Update</th></tr></thead>
                <tbody>
                    @forelse ($services as $service)
                        <tr>
                            <td>
                                <form id="service-catalog-{{ $service->id }}" method="POST" action="{{ route('services.catalog.update', $service) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="service_code" value="{{ $service->service_code }}">
                                    <label class="form-field"><span class="sr-only">Service name</span><input name="name" value="{{ $service->name }}" maxlength="255" required></label>
                                    <label class="form-field"><span class="sr-only">Description</span><textarea name="description" rows="2" maxlength="2000">{{ $service->description }}</textarea></label>
                                </form>
                                <small>{{ $service->service_code }}</small>
                            </td>
                            <td><input form="service-catalog-{{ $service->id }}" name="category" value="{{ $service->category }}" maxlength="80" required></td>
                            <td>
                                <select form="service-catalog-{{ $service->id }}" name="job_type" required>
                                    <option value="repair" @selected($service->job_type === 'repair')>Repair</option>
                                    <option value="installation" @selected($service->job_type === 'installation')>Installation</option>
                                </select>
                            </td>
                            <td><input form="service-catalog-{{ $service->id }}" name="default_price" type="number" min="0" max="999999999999.99" step="0.01" value="{{ $service->default_price }}" required></td>
                            <td><input form="service-catalog-{{ $service->id }}" name="estimated_minutes" type="number" min="1" max="10080" value="{{ $service->estimated_minutes }}"></td>
                            <td>
                                <select form="service-catalog-{{ $service->id }}" name="is_active" required>
                                    <option value="1" @selected($service->is_active)>Active</option>
                                    <option value="0" @selected(! $service->is_active)>Inactive</option>
                                </select>
                            </td>
                            <td><button class="button button-secondary" type="submit" form="service-catalog-{{ $service->id }}">Save</button></td>
                        </tr>
                    @empty
                        <tr><td class="table-empty" colspan="7">No service categories match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($services->hasPages())
            <nav class="pagination-wrap" aria-label="Service catalog pages">
                @if ($services->onFirstPage())
                    <span class="page-button is-muted">Previous</span>
                @else
                    <a class="page-button" href="{{ $services->previousPageUrl() }}">Previous</a>
                @endif
                <span class="page-count">Page {{ $services->currentPage() }} of {{ $services->lastPage() }}</span>
                @if ($services->hasMorePages())
                    <a class="page-button" href="{{ $services->nextPageUrl() }}">Next</a>
                @else
                    <span class="page-button is-muted">Next</span>
                @endif
            </nav>
        @endif
    </section>
@endsection
