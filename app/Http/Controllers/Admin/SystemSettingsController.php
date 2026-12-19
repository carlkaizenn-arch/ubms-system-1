<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\SystemSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemSettingsController extends Controller
{
    public function index(): View
    {
        return view('admin.settings.index', [
            'companyProfile' => SystemSetting::companyProfile(),
            'attendanceGracePeriodMinutes' => SystemSetting::attendanceGracePeriodMinutes(),
            'purchaseStandardVatRate' => SystemSetting::purchaseStandardVatRate(),
        ]);
    }

    public function logo(): StreamedResponse
    {
        $profile = SystemSetting::companyProfile();
        $path = $profile['logo_path'];
        $diskName = $profile['logo_disk'];

        abort_unless(is_string($path) && str_starts_with($path, 'company/logos/'), 404);
        abort_unless(is_string($diskName) && config("filesystems.disks.{$diskName}"), 404);

        $disk = Storage::disk($diskName);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => $disk->mimeType($path) ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:254'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
            'company_logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2000,max_height=2000'],
            'attendance_grace_minutes' => ['nullable', 'integer', 'between:0,120'],
            'purchase_standard_vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
        ]);
        $attendanceGraceMinutes = (int) ($validated['attendance_grace_minutes'] ?? SystemSetting::attendanceGracePeriodMinutes());
        $purchaseStandardVatRate = (float) ($validated['purchase_standard_vat_rate'] ?? SystemSetting::purchaseStandardVatRate());
        unset($validated['attendance_grace_minutes']);
        unset($validated['purchase_standard_vat_rate']);

        $existingProfile = SystemSetting::companyProfile();
        $logoDisk = (string) config('filesystems.product_image_disk', 'public');
        $newLogoPath = null;

        if (isset($validated['company_logo'])) {
            $newLogoPath = $validated['company_logo']->store('company/logos', $logoDisk);

            if (! is_string($newLogoPath)) {
                return back()->withErrors(['company_logo' => 'The logo could not be saved. Please try again.'])->withInput();
            }
        }
        unset($validated['company_logo']);

        $profile = array_replace([
            'company_name' => '',
            'contact_email' => '',
            'contact_phone' => '',
            'address' => '',
            'receipt_footer' => '',
            'logo_path' => null,
            'logo_disk' => null,
        ], $existingProfile, $validated);

        if ($newLogoPath !== null) {
            $profile['logo_path'] = $newLogoPath;
            $profile['logo_disk'] = $logoDisk;
        }

        DB::transaction(function () use ($request, $profile, $attendanceGraceMinutes, $purchaseStandardVatRate): void {
            $setting = SystemSetting::query()->updateOrCreate(
                ['key' => 'profile'],
                [
                    'group' => 'company',
                    'value' => $profile,
                    'updated_by' => $request->user()->id,
                ],
            );
            SystemSetting::query()->updateOrCreate(
                ['key' => 'policy'],
                [
                    'group' => 'attendance',
                    'value' => ['grace_period_minutes' => $attendanceGraceMinutes],
                    'updated_by' => $request->user()->id,
                ],
            );
            SystemSetting::query()->updateOrCreate(
                ['key' => 'purchase_policy'],
                [
                    'group' => 'tax',
                    'value' => ['standard_vat_rate' => $purchaseStandardVatRate],
                    'updated_by' => $request->user()->id,
                ],
            );

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'admin.settings_updated',
                'subject_type' => SystemSetting::class,
                'subject_id' => $setting->id,
                'details' => ['settings' => ['company.profile', 'attendance.policy', 'tax.purchase_policy']],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        Cache::store('file')->forget('system-settings.company-profile');

        if ($newLogoPath !== null && $existingProfile['logo_path'] && $existingProfile['logo_disk']) {
            Storage::disk($existingProfile['logo_disk'])->delete($existingProfile['logo_path']);
        }

        return redirect()
            ->route('admin.settings.index')
            ->with('status', 'Company, logo, attendance, and tax settings saved.');
    }
}
