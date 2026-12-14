<?php

namespace App\Services\Sales;

use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerRegistrationService
{
    /**
     * @param  array{name: string, email?: string|null, phone?: string|null, address?: string|null, notes?: string|null}  $attributes
     */
    public function registerOrReuse(array $attributes, Request $request): Customer
    {
        $name = trim($attributes['name']);
        $email = strtolower(trim((string) ($attributes['email'] ?? '')));
        $phone = trim((string) ($attributes['phone'] ?? ''));
        $normalizedPhone = preg_replace('/\D+/', '', $phone) ?? '';
        $matches = collect();
        if ($email !== '' || $normalizedPhone !== '') {
            $matches = Customer::query()
                ->where(function ($query) use ($email, $normalizedPhone): void {
                    if ($email !== '') {
                        $query->whereRaw('LOWER(TRIM(email)) = ?', [$email]);
                    }

                    if ($normalizedPhone !== '') {
                        $phoneExpression = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), '.', ''), '/', '')";
                        $method = $email === '' ? 'whereRaw' : 'orWhereRaw';
                        $query->{$method}($phoneExpression.' = ?', [$normalizedPhone]);
                    }
                })
                ->lockForUpdate()
                ->limit(2)
                ->get();
        }

        if ($matches->count() > 1) {
            throw ValidationException::withMessages([
                'customer_email' => 'These details match more than one customer record. Select the existing customer instead.',
            ]);
        }

        if ($matches->isNotEmpty()) {
            return $matches->first();
        }

        $customer = Customer::query()->create([
            'customer_number' => 'CUS-'.Str::upper((string) Str::ulid()),
            'name' => $name,
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'address' => trim((string) ($attributes['address'] ?? '')) ?: null,
            'notes' => trim((string) ($attributes['notes'] ?? '')) ?: null,
        ]);

        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => 'customers.created',
            'subject_type' => Customer::class,
            'subject_id' => $customer->id,
            'details' => ['customer_number' => $customer->customer_number],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $customer;
    }
}
