<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\Position;
use App\Models\Role;
use App\Models\Sale;
use App\Models\ServiceAssignment;
use App\Models\ServiceJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServiceOrderPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_cashier_can_take_partial_and_final_payment_before_releasing_a_repaired_device(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->completeServiceJob($cashier);
        $sale = Sale::query()->findOrFail($job->sale_id);
        $firstPaymentKey = (string) Str::uuid();
        $finalPaymentKey = (string) Str::uuid();

        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => $firstPaymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => '75.00',
        ])->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'Payment recorded.')
            ->assertSessionHas('paymentSuccess', true);

        $this->actingAs($cashier)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Payment Successful')
            ->assertSee('View Receipt')
            ->assertSee('Print Receipt');

        $sale->refresh();
        $job->refresh();
        $this->assertSame('pending_payment', $sale->status);
        $this->assertSame('partial', $sale->payment_status);
        $this->assertSame('partial', $job->payment_status);
        $this->assertSame('75.00', $sale->payments()->firstOrFail()->amount);
        $this->assertSame('75.00', $sale->payments()->firstOrFail()->tendered_amount);
        $this->assertSame('0.00', $sale->payments()->firstOrFail()->change_amount);

        $this->actingAs($cashier)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Remaining balance')
            ->assertSee('₱125.00')
            ->assertSee('Record customer payment');

        $this->from(route('services.show', $job))->actingAs($cashier)
            ->post(route('services.release', $job))
            ->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors([
                'release' => 'The device can only be released after its linked sales order is fully paid.',
            ]);

        $this->assertSame('awaiting_payment', $job->fresh()->status);
        $this->assertNull($job->fresh()->released_at);

        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => $finalPaymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => '150.00',
        ])->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'Payment recorded.')
            ->assertSessionHas('paymentSuccess', true);

        $this->actingAs($cashier)->get(route('sales.show', $sale))
            ->assertOk()
            ->assertSee('Payment Successful')
            ->assertSee('Print Receipt');

        $sale->refresh();
        $job->refresh();
        $finalPayment = $sale->payments()->where('idempotency_key', $finalPaymentKey)->firstOrFail();
        $this->assertSame('completed', $sale->status);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame('paid', $job->payment_status);
        $this->assertSame('125.00', $finalPayment->amount);
        $this->assertSame('150.00', $finalPayment->tendered_amount);
        $this->assertSame('25.00', $finalPayment->change_amount);
        $this->assertSame('225.00', $sale->tendered_amount);
        $this->assertSame('25.00', $sale->change_amount);
        $this->assertSame(2, Payment::query()->where('sale_id', $sale->id)->count());
        $this->assertSame(200.0, (float) Payment::query()->where('sale_id', $sale->id)->sum('amount'));

        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => $firstPaymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => '75.00',
        ])->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'This payment was already recorded; showing the sales order.')
            ->assertSessionMissing('paymentSuccess');

        $this->assertSame(2, Payment::query()->where('sale_id', $sale->id)->count());

        $otherCashier = $this->userWithRole('cashier');
        $this->from(route('sales.show', $sale))->actingAs($otherCashier)
            ->post(route('sales.payments.store', $sale), [
                'idempotency_key' => $firstPaymentKey,
                'payment_method' => 'cash',
                'amount_tendered' => '75.00',
            ])->assertRedirect(route('sales.show', $sale))
            ->assertSessionHasErrors([
                'idempotency_key' => 'This payment request has already been used.',
            ]);

        $this->actingAs($cashier)->post(route('services.release', $job))
            ->assertRedirect()
            ->assertSessionHas('status', 'Device released.');

        $this->assertSame('released', $job->fresh()->status);
        $this->assertNotNull($job->fresh()->released_at);
        $this->assertDatabaseHas('service_job_updates', [
            'service_job_id' => $job->id,
            'status' => 'released',
        ]);
    }

    public function test_non_cash_payments_require_a_reference_and_cannot_exceed_the_balance(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->completeServiceJob($cashier);
        $sale = Sale::query()->findOrFail($job->sale_id);

        $this->from(route('sales.show', $sale))->actingAs($cashier)
            ->post(route('sales.payments.store', $sale), [
                'idempotency_key' => (string) Str::uuid(),
                'payment_method' => 'card',
                'amount_tendered' => '200.00',
            ])->assertRedirect(route('sales.show', $sale))
            ->assertSessionHasErrors('reference_number');

        $this->from(route('sales.show', $sale))->actingAs($cashier)
            ->post(route('sales.payments.store', $sale), [
                'idempotency_key' => (string) Str::uuid(),
                'payment_method' => 'bank_transfer',
                'amount_tendered' => '200.01',
                'reference_number' => 'BANK-REF-1001',
            ])->assertRedirect(route('sales.show', $sale))
            ->assertSessionHasErrors([
                'amount_tendered' => 'Non-cash payments cannot exceed the remaining balance.',
            ]);

        $this->assertSame(0, Payment::query()->where('sale_id', $sale->id)->count());
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertSame('unpaid', $job->fresh()->payment_status);
    }

    public function test_hr_staff_cannot_record_a_service_order_payment(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->completeServiceJob($cashier);
        $sale = Sale::query()->findOrFail($job->sale_id);
        $hrStaff = $this->userWithRole('hr_staff');

        $this->actingAs($hrStaff)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => '200.00',
        ])->assertForbidden();

        $this->assertSame(0, Payment::query()->where('sale_id', $sale->id)->count());
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
    }

    public function test_finance_staff_can_record_partial_and_final_receivable_payments_without_duplicates(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->completeServiceJob($cashier);
        $sale = Sale::query()->findOrFail($job->sale_id);
        $financeUser = $this->userWithRole('finance_staff');
        $paymentKey = (string) Str::uuid();

        $this->actingAs($financeUser)->get(route('finance.purchases-payables', ['tab' => 'receivables']))
            ->assertOk()
            ->assertSee($sale->sale_number)
            ->assertSee('Service Payment Customer');

        $this->post(route('finance.receivables.payments.store', $sale), [
            'idempotency_key' => $paymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => '75.00',
        ])->assertRedirect(route('finance.purchases-payables', ['tab' => 'receivables']));

        $this->post(route('finance.receivables.payments.store', $sale), [
            'idempotency_key' => $paymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => '75.00',
        ])->assertRedirect(route('finance.purchases-payables', ['tab' => 'receivables']));

        $this->get(route('finance.purchases-payables', ['tab' => 'receivables']))
            ->assertOk()
            ->assertSee('₱75.00')
            ->assertSee('₱125.00');

        $this->post(route('finance.receivables.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => '125.00',
        ])->assertRedirect(route('finance.purchases-payables', ['tab' => 'receivables']));

        $this->assertSame(2, Payment::query()->where('sale_id', $sale->id)->count());
        $this->assertSame(200.0, (float) Payment::query()->where('sale_id', $sale->id)->sum('amount'));
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame('paid', $sale->fresh()->payment_status);
    }

    private function completeServiceJob(User $cashier): ServiceJob
    {
        $customer = Customer::query()->create([
            'customer_number' => 'CUS-TEST-'.Str::upper((string) Str::ulid()),
            'name' => 'Service Payment Customer',
            'phone' => '555-0118',
        ]);
        $employee = Employee::query()->create([
            'employee_number' => 'EMP-TEST-'.Str::upper((string) Str::ulid()),
            'first_name' => 'Taylor',
            'last_name' => 'Technician',
            'position_id' => Position::query()->where('code', 'TECHNICIAN')->value('id'),
            'employment_type' => 'full_time',
            'status' => 'active',
        ]);
        $job = ServiceJob::query()->create([
            'job_number' => 'JOB-TEST-'.Str::upper((string) Str::ulid()),
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
            'requested_service' => 'Diagnose and repair.',
            'service_price' => 200,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);

        ServiceAssignment::query()->create([
            'service_job_id' => $job->id,
            'employee_id' => $employee->id,
            'assigned_by' => $cashier->id,
            'assigned_at' => now(),
        ]);
        $job->update(['status' => 'assigned']);

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Repair started.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'notes' => 'Repair completed.',
        ])->assertRedirect();

        return $job->fresh();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }
}
