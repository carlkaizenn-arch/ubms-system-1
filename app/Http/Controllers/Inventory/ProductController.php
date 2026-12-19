<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ServicePartUsed;
use App\Models\Unit;
use App\Models\WarehouseLocation;
use App\Services\Images\ProductImageOptimizer;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class ProductController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'stock' => ['nullable', Rule::in(['all', 'low', 'out'])],
            'category' => ['nullable', 'integer', 'exists:categories,id'],
            'sales_activity' => ['nullable', Rule::in(['no_sales_60d'])],
        ]);
        $search = trim($filters['search'] ?? '');
        $categoryFilter = (string) ($filters['category'] ?? '');
        $salesActivityFilter = $filters['sales_activity'] ?? '';
        $salesWindowEnd = CarbonImmutable::now((string) config('app.business_timezone'))
            ->setTimezone((string) config('app.timezone'));
        $salesWindowStart = $salesWindowEnd->setTimezone((string) config('app.business_timezone'))
            ->subDays(60)->setTimezone((string) config('app.timezone'));

        $products = Product::query()
            ->with(['category', 'brand', 'unit'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('sku', 'like', '%'.$search.'%')
                        ->orWhere('barcode', 'like', '%'.$search.'%');
                });
            })
            ->when(($filters['stock'] ?? 'all') === 'low', function ($query): void {
                $query->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->where('stock_on_hand', '>', 0)
                    ->whereColumn('stock_on_hand', '<=', 'reorder_level');
            })
            ->when(($filters['stock'] ?? 'all') === 'out', function ($query): void {
                $query->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->where('stock_on_hand', '<=', 0);
            })
            ->when($categoryFilter !== '', function ($query) use ($categoryFilter): void {
                $query->where('category_id', $categoryFilter);
            })
            ->when($salesActivityFilter === 'no_sales_60d', function ($query) use ($salesWindowStart, $salesWindowEnd): void {
                $query->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->whereNotExists(function ($salesQuery) use ($salesWindowStart, $salesWindowEnd): void {
                        $salesQuery->selectRaw('1')
                            ->from('sale_items')
                            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                            ->whereColumn('sale_items.product_id', 'products.id')
                            ->where('sale_items.item_type', 'product')
                            ->where('sales.status', 'completed')
                            ->where('sales.completed_at', '>=', $salesWindowStart)
                            ->where('sales.completed_at', '<', $salesWindowEnd);
                    });
            })
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view('inventory.products.index', [
            'products' => $products,
            'search' => $search,
            'stockFilter' => $filters['stock'] ?? 'all',
            'categoryFilter' => $categoryFilter,
            'salesActivityFilter' => $salesActivityFilter,
            'categories' => Category::query()->orderBy('name')->get(),
            'productCount' => Product::query()->count(),
            'lowStockCount' => Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->where('stock_on_hand', '>', 0)
                ->whereColumn('stock_on_hand', '<=', 'reorder_level')
                ->count(),
        ]);
    }

    public function create(): View
    {
        return view('inventory.products.form', $this->formOptions() + ['product' => null]);
    }

    public function store(
        Request $request,
        ProductImageOptimizer $imageOptimizer,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
    ): RedirectResponse {
        $validated = $this->validateProduct($request);
        $initialStock = (float) ($validated['initial_stock'] ?? 0);
        $initialStockLocationId = (int) ($validated['initial_stock_location_id'] ?? 0);
        $quantityPrecision->assertValid(
            Unit::query()->whereKey($validated['unit_id'])->value('abbreviation'),
            $validated['initial_stock'],
            'initial_stock',
        );
        $tracksInventory = (bool) ($validated['tracks_inventory'] ?? false);
        $validated['requires_serial_number'] = (bool) ($validated['requires_serial_number'] ?? false);

        if ($validated['requires_serial_number'] && ! $tracksInventory) {
            throw ValidationException::withMessages([
                'requires_serial_number' => 'Serialized products must track inventory.',
            ]);
        }

        $brandName = $this->normalizeBrandName($validated['brand'] ?? null);
        unset($validated['brand']);
        $imagePath = $this->storeProductImage($validated['image'] ?? null, $imageOptimizer);
        unset($validated['image']);

        if (! $tracksInventory && $initialStock > 0) {
            if ($imagePath !== null) {
                $this->deleteProductImage($imagePath);
            }

            throw ValidationException::withMessages([
                'initial_stock' => 'Initial stock must be zero when inventory tracking is disabled.',
            ]);
        }

        if ($initialStock > 0 && $initialStockLocationId <= 0) {
            throw ValidationException::withMessages([
                'initial_stock_location_id' => 'Choose the warehouse or store for the opening stock.',
            ]);
        }

        if ($initialStockLocationId > 0) {
            $initialStockLocation = WarehouseLocation::query()
                ->whereKey($initialStockLocationId)
                ->whereIn('location_type', [
                    WarehouseLocation::TYPE_WAREHOUSE,
                    WarehouseLocation::TYPE_STORE,
                ])
                ->first();

            if (! $initialStockLocation) {
                throw ValidationException::withMessages([
                    'initial_stock_location_id' => 'Choose a valid warehouse or store for the opening stock.',
                ]);
            }
        }

        if ($imagePath !== null) {
            $validated['image_path'] = $imagePath;
        }

        try {
            $product = DB::transaction(function () use (
                $validated,
                $initialStock,
                $tracksInventory,
                $brandName,
                $request,
                $stockLedger,
                $initialStockLocationId,
            ): Product {
                unset($validated['initial_stock']);
                unset($validated['initial_stock_location_id']);
                $validated['brand_id'] = $this->resolveBrand($brandName)?->id;
                $product = Product::query()->create($validated + [
                    'stock_on_hand' => 0,
                    'tracks_inventory' => $tracksInventory,
                    'is_active' => true,
                ]);

                if ($initialStock > 0) {
                    $location = WarehouseLocation::query()
                        ->whereKey($initialStockLocationId)
                        ->whereIn('location_type', [
                            WarehouseLocation::TYPE_WAREHOUSE,
                            WarehouseLocation::TYPE_STORE,
                        ])
                        ->lockForUpdate()
                        ->firstOrFail();

                    $stockLedger->change(
                        $product,
                        $location,
                        (int) round($initialStock * 1000),
                        'opening_balance',
                        $request->user(),
                        'Opening stock recorded when product was created.',
                        toLocation: $location,
                    );
                }

                ActivityLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'inventory.product_created',
                    'subject_type' => Product::class,
                    'subject_id' => $product->id,
                    'details' => ['sku' => $product->sku, 'initial_stock' => $initialStock],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return $product;
            });
        } catch (Throwable $exception) {
            if ($imagePath !== null) {
                $this->deleteProductImage($imagePath);
            }

            if (! $exception instanceof ValidationException && $exception instanceof QueryException) {
                $this->throwProductDatabaseError($exception);
            }

            if (! $exception instanceof ValidationException
                && $exception instanceof RuntimeException
                && str_contains(strtolower($exception->getMessage()), 'product photo')) {
                throw ValidationException::withMessages([
                    'image' => 'The product photo could not be stored. Check the storage configuration and try again.',
                ]);
            }

            throw $exception;
        }

        return redirect()
            ->route('inventory.products.edit', $product)
            ->with('status', 'Product created.');
    }

    public function edit(Product $product): View
    {
        $product->load(['category', 'brand', 'unit']);

        return view('inventory.products.form', $this->formOptions() + ['product' => $product]);
    }

    public function show(Product $product): View
    {
        $product->load(['category', 'brand', 'unit', 'inventoryBalances.location']);

        return view('inventory.products.show', [
            'product' => $product,
            'stockLocations' => WarehouseLocation::query()
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
                ->orderBy('location_type')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function quickView(Product $product): View
    {
        $product->load([
            'category:id,name',
            'brand:id,name',
            'unit:id,name,abbreviation',
            'inventoryBalances.location:id,code,name,location_type',
        ]);
        $movements = InventoryMovement::query()
            ->where('product_id', $product->id)
            ->with(['fromLocation:id,name', 'toLocation:id,name', 'performedBy:id,name'])
            ->latest('created_at')
            ->latest('id')
            ->limit(8)
            ->get();
        $reservedByLocation = ServicePartUsed::query()
            ->where('product_id', $product->id)
            ->whereNull('inventory_movement_id')
            ->whereNull('removed_at')
            ->selectRaw('warehouse_location_id, SUM(quantity) as reserved_quantity')
            ->groupBy('warehouse_location_id')
            ->pluck('reserved_quantity', 'warehouse_location_id');

        return view('inventory.products.quick-view', [
            'product' => $product,
            'movements' => $movements,
            'reservedByLocation' => $reservedByLocation,
        ]);
    }

    public function update(Request $request, Product $product, ProductImageOptimizer $imageOptimizer): RedirectResponse
    {
        $validated = $this->validateProduct($request, $product);
        unset($validated['initial_stock']);
        $validated['tracks_inventory'] = (bool) ($validated['tracks_inventory'] ?? false);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? false);
        $validated['requires_serial_number'] = (bool) ($validated['requires_serial_number'] ?? false);

        if ($validated['requires_serial_number'] && ! $validated['tracks_inventory']) {
            throw ValidationException::withMessages([
                'requires_serial_number' => 'Serialized products must track inventory.',
            ]);
        }

        $brandName = $this->normalizeBrandName($validated['brand'] ?? null);
        unset($validated['brand']);
        $imagePath = $this->storeProductImage($validated['image'] ?? null, $imageOptimizer);
        unset($validated['image']);

        if ($imagePath !== null) {
            $validated['image_path'] = $imagePath;
        }

        try {
            DB::transaction(function () use ($validated, $product, $brandName, $request): void {
                $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);

                if (! $validated['tracks_inventory'] && (float) $lockedProduct->stock_on_hand > 0) {
                    throw ValidationException::withMessages([
                        'tracks_inventory' => 'Reduce stock to zero before disabling inventory tracking.',
                    ]);
                }

                $validated['brand_id'] = $this->resolveBrand($brandName)?->id;
                $lockedProduct->update($validated);

                ActivityLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'inventory.product_updated',
                    'subject_type' => Product::class,
                    'subject_id' => $lockedProduct->id,
                    'details' => ['sku' => $lockedProduct->sku],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($imagePath !== null) {
                $this->deleteProductImage($imagePath);
            }

            throw $exception;
        }

        if ($imagePath !== null && $product->image_path !== null) {
            $this->deleteProductImage($product->image_path);
        }

        return back()->with('status', 'Product details updated.');
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        $imagePath = $product->image_path;

        DB::transaction(function () use ($product, $request): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);

            if ((float) $lockedProduct->stock_on_hand > 0 || $this->hasTransactionHistory($lockedProduct->id)) {
                throw ValidationException::withMessages([
                    'product' => 'Products with stock or transaction history cannot be deleted. Mark the product unavailable instead.',
                ]);
            }

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'inventory.product_deleted',
                'subject_type' => Product::class,
                'subject_id' => $lockedProduct->id,
                'details' => ['sku' => $lockedProduct->sku],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $lockedProduct->delete();
        });

        if ($imagePath !== null) {
            $this->deleteProductImage($imagePath);
        }

        return redirect()
            ->route('inventory.products.index')
            ->with('status', 'Product deleted.');
    }

    private function validateProduct(Request $request, ?Product $product = null): array
    {
        return $request->validate([
            'sku' => ['required', 'string', 'max:80', Rule::unique('products', 'sku')->ignore($product?->id)],
            'barcode' => ['nullable', 'string', 'max:120', Rule::unique('products', 'barcode')->ignore($product?->id)],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'specifications' => ['nullable', 'string', 'max:5000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'purchase_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'purchase_tax_classification' => [Rule::prohibitedIf(! $request->user()->hasPermission('settings.manage')), 'nullable', Rule::in(['standard_vat', 'zero_rated', 'vat_exempt', 'non_vat'])],
            'purchase_tax_rate' => [Rule::prohibitedIf(! $request->user()->hasPermission('settings.manage')), 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2', 'prohibited_unless:purchase_tax_classification,standard_vat'],
            'purchase_price_includes_tax' => [Rule::prohibitedIf(! $request->user()->hasPermission('settings.manage')), 'nullable', 'boolean'],
            'selling_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'reorder_level' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'extensions:jpg,jpeg,png,webp',
                'dimensions:max_width=2400,max_height=2400',
                'max:2048',
            ],
            'tracks_inventory' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'requires_serial_number' => ['sometimes', 'boolean'],
            'warranty_period_months' => ['nullable', 'integer', 'between:1,1200'],
            'initial_stock' => [$product ? 'nullable' : 'required', 'numeric', 'min:0', 'decimal:0,3'],
            'initial_stock_location_id' => [
                $product ? 'prohibited' : 'nullable',
                'integer',
                'exists:warehouse_locations,id',
            ],
        ]);
    }

    private function normalizeBrandName(?string $brandName): ?string
    {
        $brandName = trim($brandName ?? '');

        return $brandName === '' ? null : $brandName;
    }

    private function resolveBrand(?string $brandName): ?Brand
    {
        if ($brandName === null) {
            return null;
        }

        return Brand::query()->firstOrCreate(
            ['name' => $brandName],
            ['is_active' => true],
        );
    }

    private function storeProductImage(?UploadedFile $image, ProductImageOptimizer $imageOptimizer): ?string
    {
        if ($image === null) {
            return null;
        }

        try {
            $disk = Storage::disk($this->productImageDisk());
            $path = $image->hashName('products');
            $stored = $disk->put($path, $imageOptimizer->optimize($image));

            if (! $stored) {
                throw new RuntimeException('The product photo could not be stored.');
            }

            return $path;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'image' => 'The product photo could not be processed or stored. Check the image format and storage connection, then try again.',
            ]);
        }
    }

    private function deleteProductImage(string $path): void
    {
        Storage::disk($this->productImageDisk())->delete($path);
    }

    private function productImageDisk(): string
    {
        return (string) config('filesystems.product_image_disk', 'public');
    }

    private function hasTransactionHistory(int $productId): bool
    {
        foreach ([
            'inventory_movements',
            'purchase_order_items',
            'purchase_receipt_items',
            'sale_items',
            'service_parts_used',
        ] as $table) {
            if (DB::table($table)->where('product_id', $productId)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function throwProductDatabaseError(QueryException $exception): never
    {
        $errorText = strtolower(
            $exception->getMessage().' '.json_encode($exception->errorInfo ?? []),
        );

        if (str_contains($errorText, '23505')
            || str_contains($errorText, 'duplicate key')
            || str_contains($errorText, 'unique constraint')) {
            if (str_contains($errorText, 'barcode')) {
                throw ValidationException::withMessages([
                    'barcode' => 'This barcode is already used by another product.',
                ]);
            }

            if (str_contains($errorText, 'sku')) {
                throw ValidationException::withMessages([
                    'sku' => 'This SKU is already used by another product.',
                ]);
            }

            throw ValidationException::withMessages([
                'product' => 'A duplicate product value was found. Please verify the SKU and barcode.',
            ]);
        }

        throw ValidationException::withMessages([
            'product' => 'The product could not be saved. Please verify the selected category, brand, unit, and warehouse, then try again.',
        ]);
    }

    /**
     * @return array{categories: Collection, brands: Collection, units: Collection, stockLocations: Collection}
     */
    private function formOptions(): array
    {
        return [
            'categories' => Category::query()->orderBy('name')->get(),
            'brands' => Brand::query()->where('is_active', true)->orderBy('name')->get(),
            'units' => Unit::query()->orderBy('name')->get(),
            'stockLocations' => WarehouseLocation::query()
                ->whereIn('location_type', [WarehouseLocation::TYPE_WAREHOUSE, WarehouseLocation::TYPE_STORE])
                ->orderBy('location_type')
                ->orderBy('name')
                ->get(),
        ];
    }
}
