<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(['supplier' => ['nullable', 'integer', 'min:1']]);

        return view('purchasing.suppliers.index', [
            'suppliers' => Supplier::query()->when(isset($filters['supplier']), fn ($query) => $query->whereKey($filters['supplier']))
                ->orderBy('name')->paginate(20)->withQueryString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
            'tax_id' => ['nullable', 'string', 'max:80'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:3650'],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            $supplier = Supplier::query()->create($validated + [
                'supplier_code' => 'SUP-'.Str::upper((string) Str::ulid()),
                'is_active' => true,
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'purchasing.supplier_created',
                'subject_type' => Supplier::class,
                'subject_id' => $supplier->id,
                'details' => ['supplier_code' => $supplier->supplier_code],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()
            ->route('purchasing.suppliers.index')
            ->with('status', 'Supplier added.');
    }
}
