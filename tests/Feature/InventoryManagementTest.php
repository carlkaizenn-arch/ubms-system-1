<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InventoryManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_product_creation_records_opening_stock_as_a_movement(): void
    {
        $user = $this->userWithRole('administrator');
        $location = WarehouseLocation::query()
            ->where('location_type', WarehouseLocation::TYPE_WAREHOUSE)
            ->firstOrFail();

        $this->actingAs($user)->post(route('inventory.products.store'), [
            'name' => 'USB-C Charger',
            'sku' => 'CHG-001',
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'purchase_price' => '250.00',
            'selling_price' => '450.00',
            'reorder_level' => '4',
            'initial_stock' => '8',
            'initial_stock_location_id' => $location->id,
            'tracks_inventory' => '1',
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'CHG-001')->firstOrFail();

        $this->assertSame('8.000', $product->stock_on_hand);
        $this->assertDatabaseHas('inventory_balances', [
            'location_id' => $location->id,
            'product_id' => $product->id,
            'quantity' => 8,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'movement_type' => 'opening_balance',
            'quantity' => 8,
        ]);
    }

    public function test_product_creation_requires_a_location_for_opening_stock(): void
    {
        $user = $this->userWithRole('administrator');

        $this->from(route('inventory.products.create'))
            ->actingAs($user)
            ->post(route('inventory.products.store'), [
                'name' => 'New Charger',
                'sku' => 'CHG-NO-LOCATION',
                'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
                'purchase_price' => '250.00',
                'selling_price' => '450.00',
                'reorder_level' => '4',
                'initial_stock' => '8',
                'tracks_inventory' => '1',
            ])
            ->assertRedirect(route('inventory.products.create'))
            ->assertSessionHasErrors('initial_stock_location_id');

        $this->assertDatabaseMissing('products', ['sku' => 'CHG-NO-LOCATION']);
    }

    public function test_product_creation_rejects_duplicate_sku_and_barcode_with_field_errors(): void
    {
        $user = $this->userWithRole('administrator');
        $existing = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'DUPLICATE-SKU',
            'barcode' => 'DUPLICATE-BARCODE',
            'name' => 'Existing product',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => 0,
            'reorder_level' => 0,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        $this->from(route('inventory.products.create'))
            ->actingAs($user)
            ->post(route('inventory.products.store'), [
                'name' => 'Duplicate SKU',
                'sku' => $existing->sku,
                'unit_id' => $existing->unit_id,
                'purchase_price' => '100.00',
                'selling_price' => '150.00',
                'reorder_level' => '0',
                'initial_stock' => '0',
                'tracks_inventory' => '1',
            ])
            ->assertRedirect(route('inventory.products.create'))
            ->assertSessionHasErrors([
                'sku' => 'The sku has already been taken.',
            ]);

        $this->from(route('inventory.products.create'))
            ->actingAs($user)
            ->post(route('inventory.products.store'), [
                'name' => 'Duplicate barcode',
                'sku' => 'UNIQUE-SKU',
                'barcode' => $existing->barcode,
                'unit_id' => $existing->unit_id,
                'purchase_price' => '100.00',
                'selling_price' => '150.00',
                'reorder_level' => '0',
                'initial_stock' => '0',
                'tracks_inventory' => '1',
            ])
            ->assertRedirect(route('inventory.products.create'))
            ->assertSessionHasErrors([
                'barcode' => 'The barcode has already been taken.',
            ]);
    }

    public function test_product_form_accepts_typed_brand_specs_and_description(): void
    {
        $user = $this->userWithRole('administrator');

        $this->actingAs($user)
            ->get(route('inventory.products.create'))
            ->assertOk()
            ->assertSee('name="brand" type="text"', false)
            ->assertSee('list="product-brands"', false)
            ->assertSee('name="specifications"', false)
            ->assertSee('name="description"', false);

        $this->actingAs($user)->post(route('inventory.products.store'), [
            'name' => 'Wireless Headphones',
            'brand' => 'Soundwave Audio',
            'specifications' => 'Bluetooth 5.3, 40-hour battery',
            'description' => 'Over-ear wireless headphones',
            'sku' => 'HEADPHONE-001',
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'purchase_price' => '1200.00',
            'selling_price' => '1800.00',
            'reorder_level' => '2',
            'initial_stock' => '0',
            'tracks_inventory' => '1',
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'HEADPHONE-001')->firstOrFail();

        $this->assertSame('Soundwave Audio', $product->brand->name);
        $this->assertSame('Bluetooth 5.3, 40-hour battery', $product->specifications);
        $this->assertSame('Over-ear wireless headphones', $product->description);

        $this->actingAs($user)
            ->put(route('inventory.products.update', $product), [
                'name' => $product->name,
                'brand' => 'Soundwave Audio Plus',
                'specifications' => 'Bluetooth 5.4, 50-hour battery',
                'description' => 'Updated wireless headphones',
                'sku' => $product->sku,
                'unit_id' => $product->unit_id,
                'purchase_price' => '1200.00',
                'selling_price' => '1800.00',
                'reorder_level' => '2',
                'tracks_inventory' => '1',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $product->refresh();
        $this->assertSame('Soundwave Audio Plus', $product->brand->name);
        $this->assertSame('Bluetooth 5.4, 50-hour battery', $product->specifications);
        $this->assertSame('Updated wireless headphones', $product->description);

        $this->actingAs($user)
            ->get(route('inventory.products.show', $product))
            ->assertOk()
            ->assertSee('Bluetooth 5.4, 50-hour battery')
            ->assertSee('Updated wireless headphones')
            ->assertSee('Soundwave Audio Plus');
    }

    public function test_stock_adjustment_is_atomic_and_cannot_create_negative_stock(): void
    {
        $user = $this->userWithRole('administrator');
        $product = $this->productWithStock(2);

        $location = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        $this->actingAs($user)->from(route('inventory.adjustments.create'))
            ->post(route('inventory.adjustments.store'), [
                'location_id' => $location->id,
                'product_id' => $product->id,
                'physical_quantity' => '-1',
                'reason' => 'damaged',
                'notes' => 'Damaged stock',
            ])
            ->assertRedirect(route('inventory.adjustments.create'))
            ->assertSessionHasErrors('physical_quantity');

        $this->assertSame('2.000', $product->fresh()->stock_on_hand);
        $this->assertSame(1, InventoryMovement::query()->count());
    }

    public function test_stock_increase_updates_balance_and_writes_ledger_entry(): void
    {
        $user = $this->userWithRole('administrator');
        $product = $this->productWithStock(2);

        $location = WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->firstOrFail();
        $this->actingAs($user)->post(route('inventory.adjustments.store'), [
            'product_id' => $product->id,
            'location_id' => $location->id,
            'physical_quantity' => '3',
            'reason' => 'physical_count',
            'notes' => 'Cycle count correction',
        ])->assertRedirect();

        $this->assertSame('3.000', $product->fresh()->stock_on_hand);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'movement_type' => 'adjustment',
            'quantity' => 1,
            'previous_quantity' => 2,
            'resulting_quantity' => 3,
        ]);
    }

    public function test_inventory_table_filters_by_category_and_shows_stock_statuses(): void
    {
        $user = $this->userWithRole('administrator');
        $category = Category::query()->create(['name' => 'Chargers']);
        $unitId = Unit::query()->where('abbreviation', 'pc')->value('id');

        foreach ([
            ['SKU-IN-STOCK', 'Adapter', 5, 2],
            ['SKU-LOW-STOCK', 'USB cable', 1, 2],
            ['SKU-OUT-OF-STOCK', 'Wall plug', 0, 2],
        ] as [$sku, $name, $stock, $reorderLevel]) {
            Product::query()->create([
                'category_id' => $category->id,
                'unit_id' => $unitId,
                'sku' => $sku,
                'name' => $name,
                'purchase_price' => 100,
                'selling_price' => 150,
                'stock_on_hand' => $stock,
                'reorder_level' => $reorderLevel,
                'tracks_inventory' => true,
                'is_active' => true,
            ]);
        }

        Product::query()->create([
            'unit_id' => $unitId,
            'sku' => 'SKU-OTHER-CATEGORY',
            'name' => 'Other product',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => 5,
            'reorder_level' => 2,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('inventory.products.index', ['category' => $category->id]))
            ->assertOk()
            ->assertSee('SKU-IN-STOCK')
            ->assertSee('SKU-LOW-STOCK')
            ->assertSee('SKU-OUT-OF-STOCK')
            ->assertSee('In Stock')
            ->assertSee('Low Stock')
            ->assertSee('Out of Stock')
            ->assertDontSee('SKU-OTHER-CATEGORY');

        $this->actingAs($user)
            ->get(route('inventory.products.index', ['category' => $category->id, 'stock' => 'out']))
            ->assertOk()
            ->assertSee('SKU-OUT-OF-STOCK')
            ->assertDontSee('SKU-LOW-STOCK');

        $outOfStockProduct = Product::query()->where('sku', 'SKU-OUT-OF-STOCK')->firstOrFail();
        $this->actingAs($user)
            ->get(route('inventory.products.show', $outOfStockProduct))
            ->assertOk()
            ->assertSee('Physical stock adjustment')
            ->assertSee('Out of Stock');
    }

    public function test_invalid_product_photo_returns_a_field_level_error(): void
    {
        Storage::fake('public');
        $user = $this->userWithRole('administrator');
        $invalidImage = UploadedFile::fake()->create('broken.png', 100, 'image/png');

        $this->from(route('inventory.products.create'))
            ->actingAs($user)
            ->post(route('inventory.products.store'), [
                'name' => 'Broken photo product',
                'sku' => 'BROKEN-PHOTO',
                'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
                'purchase_price' => '250.00',
                'selling_price' => '450.00',
                'reorder_level' => '4',
                'initial_stock' => '0',
                'tracks_inventory' => '1',
                'image' => $invalidImage,
            ])
            ->assertRedirect(route('inventory.products.create'))
            ->assertSessionHasErrors('image');

        $this->assertDatabaseMissing('products', ['sku' => 'BROKEN-PHOTO']);
    }

    public function test_product_photo_upload_is_saved_and_shown_in_inventory(): void
    {
        Storage::fake('public');
        $user = $this->userWithRole('administrator');
        $png = UploadedFile::fake()->image('charger.png', 1, 1);

        $this->actingAs($user)->post(route('inventory.products.store'), [
            'name' => 'USB-C Charger',
            'sku' => 'CHG-PHOTO',
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'purchase_price' => '250.00',
            'selling_price' => '450.00',
            'reorder_level' => '4',
            'initial_stock' => '0',
            'tracks_inventory' => '1',
            'image' => $png,
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'CHG-PHOTO')->firstOrFail();

        $this->assertNotNull($product->image_path);
        Storage::disk('public')->assertExists($product->image_path);
        $this->actingAs($user)->get(route('inventory.products.index'))->assertSee($product->image_path);
    }

    public function test_large_product_photos_are_resized_before_storage(): void
    {
        Storage::fake('public');
        $user = $this->userWithRole('administrator');

        $this->actingAs($user)->post(route('inventory.products.store'), [
            'name' => 'Large photo product',
            'sku' => 'CHG-LARGE-PHOTO',
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'purchase_price' => '250.00',
            'selling_price' => '450.00',
            'reorder_level' => '4',
            'initial_stock' => '0',
            'tracks_inventory' => '1',
            'image' => UploadedFile::fake()->image('charger.jpg', 2000, 1000),
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'CHG-LARGE-PHOTO')->firstOrFail();
        $contents = Storage::disk('public')->get($product->image_path);
        $imageSize = getimagesizefromstring($contents);

        $this->assertSame(1600, $imageSize[0]);
        $this->assertSame(800, $imageSize[1]);
    }

    public function test_product_photo_uses_the_configured_private_storage_disk_and_temporary_url(): void
    {
        Storage::fake('supabase');
        config(['filesystems.product_image_disk' => 'supabase']);
        $user = $this->userWithRole('administrator');
        $png = UploadedFile::fake()->image('charger.png', 1, 1);

        $this->actingAs($user)->post(route('inventory.products.store'), [
            'name' => 'USB-C Charger',
            'sku' => 'CHG-PRIVATE-PHOTO',
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'purchase_price' => '250.00',
            'selling_price' => '450.00',
            'reorder_level' => '4',
            'initial_stock' => '0',
            'tracks_inventory' => '1',
            'image' => $png,
        ])->assertRedirect();

        $product = Product::query()->where('sku', 'CHG-PRIVATE-PHOTO')->firstOrFail();
        Storage::disk('supabase')->assertExists($product->image_path);

        $this->actingAs($user)
            ->get(route('inventory.products.index'))
            ->assertOk()
            ->assertSee($product->image_path)
            ->assertSee('expiration=', false);

        $this->actingAs($user)
            ->delete(route('inventory.products.destroy', $product))
            ->assertRedirect(route('inventory.products.index'));

        Storage::disk('supabase')->assertMissing($product->image_path);
    }

    public function test_replacing_a_product_photo_removes_the_old_file_from_the_configured_disk(): void
    {
        Storage::fake('supabase');
        config(['filesystems.product_image_disk' => 'supabase']);
        $user = $this->userWithRole('administrator');
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'CHG-REPLACE-PHOTO',
            'name' => 'USB-C Charger',
            'image_path' => 'products/old-photo.png',
            'purchase_price' => '250.00',
            'selling_price' => '450.00',
            'stock_on_hand' => 0,
            'reorder_level' => 4,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        Storage::disk('supabase')->put($product->image_path, 'old photo');
        $png = UploadedFile::fake()->image('new-charger.png', 1, 1);

        $this->actingAs($user)->put(route('inventory.products.update', $product), [
            'name' => $product->name,
            'sku' => $product->sku,
            'unit_id' => $product->unit_id,
            'purchase_price' => '250.00',
            'selling_price' => '450.00',
            'reorder_level' => '4',
            'tracks_inventory' => '1',
            'is_active' => '1',
            'image' => $png,
        ])->assertRedirect();

        $product->refresh();

        $this->assertNotSame('products/old-photo.png', $product->image_path);
        Storage::disk('supabase')->assertMissing('products/old-photo.png');
        Storage::disk('supabase')->assertExists($product->image_path);
    }

    public function test_product_can_be_deleted_only_when_stock_and_transaction_history_are_clear(): void
    {
        $user = $this->userWithRole('administrator');
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'DELETE-ME',
            'name' => 'Unused item',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => 0,
            'reorder_level' => 0,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->delete(route('inventory.products.destroy', $product))
            ->assertRedirect(route('inventory.products.index'));
        $this->assertDatabaseMissing('products', ['id' => $product->id]);

        $usedProduct = $this->productWithStock(2);
        $this->actingAs($user)
            ->from(route('inventory.products.index'))
            ->delete(route('inventory.products.destroy', $usedProduct))
            ->assertRedirect(route('inventory.products.index'))
            ->assertSessionHasErrors('product');
        $this->assertDatabaseHas('products', ['id' => $usedProduct->id]);
    }

    public function test_cashier_can_view_inventory_but_cannot_create_products(): void
    {
        $user = $this->userWithRole('cashier');

        $this->actingAs($user)->get(route('inventory.products.index'))->assertOk();
        $this->actingAs($user)->get(route('inventory.products.create'))->assertForbidden();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }

    private function productWithStock(float $quantity): Product
    {
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'TEST-001',
            'name' => 'Test product',
            'purchase_price' => 100,
            'selling_price' => 150,
            'stock_on_hand' => 0,
            'reorder_level' => 1,
            'tracks_inventory' => true,
        ]);

        $product->stock_on_hand = $quantity;
        $product->save();
        InventoryMovement::query()->create([
            'product_id' => $product->id,
            'movement_type' => 'opening_balance',
            'quantity' => $quantity,
            'unit_cost' => 100,
            'notes' => 'Test opening balance',
        ]);
        InventoryBalance::query()->create([
            'location_id' => WarehouseLocation::query()->where('location_type', WarehouseLocation::TYPE_STORE)->value('id'),
            'product_id' => $product->id,
            'quantity' => $quantity,
        ]);

        return $product;
    }
}
