<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceJob;
use App\Models\ServiceJobInstalledUnit;
use App\Models\ServiceJobLine;
use App\Models\ServicePartUsed;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ServiceJobBillingService
{
    public function __construct(
        private VatCalculator $vatCalculator,
        private StockLedger $stockLedger,
        private QuantityPrecision $quantityPrecision,
    ) {}

    public function createOrder(
        ServiceJob $serviceJob,
        User $cashier,
        string $ipAddress,
        ?string $userAgent,
    ): Sale {
        return DB::transaction(function () use ($serviceJob, $cashier, $ipAddress, $userAgent): Sale {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $sale = $job->sale_id === null
                ? null
                : Sale::query()->lockForUpdate()->findOrFail($job->sale_id);
            $saleForJob = Sale::query()
                ->where('service_job_id', $job->id)
                ->lockForUpdate()
                ->first();

            if ($sale !== null && $saleForJob !== null && $sale->id !== $saleForJob->id) {
                throw ValidationException::withMessages([
                    'order' => 'This service job is linked to conflicting sales orders.',
                ]);
            }

            $sale ??= $saleForJob;

            if ($sale !== null) {
                if ($sale->service_job_id !== null && $sale->service_job_id !== $job->id) {
                    throw ValidationException::withMessages([
                        'order' => 'The linked sale belongs to a different service job.',
                    ]);
                }

                if ($sale->service_job_id === null) {
                    $sale->service_job_id = $job->id;
                    $sale->save();
                }

                if ($job->sale_id === null) {
                    $job->sale_id = $sale->id;
                    $job->save();
                }

                return $sale;
            }

            if (! in_array($job->status, ['service_finished', 'awaiting_payment', 'completed'], true)) {
                throw ValidationException::withMessages([
                    'order' => $job->job_type === 'installation'
                        ? 'Only finished installations can have a sales order.'
                        : 'Only finished repairs can have a sales order.',
                ]);
            }

            $parts = ServicePartUsed::query()
                ->where('service_job_id', $job->id)
                ->whereNull('removed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $serviceLines = ServiceJobLine::query()
                ->where('service_job_id', $job->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $productIds = $parts->pluck('product_id')->unique()->values();
            $products = Product::query()
                ->whereKey($productIds)
                ->with('unit:id,name,abbreviation')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages([
                    'order' => 'A part on this service job is no longer available.',
                ]);
            }

            $sourceLocationIds = $parts
                ->whereNull('inventory_movement_id')
                ->pluck('warehouse_location_id');

            if ($parts->whereNull('inventory_movement_id')->contains(fn (ServicePartUsed $part): bool => $part->warehouse_location_id === null)) {
                throw ValidationException::withMessages([
                    'order' => 'Choose a source location for every recorded part before completing this repair.',
                ]);
            }

            $stockLocations = WarehouseLocation::query()
                ->whereKey($sourceLocationIds)
                ->whereIn('location_type', [
                    WarehouseLocation::TYPE_WAREHOUSE,
                    WarehouseLocation::TYPE_STORE,
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($stockLocations->count() !== $sourceLocationIds->unique()->count()) {
                throw ValidationException::withMessages([
                    'order' => 'A recorded part does not have a valid source location.',
                ]);
            }

            /** @var list<array{part: ServicePartUsed, product: Product, location: WarehouseLocation|null, quantity_milli_units: int, unit_price_cents: int, unit_cost_cents: int, line_total_cents: int}> $lines */
            $lines = [];
            $grossTotalCents = 0;
            $servicePriceCents = $serviceLines->isEmpty()
                ? (int) round((float) $job->service_price * 100)
                : (int) $serviceLines->sum(fn (ServiceJobLine $line): int => (int) round((float) $line->line_amount * 100));
            $serviceDiscountCents = $serviceLines->isEmpty()
                ? (int) round((float) $job->service_discount * 100)
                : (int) $serviceLines->sum(fn (ServiceJobLine $line): int => (int) round((float) $line->discount_amount * 100));
            $additionalChargeCents = (int) round((float) $job->additional_charge_amount * 100);

            if ($serviceDiscountCents > $servicePriceCents) {
                throw ValidationException::withMessages([
                    'service_discount' => 'The service discount cannot exceed the service charge.',
                ]);
            }

            if ($job->job_type === 'installation'
                && ! $parts->contains(fn (ServicePartUsed $part): bool => $part->usage_type === 'installed_product')) {
                throw ValidationException::withMessages([
                    'order' => 'Record at least one product to install before creating the sales order.',
                ]);
            }

            if ($servicePriceCents > 0) {
                $grossTotalCents += $servicePriceCents - $serviceDiscountCents;
            }

            $grossTotalCents += $additionalChargeCents;

            foreach ($parts as $part) {
                $product = $products->get($part->product_id);

                if (! $product instanceof Product) {
                    throw ValidationException::withMessages([
                        'order' => 'A part on this service job is no longer available.',
                    ]);
                }

                $quantityMilliUnits = (int) round((float) $part->quantity * 1000);
                $this->quantityPrecision->assertValid(
                    $product->unit->abbreviation,
                    $quantityMilliUnits / 1000,
                    'quantity',
                );
                $unitPriceCents = (int) round((float) $product->selling_price * 100);
                $unitCostCents = (int) round((float) $part->unit_cost * 100);
                $lineTotalCents = (int) round($quantityMilliUnits * $unitPriceCents / 1000);
                $grossTotalCents += $lineTotalCents;

                $lines[] = [
                    'part' => $part,
                    'product' => $product,
                    'location' => $part->inventory_movement_id === null
                        ? $stockLocations->get($part->warehouse_location_id)
                        : null,
                    'quantity_milli_units' => $quantityMilliUnits,
                    'unit_price_cents' => $unitPriceCents,
                    'unit_cost_cents' => $unitCostCents,
                    'line_total_cents' => $lineTotalCents,
                ];
            }

            if ($grossTotalCents <= 0) {
                throw ValidationException::withMessages([
                    'order' => 'The service job must have a positive billable total.',
                ]);
            }

            ['subtotal_cents' => $subtotalCents, 'tax_cents' => $taxCents] =
                $this->vatCalculator->splitInclusiveAmount($grossTotalCents);

            $saleNotes = ['Service job '.$job->job_number];
            foreach (array_filter([
                $job->reported_problem,
                $job->requested_service,
                $job->service_notes,
                $job->customer_signoff_notes,
            ]) as $serviceNote) {
                $saleNotes[] = $serviceNote;
            }
            foreach ($lines as $line) {
                if (trim((string) $line['part']->notes) !== '') {
                    $saleNotes[] = $line['product']->name.': '.$line['part']->notes;
                }
            }

            $sale = Sale::query()->create([
                'sale_number' => 'PENDING-'.Str::ulid(),
                'customer_id' => $job->customer_id,
                'service_job_id' => $job->id,
                'cashier_id' => $cashier->id,
                'status' => 'pending_payment',
                'subtotal' => $subtotalCents / 100,
                'discount_amount' => $serviceDiscountCents / 100,
                'tax_amount' => $taxCents / 100,
                'total' => $grossTotalCents / 100,
                'tendered_amount' => 0,
                'change_amount' => 0,
                'payment_status' => 'unpaid',
                'notes' => implode(PHP_EOL, $saleNotes),
            ]);
            $sale->sale_number = 'SVC-'.now()->format('Ymd').'-'.str_pad((string) $sale->id, 8, '0', STR_PAD_LEFT);
            $sale->save();

            if ($serviceLines->isNotEmpty()) {
                foreach ($serviceLines as $serviceLine) {
                    $description = $serviceLine->service_name;
                    if ($serviceLine->width !== null && $serviceLine->height !== null) {
                        $description .= ' · '.$serviceLine->width.' × '.$serviceLine->height.' m';
                    }

                    SaleItem::query()->create([
                        'sale_id' => $sale->id,
                        'item_type' => 'service',
                        'service_id' => $serviceLine->service_id,
                        'description' => $description,
                        'quantity' => $serviceLine->quantity,
                        'unit_price' => $serviceLine->quantity > 0
                            ? round((float) $serviceLine->line_amount / (float) $serviceLine->quantity, 2)
                            : $serviceLine->line_amount,
                        'unit_cost' => 0,
                        'discount_amount' => $serviceLine->discount_amount,
                        'line_total' => $serviceLine->line_total,
                    ]);
                }
            } elseif ($servicePriceCents > 0 || $serviceDiscountCents > 0) {
                SaleItem::query()->create([
                    'sale_id' => $sale->id,
                    'item_type' => 'service',
                    'service_id' => $job->service_id,
                    'description' => ($job->job_type === 'installation' ? 'Installation labor - ' : 'Service fee - ')
                        .$job->job_number,
                    'quantity' => 1,
                    'unit_price' => $servicePriceCents / 100,
                    'unit_cost' => 0,
                    'discount_amount' => $serviceDiscountCents / 100,
                    'line_total' => ($servicePriceCents - $serviceDiscountCents) / 100,
                ]);
            }

            if ($additionalChargeCents > 0) {
                SaleItem::query()->create([
                    'sale_id' => $sale->id,
                    'item_type' => 'service',
                    'service_id' => $job->service_id,
                    'description' => $job->additional_charge_description ?: 'Additional service charge - '.$job->job_number,
                    'quantity' => 1,
                    'unit_price' => $additionalChargeCents / 100,
                    'unit_cost' => 0,
                    'discount_amount' => 0,
                    'line_total' => $additionalChargeCents / 100,
                ]);
            }

            foreach ($lines as $line) {
                $part = $line['part'];
                $product = $line['product'];
                $location = $line['location'];

                SaleItem::query()->create([
                    'sale_id' => $sale->id,
                    'item_type' => 'product',
                    'product_id' => $product->id,
                    'description' => match ($part->usage_type) {
                        'installed_product' => 'Installed product - '.$product->name,
                        'material' => 'Installation material - '.$product->name,
                        default => $product->name,
                    },
                    'quantity' => $line['quantity_milli_units'] / 1000,
                    'unit_price' => $line['unit_price_cents'] / 100,
                    'unit_cost' => $line['unit_cost_cents'] / 100,
                    'discount_amount' => 0,
                    'line_total' => $line['line_total_cents'] / 100,
                ]);

                if ($part->inventory_movement_id !== null) {
                    continue;
                }

                if (! $location instanceof WarehouseLocation) {
                    throw ValidationException::withMessages([
                        'order' => 'A recorded part does not have a valid source location.',
                    ]);
                }

                $movement = $this->stockLedger->change(
                    $product,
                    $location,
                    -$line['quantity_milli_units'],
                    match ($job->job_type) {
                        'installation' => $part->usage_type === 'installed_product'
                            ? 'installation_product'
                            : 'installation_material',
                        default => 'service_part',
                    },
                    $cashier,
                    'Parts issued for service job '.$job->job_number.'.',
                    Sale::class,
                    $sale->id,
                    fromLocation: $location,
                    unitCost: $line['unit_cost_cents'] / 100,
                    serviceJobId: $job->id,
                );
                $part->inventory_movement_id = $movement->id;
                $part->save();
            }

            if ($job->job_type === 'installation') {
                $warrantyStartDate = $job->completed_at
                    ->setTimezone((string) config('app.business_timezone'))
                    ->toDateString();

                foreach ($lines as $line) {
                    $part = $line['part'];
                    $product = $line['product'];
                    if ($part->usage_type !== 'installed_product' || ! $product->requires_serial_number) {
                        continue;
                    }

                    $serialNumbers = $part->serial_numbers ?? [];
                    if ($line['quantity_milli_units'] % 1000 !== 0
                        || count($serialNumbers) !== intdiv($line['quantity_milli_units'], 1000)
                        || count(array_unique($serialNumbers)) !== count($serialNumbers)) {
                        throw ValidationException::withMessages([
                            'serial_numbers' => 'Each serialized product requires one unique serial number per installed unit.',
                        ]);
                    }

                    if (ServiceJobInstalledUnit::query()
                        ->whereIn('serial_number', $serialNumbers)
                        ->lockForUpdate()
                        ->exists()) {
                        throw ValidationException::withMessages([
                            'serial_numbers' => 'One or more serial numbers are already linked to another installation.',
                        ]);
                    }

                    foreach ($serialNumbers as $serialNumber) {
                        ServiceJobInstalledUnit::query()->create([
                            'service_job_id' => $job->id,
                            'service_part_used_id' => $part->id,
                            'product_id' => $product->id,
                            'customer_id' => $job->customer_id,
                            'serial_number' => $serialNumber,
                            'warranty_started_at' => $warrantyStartDate,
                            'warranty_period_months' => $product->warranty_period_months,
                        ]);
                    }
                }
            }

            $job->sale_id = $sale->id;
            $job->payment_status = 'unpaid';
            $job->save();

            ActivityLog::query()->create([
                'user_id' => $cashier->id,
                'action' => 'sales.order_created',
                'subject_type' => Sale::class,
                'subject_id' => $sale->id,
                'details' => [
                    'sale_number' => $sale->sale_number,
                    'service_job_id' => $job->id,
                    'service_job_number' => $job->job_number,
                    'total' => $sale->total,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            return $sale;
        });
    }
}
