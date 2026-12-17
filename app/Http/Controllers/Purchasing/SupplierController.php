<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Supplier;
use App\Services\Purchasing\SupplierPayableLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function index(Request $request, SupplierPayableLedger $payables): View
    {
        $filters = $request->validate([
            'supplier' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:all,active,inactive'],
        ]);
        $search = trim($filters['search'] ?? '');

        $suppliers = Supplier::query()
            ->withCount('purchaseOrders')
            ->with(['purchaseOrders' => fn (HasMany $orders) => $orders->latest('id')->limit(5)])
            ->when(isset($filters['supplier']), fn (Builder $query) => $query->whereKey($filters['supplier']))
            ->when(isset($filters['status']) && $filters['status'] !== 'all', fn (Builder $query) => $query->where('is_active', $filters['status'] === 'active'))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('name', 'like', '%'.$search.'%')->orWhere('supplier_code', 'like', '%'.$search.'%')
                ->orWhere('contact_person', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('phone', 'like', '%'.$search.'%')))
            ->orderBy('name')->paginate(20)->withQueryString();
        $supplierBalances = $payables->supplierBalances($suppliers->getCollection()->modelKeys());

        return view('purchasing.suppliers.index', [
            'suppliers' => $suppliers,
            'supplierBalances' => $supplierBalances,
            'search' => $search,
            'status' => $filters['status'] ?? 'all',
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $canManageTaxSettings = $request->user()->hasPermission('settings.manage');
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
            'tax_id' => ['nullable', 'string', 'max:80'],
            'vat_registered' => [Rule::prohibitedIf(! $canManageTaxSettings), 'sometimes', 'boolean'],
            'default_tax_classification' => [Rule::prohibitedIf(! $canManageTaxSettings), 'sometimes', 'string', 'in:standard_vat,zero_rated,vat_exempt,non_vat'],
            'default_pricing_mode' => [Rule::prohibitedIf(! $canManageTaxSettings), 'sometimes', 'string', 'in:inclusive,exclusive'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:3650'],
        ]);
        $validated += ['vat_registered' => $validated['vat_registered'] ?? false, 'default_tax_classification' => $validated['default_tax_classification'] ?? 'non_vat', 'default_pricing_mode' => $validated['default_pricing_mode'] ?? 'exclusive'];
        $this->assertSupplierTaxClassification($validated);

        $supplier = DB::transaction(function () use ($validated, $request): Supplier {
            $duplicate = Supplier::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
                ->lockForUpdate()->first();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'name' => 'A supplier with this name already exists. Use the existing supplier record.',
                ]);
            }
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

            return $supplier;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $supplier->id,
                'name' => $supplier->name,
                'supplier_code' => $supplier->supplier_code,
                'vat_registered' => $supplier->vat_registered,
                'default_tax_classification' => $supplier->default_tax_classification,
                'default_pricing_mode' => $supplier->default_pricing_mode,
            ], 201);
        }

        return redirect()
            ->route('purchasing.suppliers.index')
            ->with('status', 'Supplier added.');
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $canManageTaxSettings = $request->user()->hasPermission('settings.manage');
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
            'tax_id' => ['nullable', 'string', 'max:80'],
            'vat_registered' => [Rule::prohibitedIf(! $canManageTaxSettings), 'sometimes', 'boolean'],
            'default_tax_classification' => [Rule::prohibitedIf(! $canManageTaxSettings), 'sometimes', 'string', 'in:standard_vat,zero_rated,vat_exempt,non_vat'],
            'default_pricing_mode' => [Rule::prohibitedIf(! $canManageTaxSettings), 'sometimes', 'string', 'in:inclusive,exclusive'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'is_active' => ['required', 'boolean'],
        ]);
        if (! $canManageTaxSettings) {
            unset($validated['vat_registered'], $validated['default_tax_classification'], $validated['default_pricing_mode']);
        }
        $supplierTaxSettings = $validated + [
            'vat_registered' => $validated['vat_registered'] ?? $supplier->vat_registered,
            'default_tax_classification' => $validated['default_tax_classification'] ?? $supplier->default_tax_classification,
        ];
        $this->assertSupplierTaxClassification($supplierTaxSettings);
        DB::transaction(function () use ($validated, $request, $supplier): void {
            $duplicate = Supplier::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
                ->where('id', '<>', $supplier->id)->lockForUpdate()->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['name' => 'A supplier with this name already exists.']);
            }
            if (array_key_exists('tax_id', $validated)) {
                $supplier->tax_id = $validated['tax_id'];
            }
            if (array_key_exists('vat_registered', $validated)) {
                $supplier->vat_registered = $validated['vat_registered'];
                $supplier->default_tax_classification = $validated['default_tax_classification'];
                $supplier->default_pricing_mode = $validated['default_pricing_mode'];
            }
            $supplier->update($validated);
            $supplier->save();
            ActivityLog::query()->create([
                'user_id' => $request->user()->id, 'action' => 'purchasing.supplier_updated',
                'subject_type' => Supplier::class, 'subject_id' => $supplier->id,
                'details' => ['supplier_code' => $supplier->supplier_code],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->route('purchasing.suppliers.index')->with('status', 'Supplier updated.');
    }

    public function edit(Supplier $supplier): View
    {
        return view('purchasing.suppliers.form', compact('supplier'));
    }

    public function create(): View
    {
        return view('purchasing.suppliers.form', ['supplier' => null]);
    }

    private function assertSupplierTaxClassification(array $validated): void
    {
        if (! $validated['vat_registered'] && in_array($validated['default_tax_classification'], ['standard_vat', 'zero_rated'], true)) {
            throw ValidationException::withMessages([
                'default_tax_classification' => 'Only a VAT-registered supplier can use standard VAT or zero-rated classification.',
            ]);
        }
    }
}
