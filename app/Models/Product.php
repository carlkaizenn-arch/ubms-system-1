<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'category_id',
    'brand_id',
    'unit_id',
    'sku',
    'barcode',
    'name',
    'specifications',
    'description',
    'image_path',
    'purchase_price',
    'purchase_tax_classification',
    'purchase_tax_rate',
    'purchase_price_includes_tax',
    'selling_price',
    'stock_on_hand',
    'reorder_level',
    'tracks_inventory',
    'is_active',
    'requires_serial_number',
    'warranty_period_months',
])]
class Product extends Model
{
    protected function casts(): array
    {
        return [
            'purchase_price' => 'decimal:2',
            'purchase_tax_rate' => 'decimal:2',
            'purchase_price_includes_tax' => 'boolean',
            'selling_price' => 'decimal:2',
            'stock_on_hand' => 'decimal:3',
            'reorder_level' => 'decimal:3',
            'tracks_inventory' => 'boolean',
            'is_active' => 'boolean',
            'requires_serial_number' => 'boolean',
        ];
    }

    public function imageUrl(): ?string
    {
        if ($this->image_path === null) {
            return null;
        }

        $diskName = (string) config('filesystems.product_image_disk', 'public');
        $disk = Storage::disk($diskName);

        if ($diskName === 'supabase') {
            return $disk->temporaryUrl($this->image_path, now()->addMinutes(10));
        }

        return $disk->url($this->image_path);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function inventoryBalances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class);
    }

    public function installedUnits(): HasMany
    {
        return $this->hasMany(ServiceJobInstalledUnit::class);
    }
}
