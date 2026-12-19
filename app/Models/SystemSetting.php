<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

#[Fillable([
    'group',
    'key',
    'value',
    'updated_by',
])]
class SystemSetting extends Model
{
    public static function attendanceGracePeriodMinutes(): int
    {
        $policy = static::query()
            ->where('group', 'attendance')
            ->where('key', 'policy')
            ->first()?->value ?? [];

        return max(0, (int) ($policy['grace_period_minutes'] ?? 0));
    }

    public static function purchaseStandardVatRate(): float
    {
        $policy = static::query()
            ->where('group', 'tax')
            ->where('key', 'purchase_policy')
            ->first()?->value ?? [];

        return min(100, max(0, (float) ($policy['standard_vat_rate'] ?? 12)));
    }

    /**
     * @return array{company_name: string, contact_email: string, contact_phone: string, address: string, receipt_footer: string, logo_path: ?string, logo_disk: ?string}
     */
    public static function companyProfile(): array
    {
        $profile = Cache::store('file')->rememberForever('system-settings.company-profile', static function (): array {
            return static::query()
                ->where('group', 'company')
                ->where('key', 'profile')
                ->first()?->value ?? [];
        });

        return array_replace([
            'company_name' => 'High-End Retail',
            'contact_email' => '',
            'contact_phone' => '',
            'address' => '',
            'receipt_footer' => 'Thank you for your purchase.',
            'logo_path' => null,
            'logo_disk' => null,
        ], $profile);
    }

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
