<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::store('file')->forget('system-settings.company-profile');
        $this->seed();
    }

    protected function tearDown(): void
    {
        Cache::store('file')->forget('system-settings.company-profile');
        parent::tearDown();
    }

    public function test_administrator_can_view_system_settings(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('Company profile')
            ->assertSee('Company logo')
            ->assertSee('Save company settings');
    }

    public function test_administrator_can_update_company_profile_and_audit_the_change(): void
    {
        $administrator = $this->userWithRole('administrator');
        $this->assertSame('High-End Retail', SystemSetting::companyProfile()['company_name']);
        $profile = [
            'company_name' => 'Rivera Repair and Retail',
            'contact_email' => 'contact@example.test',
            'contact_phone' => '+63 2 555 0100',
            'address' => 'Manila, Philippines',
            'receipt_footer' => 'Thank you for supporting our business.',
            'logo_path' => null,
            'logo_disk' => null,
        ];

        $this->actingAs($administrator)->put(route('admin.settings.update'), $profile)
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('status', 'Company, logo, attendance, and tax settings saved.');

        $setting = SystemSetting::query()->where('key', 'profile')->firstOrFail();
        $this->assertSame('company', $setting->group);
        $this->assertSame($profile, $setting->value);
        $this->assertSame($administrator->id, $setting->updated_by);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $administrator->id,
            'action' => 'admin.settings_updated',
            'subject_type' => SystemSetting::class,
            'subject_id' => $setting->id,
        ]);
        $this->assertSame($profile, SystemSetting::companyProfile());
        $this->assertSame(0, SystemSetting::attendanceGracePeriodMinutes());
    }

    public function test_administrator_can_upload_and_replace_the_company_logo(): void
    {
        Storage::fake('public');
        config(['filesystems.product_image_disk' => 'public']);
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->put(route('admin.settings.update'), [
            'company_name' => 'High-End Retail',
            'contact_email' => '',
            'contact_phone' => '',
            'address' => '',
            'receipt_footer' => '',
            'attendance_grace_minutes' => 0,
            'purchase_standard_vat_rate' => 12,
            'company_logo' => UploadedFile::fake()->image('company.png', 240, 120),
        ])->assertRedirect(route('admin.settings.index'));

        $firstPath = SystemSetting::companyProfile()['logo_path'];
        Storage::disk('public')->assertExists($firstPath);
        $this->actingAs($administrator)->get(route('company.logo'))->assertOk();

        $this->actingAs($administrator)->put(route('admin.settings.update'), [
            'company_name' => 'High-End Retail',
            'contact_email' => '',
            'contact_phone' => '',
            'address' => '',
            'receipt_footer' => '',
            'attendance_grace_minutes' => 0,
            'purchase_standard_vat_rate' => 12,
            'company_logo' => UploadedFile::fake()->image('replacement.webp', 240, 120),
        ])->assertRedirect(route('admin.settings.index'));

        $secondPath = SystemSetting::companyProfile()['logo_path'];
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);
    }

    public function test_company_logo_upload_rejects_non_image_files(): void
    {
        Storage::fake('public');
        config(['filesystems.product_image_disk' => 'public']);
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)
            ->from(route('admin.settings.index'))
            ->put(route('admin.settings.update'), [
                'company_name' => 'High-End Retail',
                'contact_email' => '',
                'contact_phone' => '',
                'address' => '',
                'receipt_footer' => '',
                'attendance_grace_minutes' => 0,
                'purchase_standard_vat_rate' => 12,
                'company_logo' => UploadedFile::fake()->create('company.txt', 10, 'text/plain'),
            ])
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHasErrors('company_logo');

        $this->assertDatabaseCount('system_settings', 0);
        Storage::disk('public')->assertEmpty();
    }

    public function test_administrator_can_configure_the_attendance_grace_period(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->assertSame(0, SystemSetting::attendanceGracePeriodMinutes());

        $this->actingAs($administrator)->put(route('admin.settings.update'), [
            'company_name' => 'Rivera Repair and Retail',
            'contact_email' => '',
            'contact_phone' => '',
            'address' => '',
            'receipt_footer' => '',
            'purchase_standard_vat_rate' => '12.00',
            'attendance_grace_minutes' => 7,
        ])->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('status', 'Company, logo, attendance, and tax settings saved.');

        $setting = SystemSetting::query()->where('group', 'attendance')->where('key', 'policy')->firstOrFail();
        $this->assertSame(['grace_period_minutes' => 7], $setting->value);
        $this->assertSame(7, SystemSetting::attendanceGracePeriodMinutes());
    }

    public function test_attendance_grace_period_rejects_values_above_the_supported_limit(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)
            ->from(route('admin.settings.index'))
            ->put(route('admin.settings.update'), [
                'company_name' => 'Rivera Repair and Retail',
                'contact_email' => '',
                'contact_phone' => '',
                'address' => '',
                'receipt_footer' => '',
                'purchase_standard_vat_rate' => '12.00',
                'attendance_grace_minutes' => 121,
            ])
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHasErrors('attendance_grace_minutes');

        $this->assertDatabaseCount('system_settings', 0);
    }

    public function test_user_without_settings_permission_cannot_view_settings(): void
    {
        $this->actingAs($this->userWithRole('cashier'))
            ->get(route('admin.settings.index'))
            ->assertForbidden();
    }

    public function test_invalid_contact_email_does_not_create_company_settings(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)
            ->from(route('admin.settings.index'))
            ->put(route('admin.settings.update'), [
                'company_name' => 'Rivera Repair and Retail',
                'contact_email' => 'not-an-email',
                'contact_phone' => '',
                'address' => '',
                'receipt_footer' => '',
                'purchase_standard_vat_rate' => '12.00',
            ])
            ->assertSessionHasErrors([
                'contact_email' => 'The contact email field must be a valid email address.',
            ]);

        $this->assertDatabaseCount('system_settings', 0);
    }

    public function test_receipt_escapes_company_name_and_footer_from_settings(): void
    {
        $cashier = $this->userWithRole('cashier');
        $sale = Sale::query()->create([
            'sale_number' => 'RCP-TEST-1',
            'cashier_id' => $cashier->id,
            'status' => 'completed',
            'subtotal' => '100.00',
            'total' => '100.00',
            'tendered_amount' => '100.00',
            'change_amount' => '0.00',
            'payment_status' => 'paid',
            'completed_at' => now(),
        ]);
        $sale->items()->create([
            'item_type' => 'service',
            'description' => 'Repair service',
            'quantity' => '1.000',
            'unit_price' => '100.00',
            'line_total' => '100.00',
        ]);
        Payment::query()->create([
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => '100.00',
            'status' => 'completed',
            'received_by' => $cashier->id,
            'paid_at' => now(),
        ]);
        SystemSetting::query()->create([
            'group' => 'company',
            'key' => 'profile',
            'value' => [
                'company_name' => '<img src=x onerror=alert(1)>',
                'contact_email' => '',
                'contact_phone' => '',
                'address' => '',
                'receipt_footer' => '<script>alert(1)</script>',
            ],
        ]);

        $this->actingAs($cashier)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }
}
