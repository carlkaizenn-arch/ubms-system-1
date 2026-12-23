<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeeServiceCompensationRate;
use App\Models\EmployeeServiceFeeEarning;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\LeaveRequest;
use App\Models\Position;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Service;
use App\Models\ServiceAssignment;
use App\Models\ServiceJob;
use App\Models\ServiceJobAttachment;
use App\Models\ServicePartUsed;
use App\Models\Unit;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Models\WorkSchedule;
use App\Services\Inventory\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServiceJobWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_service_job_does_not_show_paid_without_completed_sale_payments(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $job->update(['payment_status' => 'paid', 'status' => 'in_progress']);

        $this->actingAs($cashier)
            ->get(route('services.show', $job))
            ->assertOk()
            ->assertSee('<dt>Payment status</dt><dd>Unpaid</dd>', false)
            ->assertSee('<dt>Payment</dt><dd>Unpaid</dd>', false)
            ->assertDontSee('<span class="service-payment-status">Paid</span>', false);
    }

    public function test_cashier_can_intake_assign_record_parts_and_complete_a_service_order(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $technician = $this->technicianEmployee();
        $firstWarehouse = $this->warehouse('WH-001');
        $secondWarehouse = $this->warehouse('WH-002');
        $store = $this->warehouse('STORE-001');
        $meterPart = $this->productWithStock(5, 'm', $firstWarehouse);
        $this->addStock($meterPart, $secondWarehouse, 12, $cashier);
        $this->addStock($meterPart, $store, 7, $cashier);
        $piecePart = $this->productWithStock(5, 'pc', $store);

        $this->actingAs($cashier)->post(route('services.store'), [
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'device_brand' => 'Acme',
            'device_model' => 'Book 14',
            'serial_number' => 'SN-14001',
            'reported_problem' => 'Device will not power on.',
            'requested_service' => 'Diagnose and repair power issue.',
            'service_price' => '250.00',
        ])->assertRedirect();

        $job = ServiceJob::query()->firstOrFail();
        $this->assertSame('pending', $job->status);
        $this->assertSame('unpaid', $job->payment_status);
        $this->assertDatabaseHas('service_job_updates', [
            'service_job_id' => $job->id,
            'status' => 'pending',
        ]);

        $showResponse = $this->actingAs($cashier)->get(route('services.show', $job))
            ->assertOk()
            ->assertSee($job->job_number)
            ->assertSee('Device will not power on.')
            ->assertSee($technician->fullName())
            ->assertSee('data-location-name="Warehouse 1"', false)
            ->assertSee('data-location-name="Warehouse 2"', false)
            ->assertSee('data-location-name="Warehouse 3"', false)
            ->assertSee('data-location-name="Retail Store"', false)
            ->assertSee('data-stock=', false)
            ->assertSee('Available')
            ->assertSee('Assignment history')
            ->assertSee('Personnel and Schedule')
            ->assertSee('Products and Materials')
            ->assertSee('Billing and Payment')
            ->assertSee('Activity History')
            ->assertSee('data-service-progress-form', false);
        preg_match(
            '/<option\s+value="'.$meterPart->id.'"\s+data-stock="([^"]*)"/s',
            $showResponse->getContent(),
            $meterStockMatch,
        );
        $this->assertArrayHasKey(1, $meterStockMatch);
        $this->assertSame(
            [
                $firstWarehouse->id => 5,
                $secondWarehouse->id => 12,
                $store->id => 7,
            ],
            json_decode(
                html_entity_decode($meterStockMatch[1], ENT_QUOTES | ENT_HTML5),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
        );

        $this->actingAs($cashier)->get(route('services.index'))
            ->assertOk()
            ->assertSee($technician->fullName())
            ->assertSee('Not recorded');

        $this->actingAs($cashier)->post(route('services.assignments.store', $job), [
            'assignee' => 'employee:'.$technician->id,
            'notes' => 'Please diagnose first.',
        ])->assertRedirect();

        $this->assertDatabaseHas('service_assignments', [
            'service_job_id' => $job->id,
            'technician_id' => null,
            'employee_id' => $technician->id,
            'ended_at' => null,
        ]);

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Initial diagnosis complete.',
        ])->assertRedirect();

        $this->actingAs($cashier)->get(route('services.show', $job))
            ->assertOk()
            ->assertSee('value="service_finished"', false)
            ->assertSee('Finishing the repair creates its linked sales order');

        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $meterPart->id,
            'warehouse_location_id' => $firstWarehouse->id,
            'quantity' => '1.5',
            'notes' => 'Replacement power module.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $piecePart->id,
            'warehouse_location_id' => $store->id,
            'quantity' => '2',
            'notes' => 'Replacement fasteners.',
        ])->assertRedirect();

        $this->assertSame('24.000', $meterPart->fresh()->stock_on_hand);
        $this->assertSame('5.000', $piecePart->fresh()->stock_on_hand);
        $this->assertSame(2, ServicePartUsed::query()->where('service_job_id', $job->id)->count());
        $this->assertSame(4, InventoryMovement::query()->where('movement_type', 'opening_balance')->count());

        $this->actingAs($cashier)->put(route('services.billing.update', $job), [
            'service_price' => '250.00',
            'service_discount' => '0.00',
            'additional_charge_amount' => '0.00',
        ])->assertRedirect(route('services.show', $job));

        $this->from(route('services.show', $job))->actingAs($cashier)
            ->post(route('services.updates.store', $job), [
                'status' => 'service_finished',
                'notes' => 'Repair complete and tested.',
            ])
            ->assertRedirect(route('services.show', $job))
            ->assertSessionHas('serviceCompletion', true);

        $this->actingAs($cashier)->get(route('services.show', $job))
            ->assertOk()
            ->assertSee('Service Completed!')
            ->assertSee($job->job_number)
            ->assertSee('Service Customer')
            ->assertSee('Awaiting payment')
            ->assertSee('Remaining amount due')
            ->assertSee('Proceed to Payment')
            ->assertSee(route('sales.show', Sale::query()->where('service_job_id', $job->id)->firstOrFail()).'#service-payment-form', false)
            ->assertSee('service-completion-mark', false);

        $job->refresh();
        $sale = Sale::query()->findOrFail($job->sale_id);
        $this->assertSame('awaiting_payment', $job->status);
        $this->assertNotNull($job->completed_at);
        $this->assertSame('pending_payment', $sale->status);
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertSame($job->id, $sale->service_job_id);
        $this->assertSame('3.500', InventoryBalance::query()
            ->where('location_id', $firstWarehouse->id)
            ->where('product_id', $meterPart->id)
            ->value('quantity'));
        $this->assertSame('12.000', InventoryBalance::query()
            ->where('location_id', $secondWarehouse->id)
            ->where('product_id', $meterPart->id)
            ->value('quantity'));
        $this->assertSame('22.500', $meterPart->fresh()->stock_on_hand);
        $this->assertSame('3.000', InventoryBalance::query()
            ->where('location_id', $store->id)
            ->where('product_id', $piecePart->id)
            ->value('quantity'));
        $this->assertSame(2, InventoryMovement::query()->where('movement_type', 'service_part')->count());
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $meterPart->id,
            'movement_type' => 'service_part',
            'quantity' => -1.5,
            'reference_type' => Sale::class,
            'reference_id' => $sale->id,
            'service_job_id' => $job->id,
            'from_location_id' => $firstWarehouse->id,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $piecePart->id,
            'movement_type' => 'service_part',
            'quantity' => -2,
            'service_job_id' => $job->id,
            'from_location_id' => $store->id,
        ]);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'item_type' => 'service',
            'description' => 'Service fee - '.$job->job_number,
            'line_total' => 250,
        ]);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $piecePart->id,
            'quantity' => 2,
            'unit_price' => 175,
        ]);
        $this->assertFalse($job->assignments()->whereNull('ended_at')->exists());
        $this->assertDatabaseHas('service_job_updates', [
            'service_job_id' => $job->id,
            'status' => 'service_finished',
            'notes' => 'Repair complete and tested.',
        ]);

        $this->actingAs($cashier)->post(route('services.orders.store', $job))
            ->assertRedirect(route('sales.show', $sale))
            ->assertSessionHas('status', 'This service job already has a linked sales order.');

        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
        $this->assertSame(2, InventoryMovement::query()->where('movement_type', 'service_part')->count());
        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => number_format((float) $sale->total, 2, '.', ''),
        ])->assertRedirect(route('sales.show', $sale));
        $this->assertSame('completed', $job->fresh()->status);
        $this->actingAs($cashier)->get(route('services.index'))
            ->assertOk()
            ->assertSee($technician->fullName())
            ->assertSee('Available');
    }

    public function test_service_status_endpoint_returns_totals_and_only_jobs_changed_since_the_cursor(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $unchangedJob = $this->serviceJob($customer, 'JOB-STATUS-UNCHANGED');
        $unchangedJob->updated_at = now()->subMinute();
        $unchangedJob->saveQuietly();
        $changedJob = $this->serviceJob($customer, 'JOB-STATUS-CHANGED');
        $changedJob->updated_at = now()->subMinute();
        $changedJob->saveQuietly();
        $since = now()->subSeconds(10)->toIso8601String();
        $changedJob->update(['status' => 'in_progress']);

        $this->actingAs($cashier)
            ->getJson(route('services.status-updates', ['since' => $since]))
            ->assertOk()
            ->assertJsonPath('pendingJobCount', 1)
            ->assertJsonPath('ongoingJobCount', 1)
            ->assertJsonPath('completedJobCount', 0)
            ->assertJsonCount(1, 'changedJobs')
            ->assertJsonPath('changedJobs.0.id', $changedJob->id)
            ->assertJsonPath('changedJobs.0.status', 'in_progress');
    }

    public function test_cashier_can_register_a_customer_during_service_intake(): void
    {
        $cashier = $this->userWithRole('cashier');

        $this->actingAs($cashier)->post(route('services.store'), [
            'customer_name' => 'Jordan Customer',
            'customer_email' => 'jordan@example.test',
            'customer_phone' => '555-0134',
            'customer_contact' => '555-0134',
            'device_type' => 'Tablet',
            'reported_problem' => 'Screen is cracked.',
            'requested_service' => 'Replace the screen.',
            'service_price' => '300.00',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'jordan@example.test')->firstOrFail();
        $job = ServiceJob::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertStringStartsWith('CUS-', $customer->customer_number);
        $this->assertSame($customer->id, $job->customer_id);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'customers.created',
            'subject_id' => $customer->id,
        ]);
    }

    public function test_service_intake_registers_customer_without_contact_details_when_other_customers_exist(): void
    {
        $cashier = $this->userWithRole('cashier');
        Customer::query()->create([
            'customer_number' => 'CUS-EXISTING-NO-CONTACT',
            'name' => 'Existing customer',
        ]);

        $this->actingAs($cashier)->post(route('services.store'), [
            'customer_name' => 'New customer without contact',
            'device_type' => 'Tablet',
            'reported_problem' => 'Screen is cracked.',
        ])->assertRedirect();

        $customer = Customer::query()->where('name', 'New customer without contact')->firstOrFail();
        $this->assertNull($customer->email);
        $this->assertNull($customer->phone);
        $this->assertSame(2, Customer::query()->count());
    }

    public function test_service_intake_reuses_a_customer_with_a_matching_email_or_phone(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = Customer::query()->create([
            'customer_number' => 'CUS-EXISTING-001',
            'name' => 'Existing Customer',
            'email' => 'existing@example.test',
            'phone' => '555-0188',
        ]);

        $this->actingAs($cashier)->post(route('services.store'), [
            'customer_name' => 'Existing Customer Duplicate',
            'customer_email' => ' EXISTING@example.test ',
            'customer_phone' => '555-0188',
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
        ])->assertRedirect();

        $job = ServiceJob::query()->firstOrFail();
        $this->assertSame($customer->id, $job->customer_id);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_absent_or_busy_employee_technicians_cannot_be_assigned(): void
    {
        $cashier = $this->userWithRole('cashier');
        $absentTechnician = $this->technicianEmployee();
        $busyTechnician = $this->technicianEmployee();
        $customer = $this->customer();
        $targetJob = $this->serviceJob($customer);
        $busyJob = ServiceJob::query()->create([
            'job_number' => 'JOB-TEST-002',
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
            'requested_service' => 'Diagnose power issue.',
            'service_price' => 200,
            'status' => 'in_progress',
            'payment_status' => 'unpaid',
        ]);
        $this->recordAttendance($absentTechnician, 'absent');
        $this->assignTechnician($cashier, $busyJob, $busyTechnician);

        $this->actingAs($cashier)->from(route('services.show', $targetJob))
            ->post(route('services.assignments.store', $targetJob), [
                'assignee' => 'employee:'.$absentTechnician->id,
            ])->assertRedirect(route('services.show', $targetJob))
            ->assertSessionHasErrors([
                'assignee' => 'This technician is unavailable based on attendance for the scheduled date.',
            ]);

        $this->actingAs($cashier)->from(route('services.show', $targetJob))
            ->post(route('services.assignments.store', $targetJob), [
                'assignee' => 'employee:'.$busyTechnician->id,
            ])->assertRedirect(route('services.show', $targetJob))
            ->assertSessionHasErrors(['assignee']);

        $this->actingAs($cashier)->get(route('services.index'))
            ->assertOk()
            ->assertSee($absentTechnician->fullName())
            ->assertSee($busyTechnician->fullName())
            ->assertSee('Absent')
            ->assertSee($busyJob->job_number);

        $this->assertSame(0, $targetJob->assignments()->count());
    }

    public function test_finished_repairs_record_a_technician_service_fee_and_sales_order_once(): void
    {
        $cashier = $this->userWithRole('cashier');
        $technician = $this->technicianEmployee('125.00');
        $job = $this->serviceJob($this->customer());
        $this->assignTechnician($cashier, $job, $technician);

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Repair started.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'notes' => 'Repair completed.',
        ])->assertRedirect();

        $earning = EmployeeServiceFeeEarning::query()->where('service_job_id', $job->id)->firstOrFail();
        $this->assertSame($technician->id, $earning->employee_id);
        $this->assertSame('125.00', $earning->amount);
        $this->assertNotNull($earning->completed_at);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());

        $sale = Sale::query()->where('service_job_id', $job->id)->firstOrFail();
        $this->actingAs($cashier)->post(route('services.orders.store', $job))
            ->assertRedirect(route('sales.show', $sale));

        $this->assertDatabaseCount('employee_service_fee_earnings', 1);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
    }

    public function test_configured_service_does_not_set_an_estimated_intake_fee_and_cashiers_cannot_edit_the_catalog(): void
    {
        $admin = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($admin)->post(route('services.catalog.store'), [
            'service_code' => 'REPAIR-DIAG-001',
            'name' => 'Laptop diagnostics',
            'category' => 'laptop',
            'job_type' => 'repair',
            'default_price' => '450.00',
            'estimated_minutes' => 90,
            'is_active' => '1',
        ])->assertRedirect();

        $service = Service::query()->where('service_code', 'REPAIR-DIAG-001')->firstOrFail();
        $this->actingAs($cashier)->post(route('services.store'), [
            'customer_id' => $this->customer()->id,
            'service_id' => $service->id,
            'job_type' => 'repair',
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
        ])->assertRedirect();

        $job = ServiceJob::query()->where('service_id', $service->id)->firstOrFail();
        $this->assertSame('0.00', $job->service_price);
        $this->assertSame('laptop', $service->category);

        $this->actingAs($cashier)->put(route('services.billing.update', $job), [
            'service_price' => '450.00',
            'service_discount' => '0.00',
            'additional_charge_amount' => '0.00',
        ])->assertRedirect(route('services.show', $job));
        $this->assertSame('450.00', $job->fresh()->service_price);

        $this->actingAs($cashier)->post(route('services.catalog.store'), [
            'service_code' => 'CASHIER-EDIT',
            'name' => 'Unauthorized service',
            'category' => 'repair',
            'job_type' => 'repair',
            'default_price' => '1.00',
            'is_active' => '1',
        ])->assertForbidden();
    }

    public function test_approved_leave_blocks_employee_assignment(): void
    {
        $cashier = $this->userWithRole('cashier');
        $technician = $this->technicianEmployee();
        LeaveRequest::factory()->create([
            'employee_id' => $technician->id,
            'status' => 'approved',
            'starts_on' => now(config('app.business_timezone'))->toDateString(),
            'ends_on' => now(config('app.business_timezone'))->toDateString(),
        ]);
        $job = $this->serviceJob($this->customer());

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.assignments.store', $job), [
                'assignee' => 'employee:'.$technician->id,
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors('assignee');

        $this->assertSame(0, $job->assignments()->count());
    }

    public function test_assignment_is_rejected_outside_the_employees_work_schedule(): void
    {
        $cashier = $this->userWithRole('cashier');
        $technician = $this->technicianEmployee();
        $scheduledLocal = now(config('app.business_timezone'))->addDay()->setTime(12, 0);
        $job = $this->serviceJob($this->customer());
        $job->scheduled_at = $scheduledLocal->copy()->utc();
        $job->save();
        WorkSchedule::query()
            ->where('employee_id', $technician->id)
            ->where('weekday', $scheduledLocal->dayOfWeekIso)
            ->update(['starts_at' => '08:00:00', 'ends_at' => '09:00:00']);

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.assignments.store', $job), [
                'assignee' => 'employee:'.$technician->id,
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors([
                'assignee' => $technician->fullName().' is outside their work schedule at the scheduled service time.',
            ]);

        $this->assertSame(0, $job->assignments()->count());
    }

    public function test_installation_compensation_is_created_once_only_after_full_payment(): void
    {
        $cashier = $this->userWithRole('cashier');
        $service = Service::query()->create([
            'service_code' => 'INSTALL-SOLAR-001',
            'name' => 'Solar panel installation',
            'category' => 'solar',
            'job_type' => 'installation',
            'default_price' => '500.00',
            'estimated_minutes' => 120,
            'is_active' => true,
        ]);
        $customer = $this->customer();
        $job = $this->installationJob($customer, 'JOB-INSTALL-COMPENSATION');
        $job->update(['service_id' => $service->id, 'status' => 'in_progress']);
        $firstInstaller = $this->installerEmployee();
        $secondInstaller = $this->installerEmployee();
        $this->assignTechnician($cashier, $job, $firstInstaller);
        $this->assignTechnician($cashier, $job, $secondInstaller);
        EmployeeServiceCompensationRate::query()->create([
            'employee_id' => $firstInstaller->id,
            'service_id' => $service->id,
            'amount' => '125.00',
        ]);
        EmployeeServiceCompensationRate::query()->create([
            'employee_id' => $secondInstaller->id,
            'service_id' => $service->id,
            'amount' => '200.00',
        ]);
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(2, 'pc', $warehouse);

        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $product->id,
            'warehouse_location_id' => $warehouse->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'notes' => 'Install solar controller.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'customer_signoff_confirmed' => '1',
            'notes' => 'Installation passed inspection.',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('service_job_id', $job->id)->firstOrFail();
        $this->assertSame('awaiting_payment', $job->fresh()->status);
        $this->assertSame(0, EmployeeServiceFeeEarning::query()->count());

        $firstPaymentKey = (string) Str::uuid();
        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => $firstPaymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => '100.00',
        ])->assertRedirect(route('sales.show', $sale));
        $this->assertSame(0, EmployeeServiceFeeEarning::query()->count());

        $sale->refresh();
        $finalPaymentKey = (string) Str::uuid();
        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => $finalPaymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => number_format((float) $sale->total - 100, 2, '.', ''),
        ])->assertRedirect(route('sales.show', $sale));

        $this->assertSame('completed', $job->fresh()->status);
        $this->assertDatabaseCount('employee_service_fee_earnings', 2);
        $this->assertDatabaseHas('employee_service_fee_earnings', [
            'service_job_id' => $job->id,
            'employee_id' => $firstInstaller->id,
            'amount' => '125.00',
        ]);
        $this->assertDatabaseHas('employee_service_fee_earnings', [
            'service_job_id' => $job->id,
            'employee_id' => $secondInstaller->id,
            'amount' => '200.00',
        ]);

        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => $finalPaymentKey,
            'payment_method' => 'cash',
            'amount_tendered' => number_format((float) $sale->total - 100, 2, '.', ''),
        ])->assertRedirect(route('sales.show', $sale));
        $this->assertDatabaseCount('employee_service_fee_earnings', 2);
    }

    public function test_service_job_attachments_are_private_and_scoped_to_the_parent_job(): void
    {
        Storage::fake('local');
        config(['filesystems.service_attachment_disk' => 'local']);
        $cashier = $this->userWithRole('cashier');
        $hrStaff = $this->userWithRole('hr_staff');
        $job = $this->serviceJob($this->customer());

        $this->actingAs($cashier)->post(route('services.attachments.store', $job), [
            'attachments' => [UploadedFile::fake()->create('device.pdf', 40, 'application/pdf')],
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $attachment = ServiceJobAttachment::query()->firstOrFail();
        Storage::disk('local')->assertExists($attachment->file_path);
        $this->actingAs($cashier)->get(route('services.attachments.download', [$job, $attachment]))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=device.pdf');
        $this->actingAs($hrStaff)->get(route('services.attachments.download', [$job, $attachment]))
            ->assertForbidden();
    }

    public function test_hr_staff_cannot_view_or_update_service_jobs(): void
    {
        $hrStaff = $this->userWithRole('hr_staff');
        $job = $this->serviceJob($this->customer());

        $this->actingAs($hrStaff)->get(route('services.show', $job))->assertForbidden();
        $this->actingAs($hrStaff)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Unauthorized update.',
        ])->assertForbidden();
    }

    public function test_completed_service_job_cannot_be_reopened(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $job->update(['status' => 'completed', 'completed_at' => now()]);

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.updates.store', $job), [
                'status' => 'in_progress',
                'notes' => 'Attempted reopen.',
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors([
                'status' => 'The service job cannot move from its current status to the selected status.',
            ]);

        $this->assertSame('completed', $job->fresh()->status);
        $this->assertSame(0, Sale::query()->count());
    }

    public function test_insufficient_stock_at_selected_location_does_not_create_part_usage_or_movement(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $warehouse = $this->warehouse('WH-001');
        $otherWarehouse = $this->warehouse('WH-002');
        $product = $this->productWithStock(2, 'pc', $warehouse);
        $this->addStock($product, $otherWarehouse, 10, $cashier);

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.parts.store', $job), [
                'product_id' => $product->id,
                'warehouse_location_id' => $warehouse->id,
                'quantity' => '3',
                'notes' => 'Attempted part usage.',
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors([
                'quantity' => 'There is not enough stock to record these parts.',
            ]);

        $this->assertSame('2.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(0, ServicePartUsed::query()->count());
        $this->assertSame('10.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $otherWarehouse->id)
            ->value('quantity'));
        $this->assertSame(2, InventoryMovement::query()->where('movement_type', 'opening_balance')->count());
    }

    public function test_zero_part_quantity_is_rejected_without_recording_usage(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(2, 'pc', $warehouse);

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.parts.store', $job), [
                'product_id' => $product->id,
                'warehouse_location_id' => $warehouse->id,
                'quantity' => '0',
                'notes' => 'Invalid zero quantity.',
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors('quantity');

        $this->assertSame('2.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(0, ServicePartUsed::query()->count());
        $this->assertSame(0, InventoryMovement::query()->where('movement_type', 'service_part')->count());
    }

    public function test_removing_an_unissued_part_preserves_history_without_changing_stock(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(5, 'pc', $warehouse);

        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $product->id,
            'warehouse_location_id' => $warehouse->id,
            'quantity' => '2',
            'notes' => 'Part not yet issued.',
        ])->assertRedirect();
        $part = ServicePartUsed::query()->firstOrFail();

        $this->actingAs($cashier)->delete(route('services.parts.destroy', [$job, $part]))
            ->assertRedirect();

        $part->refresh();
        $this->assertNotNull($part->removed_at);
        $this->assertSame($cashier->id, $part->removed_by);
        $this->assertNull($part->return_inventory_movement_id);
        $this->assertModelExists($part);
        $this->assertSame('5.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(0, InventoryMovement::query()->where('movement_type', 'service_part_return')->count());
    }

    public function test_removing_an_issued_part_returns_it_to_its_original_location_once(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(5, 'pc', $warehouse);
        $part = $this->recordIssuedPart($cashier, $job, $product, $warehouse, 2);

        $this->actingAs($cashier)->delete(route('services.parts.destroy', [$job, $part]))
            ->assertRedirect();
        $this->actingAs($cashier)->delete(route('services.parts.destroy', [$job, $part]))
            ->assertRedirect();

        $part->refresh();
        $this->assertModelExists($part);
        $this->assertNotNull($part->removed_at);
        $this->assertSame($cashier->id, $part->removed_by);
        $this->assertNotNull($part->return_inventory_movement_id);
        $this->assertSame('5.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'service_part_return')->count());
        $this->assertDatabaseHas('inventory_movements', [
            'id' => $part->return_inventory_movement_id,
            'product_id' => $product->id,
            'service_job_id' => $job->id,
            'movement_type' => 'service_part_return',
            'quantity' => 2,
            'to_location_id' => $warehouse->id,
            'performed_by' => $cashier->id,
        ]);
    }

    public function test_cancelling_a_job_returns_issued_store_stock_once(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());
        $job->update(['status' => 'in_progress']);
        $store = $this->warehouse('STORE-001');
        $product = $this->productWithStock(5, 'pc', $store);
        $part = $this->recordIssuedPart($cashier, $job, $product, $store, 2);

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'cancelled',
            'notes' => 'Customer cancelled the repair.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'cancelled',
            'notes' => 'Cancellation confirmed.',
        ])->assertRedirect();

        $part->refresh();
        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertSame('5.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $store->id)
            ->value('quantity'));
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'service_part_return')->count());
        $this->assertDatabaseHas('inventory_movements', [
            'id' => $part->return_inventory_movement_id,
            'product_id' => $product->id,
            'service_job_id' => $job->id,
            'movement_type' => 'service_part_return',
            'quantity' => 2,
            'to_location_id' => $store->id,
            'performed_by' => $cashier->id,
        ]);
    }

    public function test_installation_intake_defaults_address_and_supports_multiple_installers(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $customer->update(['address' => '18 Example Street, Manila']);
        $firstTechnician = $this->installerEmployee();
        $secondTechnician = $this->installerEmployee();
        $scheduledAt = now(config('app.business_timezone'))->addDay()->startOfHour();

        $this->actingAs($cashier)->get(route('services.create'))
            ->assertOk()
            ->assertSee('Job type')
            ->assertSee('Installation address')
            ->assertSee('Product or equipment')
            ->assertSee('Scheduling option')
            ->assertSee('Additional charge amount');

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'installation',
            'installation_category' => 'tv_box',
            'device_type' => 'TV box receiver',
            'customer_id' => $customer->id,
            'service_price' => '500.00',
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i'),
        ])->assertRedirect();

        $job = ServiceJob::query()->where('job_type', 'installation')->firstOrFail();
        $this->assertSame('TV box receiver', $job->device_type);
        $this->assertSame('tv_box', $job->installation_category);
        $this->assertSame('18 Example Street, Manila', $job->installation_address);
        $this->assertSame(
            $scheduledAt->format('Y-m-d H:i'),
            $job->scheduled_at->setTimezone(config('app.business_timezone'))->format('Y-m-d H:i'),
        );

        $this->actingAs($cashier)->post(route('services.assignments.store', $job), [
            'assignees' => [$firstTechnician->id, $secondTechnician->id],
            'notes' => 'Installation crew.',
        ])->assertRedirect();

        $this->assertSame(2, $job->assignments()->whereNull('ended_at')->count());
        $this->actingAs($cashier)->get(route('services.index', ['job_type' => 'installation']))
            ->assertOk()
            ->assertSee($job->job_number)
            ->assertSee('Installation');
        $this->actingAs($cashier)->get(route('services.show', $job))
            ->assertOk()
            ->assertSee('Installation address')
            ->assertSee('Scheduled')
            ->assertSee($firstTechnician->fullName())
            ->assertSee($secondTechnician->fullName());
    }

    public function test_available_employee_endpoint_filters_technicians_by_specialization_schedule_attendance_and_assignments(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $service = Service::query()->create([
            'service_code' => 'REPAIR-LAPTOP-AVAIL',
            'name' => 'Laptop repair',
            'category' => 'laptop',
            'job_type' => 'repair',
            'default_price' => '300.00',
            'estimated_minutes' => 60,
            'is_active' => true,
        ]);
        $scheduledAt = now(config('app.business_timezone'))->addDays(2)->setTime(10, 0);

        $qualifiedTechnician = $this->technicianEmployee();
        $qualifiedTechnician->update(['service_specializations' => ['laptop']]);
        $wrongSpecialization = $this->technicianEmployee();
        $wrongSpecialization->update(['service_specializations' => ['solar']]);
        $absentTechnician = $this->technicianEmployee();
        Attendance::query()->create([
            'employee_id' => $absentTechnician->id,
            'attendance_date' => $scheduledAt->toDateString(),
            'status' => 'absent',
            'break_minutes' => 0,
            'late_minutes' => 0,
            'overtime_minutes' => 0,
        ]);
        $busyTechnician = $this->technicianEmployee();
        $activeJob = $this->serviceJob($customer, 'JOB-TECHNICIAN-BUSY');
        $this->assignTechnician($cashier, $activeJob, $busyTechnician);

        $this->actingAs($cashier)->get(route('services.available-employees', [
            'job_type' => 'repair',
            'service_id' => $service->id,
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i'),
        ]))->assertOk()
            ->assertJsonCount(4, 'employees')
            ->assertJsonFragment([
                'id' => $qualifiedTechnician->id,
                'status' => 'Available',
                'is_available' => true,
            ])
            ->assertJsonFragment([
                'id' => $wrongSpecialization->id,
                'status' => 'Off Duty',
                'is_available' => false,
            ])
            ->assertJsonFragment([
                'id' => $absentTechnician->id,
                'status' => 'Off Duty',
                'is_available' => false,
            ])
            ->assertJsonFragment([
                'id' => $busyTechnician->id,
                'status' => 'Busy',
                'is_available' => false,
            ]);
    }

    public function test_cashier_can_edit_and_print_an_open_job_and_preview_a_future_schedule(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer(), 'JOB-RECOVERY');
        $tech = $this->technicianEmployee();
        $date = now(config('app.business_timezone'))->addDays(2)->setTime(10, 0);

        $this->actingAs($cashier)->get(route('services.show', $job))->assertOk()
            ->assertSee('Print job order')->assertSee('Edit job order')->assertSee(route('services.availability', $job));
        $this->patch(route('services.intake.update', $job), [
            'customer_contact' => '09171234567', 'reported_problem' => 'Power connector needs inspection.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Power connector needs inspection.', $job->fresh()->reported_problem);
        $this->getJson(route('services.availability', [$job, 'scheduled_at' => $date->toDateTimeString()]))
            ->assertOk()->assertJsonPath('employees.0', $tech->fullName());

        $tech->workSchedules()->where('weekday', $date->isoWeekday())->update(['ends_at' => '23:45:00']);
        $this->getJson(route('services.availability', [$job, 'scheduled_at' => $date->copy()->setTime(23, 30)->toDateTimeString()]))
            ->assertOk()->assertJsonCount(0, 'employees');

        $this->actingAs($this->userWithRole('hr_staff'))
            ->getJson(route('services.availability', [$job, 'scheduled_at' => $date->toDateTimeString()]))
            ->assertForbidden();
        $this->patchJson(route('services.intake.update', $job), ['reported_problem' => 'Unauthorized edit'])
            ->assertForbidden();
    }

    public function test_service_now_availability_accepts_the_current_minute_and_distinguishes_overlapping_work(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $service = Service::query()->create([
            'service_code' => 'REPAIR-CURRENT-MINUTE',
            'name' => 'Laptop repair',
            'category' => 'laptop',
            'job_type' => 'repair',
            'default_price' => '300.00',
            'estimated_minutes' => 60,
            'is_active' => true,
        ]);
        $scheduledAt = now(config('app.business_timezone'))->startOfMinute();
        $availableTechnician = $this->technicianEmployee();
        $laterTechnician = $this->technicianEmployee();
        $absentTechnician = $this->technicianEmployee();
        $laterJob = $this->serviceJob($customer, 'JOB-LATER-SERVICE');
        $laterJob->update([
            'scheduled_at' => $scheduledAt->copy()->addHours(2)->utc(),
            'status' => 'scheduled',
        ]);
        $this->assignTechnician($cashier, $laterJob, $laterTechnician);
        Attendance::query()->create([
            'employee_id' => $absentTechnician->id,
            'attendance_date' => $scheduledAt->toDateString(),
            'status' => 'absent',
            'break_minutes' => 0,
            'late_minutes' => 0,
            'overtime_minutes' => 0,
        ]);

        $this->actingAs($cashier)->getJson(route('services.available-employees', [
            'job_type' => 'repair',
            'service_id' => $service->id,
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i'),
        ]))->assertOk()
            ->assertJsonFragment(['id' => $availableTechnician->id, 'status' => 'Available'])
            ->assertJsonFragment(['id' => $laterTechnician->id, 'status' => 'Available'])
            ->assertJsonFragment(['id' => $absentTechnician->id, 'status' => 'Off Duty']);
    }

    public function test_service_intake_can_be_left_unscheduled_without_entering_a_service_fee(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'repair',
            'schedule_option' => 'pending_schedule',
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
        ])->assertRedirect();

        $job = ServiceJob::query()->firstOrFail();
        $this->assertSame('pending', $job->status);
        $this->assertNull($job->scheduled_at);
        $this->assertSame('0.00', $job->service_price);
    }

    public function test_service_now_uses_the_current_business_time_and_cashiers_can_open_customers(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $businessNow = now(config('app.business_timezone'))->startOfMinute();

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'repair',
            'schedule_option' => 'service_now',
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
        ])->assertRedirect();

        $job = ServiceJob::query()->firstOrFail();
        $this->assertSame(
            $businessNow->format('Y-m-d H:i'),
            $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('Y-m-d H:i'),
        );

        $this->actingAs($cashier)->get(route('services.index'))
            ->assertOk()
            ->assertSee(route('customers.index'));
        $this->actingAs($this->userWithRole('administrator'))->get(route('services.index'))
            ->assertOk()
            ->assertSee(route('customers.index'));
    }

    public function test_repair_intake_assigns_an_available_technician_and_ignores_installation_fields(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $service = Service::query()->create([
            'service_code' => 'REPAIR-LAPTOP-INTAKE',
            'name' => 'Laptop repair',
            'category' => 'laptop',
            'job_type' => 'repair',
            'default_price' => '450.00',
            'estimated_minutes' => 90,
            'is_active' => true,
        ]);
        $technician = $this->technicianEmployee();
        $technician->update(['service_specializations' => ['laptop']]);
        $scheduledAt = now(config('app.business_timezone'))->addDay()->setTime(10, 0);

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'repair',
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'device_type' => 'Laptop',
            'device_brand' => 'Acme',
            'device_model' => 'Book 14',
            'serial_number' => 'LAPTOP-INTAKE-001',
            'reported_problem' => 'Does not power on.',
            'device_condition' => 'Screen intact.',
            'accessories_received' => 'Power adapter.',
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i'),
            'expected_completion_at' => $scheduledAt->toDateString(),
            'employee_id' => $technician->id,
            'employee_ids' => [$this->installerEmployee()->id],
            'installation_address' => 'Should not be saved.',
            'site_requirements' => 'Should not be saved.',
            'additional_charge_description' => 'Diagnostic fee',
            'additional_charge_amount' => '25.00',
            'notes' => 'Handle with care.',
        ])->assertRedirect();

        $job = ServiceJob::query()->where('service_id', $service->id)->firstOrFail();
        $this->assertSame('scheduled', $job->status);
        $this->assertSame('laptop', $job->service_category);
        $this->assertSame('0.00', $job->service_price);
        $this->assertSame('25.00', $job->additional_charge_amount);
        $this->assertSame('Diagnostic fee', $job->additional_charge_description);
        $this->assertSame('Handle with care.', $job->service_notes);
        $this->assertNull($job->installation_address);
        $this->assertNull($job->site_requirements);
        $this->assertDatabaseHas('service_assignments', [
            'service_job_id' => $job->id,
            'employee_id' => $technician->id,
            'ended_at' => null,
        ]);
        $this->assertSame(1, $job->assignments()->whereNull('ended_at')->count());

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Repair started.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'notes' => 'Repair finished.',
        ])->assertRedirect();

        $sale = Sale::query()->where('service_job_id', $job->id)->firstOrFail();
        $this->assertSame('awaiting_payment', $job->fresh()->status);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'description' => 'Diagnostic fee',
            'unit_price' => '25.00',
            'line_total' => '25.00',
        ]);
        $this->assertSame('25.00', $sale->total);
    }

    public function test_repair_intake_rejects_a_selected_technician_with_the_wrong_specialization(): void
    {
        $cashier = $this->userWithRole('cashier');
        $service = Service::query()->create([
            'service_code' => 'REPAIR-LAPTOP-INVALID-ASSIGN',
            'name' => 'Laptop repair',
            'category' => 'laptop',
            'job_type' => 'repair',
            'default_price' => '300.00',
            'estimated_minutes' => 60,
            'is_active' => true,
        ]);
        $unqualifiedTechnician = $this->technicianEmployee();
        $unqualifiedTechnician->update(['service_specializations' => ['solar']]);
        $scheduledAt = now(config('app.business_timezone'))->addDay()->setTime(10, 0);

        $this->from(route('services.create'))->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'repair',
            'customer_id' => $this->customer()->id,
            'service_id' => $service->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i'),
            'employee_id' => $unqualifiedTechnician->id,
        ])->assertRedirect(route('services.create'))
            ->assertSessionHasErrors([
                'employee_id' => 'A selected employee is no longer available or qualified for this service schedule.',
            ]);

        $this->assertSame(0, ServiceJob::query()->count());
        $this->assertSame(0, ServiceAssignment::query()->count());
    }

    public function test_installation_intake_assigns_multiple_available_installers_and_excludes_repair_fields(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $service = Service::query()->create([
            'service_code' => 'INSTALL-TVBOX-INTAKE',
            'name' => 'TV box installation',
            'category' => 'tv_box',
            'job_type' => 'installation',
            'default_price' => '500.00',
            'estimated_minutes' => 90,
            'is_active' => true,
        ]);
        $firstInstaller = $this->installerEmployee();
        $firstInstaller->update(['service_specializations' => ['tv_box']]);
        $secondInstaller = $this->installerEmployee();
        $secondInstaller->update(['service_specializations' => ['tv_box']]);
        $scheduledAt = now(config('app.business_timezone'))->addDay()->setTime(10, 0);

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'installation',
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'device_type' => 'TV box receiver',
            'installation_address' => '18 Example Street, Manila',
            'site_requirements' => 'Clear line of sight.',
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i'),
            'employee_ids' => [$firstInstaller->id, $secondInstaller->id],
            'employee_id' => 999999,
            'serial_number' => 'REPAIR-ONLY',
            'reported_problem' => 'Repair-only field.',
            'expected_completion_at' => $scheduledAt->toDateString(),
            'additional_charge_description' => 'Cable materials',
            'additional_charge_amount' => '35.00',
            'notes' => 'Call before arrival.',
        ])->assertRedirect();

        $job = ServiceJob::query()->where('service_id', $service->id)->firstOrFail();
        $this->assertSame('scheduled', $job->status);
        $this->assertSame('tv_box', $job->installation_category);
        $this->assertSame('tv_box', $job->service_category);
        $this->assertSame('TV box receiver', $job->device_type);
        $this->assertNull($job->serial_number);
        $this->assertNull($job->expected_completion_at);
        $this->assertSame('35.00', $job->additional_charge_amount);
        $this->assertSame('Call before arrival.', $job->service_notes);
        $this->assertSame(2, $job->assignments()->whereNull('ended_at')->count());
        $this->assertDatabaseHas('service_assignments', [
            'service_job_id' => $job->id,
            'employee_id' => $firstInstaller->id,
            'ended_at' => null,
        ]);
        $this->assertDatabaseHas('service_assignments', [
            'service_job_id' => $job->id,
            'employee_id' => $secondInstaller->id,
            'ended_at' => null,
        ]);

        $warehouse = $this->warehouse('WH-001');
        $equipment = $this->productWithStock(2, 'pc', $warehouse);
        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $equipment->id,
            'warehouse_location_id' => $warehouse->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'notes' => 'Install TV box receiver.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Installation started.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'customer_signoff_confirmed' => '1',
            'notes' => 'Installation finished.',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('service_job_id', $job->id)->firstOrFail();
        $this->assertSame('awaiting_payment', $job->fresh()->status);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'description' => 'Cable materials',
            'line_total' => '35.00',
        ]);
        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => '100.00',
        ])->assertRedirect(route('sales.show', $sale));
        $this->assertSame('awaiting_payment', $job->fresh()->status);

        $sale->refresh();
        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => number_format((float) $sale->total - 100, 2, '.', ''),
        ])->assertRedirect(route('sales.show', $sale));
        $this->assertSame('completed', $job->fresh()->status);
    }

    public function test_installation_part_recording_rejects_insufficient_stock(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->installationJob($this->customer());
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(1, 'pc', $warehouse);

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.parts.store', $job), [
                'product_id' => $product->id,
                'warehouse_location_id' => $warehouse->id,
                'usage_type' => 'installed_product',
                'quantity' => '2',
                'notes' => 'Install two units.',
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors([
                'quantity' => 'There is not enough stock to record these parts.',
            ]);

        $this->assertSame('1.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(0, ServicePartUsed::query()->count());
        $this->assertSame(0, InventoryMovement::query()->where('movement_type', 'installation_product')->count());
    }

    public function test_installation_serial_numbers_cannot_be_reused_by_another_job(): void
    {
        $cashier = $this->userWithRole('cashier');
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(3, 'pc', $warehouse);
        $product->update(['requires_serial_number' => true]);
        $firstJob = $this->installationJob($this->customer(), 'JOB-INSTALL-001');
        $secondJob = $this->installationJob($this->customer(), 'JOB-INSTALL-002');

        $this->actingAs($cashier)->post(route('services.parts.store', $firstJob), [
            'product_id' => $product->id,
            'warehouse_location_id' => $warehouse->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'serial_numbers' => 'UNIT-SERIAL-001',
            'notes' => 'Install serialized product.',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(1, ServicePartUsed::query()->count());

        $this->actingAs($cashier)->from(route('services.show', $secondJob))
            ->post(route('services.parts.store', $secondJob), [
                'product_id' => $product->id,
                'warehouse_location_id' => $warehouse->id,
                'usage_type' => 'installed_product',
                'quantity' => '1',
                'serial_numbers' => 'UNIT-SERIAL-001',
                'notes' => 'Attempt duplicate serial.',
            ])->assertRedirect(route('services.show', $secondJob))
            ->assertSessionHasErrors([
                'serial_numbers' => 'One or more serial numbers are already linked to another installation.',
            ]);

        $this->assertSame(1, ServicePartUsed::query()->count());
        $this->assertSame('3.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
    }

    public function test_installation_completion_creates_one_order_and_completes_after_payment(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->installationJob($this->customer(), 'JOB-INSTALL-COMPLETE');
        $job->update([
            'status' => 'in_progress',
            'service_notes' => 'Install in the customer living room.',
        ]);
        $this->assignTechnician($cashier, $job, $this->installerEmployee());
        $warehouse = $this->warehouse('WH-001');
        $store = $this->warehouse('STORE-001');
        $installedProduct = $this->productWithStock(3, 'pc', $warehouse);
        $installedProduct->update([
            'requires_serial_number' => true,
            'warranty_period_months' => 24,
        ]);
        $material = $this->productWithStock(5, 'pc', $store);

        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $installedProduct->id,
            'warehouse_location_id' => $warehouse->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'serial_numbers' => 'INSTALL-UNIT-100',
            'notes' => 'Install display unit.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $material->id,
            'warehouse_location_id' => $store->id,
            'usage_type' => 'material',
            'quantity' => '2',
            'notes' => 'Mounting materials.',
        ])->assertRedirect();

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'customer_signoff_name' => 'Jordan Customer',
            'customer_signoff_notes' => 'Installation checked and accepted.',
            'notes' => 'Installation complete.',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $job->refresh();
        $sale = Sale::query()->findOrFail($job->sale_id);
        $this->assertSame('awaiting_payment', $job->status);
        $this->assertSame($cashier->id, $job->completed_by);
        $this->assertSame('Jordan Customer', $job->customer_signoff_name);
        $this->assertSame('pending_payment', $sale->status);
        $this->assertDatabaseHas('service_job_updates', [
            'service_job_id' => $job->id,
            'status' => 'service_finished',
            'notes' => 'Installation complete.',
        ]);
        $this->assertDatabaseHas('service_job_updates', [
            'service_job_id' => $job->id,
            'status' => 'awaiting_payment',
            'notes' => 'Sales order '.$sale->sale_number.' created; awaiting customer payment.',
        ]);
        $this->assertStringContainsString('Install in the customer living room.', $sale->notes);
        $this->assertStringContainsString('Mounting materials.', $sale->notes);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
        $this->assertSame(3, $sale->items()->count());
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'item_type' => 'service',
            'description' => 'Installation labor - '.$job->job_number,
            'line_total' => 300,
        ]);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $installedProduct->id,
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $material->id,
            'quantity' => 2,
        ]);
        $this->assertSame(1, $job->installedUnits()->count());
        $this->assertSame(
            $job->completed_at->setTimezone(config('app.business_timezone'))->toDateString(),
            $job->installedUnits()->firstOrFail()->warranty_started_at->toDateString(),
        );
        $this->assertDatabaseHas('service_job_installed_units', [
            'service_job_id' => $job->id,
            'product_id' => $installedProduct->id,
            'customer_id' => $job->customer_id,
            'serial_number' => 'INSTALL-UNIT-100',
            'warranty_period_months' => 24,
        ]);
        $this->assertSame('2.000', InventoryBalance::query()
            ->where('product_id', $installedProduct->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame('3.000', InventoryBalance::query()
            ->where('product_id', $material->id)
            ->where('location_id', $store->id)
            ->value('quantity'));
        $this->assertSame(2, InventoryMovement::query()
            ->whereIn('movement_type', ['installation_product', 'installation_material'])
            ->count());

        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => '100.00',
        ])->assertRedirect(route('sales.show', $sale));

        $job->refresh();
        $this->assertSame('awaiting_payment', $job->status);
        $this->assertSame('partial', $job->payment_status);

        $sale->refresh();
        $this->actingAs($cashier)->post(route('sales.payments.store', $sale), [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => 'cash',
            'amount_tendered' => number_format((float) $sale->total - 100, 2, '.', ''),
        ])->assertRedirect(route('sales.show', $sale));

        $this->assertSame('completed', $job->fresh()->status);
        $this->assertSame('paid', $job->fresh()->payment_status);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
        $this->assertSame(2, InventoryMovement::query()
            ->whereIn('movement_type', ['installation_product', 'installation_material'])
            ->count());
    }

    public function test_cancelling_an_installation_releases_reserved_stock_without_movement(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->installationJob($this->customer(), 'JOB-INSTALL-CANCEL');
        $job->update(['status' => 'in_progress']);
        $store = $this->warehouse('STORE-001');
        $product = $this->productWithStock(5, 'pc', $store);
        $product->update(['requires_serial_number' => true]);

        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $product->id,
            'warehouse_location_id' => $store->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'serial_numbers' => 'CANCELLED-UNIT-001',
            'notes' => 'Reserve installation unit.',
        ])->assertRedirect();

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'cancelled',
            'notes' => 'Installation cancelled by customer.',
        ])->assertRedirect();

        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertSame('5.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $store->id)
            ->value('quantity'));
        $this->assertSame(0, InventoryMovement::query()
            ->where('service_job_id', $job->id)
            ->where('movement_type', 'service_part_return')
            ->count());

        $replacementJob = $this->installationJob($this->customer(), 'JOB-INSTALL-CANCEL-RETRY');
        $this->actingAs($cashier)->post(route('services.parts.store', $replacementJob), [
            'product_id' => $product->id,
            'warehouse_location_id' => $store->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'serial_numbers' => 'CANCELLED-UNIT-001',
            'notes' => 'Reuse returned unit.',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('5.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $store->id)
            ->value('quantity'));
    }

    public function test_hr_cannot_complete_an_assigned_installation_job(): void
    {
        $cashier = $this->userWithRole('cashier');
        $hrStaff = $this->userWithRole('hr_staff');
        $job = $this->installationJob($this->customer(), 'JOB-INSTALL-AUTH');
        $job->update(['status' => 'in_progress']);
        $this->assignTechnician($cashier, $job, $this->installerEmployee());

        $this->actingAs($hrStaff)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'customer_signoff_confirmed' => '1',
            'notes' => 'Unauthorized completion attempt.',
        ])->assertForbidden();

        $this->assertSame('in_progress', $job->fresh()->status);
        $this->assertNull($job->fresh()->sale_id);
        $this->assertSame(0, Sale::query()->count());
    }

    public function test_assigned_installer_can_finish_an_installation_without_a_user_role(): void
    {
        $cashier = $this->userWithRole('cashier');
        $technicianUser = User::factory()->create();
        $technician = $this->installerEmployee();
        $technician->update(['user_id' => $technicianUser->id]);
        $job = $this->installationJob($this->customer(), 'JOB-INSTALL-TECH');
        $job->update(['status' => 'in_progress']);
        $this->assignTechnician($cashier, $job, $technician);
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(2, 'pc', $warehouse);

        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $product->id,
            'warehouse_location_id' => $warehouse->id,
            'usage_type' => 'installed_product',
            'quantity' => '1',
            'notes' => 'Install unit.',
        ])->assertRedirect();

        $this->actingAs($technicianUser)->get(route('services.show', $job))
            ->assertOk()
            ->assertSee('Update job');
        $this->actingAs($technicianUser)->post(route('services.updates.store', $job), [
            'status' => 'service_finished',
            'customer_signoff_confirmed' => '1',
            'notes' => 'Installation completed by assigned technician.',
        ])->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('awaiting_payment', $job->fresh()->status);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
    }

    public function test_only_one_job_can_complete_against_the_last_available_unit(): void
    {
        $cashier = $this->userWithRole('cashier');
        $warehouse = $this->warehouse('WH-001');
        $product = $this->productWithStock(1, 'pc', $warehouse);
        $firstJob = $this->serviceJob($this->customer(), 'JOB-TEST-001');
        $secondJob = $this->serviceJob($this->customer(), 'JOB-TEST-002');

        $this->assignTechnician($cashier, $firstJob, $this->technicianEmployee());
        $firstJob->update(['status' => 'in_progress']);
        $this->actingAs($cashier)->post(route('services.parts.store', $firstJob), [
            'product_id' => $product->id,
            'warehouse_location_id' => $warehouse->id,
            'quantity' => '1',
            'notes' => 'Part reserved for repair.',
        ])->assertRedirect();
        $this->actingAs($cashier)->from(route('services.show', $secondJob))
            ->post(route('services.parts.store', $secondJob), [
                'product_id' => $product->id,
                'warehouse_location_id' => $warehouse->id,
                'quantity' => '1',
                'notes' => 'Part already reserved for another repair.',
            ])->assertRedirect(route('services.show', $secondJob))
            ->assertSessionHasErrors('quantity');

        $this->actingAs($cashier)->post(route('services.updates.store', $firstJob), [
            'status' => 'service_finished',
            'notes' => 'First repair complete.',
        ])->assertRedirect();
        $this->assertSame('awaiting_payment', $firstJob->fresh()->status);
        $this->assertSame('pending', $secondJob->fresh()->status);
        $this->assertSame(1, Sale::query()->where('service_job_id', $firstJob->id)->count());
        $this->assertSame(0, Sale::query()->where('service_job_id', $secondJob->id)->count());
        $this->assertSame('0.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(1, InventoryMovement::query()->where('movement_type', 'service_part')->count());
    }

    public function test_completion_rolls_back_order_and_status_if_warehouse_stock_is_no_longer_available(): void
    {
        $cashier = $this->userWithRole('cashier');
        $warehouse = $this->warehouse('WH-001');
        $technician = $this->technicianEmployee();
        $job = $this->serviceJob($this->customer());
        $product = $this->productWithStock(2, 'pc', $warehouse);
        $this->assignTechnician($cashier, $job, $technician);

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Repair started.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.parts.store', $job), [
            'product_id' => $product->id,
            'warehouse_location_id' => $warehouse->id,
            'quantity' => '2',
            'notes' => 'Part used during repair.',
        ])->assertRedirect();

        DB::transaction(function () use ($cashier, $product, $warehouse): void {
            app(StockLedger::class)->change(
                $product,
                $warehouse,
                -1000,
                'adjustment',
                $cashier,
                'Test stock became unavailable.',
                fromLocation: $warehouse,
            );
        });

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.updates.store', $job), [
                'status' => 'service_finished',
                'notes' => 'Repair complete.',
            ])->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors('quantity');

        $this->assertSame('in_progress', $job->fresh()->status);
        $this->assertNull($job->fresh()->sale_id);
        $this->assertSame(0, Sale::query()->count());
        $this->assertSame('1.000', InventoryBalance::query()
            ->where('product_id', $product->id)
            ->where('location_id', $warehouse->id)
            ->value('quantity'));
        $this->assertSame(0, InventoryMovement::query()->where('movement_type', 'service_part')->count());
    }

    public function test_cashier_cannot_create_a_sales_order_before_repair_completion(): void
    {
        $cashier = $this->userWithRole('cashier');
        $job = $this->serviceJob($this->customer());

        $this->actingAs($cashier)->from(route('services.show', $job))
            ->post(route('services.orders.store', $job))
            ->assertRedirect(route('services.show', $job))
            ->assertSessionHasErrors([
                'order' => 'Only finished repairs can have a sales order.',
            ]);

        $this->assertSame(0, Sale::query()->count());
        $this->assertSame('pending', $job->fresh()->status);
    }

    public function test_cashier_can_create_a_customer_with_a_generated_number(): void
    {
        $cashier = $this->userWithRole('cashier');

        $this->actingAs($cashier)->post(route('customers.store'), [
            'name' => 'Jordan Customer',
            'email' => 'jordan@example.test',
            'phone' => '555-0134',
        ])->assertRedirect(route('customers.index'));

        $customer = Customer::query()->firstOrFail();
        $this->assertStringStartsWith('CUS-', $customer->customer_number);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'customers.created',
            'subject_id' => $customer->id,
        ]);
    }

    public function test_catalog_service_order_supports_multiple_lines_vat_and_immediate_payment(): void
    {
        $cashier = $this->userWithRole('cashier');
        $customer = $this->customer();
        $measurementService = Service::query()->create([
            'service_code' => 'TEST-PRINT-MEASURE',
            'name' => 'Test measured print',
            'category' => 'Test printing',
            'job_type' => 'printing',
            'default_price' => '500.00',
            'pricing_method' => 'measurement',
            'is_active' => true,
        ]);
        $pageService = Service::query()->create([
            'service_code' => 'TEST-PRINT-PAGE',
            'name' => 'Test document print',
            'category' => 'Test printing',
            'job_type' => 'printing',
            'default_price' => '10.00',
            'pricing_method' => 'per_page',
            'is_active' => true,
        ]);

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'service',
            'schedule_option' => 'service_now',
            'customer_mode' => 'existing',
            'customer_id' => $customer->id,
            'job_lines' => [
                [
                    'job_type' => 'printing',
                    'category' => 'Test printing',
                    'service_id' => $measurementService->id,
                    'quantity' => '2.000',
                    'width' => '2.000',
                    'height' => '1.000',
                    'unit_rate' => '500.00',
                    'discount_amount' => '100.00',
                ],
                [
                    'job_type' => 'printing',
                    'category' => 'Test printing',
                    'service_id' => $pageService->id,
                    'quantity' => '5.000',
                    'unit_rate' => '',
                    'discount_amount' => '0.00',
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => '2000.00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $job = ServiceJob::query()->where('job_type', 'service')->firstOrFail();
        $sale = Sale::query()->where('service_job_id', $job->id)->firstOrFail();
        $this->assertSame('completed', $job->status);
        $this->assertSame('paid', $job->payment_status);
        $this->assertSame('2050.00', $job->service_price);
        $this->assertSame('100.00', $job->service_discount);
        $this->assertSame('1950.00', $sale->total);
        $this->assertSame('1741.07', $sale->subtotal);
        $this->assertSame('208.93', $sale->tax_amount);
        $this->assertSame(2, $job->serviceLines()->count());
        $this->assertSame(2, $sale->items()->where('item_type', 'service')->whereNull('product_id')->count());
        $this->assertDatabaseHas('payments', [
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => '1950.00',
            'tendered_amount' => '2000.00',
            'change_amount' => '50.00',
        ]);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
    }

    public function test_scheduled_catalog_service_completes_once_and_creates_its_order(): void
    {
        $cashier = $this->userWithRole('cashier');
        $service = Service::query()->create([
            'service_code' => 'TEST-LOGO-DESIGN',
            'name' => 'Test logo design',
            'category' => 'Test design',
            'job_type' => 'design',
            'default_price' => '1200.00',
            'pricing_method' => 'fixed',
            'is_active' => true,
        ]);
        $scheduledAt = now(config('app.business_timezone'))->addDay()->startOfHour();

        $this->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'service',
            'schedule_option' => 'schedule_later',
            'scheduled_at' => $scheduledAt->format('Y-m-d\\TH:i'),
            'customer_mode' => 'existing',
            'customer_id' => $this->customer()->id,
            'job_lines' => [[
                'job_type' => 'design',
                'category' => 'Test design',
                'service_id' => $service->id,
                'quantity' => '1.000',
                'unit_rate' => '',
                'discount_amount' => '0.00',
            ]],
        ])->assertRedirect();

        $job = ServiceJob::query()->where('job_type', 'service')->firstOrFail();
        $this->assertSame('pending', $job->status);
        $this->assertSame('unpaid', $job->payment_status);
        $this->assertNotNull($job->scheduled_at);

        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'in_progress',
            'notes' => 'Design work started.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'completed',
            'notes' => 'Design delivered.',
        ])->assertRedirect();
        $this->actingAs($cashier)->post(route('services.updates.store', $job), [
            'status' => 'completed',
            'notes' => 'Confirm completion.',
        ])->assertRedirect();

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertSame('unpaid', $job->payment_status);
        $this->assertSame(1, Sale::query()->where('service_job_id', $job->id)->count());
    }

    public function test_catalog_service_rejects_missing_measurements_and_zero_rate(): void
    {
        $cashier = $this->userWithRole('cashier');
        $service = Service::query()->create([
            'service_code' => 'TEST-ZERO-RATE',
            'name' => 'Test tarpaulin',
            'category' => 'Test format',
            'job_type' => 'printing',
            'default_price' => '0.00',
            'pricing_method' => 'measurement',
            'is_active' => true,
        ]);

        $this->from(route('services.create'))->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'service',
            'schedule_option' => 'service_now',
            'customer_mode' => 'existing',
            'customer_id' => $this->customer()->id,
            'job_lines' => [[
                'service_id' => $service->id,
                'quantity' => '1.000',
                'unit_rate' => '',
                'discount_amount' => '0.00',
            ]],
        ])->assertRedirect(route('services.create'))
            ->assertSessionHasErrors(['job_lines.0.width']);

        $this->from(route('services.create'))->actingAs($cashier)->post(route('services.store'), [
            'job_type' => 'service',
            'schedule_option' => 'service_now',
            'customer_mode' => 'existing',
            'customer_id' => $this->customer()->id,
            'job_lines' => [[
                'service_id' => $service->id,
                'quantity' => '1.000',
                'width' => '2.000',
                'height' => '1.000',
                'unit_rate' => '',
                'discount_amount' => '0.00',
            ]],
        ])->assertRedirect(route('services.create'))
            ->assertSessionHasErrors(['job_lines.0.unit_rate']);

        $this->assertSame(0, ServiceJob::query()->where('job_type', 'service')->count());
        $this->assertSame(0, Sale::query()->count());
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }

    private function customer(): Customer
    {
        return Customer::query()->create([
            'customer_number' => 'CUS-TEST-'.str_pad((string) (Customer::query()->count() + 1), 3, '0', STR_PAD_LEFT),
            'name' => 'Service Customer',
            'phone' => '555-0101',
        ]);
    }

    private function serviceJob(Customer $customer, string $jobNumber = 'JOB-TEST-001'): ServiceJob
    {
        return ServiceJob::query()->create([
            'job_number' => $jobNumber,
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'reported_problem' => 'Does not start.',
            'requested_service' => 'Diagnose power issue.',
            'service_price' => 200,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);
    }

    private function installationJob(Customer $customer, string $jobNumber = 'JOB-INSTALL-TEST'): ServiceJob
    {
        return ServiceJob::query()->create([
            'job_number' => $jobNumber,
            'job_type' => 'installation',
            'customer_id' => $customer->id,
            'device_type' => 'Installation',
            'reported_problem' => 'Installation job',
            'service_price' => 300,
            'installation_address' => '18 Example Street, Manila',
            'scheduled_at' => now()->addDay(),
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);
    }

    private function technicianEmployee(?string $serviceFee = null): Employee
    {
        $count = Employee::query()->count() + 1;
        $employee = Employee::query()->create([
            'employee_number' => 'EMP-TECH-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT),
            'first_name' => 'Tech',
            'last_name' => 'Employee '.$count,
            'position_id' => Position::query()->where('code', 'TECHNICIAN')->value('id'),
            'employment_type' => 'full_time',
            'status' => 'active',
            'service_fee_per_completed_repair' => $serviceFee,
        ]);
        $this->scheduleEmployee($employee);

        return $employee;
    }

    private function installerEmployee(): Employee
    {
        $count = Employee::query()->count() + 1;
        $employee = Employee::query()->create([
            'employee_number' => 'EMP-INSTALLER-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT),
            'first_name' => 'Install',
            'last_name' => 'Employee '.$count,
            'position_id' => Position::query()->where('code', 'INSTALLER')->value('id'),
            'employment_type' => 'full_time',
            'status' => 'active',
        ]);
        $this->scheduleEmployee($employee);

        return $employee;
    }

    private function scheduleEmployee(Employee $employee): void
    {
        $today = now(config('app.business_timezone'))->toDateString();
        foreach (range(1, 7) as $weekday) {
            WorkSchedule::query()->create([
                'employee_id' => $employee->id,
                'weekday' => $weekday,
                'starts_at' => '00:00:00',
                'ends_at' => '23:59:59',
                'break_minutes' => 0,
                'effective_from' => $today,
            ]);
        }
    }

    private function recordAttendance(Employee $employee, string $status): void
    {
        Attendance::query()->create([
            'employee_id' => $employee->id,
            'attendance_date' => now(config('app.business_timezone'))->toDateString(),
            'status' => $status,
            'break_minutes' => 0,
            'late_minutes' => 0,
            'overtime_minutes' => 0,
        ]);
    }

    private function assignTechnician(User $cashier, ServiceJob $job, Employee $employee): void
    {
        ServiceAssignment::query()->create([
            'service_job_id' => $job->id,
            'employee_id' => $employee->id,
            'assigned_by' => $cashier->id,
            'assigned_at' => now(),
        ]);
        if ($job->status === 'pending') {
            $job->status = $job->job_type === 'installation' && $job->scheduled_at !== null
                ? 'scheduled'
                : 'assigned';
            $job->save();
        }
    }

    private function warehouse(string $code): WarehouseLocation
    {
        return WarehouseLocation::query()->where('code', $code)->firstOrFail();
    }

    private function productWithStock(float $quantity, string $unitAbbreviation, WarehouseLocation $warehouse): Product
    {
        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', $unitAbbreviation)->value('id'),
            'sku' => 'PART-TEST-'.str_pad((string) (Product::query()->count() + 1), 3, '0', STR_PAD_LEFT),
            'name' => 'Power module '.(Product::query()->count() + 1),
            'purchase_price' => 100,
            'selling_price' => 175,
            'stock_on_hand' => $quantity,
            'reorder_level' => 1,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);

        InventoryMovement::query()->create([
            'product_id' => $product->id,
            'to_location_id' => $warehouse->id,
            'movement_type' => 'opening_balance',
            'quantity' => $quantity,
            'unit_cost' => 100,
            'notes' => 'Test opening stock.',
        ]);
        InventoryBalance::query()->create([
            'location_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
        ]);

        return $product;
    }

    private function addStock(
        Product $product,
        WarehouseLocation $location,
        float $quantity,
        User $cashier,
    ): void {
        DB::transaction(function () use ($product, $location, $quantity, $cashier): void {
            app(StockLedger::class)->change(
                $product,
                $location,
                (int) round($quantity * 1000),
                'opening_balance',
                $cashier,
                'Test opening stock.',
                toLocation: $location,
            );
        });
    }

    private function recordIssuedPart(
        User $cashier,
        ServiceJob $job,
        Product $product,
        WarehouseLocation $location,
        float $quantity,
    ): ServicePartUsed {
        $movement = DB::transaction(fn (): InventoryMovement => app(StockLedger::class)->change(
            $product,
            $location,
            -(int) round($quantity * 1000),
            'service_part',
            $cashier,
            'Test part issued for service job.',
            ServiceJob::class,
            $job->id,
            fromLocation: $location,
            serviceJobId: $job->id,
        ));

        return ServicePartUsed::query()->create([
            'service_job_id' => $job->id,
            'product_id' => $product->id,
            'warehouse_location_id' => $location->id,
            'inventory_movement_id' => $movement->id,
            'recorded_by' => $cashier->id,
            'quantity' => $quantity,
            'unit_cost' => $product->purchase_price,
            'notes' => 'Part issued for a test.',
        ]);
    }
}
