@extends('layouts.app')

@section('title', 'Service catalog')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">SERVICE CONFIGURATION</p>
            <h1>Service catalog</h1>
            <p>Manage job types, service categories, offerings, pricing methods, and availability.</p>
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
        <h2>Add service offering</h2>
        <form method="POST" action="{{ route('services.catalog.store') }}" class="service-form-grid service-catalog-form">
            @csrf
            <label class="form-field"><span>Service code</span><input name="service_code" value="{{ old('service_code') }}" maxlength="60" required></label>
            <label class="form-field"><span>Job type</span><input name="job_type" list="service-job-types" value="{{ old('job_type', 'repair') }}" maxlength="80" placeholder="Repair, installation, printing" required></label>
            <label class="form-field"><span>Service category</span><input name="category" value="{{ old('category') }}" maxlength="80" placeholder="Enter a category" required></label>
            <label class="form-field"><span>Specific service</span><input name="name" value="{{ old('name') }}" maxlength="255" placeholder="Enter an offering" required></label>
            <label class="form-field"><span>Pricing method</span>
                <select name="pricing_method" required>
                    <option value="fixed" @selected(old('pricing_method', 'fixed') === 'fixed')>Fixed</option>
                    <option value="per_piece" @selected(old('pricing_method') === 'per_piece')>Per piece</option>
                    <option value="per_page" @selected(old('pricing_method') === 'per_page')>Per page</option>
                    <option value="measurement" @selected(old('pricing_method') === 'measurement')>By measurement</option>
                    <option value="custom" @selected(old('pricing_method') === 'custom')>Custom agreed price</option>
                </select>
            </label>
            <label class="form-field"><span>Default rate (₱)</span><input name="default_price" type="number" min="0" max="999999999999.99" step="0.01" value="{{ old('default_price', '0.00') }}" required></label>
            <label class="form-field"><span>Estimated minutes</span><input name="estimated_minutes" type="number" min="1" max="10080" value="{{ old('estimated_minutes') }}"></label>
            <label class="form-field service-full-field"><span>Description</span><textarea name="description" rows="2" maxlength="2000">{{ old('description') }}</textarea></label>
            <input type="hidden" name="is_active" value="1">
            <button class="button button-primary" type="submit">Add service</button>
        </form>
    </section>

    <datalist id="service-job-types">
        @foreach ($jobTypes as $type)
            <option value="{{ $type }}"></option>
        @endforeach
    </datalist>

    <section class="panel inventory-panel">
        <form class="inventory-filters" method="GET" action="{{ route('services.catalog.index') }}">
            <label class="search-control"><span aria-hidden="true">⌕</span><input type="search" name="search" value="{{ $search }}" placeholder="Search category, name, or code"></label>
            <select name="job_type" aria-label="Filter by job type">
                <option value="all">All job types</option>
                @foreach ($jobTypes as $type)
                    <option value="{{ $type }}" @selected($jobType === $type)>{{ str($type)->replace('_', ' ')->title() }}</option>
                @endforeach
            </select>
            <button class="button button-secondary" type="submit">Apply</button>
        </form>
        <div class="table-scroll">
            <table class="data-table service-catalog-table">
                <thead><tr><th>Code / service</th><th>Category</th><th>Type</th><th>Pricing</th><th>Default rate</th><th>Duration</th><th>Availability</th><th>Update</th></tr></thead>
                <tbody>
                    @forelse ($services as $service)
                        <tr>
                            <td>
                                <form id="service-catalog-{{ $service->id }}" method="POST" action="{{ route('services.catalog.update', $service) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="service_code" value="{{ $service->service_code }}">
                                    <label class="form-field"><span class="sr-only">Description</span><textarea name="description" rows="2" maxlength="2000">{{ $service->description }}</textarea></label>
                                </form>
                                <label class="form-field"><span class="sr-only">Service name</span><input form="service-catalog-{{ $service->id }}" name="name" value="{{ $service->name }}" maxlength="255" required></label>
                                <small>{{ $service->service_code }}</small>
                            </td>
                            <td><input form="service-catalog-{{ $service->id }}" name="category" value="{{ $service->category }}" maxlength="80" required></td>
                            <td>
                                <input form="service-catalog-{{ $service->id }}" name="job_type" list="service-job-types" value="{{ $service->job_type }}" maxlength="80" required>
                            </td>
                            <td>
                                <select form="service-catalog-{{ $service->id }}" name="pricing_method" required>
                                    @foreach (['fixed' => 'Fixed', 'per_piece' => 'Per piece', 'per_page' => 'Per page', 'measurement' => 'By measurement', 'custom' => 'Custom agreed'] as $value => $label)
                                        <option value="{{ $value }}" @selected($service->pricing_method === $value)>{{ $label }}</option>
                                    @endforeach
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
                        <tr><td class="table-empty" colspan="8">No services match this filter.</td></tr>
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
