<?php

namespace App\Http\Controllers\Services;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ServiceAssignment;
use App\Models\ServiceJob;
use App\Models\ServiceJobInstalledUnit;
use App\Models\ServiceJobUpdate;
use App\Models\ServicePartUsed;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Services\Hr\EmployeeServiceFeeAccrual;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use App\Services\ServiceJobBillingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ServiceJobController extends Controller
{
    private const STATUS_LABELS = [
        'pending' => 'Pending',
        'scheduled' => 'Scheduled',
        'diagnosed' => 'Diagnosed',
        'in_progress' => 'In progress',
        'waiting_for_parts' => 'Waiting for parts',
        'completed' => 'Completed',
        'sales_order_created' => 'Sales order created',
        'closed' => 'Closed',
        'released' => 'Released',
        'cancelled' => 'Cancelled',
    ];

    private const REPAIR_STATUS_TRANSITIONS = [
        'pending' => ['diagnosed', 'in_progress', 'cancelled'],
        'diagnosed' => ['in_progress', 'waiting_for_parts', 'cancelled'],
        'in_progress' => ['waiting_for_parts', 'completed', 'cancelled'],
        'waiting_for_parts' => ['in_progress', 'cancelled'],
        'completed' => [],
        'released' => [],
        'cancelled' => [],
    ];

    private const INSTALLATION_STATUS_TRANSITIONS = [
        'pending' => ['scheduled', 'cancelled'],
        'scheduled' => ['in_progress', 'cancelled'],
        'in_progress' => ['completed', 'cancelled'],
        'completed' => [],
        'sales_order_created' => [],
        'closed' => [],
        'cancelled' => [],
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:all,pending,scheduled,diagnosed,in_progress,waiting_for_parts,completed,sales_order_created,closed,released,cancelled'],
            'job_type' => ['nullable', 'string', 'in:all,repair,installation'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';
        $jobType = $filters['job_type'] ?? 'all';
        $jobs = ServiceJob::query()
            ->with(['customer', 'assignments' => fn ($query) => $query
                ->with(['technician', 'employee'])
                ->latest('assigned_at')])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('job_number', 'like', '%'.$search.'%')
                        ->orWhere('device_type', 'like', '%'.$search.'%')
                        ->orWhere('serial_number', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn (Builder $customers) => $customers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($jobType !== 'all', fn (Builder $query) => $query->where('job_type', $jobType))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('services.index', [
            'jobs' => $jobs,
            'search' => $search,
            'status' => $status,
            'jobType' => $jobType,
            'openJobCount' => ServiceJob::query()->whereNotIn('status', ['completed', 'closed', 'released', 'cancelled'])->count(),
            'completedJobCount' => ServiceJob::query()->whereIn('status', ['completed', 'sales_order_created', 'closed', 'released'])->count(),
            'technicians' => $request->user()->hasPermission('services.assign')
                ? $this->technicianRoster()
                : collect(),
        ]);
    }

    public function statusUpdates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => ['required', 'date'],
        ]);
        $cursor = now()->subSeconds(2);
        $since = Carbon::parse($validated['since'])->utc();
        $changedJobs = ServiceJob::query()
            ->where('updated_at', '>', $since)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->get(['id', 'status', 'updated_at'])
            ->map(fn (ServiceJob $job): array => [
                'id' => $job->id,
                'status' => $job->status,
                'statusLabel' => str($job->status)->replace('_', ' ')->title()->toString(),
                'updatedAt' => $job->updated_at?->toIso8601String(),
            ]);

        return response()->json([
            'openJobCount' => ServiceJob::query()
                ->whereNotIn('status', ['completed', 'closed', 'released', 'cancelled'])
                ->count(),
            'completedJobCount' => ServiceJob::query()
                ->whereIn('status', ['completed', 'sales_order_created', 'closed', 'released'])
                ->count(),
            'changedJobs' => $changedJobs,
            'cursor' => $cursor->toIso8601String(),
        ]);
    }

    public function create(): View
    {
        return view('services.create', [
            'customers' => Customer::query()->orderBy('name')->get(['id', 'customer_number', 'name', 'phone', 'address']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->mergeIfMissing(['job_type' => 'repair']);
        $validated = $request->validate([
            'job_type' => ['required', Rule::in(['repair', 'installation'])],
            'customer_id' => ['nullable', 'required_without:customer_name', 'integer', 'exists:customers,id'],
            'customer_name' => ['nullable', 'required_without:customer_id', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:254'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'customer_address' => ['nullable', 'string', 'max:5000'],
            'customer_contact' => ['nullable', 'string', 'max:40'],
            'device_type' => ['nullable', 'required_if:job_type,repair', 'string', 'max:80'],
            'device_brand' => ['nullable', 'string', 'max:100'],
            'device_model' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'reported_problem' => ['nullable', 'required_if:job_type,repair', 'string', 'max:5000'],
            'requested_service' => ['nullable', 'string', 'max:5000'],
            'service_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'expected_completion_at' => ['exclude_unless:job_type,repair', 'nullable', 'date', 'after_or_equal:today'],
            'installation_address' => ['exclude_unless:job_type,installation', 'nullable', 'string', 'max:5000'],
            'installation_category' => ['exclude_unless:job_type,installation', 'required', 'string', 'in:tv_box,solar,security_system,general,other'],
            'scheduled_at' => ['exclude_unless:job_type,installation', 'required', 'date'],
            'installation_notes' => ['exclude_unless:job_type,installation', 'nullable', 'string', 'max:5000'],
        ]);

        $businessTimezone = (string) config('app.business_timezone');
        $scheduledAt = null;
        if ($validated['job_type'] === 'installation') {
            $scheduledAt = Carbon::parse($validated['scheduled_at'], $businessTimezone);

            if ($scheduledAt->isPast()) {
                throw ValidationException::withMessages([
                    'scheduled_at' => 'The installation must be scheduled for a future date and time.',
                ]);
            }

            $scheduledAt = $scheduledAt->utc();
        }

        $job = DB::transaction(function () use ($validated, $request, $scheduledAt): ServiceJob {
            if (! empty($validated['customer_id'])) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($validated['customer_id']);
            } else {
                $customer = Customer::query()->create([
                    'customer_number' => 'CUS-'.Str::upper((string) Str::ulid()),
                    'name' => $validated['customer_name'],
                    'email' => $validated['customer_email'] ?? null,
                    'phone' => $validated['customer_phone'] ?? null,
                    'address' => $validated['customer_address'] ?? null,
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
            }

            $installationAddress = trim($validated['installation_address'] ?? '') ?: $customer->address;
            if ($validated['job_type'] === 'installation' && trim((string) $installationAddress) === '') {
                throw ValidationException::withMessages([
                    'installation_address' => 'Enter an installation address or add an address to the customer record.',
                ]);
            }

            $job = ServiceJob::query()->create([
                'job_number' => 'JOB-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                'job_type' => $validated['job_type'],
                'customer_id' => $customer->id,
                'customer_contact' => ($validated['customer_contact'] ?? null) ?: $customer->phone,
                'device_type' => $validated['job_type'] === 'installation'
                    ? 'Installation'
                    : $validated['device_type'],
                'device_brand' => $validated['device_brand'] ?? null,
                'device_model' => $validated['device_model'] ?? null,
                'serial_number' => $validated['serial_number'] ?? null,
                'reported_problem' => $validated['job_type'] === 'installation'
                    ? 'Installation job'
                    : $validated['reported_problem'],
                'requested_service' => $validated['job_type'] === 'installation'
                    ? null
                    : ($validated['requested_service'] ?? null),
                'service_price' => $validated['service_price'],
                'expected_completion_at' => $validated['expected_completion_at'] ?? null,
                'installation_address' => $validated['job_type'] === 'installation'
                    ? $installationAddress
                    : null,
                'installation_category' => $validated['job_type'] === 'installation'
                    ? $validated['installation_category']
                    : null,
                'scheduled_at' => $scheduledAt,
                'service_notes' => $validated['installation_notes'] ?? null,
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'created_by' => $request->user()->id,
            ]);

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => 'pending',
                'notes' => 'Service job created.',
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.job_created',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['job_number' => $job->job_number, 'customer_id' => $customer->id],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $job;
        });

        return redirect()
            ->route('services.show', $job)
            ->with('status', 'Service job created.');
    }

    public function show(Request $request, ServiceJob $serviceJob): View
    {
        $this->authorizeJobAccess($serviceJob, $request->user(), 'services.view');
        $serviceJob->load([
            'customer',
            'creator',
            'completedBy',
            'sale.payments.receivedBy',
            'installedUnits.product',
            'assignments' => fn ($query) => $query->with(['technician', 'employee', 'assignedBy'])->latest('assigned_at'),
            'updates' => fn ($query) => $query->with('user')->latest(),
            'partsUsed' => fn ($query) => $query->with([
                'product',
                'warehouseLocation',
                'inventoryMovement.fromLocation',
            ])->latest(),
        ]);
        $hasActiveAssignment = $serviceJob->assignments->contains(
            fn (ServiceAssignment $assignment): bool => $assignment->ended_at === null,
        );
        $canUpdateJob = $request->user()->hasPermission('services.update')
            || $request->user()->hasPermission('services.assign')
            || $serviceJob->assignments->contains(fn (ServiceAssignment $assignment): bool => $assignment->ended_at === null
                && ((int) $assignment->technician_id === (int) $request->user()->id
                    || (int) $assignment->employee?->user_id === (int) $request->user()->id));

        $technicians = $request->user()->hasPermission('services.assign')
            ? $this->technicianRoster($serviceJob)
            : collect();
        $stockLocations = WarehouseLocation::query()
            ->whereIn('location_type', [
                WarehouseLocation::TYPE_WAREHOUSE,
                WarehouseLocation::TYPE_STORE,
            ])
            ->orderByRaw("CASE WHEN location_type = 'warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'location_type']);
        $stockLocationIds = $stockLocations->pluck('id');

        return view('services.show', [
            'job' => $serviceJob,
            'technicians' => $technicians,
            'stockLocations' => $stockLocations,
            'hasActiveAssignment' => $hasActiveAssignment,
            'canUpdateJob' => $canUpdateJob,
            'statusOptions' => $this->statusOptions($serviceJob, $hasActiveAssignment),
            'products' => $request->user()->hasPermission('services.parts.record')
                ? Product::query()
                    ->where('is_active', true)
                    ->where('tracks_inventory', true)
                    ->with([
                        'unit:id,name,abbreviation',
                        'inventoryBalances' => fn ($query) => $query->whereIn('location_id', $stockLocationIds),
                    ])
                    ->orderBy('name')
                    ->get(['id', 'name', 'sku', 'unit_id', 'requires_serial_number', 'warranty_period_months'])
                : collect(),
        ]);
    }

    public function assign(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        $validated = $serviceJob->job_type === 'installation'
            ? $request->validate([
                'assignees' => ['required', 'array', 'min:1'],
                'assignees.*' => ['required', 'integer', 'distinct', 'exists:employees,id'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ])
            : $request->validate([
                'assignee' => ['required', 'string', 'regex:/^employee:[1-9][0-9]*$/'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ]);
        $employeeIds = $serviceJob->job_type === 'installation'
            ? array_map('intval', $validated['assignees'])
            : [(int) explode(':', $validated['assignee'], 2)[1]];

        DB::transaction(function () use ($validated, $serviceJob, $request, $employeeIds): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);

            if (in_array($job->status, ['completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'assignee' => 'A closed service job cannot be reassigned.',
                ]);
            }

            $employees = Employee::query()
                ->where('status', 'active')
                ->whereHas('position', fn (Builder $query) => $query->where('code', 'TECHNICIAN'))
                ->whereKey($employeeIds)
                ->lockForUpdate()
                ->get();

            if ($employees->count() !== count($employeeIds)) {
                throw ValidationException::withMessages([
                    'assignees' => 'Choose active employees with the Technician position.',
                ]);
            }

            $unavailableEmployeeIds = Attendance::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('attendance_date', today())
                ->whereIn('status', ['absent', 'on_leave'])
                ->pluck('employee_id');

            if ($unavailableEmployeeIds->isNotEmpty()) {
                $errorKey = $job->job_type === 'installation' ? 'assignees' : 'assignee';
                $message = $job->job_type === 'installation'
                    ? 'A selected technician is unavailable based on today\'s attendance.'
                    : 'This technician is unavailable based on today\'s attendance.';
                throw ValidationException::withMessages([
                    $errorKey => $message,
                ]);
            }

            $employeeUserIds = $employees->pluck('user_id')->filter()->values();
            $hasActiveJob = ServiceAssignment::query()
                ->whereNull('ended_at')
                ->where('service_job_id', '!=', $job->id)
                ->whereHas('serviceJob', fn (Builder $query) => $query
                    ->whereNotIn('status', ['completed', 'sales_order_created', 'closed', 'released', 'cancelled']))
                ->where(function (Builder $query) use ($employeeIds, $employeeUserIds): void {
                    $query->whereIn('employee_id', $employeeIds);

                    if ($employeeUserIds->isNotEmpty()) {
                        $query->orWhereIn('technician_id', $employeeUserIds);
                    }
                })
                ->lockForUpdate()
                ->exists();

            if ($hasActiveJob) {
                $errorKey = $job->job_type === 'installation' ? 'assignees' : 'assignee';
                $message = $job->job_type === 'installation'
                    ? 'A selected technician already has an active service job.'
                    : 'This technician already has an active service job.';
                throw ValidationException::withMessages([
                    $errorKey => $message,
                ]);
            }

            $activeAssignments = $job->assignments()->whereNull('ended_at')->get();
            $activeEmployeeIds = $activeAssignments->pluck('employee_id')->filter()->map(fn ($id): int => (int) $id);
            $job->assignments()
                ->whereNull('ended_at')
                ->where(function (Builder $query) use ($employeeIds): void {
                    $query->whereNull('employee_id')
                        ->orWhereNotIn('employee_id', $employeeIds);
                })
                ->update(['ended_at' => now()]);
            $newEmployees = $employees->reject(fn (Employee $employee): bool => $activeEmployeeIds->contains($employee->id));
            foreach ($newEmployees as $employee) {
                ServiceAssignment::query()->create([
                    'service_job_id' => $job->id,
                    'employee_id' => $employee->id,
                    'assigned_by' => $request->user()->id,
                    'assigned_at' => now(),
                    'notes' => $validated['notes'] ?? null,
                ]);
            }

            $technicianNames = $employees->map(fn (Employee $employee): string => $employee->fullName())->implode(', ');

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => $validated['notes'] ?? 'Assigned to '.$technicianNames.'.',
                'metadata' => ['employee_ids' => $employeeIds],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.job_assigned',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['employee_ids' => $employeeIds],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('status', 'Technician assignments updated.');
    }

    public function update(
        Request $request,
        ServiceJob $serviceJob,
        EmployeeServiceFeeAccrual $serviceFeeAccrual,
        ServiceJobBillingService $billing,
        StockLedger $stockLedger,
    ): RedirectResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in([
                'pending',
                'scheduled',
                'diagnosed',
                'in_progress',
                'waiting_for_parts',
                'completed',
                'closed',
                'cancelled',
            ])],
            'notes' => ['required', 'string', 'max:2000'],
            'customer_signoff_confirmed' => ['nullable', 'boolean'],
            'customer_signoff_name' => ['nullable', 'string', 'max:255'],
            'customer_signoff_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($validated, $serviceJob, $request, $serviceFeeAccrual, $billing, $stockLedger): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user(), 'services.update');

            if ($validated['status'] !== $job->status
                && ! in_array($validated['status'], $this->statusTransitions($job)[$job->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => 'The service job cannot move from its current status to the selected status.',
                ]);
            }

            $wasCompleted = $job->status === 'completed';
            $recordInstallationCompletion = ! $wasCompleted
                && $validated['status'] === 'completed'
                && $job->job_type === 'installation';
            $createdSaleNumber = null;

            if (! $wasCompleted && $validated['status'] === 'completed'
                && ! $job->assignments()->whereNull('ended_at')->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'Assign at least one technician before completing the job.',
                ]);
            }

            if (! $wasCompleted && $validated['status'] === 'completed' && $job->job_type === 'installation') {
                $hasInstalledProduct = $job->partsUsed()
                    ->whereNull('removed_at')
                    ->where('usage_type', 'installed_product')
                    ->exists();
                if (! $hasInstalledProduct) {
                    throw ValidationException::withMessages([
                        'status' => 'Record at least one product to install before completing this job.',
                    ]);
                }

                if (! ($validated['customer_signoff_confirmed'] ?? false)
                    && trim($validated['customer_signoff_name'] ?? '') === '') {
                    throw ValidationException::withMessages([
                        'customer_signoff_confirmed' => 'Record the customer sign-off name or confirm the sign-off checkbox.',
                    ]);
                }
            }

            $job->status = $validated['status'];
            if ($job->status === 'completed' && $job->completed_at === null) {
                $job->completed_at = now();
                $job->completed_by = $request->user()->id;
                if ($job->job_type === 'installation') {
                    $job->customer_signoff_confirmed = (bool) ($validated['customer_signoff_confirmed'] ?? false);
                    $job->customer_signoff_name = trim($validated['customer_signoff_name'] ?? '') ?: null;
                    $job->customer_signoff_notes = $validated['customer_signoff_notes'] ?? null;
                }
            }
            $job->save();

            if (! $wasCompleted && $job->status === 'completed') {
                if ($job->job_type === 'repair') {
                    $serviceFeeAccrual->recordCompletedRepair($job, $request->user());
                }
                $sale = $billing->createOrder(
                    $job,
                    $request->user(),
                    $request->ip(),
                    $request->userAgent(),
                );
                $createdSaleNumber = $sale->sale_number;
                $job->sale_id = $sale->id;
                if ($job->job_type === 'installation') {
                    $job->status = 'sales_order_created';
                }
                $job->save();
                $job->assignments()->whereNull('ended_at')->update(['ended_at' => now()]);

                if ($recordInstallationCompletion) {
                    ServiceJobUpdate::query()->create([
                        'service_job_id' => $job->id,
                        'user_id' => $request->user()->id,
                        'status' => 'completed',
                        'notes' => $validated['notes'],
                        'metadata' => [
                            'customer_signoff_confirmed' => $job->customer_signoff_confirmed,
                            'customer_signoff_name' => $job->customer_signoff_name,
                        ],
                    ]);
                }
            } elseif ($job->status === 'cancelled') {
                $this->returnIssuedParts($job, $request, $stockLedger);
                $job->assignments()->whereNull('ended_at')->update(['ended_at' => now()]);
            }

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => $recordInstallationCompletion
                    ? 'Sales order '.$createdSaleNumber.' created.'
                    : $validated['notes'],
                'metadata' => $job->sale_id === null ? null : ['sale_id' => $job->sale_id],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.job_updated',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['status' => $job->status],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('status', 'Service job updated.');
    }

    public function recordPart(
        Request $request,
        ServiceJob $serviceJob,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
    ): RedirectResponse {
        $request->mergeIfMissing([
            'usage_type' => $serviceJob->job_type === 'installation' ? 'material' : 'repair_part',
        ]);
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'warehouse_location_id' => ['required', 'integer', 'exists:warehouse_locations,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'notes' => ['required', 'string', 'max:1000'],
            'usage_type' => ['required', Rule::in(
                $serviceJob->job_type === 'installation'
                    ? ['installed_product', 'material']
                    : ['repair_part'],
            )],
            'serial_numbers' => ['nullable', 'string', 'max:4000'],
        ]);

        DB::transaction(function () use ($validated, $serviceJob, $request, $stockLedger, $quantityPrecision): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user());

            if (in_array($job->status, ['completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'product_id' => 'Parts cannot be added to a closed service job.',
                ]);
            }
            if (($job->job_type === 'installation' && ! in_array($validated['usage_type'], ['installed_product', 'material'], true))
                || ($job->job_type === 'repair' && $validated['usage_type'] !== 'repair_part')) {
                throw ValidationException::withMessages([
                    'usage_type' => 'Choose an inventory line type that matches this job.',
                ]);
            }

            $product = Product::query()->lockForUpdate()->findOrFail($validated['product_id']);
            $product->loadMissing('unit');
            $location = WarehouseLocation::query()
                ->whereIn('location_type', [
                    WarehouseLocation::TYPE_WAREHOUSE,
                    WarehouseLocation::TYPE_STORE,
                ])
                ->lockForUpdate()
                ->find($validated['warehouse_location_id']);

            if ($location === null) {
                throw ValidationException::withMessages([
                    'warehouse_location_id' => 'Choose a valid source location.',
                ]);
            }

            $quantityMilliUnits = (int) round((float) $validated['quantity'] * 1000);
            $stockMilliUnits = $stockLedger->availableMilliUnits($product, $location);

            if (! $product->is_active || ! $product->tracks_inventory) {
                throw ValidationException::withMessages([
                    'product_id' => 'Choose an active product that tracks inventory.',
                ]);
            }

            $quantityPrecision->assertValid(
                $product->unit->abbreviation,
                $validated['quantity'],
                'quantity',
            );
            $serialNumbers = collect(preg_split('/\R/u', trim($validated['serial_numbers'] ?? '')) ?: [])
                ->map(fn (string $serialNumber): string => trim($serialNumber))
                ->filter()
                ->values();
            $requiresSerialNumbers = $job->job_type === 'installation'
                && $validated['usage_type'] === 'installed_product'
                && $product->requires_serial_number;

            if ($requiresSerialNumbers) {
                if ($quantityMilliUnits % 1000 !== 0
                    || $serialNumbers->count() !== intdiv($quantityMilliUnits, 1000)) {
                    throw ValidationException::withMessages([
                        'serial_numbers' => 'Enter exactly one serial number for each whole installed unit.',
                    ]);
                }
            } elseif ($serialNumbers->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'serial_numbers' => 'Serial numbers are accepted only for serialized installed products.',
                ]);
            }

            if ($serialNumbers->unique()->count() !== $serialNumbers->count()) {
                throw ValidationException::withMessages([
                    'serial_numbers' => 'Serial numbers must be unique within this product line.',
                ]);
            }

            if ($serialNumbers->isNotEmpty()) {
                $hasReservedSerial = ServicePartUsed::query()
                    ->whereNull('removed_at')
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs->where('status', '!=', 'cancelled'))
                    ->where(function (Builder $query) use ($serialNumbers): void {
                        foreach ($serialNumbers as $serialNumber) {
                            $query->orWhereJsonContains('serial_numbers', $serialNumber);
                        }
                    })
                    ->exists();

                if ($hasReservedSerial
                    || ServiceJobInstalledUnit::query()
                        ->whereIn('serial_number', $serialNumbers)
                        ->exists()) {
                    throw ValidationException::withMessages([
                        'serial_numbers' => 'One or more serial numbers are already linked to another installation.',
                    ]);
                }
            }

            if ($stockMilliUnits < $quantityMilliUnits) {
                throw ValidationException::withMessages([
                    'quantity' => 'There is not enough stock to record these parts.',
                ]);
            }

            $quantity = $quantityMilliUnits / 1000;

            $part = ServicePartUsed::query()->create([
                'service_job_id' => $job->id,
                'product_id' => $product->id,
                'warehouse_location_id' => $location->id,
                'recorded_by' => $request->user()->id,
                'quantity' => $quantity,
                'unit_cost' => $product->purchase_price,
                'usage_type' => $validated['usage_type'],
                'serial_numbers' => $serialNumbers->isEmpty() ? null : $serialNumbers->all(),
                'notes' => $validated['notes'],
            ]);

            if ($job->job_type === 'installation') {
                $movement = $stockLedger->change(
                    $product,
                    $location,
                    -$quantityMilliUnits,
                    $validated['usage_type'] === 'installed_product'
                        ? 'installation_product'
                        : 'installation_material',
                    $request->user(),
                    'Stock issued for installation job '.$job->job_number.'.',
                    ServiceJob::class,
                    $job->id,
                    fromLocation: $location,
                    unitCost: (float) $product->purchase_price,
                    serviceJobId: $job->id,
                );
                $part->inventory_movement_id = $movement->id;
                $part->save();
            }

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => ucfirst(str_replace('_', ' ', $validated['usage_type'])).' recorded: '
                    .number_format($quantity, 3).' × '.$product->name
                    .' from '.$location->name.'.',
                'metadata' => [
                    'service_part_used_id' => $part->id,
                    'usage_type' => $validated['usage_type'],
                ],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.part_recorded',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'warehouse_location_id' => $location->id,
                    'available_stock' => $stockMilliUnits / 1000,
                    'usage_type' => $validated['usage_type'],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with(
            'status',
            $serviceJob->job_type === 'installation'
                ? 'Installation stock issued and logged.'
                : 'Part usage recorded; stock will be deducted when the repair is completed.',
        );
    }

    public function removePart(
        Request $request,
        ServiceJob $serviceJob,
        ServicePartUsed $servicePartUsed,
        StockLedger $stockLedger,
    ): RedirectResponse {
        $alreadyRemoved = DB::transaction(function () use ($request, $serviceJob, $servicePartUsed, $stockLedger): bool {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user());

            if (in_array($job->status, ['completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'part' => 'Parts cannot be removed from a closed service job.',
                ]);
            }

            $part = $job->partsUsed()
                ->with(['product.unit', 'warehouseLocation', 'inventoryMovement.fromLocation'])
                ->lockForUpdate()
                ->findOrFail($servicePartUsed->id);

            if ($part->removed_at !== null) {
                return true;
            }

            $this->returnIssuedParts($job, $request, $stockLedger, $part);
            $part->refresh();
            $part->removed_at = now();
            $part->removed_by = $request->user()->id;
            $part->save();

            $sourceLocation = $part->warehouseLocation ?? $part->inventoryMovement?->fromLocation;
            $returnNote = $part->return_inventory_movement_id === null
                ? ' No stock had been deducted yet.'
                : ' Issued stock was returned to '.$sourceLocation?->name.'.';

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => 'Part removed: '.number_format((float) $part->quantity, 3).' × '
                    .$part->product->name.'.'.$returnNote,
                'metadata' => [
                    'service_part_used_id' => $part->id,
                    'return_inventory_movement_id' => $part->return_inventory_movement_id,
                ],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.part_removed',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => [
                    'service_part_used_id' => $part->id,
                    'product_id' => $part->product_id,
                    'quantity' => $part->quantity,
                    'location_id' => $sourceLocation?->id,
                    'return_inventory_movement_id' => $part->return_inventory_movement_id,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return false;
        });

        return back()->with(
            'status',
            $alreadyRemoved ? 'This part was already removed.' : 'Part removed from the service job.',
        );
    }

    public function createOrder(
        Request $request,
        ServiceJob $serviceJob,
        ServiceJobBillingService $billing,
    ): RedirectResponse {
        $sale = $billing->createOrder(
            $serviceJob,
            $request->user(),
            $request->ip(),
            $request->userAgent(),
        );

        return redirect()
            ->route('sales.show', $sale)
            ->with(
                'status',
                $sale->wasRecentlyCreated
                    ? 'Linked sales order created.'
                    : 'This service job already has a linked sales order.',
            );
    }

    public function release(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        $alreadyReleased = DB::transaction(function () use ($request, $serviceJob): bool {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);

            if ($job->status === 'released') {
                return true;
            }

            if ($job->status !== 'completed' || $job->sale_id === null || $job->payment_status !== 'paid') {
                throw ValidationException::withMessages([
                    'release' => 'The device can only be released after its linked sales order is fully paid.',
                ]);
            }

            $sale = Sale::query()->lockForUpdate()->findOrFail($job->sale_id);
            $paidCents = (int) round((float) Payment::query()
                ->where('sale_id', $sale->id)
                ->where('status', 'completed')
                ->sum('amount') * 100);
            $totalCents = (int) round((float) $sale->total * 100);

            if ($sale->service_job_id !== $job->id
                || $sale->status !== 'completed'
                || $sale->payment_status !== 'paid'
                || $paidCents < $totalCents) {
                throw ValidationException::withMessages([
                    'release' => 'The device can only be released after its linked sales order is fully paid.',
                ]);
            }

            $job->status = 'released';
            $job->released_at = now();
            $job->save();

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => 'released',
                'notes' => 'Device released after full payment of '.$sale->sale_number.'.',
                'metadata' => ['sale_id' => $sale->id],
            ]);

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.device_released',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => ['sale_id' => $sale->id, 'sale_number' => $sale->sale_number],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return false;
        });

        return back()->with(
            'status',
            $alreadyReleased ? 'This device has already been released.' : 'Device released.',
        );
    }

    /**
     * @return array<string, string>
     */
    private function statusOptions(ServiceJob $serviceJob, bool $hasActiveAssignment): array
    {
        $statuses = array_merge(
            [$serviceJob->status],
            $this->statusTransitions($serviceJob)[$serviceJob->status] ?? [],
        );

        if (! $hasActiveAssignment) {
            $statuses = array_values(array_filter(
                $statuses,
                fn (string $status): bool => $status !== 'completed',
            ));
        }

        return collect($statuses)
            ->mapWithKeys(fn (string $status): array => [$status => self::STATUS_LABELS[$status]])
            ->all();
    }

    /**
     * @return array<string, list<string>>
     */
    private function statusTransitions(ServiceJob $serviceJob): array
    {
        return $serviceJob->job_type === 'installation'
            ? self::INSTALLATION_STATUS_TRANSITIONS
            : self::REPAIR_STATUS_TRANSITIONS;
    }

    private function returnIssuedParts(
        ServiceJob $serviceJob,
        Request $request,
        StockLedger $stockLedger,
        ?ServicePartUsed $onlyPart = null,
    ): void {
        $partsQuery = $serviceJob->partsUsed()
            ->whereNotNull('inventory_movement_id')
            ->whereNull('return_inventory_movement_id')
            ->whereNull('removed_at')
            ->with(['product.unit', 'warehouseLocation', 'inventoryMovement.fromLocation'])
            ->lockForUpdate();

        if ($onlyPart !== null) {
            $partsQuery->whereKey($onlyPart->id);
        }

        foreach ($partsQuery->get() as $part) {
            $location = $part->warehouseLocation ?? $part->inventoryMovement?->fromLocation;

            if ($location === null) {
                throw ValidationException::withMessages([
                    'warehouse_location_id' => 'The original stock location is unavailable, so the part cannot be returned.',
                ]);
            }

            $quantityMilliUnits = (int) round((float) $part->quantity * 1000);
            $movement = $stockLedger->change(
                $part->product,
                $location,
                $quantityMilliUnits,
                'service_part_return',
                $request->user(),
                'Returned parts for service job '.$serviceJob->job_number.'.',
                ServiceJob::class,
                $serviceJob->id,
                toLocation: $location,
                unitCost: (float) $part->unit_cost,
                serviceJobId: $serviceJob->id,
            );
            $part->return_inventory_movement_id = $movement->id;
            $part->save();
        }
    }

    /**
     * @return Collection<int, Employee>
     */
    private function technicianRoster(?ServiceJob $currentJob = null): Collection
    {
        return Employee::query()
            ->where('status', 'active')
            ->whereHas('position', fn (Builder $query) => $query->where('code', 'TECHNICIAN'))
            ->withCount([
                'serviceAssignments as active_service_job_count' => fn (Builder $query) => $query
                    ->whereNull('ended_at')
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->whereNotIn('status', ['completed', 'sales_order_created', 'closed', 'released', 'cancelled'])
                        ->when($currentJob !== null, fn (Builder $jobs) => $jobs->where('id', '!=', $currentJob->id))),
                'serviceAssignments as completed_repairs_count' => fn (Builder $query) => $query
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->where('job_type', 'repair')
                        ->whereIn('status', ['completed', 'closed', 'released'])),
            ])
            ->with([
                'attendance' => fn (HasMany $query) => $query
                    ->whereDate('attendance_date', today()),
                'serviceAssignments' => fn (HasMany $query) => $query
                    ->whereNull('ended_at')
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->whereNotIn('status', ['completed', 'sales_order_created', 'closed', 'released', 'cancelled'])
                        ->when($currentJob !== null, fn (Builder $jobs) => $jobs->where('id', '!=', $currentJob->id)))
                    ->with('serviceJob:id,job_number,status'),
            ])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->each(function (Employee $employee): void {
                $attendanceStatus = $employee->attendance->first()?->status;
                $activeJobCount = (int) $employee->active_service_job_count;
                $isMarkedUnavailable = in_array($attendanceStatus, ['absent', 'on_leave'], true);
                $isAvailable = $activeJobCount === 0 && ! $isMarkedUnavailable;

                $employee->setAttribute(
                    'attendance_status_label',
                    $attendanceStatus === null
                        ? 'Not recorded'
                        : str($attendanceStatus)->replace('_', ' ')->title()->toString(),
                );
                $employee->setAttribute(
                    'availability_status',
                    $isMarkedUnavailable
                        ? str($attendanceStatus)->replace('_', ' ')->title()->toString()
                        : ($activeJobCount > 0 ? 'Busy' : 'Available'),
                );
                $employee->setAttribute('is_available', $isAvailable);
            });
    }

    private function authorizeJobAccess(
        ServiceJob $serviceJob,
        User $user,
        string $permission = 'services.view',
    ): void {
        if ($user->hasPermission($permission) || $user->hasPermission('services.assign')) {
            return;
        }

        abort_unless(
            $serviceJob->assignments()
                ->whereNull('ended_at')
                ->where(function (Builder $query) use ($user): void {
                    $query->where('technician_id', $user->id)
                        ->orWhereHas('employee', fn (Builder $employees) => $employees->where('user_id', $user->id));
                })
                ->exists(),
            403,
        );
    }
}
