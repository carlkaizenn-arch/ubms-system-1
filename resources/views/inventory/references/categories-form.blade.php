@extends('layouts.app')

@section('title', $category ? 'Edit category' : 'Add category')

@section('content')
    <section class="warehouse-page">
        <nav class="warehouse-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('inventory.products.index') }}">Inventory</a><span aria-hidden="true">/</span><a href="{{ route('inventory.categories.index') }}">Categories</a><span aria-hidden="true">/</span><span>{{ $category ? 'Edit' : 'Add' }}</span></nav>
        <section class="page-heading"><div><p class="eyebrow">INVENTORY · PRODUCT CLASSIFICATION</p><h1>{{ $category ? 'Edit category' : 'Add category' }}</h1><p>Maintain the shared product category catalog.</p></div><a class="button button-secondary" href="{{ route('inventory.categories.index') }}">Back to categories</a></section>
        @if ($errors->any())<div class="notice notice-error" role="alert"><span class="notice-title">Please review the category details.</span><span>{{ $errors->first() }}</span></div>@endif
        <section class="panel warehouse-form-panel">
            <form method="POST" action="{{ $category ? route('inventory.categories.update', $category) : route('inventory.categories.store') }}" class="product-form warehouse-form">
                @csrf
                @if ($category) @method('PUT') @endif
                <div class="form-grid">
                    <label>Category name<input name="name" value="{{ old('name', $category?->name) }}" maxlength="255" required></label>
                    <label class="warehouse-wide-field">Description <span class="optional">(optional)</span><textarea name="description" rows="4" maxlength="2000">{{ old('description', $category?->description) }}</textarea></label>
                </div>
                <div class="warehouse-form-actions"><button class="button button-primary" type="submit">{{ $category ? 'Save changes' : 'Create category' }}</button><a class="button button-secondary" href="{{ route('inventory.categories.index') }}">Cancel</a></div>
            </form>
        </section>
    </section>
@endsection
