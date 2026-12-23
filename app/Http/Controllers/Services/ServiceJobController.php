<?php

namespace App\Http\Controllers\Services;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeeServiceFeeEarning;
use App\Models\LeaveRequest;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use App\Models\ServiceAssignment;
use App\Models\ServiceJob;
use App\Models\ServiceJobInstalledUnit;
use App\Models\ServiceJobLine;
use App\Models\ServiceJobUpdate;
use App\Models\ServicePartUsed;
use App\Models\User;
use App\Models\WarehouseLocation;
use App\Models\WorkSchedule;
use App\Services\Hr\EmployeeServiceFeeAccrual;
use App\Services\Inventory\QuantityPrecision;
use App\Services\Inventory\StockLedger;
use App\Services\SalePaymentService;
use App\Services\Sales\CustomerRegistrationService;
use App\Services\ServiceJobAttachmentStorage;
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
use Throwable;

class ServiceJobController extends Controller
{
    private const STATUS_LABELS = [
        'pending' => 'Pending',
        'in_progress' => 'In progress',
        'completed' => 'Completed',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
        'assigned' => 'Assigned',
        'scheduled' => 'Scheduled',
        'diagnosed' => 'Diagnosed',
        'waiting_for_parts' => 'Waiting for parts',
        'service_finished' => 'Service finished',
        'awaiting_payment' => 'Awaiting payment',
        'sales_order_created' => 'Sales order created',
        'released' => 'Released',
    ];

    private const CATALOG_SERVICE_STATUS_TRANSITIONS = [
        'pending' => ['in_progress', 'completed', 'cancelled'],
        'in_progress' => ['completed', 'cancelled'],
        'completed' => ['closed'],
        'closed' => [],
        'cancelled' => [],
    ];

    private const REPAIR_STATUS_TRANSITIONS = [
        'pending' => ['assigned', 'cancelled'],
        'assigned' => ['scheduled', 'diagnosed', 'in_progress', 'cancelled'],
        'scheduled' => ['diagnosed', 'in_progress', 'cancelled'],
        'diagnosed' => ['in_progress', 'waiting_for_parts', 'cancelled'],
        'in_progress' => ['waiting_for_parts', 'service_finished', 'cancelled'],
        'waiting_for_parts' => ['in_progress', 'service_finished', 'cancelled'],
        'service_finished' => [],
        'awaiting_payment' => [],
        'completed' => [],
        'released' => [],
        'cancelled' => [],
    ];

    private const INSTALLATION_STATUS_TRANSITIONS = [
        'pending' => ['assigned', 'cancelled'],
        'assigned' => ['scheduled', 'cancelled'],
        'scheduled' => ['in_progress', 'cancelled'],
        'in_progress' => ['waiting_for_parts', 'service_finished', 'cancelled'],
        'waiting_for_parts' => ['in_progress', 'service_finished', 'cancelled'],
        'service_finished' => [],
        'awaiting_payment' => [],
        'completed' => [],
        'sales_order_created' => [],
        'closed' => [],
        'cancelled' => [],
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:all,open,pending,assigned,scheduled,diagnosed,in_progress,waiting_for_parts,service_finished,awaiting_payment,completed,sales_order_created,closed,released,cancelled'],
            'job_type' => ['nullable', 'string', 'in:all,repair,installation,service'],
            'scheduled_date' => ['nullable', 'date'],
            'technician' => ['nullable', 'integer', 'min:1'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';
        $jobType = $filters['job_type'] ?? 'all';
        $scheduledDate = $filters['scheduled_date'] ?? null;
        $technicianId = $request->user()->hasPermission('services.assign') ? ($filters['technician'] ?? null) : null;
        $jobs = ServiceJob::query()
            ->with(['customer', 'service', 'assignments' => fn ($query) => $query
                ->with(['technician', 'employee'])
                ->latest('assigned_at')])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('job_number', 'like', '%'.$search.'%')
                        ->orWhere('device_type', 'like', '%'.$search.'%')
                        ->orWhere('serial_number', 'like', '%'.$search.'%')
                        ->orWhere('requested_service', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', fn (Builder $customers) => $customers
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when($status === 'open', fn (Builder $query) => $query->whereNotIn('status', ['completed', 'closed', 'released', 'cancelled', 'sales_order_created']))
            ->when($status !== 'all' && $status !== 'open', fn (Builder $query) => $query->where('status', $status))
            ->when($jobType !== 'all', fn (Builder $query) => $query->where('job_type', $jobType))
            ->when($scheduledDate !== null, fn (Builder $query) => $query->whereDate('scheduled_at', $scheduledDate))
            ->when(isset($filters['service_id']), fn (Builder $query) => $query->where('service_id', $filters['service_id']))
            ->when($technicianId, fn (Builder $query) => $query
                ->whereHas('assignments', fn (Builder $assignment) => $assignment->where('employee_id', $technicianId)))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $technicians = $request->user()->hasPermission('services.assign')
            ? $this->serviceEmployeeRoster('TECHNICIAN')
            : collect();
        $installers = $request->user()->hasPermission('services.assign')
            ? $this->serviceEmployeeRoster('INSTALLER')
            : collect();

        return view('services.index', [
            'jobs' => $jobs,
            'search' => $search,
            'status' => $status,
            'jobType' => $jobType,
            'scheduledDate' => $scheduledDate,
            'serviceId' => (string) ($filters['service_id'] ?? ''),
            'technicianId' => $technicianId,
            'serviceFees' => $technicianId && $request->user()->hasPermission('payroll.view')
                ? EmployeeServiceFeeEarning::query()->where('employee_id', $technicianId)
                    ->with(['serviceJob:id,job_number', 'payroll:id,payment_status'])
                    ->orderByDesc('completed_at')->orderByDesc('id')->paginate(15, ['*'], 'fee_page')->withQueryString()
                : null,
            ...$this->jobStatusCounts(),
            'availableTechnicianCount' => $technicians->where('is_available', true)->count(),
            'availableInstallerCount' => $installers->where('is_available', true)->count(),
            'technicians' => $technicians,
            'installers' => $installers,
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

        $technicians = $this->serviceEmployeeRoster('TECHNICIAN');
        $installers = $this->serviceEmployeeRoster('INSTALLER');

        return response()->json([
            ...$this->jobStatusCounts(),
            'availableTechnicianCount' => $technicians->where('is_available', true)->count(),
            'availableInstallerCount' => $installers->where('is_available', true)->count(),
            'changedJobs' => $changedJobs,
            'cursor' => $cursor->toIso8601String(),
        ]);
    }

    /** @return array<string, int> */
    private function jobStatusCounts(): array
    {
        $counts = ServiceJob::query()->toBase()
            ->select('status')
            ->selectRaw('COUNT(*) as job_count')
            ->groupBy('status')
            ->pluck('job_count', 'status');

        return [
            'pendingJobCount' => (int) $counts->only(['pending', 'assigned'])->sum(),
            'ongoingJobCount' => (int) $counts->only(['scheduled', 'diagnosed', 'in_progress', 'waiting_for_parts'])->sum(),
            'awaitingPaymentCount' => (int) $counts->only(['awaiting_payment', 'sales_order_created'])->sum(),
            'completedJobCount' => (int) $counts->only(['completed', 'closed', 'released'])->sum(),
        ];
    }

    public function create(): View
    {
        $services = Service::query()
            ->where('is_active', true)
            ->orderBy('job_type')
            ->orderBy('category')
            ->orderBy('name')
            ->get(['id', 'service_code', 'name', 'category', 'job_type', 'default_price', 'pricing_method', 'estimated_minutes']);

        return view('services.create', [
            'customers' => Customer::query()->orderBy('name')->get(['id', 'customer_number', 'name', 'phone', 'address']),
            'services' => $services,
            'catalogServices' => $services->whereNotIn('job_type', ['repair', 'installation'])->values(),
            'canAssign' => request()->user()->hasPermission('services.assign'),
            'canTakePayment' => request()->user()->hasPermission('sales.create'),
            'paymentIdempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function availableEmployees(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'job_type' => ['required', Rule::in(['repair', 'installation'])],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'service_category' => ['nullable', 'string', 'max:80'],
            'scheduled_at' => ['required', 'date'],
        ]);
        $service = null;
        if (! empty($validated['service_id'])) {
            $service = Service::query()->findOrFail($validated['service_id']);
            if (! $service->is_active || $service->job_type !== $validated['job_type']) {
                throw ValidationException::withMessages([
                    'service_id' => 'Choose an active service category for this job type.',
                ]);
            }
        }

        $serviceCategory = $service?->category ?? trim((string) ($validated['service_category'] ?? ''));
        if ($serviceCategory === '') {
            return response()->json(['employees' => []]);
        }

        $businessTimezone = (string) config('app.business_timezone');
        $scheduledAt = Carbon::parse($validated['scheduled_at'], $businessTimezone);
        if ($scheduledAt->copy()->startOfMinute()->lt(now($businessTimezone)->startOfMinute())) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Choose the current or a future service minute to check availability.',
            ]);
        }

        $job = new ServiceJob([
            'job_type' => $validated['job_type'],
            'service_category' => $serviceCategory,
            'installation_category' => $validated['job_type'] === 'installation' ? $serviceCategory : null,
            'scheduled_at' => $scheduledAt->utc(),
        ]);
        $job->setRelation('service', $service);

        $employees = $this->serviceEmployeeRoster(
            $validated['job_type'] === 'installation' ? 'INSTALLER' : 'TECHNICIAN',
            $job,
        )->map(fn (Employee $employee): array => [
            'id' => $employee->id,
            'name' => $employee->fullName(),
            'status' => $employee->availability_status,
            'reason' => $employee->availability_reason,
            'is_available' => $employee->is_available,
            'active_jobs' => $employee->active_service_job_count,
        ])
            ->values();

        return response()->json(['employees' => $employees]);
    }

    public function store(
        Request $request,
        ServiceJobAttachmentStorage $attachmentStorage,
        CustomerRegistrationService $customerRegistration,
        ServiceJobBillingService $billing,
        SalePaymentService $payments,
        EmployeeServiceFeeAccrual $serviceFeeAccrual,
    ): RedirectResponse {
        if ($request->input('job_type') === 'service') {
            return $this->storeCatalogJob(
                $request,
                $attachmentStorage,
                $customerRegistration,
                $billing,
                $payments,
                $serviceFeeAccrual,
            );
        }

        $request->mergeIfMissing(['job_type' => 'repair']);
        $request->mergeIfMissing([
            'schedule_option' => $request->filled('scheduled_at') ? 'schedule_later' : 'pending_schedule',
            'customer_mode' => $request->filled('customer_id') ? 'existing' : 'new',
        ]);
        $jobType = $request->input('job_type');
        $hasAssignees = $request->input('schedule_option') !== 'pending_schedule'
            && ($jobType === 'installation'
            ? count((array) $request->input('employee_ids', [])) > 0
            : $request->filled('employee_id'));
        $validated = $request->validate([
            'job_type' => ['required', Rule::in(['repair', 'installation'])],
            'schedule_option' => ['required', Rule::in(['service_now', 'schedule_later', 'pending_schedule'])],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'service_category' => [
                Rule::excludeIf($request->filled('service_id')),
                Rule::requiredIf(
                    ($jobType === 'installation' || ($jobType === 'repair' && $hasAssignees))
                    && ! $request->filled('installation_category')
                    && ! $request->filled('service_id'),
                ),
                'nullable',
                'string',
                'max:80',
            ],
            'customer_mode' => ['required', Rule::in(['existing', 'new'])],
            'customer_id' => [
                'exclude_unless:customer_mode,existing',
                'required_if:customer_mode,existing',
                'integer',
                'exists:customers,id',
            ],
            'customer_name' => [
                'exclude_unless:customer_mode,new',
                'required_if:customer_mode,new',
                'string',
                'max:255',
            ],
            'customer_email' => ['exclude_unless:customer_mode,new', 'nullable', 'email', 'max:254'],
            'customer_phone' => ['exclude_unless:customer_mode,new', 'nullable', 'string', 'max:40'],
            'customer_address' => ['exclude_unless:customer_mode,new', 'nullable', 'string', 'max:5000'],
            'customer_contact' => ['nullable', 'string', 'max:40'],
            'device_type' => ['required', 'string', 'max:80'],
            'device_brand' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:100'],
            'device_model' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:120'],
            'serial_number' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:120'],
            'device_condition' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:5000'],
            'accessories_received' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:2000'],
            'diagnosis' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:5000'],
            'reported_problem' => ['exclude_unless:job_type,repair', 'required', 'string', 'max:5000'],
            'requested_service' => ['exclude_unless:job_type,repair', 'nullable', 'string', 'max:5000'],
            'expected_completion_at' => ['exclude_unless:job_type,repair', 'nullable', 'date'],
            'scheduled_at' => ['exclude_unless:schedule_option,schedule_later', 'required', 'date'],
            'installation_address' => ['exclude_unless:job_type,installation', 'nullable', 'string', 'max:5000'],
            'installation_category' => [
                'exclude_unless:job_type,installation',
                'nullable',
                'string',
                'max:80',
            ],
            'site_requirements' => ['exclude_unless:job_type,installation', 'nullable', 'string', 'max:5000'],
            'installation_notes' => ['exclude_unless:job_type,installation', 'nullable', 'string', 'max:5000'],
            'employee_id' => [
                'exclude_unless:job_type,repair',
                'exclude_if:schedule_option,pending_schedule',
                'nullable',
                'integer',
                'exists:employees,id',
            ],
            'employee_ids' => [
                'exclude_unless:job_type,installation',
                'exclude_if:schedule_option,pending_schedule',
                'nullable',
                'array',
                'min:1',
            ],
            'employee_ids.*' => [
                'exclude_unless:job_type,installation',
                'integer',
                'distinct',
                'exists:employees,id',
            ],
            'additional_charge_amount' => [
                'nullable',
                'numeric',
                'min:0',
                'decimal:0,2',
                'max:999999999999.99',
            ],
            'additional_charge_description' => [
                Rule::requiredIf(fn (): bool => is_numeric($request->input('additional_charge_amount'))
                    && (float) $request->input('additional_charge_amount') > 0),
                'nullable',
                'string',
                'max:255',
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'extensions:pdf,jpg,jpeg,png,docx', 'max:10240'],
        ]);

        $employeeIds = $validated['job_type'] === 'installation'
            ? array_map('intval', $validated['employee_ids'] ?? [])
            : (isset($validated['employee_id']) ? [(int) $validated['employee_id']] : []);
        if ($employeeIds !== [] && ! $request->user()->hasPermission('services.assign')) {
            throw ValidationException::withMessages([
                $validated['job_type'] === 'installation' ? 'employee_ids' : 'employee_id' => 'You do not have permission to assign service employees.',
            ]);
        }

        $businessTimezone = (string) config('app.business_timezone');
        $scheduledAt = match ($validated['schedule_option']) {
            'service_now' => now($businessTimezone)->utc(),
            'schedule_later' => Carbon::parse($validated['scheduled_at'], $businessTimezone)->utc(),
            default => null,
        };
        if ($validated['schedule_option'] === 'schedule_later') {
            $scheduledLocal = $scheduledAt?->copy()->setTimezone($businessTimezone);
            if ($scheduledLocal?->copy()->startOfMinute()->lt(now($businessTimezone)->startOfMinute())) {
                throw ValidationException::withMessages([
                    'scheduled_at' => 'Choose the current or a future service minute.',
                ]);
            }
        }

        $uploadedAttachments = $validated['attachments'] ?? [];
        unset($validated['attachments']);
        $storedPaths = [];

        try {
            $job = DB::transaction(function () use ($validated, $request, $scheduledAt, $uploadedAttachments, $attachmentStorage, $employeeIds, $customerRegistration, &$storedPaths): ServiceJob {
                $service = null;
                if (! empty($validated['service_id'])) {
                    $service = Service::query()->lockForUpdate()->findOrFail($validated['service_id']);
                    if (! $service->is_active || $service->job_type !== $validated['job_type']) {
                        throw ValidationException::withMessages([
                            'service_id' => 'Choose an active service category for this job type.',
                        ]);
                    }
                }

                if ($validated['customer_mode'] === 'existing') {
                    $customer = Customer::query()->lockForUpdate()->findOrFail($validated['customer_id']);
                } else {
                    $customer = $customerRegistration->registerOrReuse([
                        'name' => $validated['customer_name'],
                        'email' => $validated['customer_email'] ?? null,
                        'phone' => $validated['customer_phone'] ?? null,
                        'address' => $validated['customer_address'] ?? null,
                    ], $request);
                }

                $installationAddress = trim($validated['installation_address'] ?? '') ?: $customer->address;
                if ($validated['job_type'] === 'installation' && trim((string) $installationAddress) === '') {
                    throw ValidationException::withMessages([
                        'installation_address' => 'Enter an installation address or add an address to the customer record.',
                    ]);
                }

                $serviceCategory = $service?->category
                    ?? ($validated['service_category'] ?? $validated['installation_category'] ?? null);
                $installationCategory = $validated['job_type'] === 'installation'
                    ? $serviceCategory
                    : null;
                $job = ServiceJob::query()->create([
                    'job_number' => 'JOB-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                    'job_type' => $validated['job_type'],
                    'customer_id' => $customer->id,
                    'service_id' => $service?->id,
                    'service_category' => $serviceCategory,
                    'customer_contact' => ($validated['customer_contact'] ?? null) ?: $customer->phone,
                    'device_type' => $validated['device_type'],
                    'device_brand' => $validated['device_brand'] ?? null,
                    'device_model' => $validated['device_model'] ?? null,
                    'serial_number' => $validated['serial_number'] ?? null,
                    'device_condition' => $validated['device_condition'] ?? null,
                    'accessories_received' => $validated['accessories_received'] ?? null,
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'reported_problem' => $validated['job_type'] === 'installation'
                        ? 'Installation job'
                        : $validated['reported_problem'],
                    'requested_service' => $validated['job_type'] === 'installation'
                        ? null
                        : (($validated['requested_service'] ?? null) ?: $service?->name),
                    'service_price' => 0,
                    'service_discount' => 0,
                    'additional_charge_description' => (float) ($validated['additional_charge_amount'] ?? 0) > 0
                        ? $validated['additional_charge_description']
                        : null,
                    'additional_charge_amount' => $validated['additional_charge_amount'] ?? 0,
                    'expected_completion_at' => $validated['expected_completion_at'] ?? null,
                    'installation_address' => $validated['job_type'] === 'installation'
                        ? $installationAddress
                        : null,
                    'installation_category' => $installationCategory,
                    'scheduled_at' => $scheduledAt,
                    'service_notes' => ($validated['notes'] ?? null) ?: ($validated['installation_notes'] ?? null),
                    'site_requirements' => $validated['site_requirements'] ?? null,
                    'status' => 'pending',
                    'payment_status' => 'unpaid',
                    'created_by' => $request->user()->id,
                ]);

                $job->setRelation('service', $service);
                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => 'pending',
                    'notes' => ($validated['notes'] ?? null) ?: 'Service job created.',
                ]);

                if ($employeeIds !== []) {
                    $employeePosition = $job->job_type === 'installation' ? 'INSTALLER' : 'TECHNICIAN';
                    $lockedEmployees = Employee::query()
                        ->whereKey($employeeIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');
                    $availableEmployeeIds = $this->serviceEmployeeRoster($employeePosition, $job)
                        ->where('is_available', true)
                        ->modelKeys();

                    if ($lockedEmployees->count() !== count($employeeIds)
                        || count(array_intersect($employeeIds, $availableEmployeeIds)) !== count($employeeIds)) {
                        throw ValidationException::withMessages([
                            $job->job_type === 'installation' ? 'employee_ids' : 'employee_id' => 'A selected employee is no longer available or qualified for this service schedule.',
                        ]);
                    }

                    $employeeNames = [];
                    foreach ($employeeIds as $employeeId) {
                        $employee = $lockedEmployees->get($employeeId);
                        if ($employee === null) {
                            continue;
                        }
                        $employeeNames[] = $employee->fullName();
                        ServiceAssignment::query()->create([
                            'service_job_id' => $job->id,
                            'employee_id' => $employee->id,
                            'assigned_by' => $request->user()->id,
                            'assigned_at' => now(),
                            'notes' => $validated['notes'] ?? null,
                        ]);
                    }

                    $job->status = $scheduledAt === null ? 'assigned' : 'scheduled';
                    $job->save();
                    ServiceJobUpdate::query()->create([
                        'service_job_id' => $job->id,
                        'user_id' => $request->user()->id,
                        'status' => $job->status,
                        'notes' => 'Assigned to '.implode(', ', $employeeNames).'.',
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
                }

                $attachmentStorage->storeMany($job, $uploadedAttachments, $request->user(), $storedPaths);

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
        } catch (Throwable $exception) {
            $attachmentStorage->deleteStoredPaths($storedPaths);

            throw $exception;
        }

        return redirect()
            ->route('services.show', $job)
            ->with('status', 'Service job created.');
    }

    private function storeCatalogJob(
        Request $request,
        ServiceJobAttachmentStorage $attachmentStorage,
        CustomerRegistrationService $customerRegistration,
        ServiceJobBillingService $billing,
        SalePaymentService $payments,
        EmployeeServiceFeeAccrual $serviceFeeAccrual,
    ): RedirectResponse {
        $request->mergeIfMissing([
            'schedule_option' => $request->filled('scheduled_at') ? 'schedule_later' : 'service_now',
            'customer_mode' => $request->filled('customer_id') ? 'existing' : 'new',
        ]);

        $validated = $request->validate([
            'job_type' => ['required', Rule::in(['service'])],
            'schedule_option' => ['required', Rule::in(['service_now', 'schedule_later', 'pending_schedule'])],
            'scheduled_at' => ['exclude_unless:schedule_option,schedule_later', 'required', 'date'],
            'customer_mode' => ['required', Rule::in(['existing', 'new'])],
            'customer_id' => ['exclude_unless:customer_mode,existing', 'required_if:customer_mode,existing', 'integer', 'exists:customers,id'],
            'customer_name' => ['exclude_unless:customer_mode,new', 'required_if:customer_mode,new', 'string', 'max:255'],
            'customer_email' => ['exclude_unless:customer_mode,new', 'nullable', 'email', 'max:254'],
            'customer_phone' => ['exclude_unless:customer_mode,new', 'nullable', 'string', 'max:40'],
            'customer_address' => ['exclude_unless:customer_mode,new', 'nullable', 'string', 'max:5000'],
            'customer_contact' => ['nullable', 'string', 'max:40'],
            'job_specifications' => ['nullable', 'string', 'max:5000'],
            'job_lines' => ['required', 'array', 'min:1', 'max:30'],
            'job_lines.*.service_id' => ['required', 'integer', 'exists:services,id'],
            'job_lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3', 'max:999999999.999'],
            'job_lines.*.width' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3', 'max:999999.999'],
            'job_lines.*.height' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3', 'max:999999.999'],
            'job_lines.*.unit_rate' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'job_lines.*.discount_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'additional_charge_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'additional_charge_description' => [
                Rule::requiredIf(fn (): bool => is_numeric($request->input('additional_charge_amount'))
                    && (float) $request->input('additional_charge_amount') > 0),
                'nullable', 'string', 'max:255',
            ],
            'payment_method' => [
                Rule::requiredIf($request->filled('amount_tendered')),
                'nullable',
                Rule::in(['cash', 'card', 'bank_transfer', 'mobile_wallet']),
            ],
            'amount_tendered' => ['exclude_without:payment_method', 'required_with:payment_method', 'numeric', 'gt:0', 'max:999999999999.99', 'decimal:0,2'],
            'reference_number' => [
                Rule::requiredIf(in_array($request->input('payment_method'), ['card', 'bank_transfer', 'mobile_wallet'], true)),
                'nullable', 'string', 'max:120',
            ],
            'idempotency_key' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'extensions:pdf,jpg,jpeg,png,docx', 'max:10240'],
        ]);

        if ($request->filled('payment_method') && ! $request->user()->hasPermission('sales.create')) {
            throw ValidationException::withMessages([
                'payment_method' => 'You do not have permission to record service payments.',
            ]);
        }
        if ($request->filled('payment_method') && $validated['schedule_option'] !== 'service_now') {
            throw ValidationException::withMessages([
                'payment_method' => 'Payment can be recorded when the service is completed immediately.',
            ]);
        }

        $businessTimezone = (string) config('app.business_timezone');
        $scheduledAt = match ($validated['schedule_option']) {
            'service_now' => now($businessTimezone)->utc(),
            'schedule_later' => Carbon::parse($validated['scheduled_at'], $businessTimezone)->utc(),
            default => null,
        };
        if ($validated['schedule_option'] === 'schedule_later'
            && $scheduledAt?->copy()->setTimezone($businessTimezone)->startOfMinute()->lt(now($businessTimezone)->startOfMinute())) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Choose the current or a future service minute.',
            ]);
        }

        $uploadedAttachments = $validated['attachments'] ?? [];
        unset($validated['attachments']);
        $storedPaths = [];

        try {
            $job = DB::transaction(function () use (
                $validated,
                $request,
                $scheduledAt,
                $uploadedAttachments,
                $attachmentStorage,
                $customerRegistration,
                $billing,
                $payments,
                $serviceFeeAccrual,
                &$storedPaths,
            ): ServiceJob {
                $serviceIds = collect($validated['job_lines'])->pluck('service_id')->map(fn ($id): int => (int) $id)->unique();
                $services = Service::query()->whereKey($serviceIds)->lockForUpdate()->get()->keyBy('id');
                if ($services->count() !== $serviceIds->count()) {
                    throw ValidationException::withMessages(['job_lines' => 'One or more selected services are no longer available.']);
                }

                $calculatedLines = [];
                $serviceAmountCents = 0;
                $serviceDiscountCents = 0;
                foreach ($validated['job_lines'] as $index => $line) {
                    $service = $services->get((int) $line['service_id']);
                    if (! $service instanceof Service || ! $service->is_active || in_array($service->job_type, ['repair', 'installation'], true)) {
                        throw ValidationException::withMessages([
                            "job_lines.{$index}.service_id" => 'Choose an active catalog service for this service order.',
                        ]);
                    }

                    $quantityMilli = (int) round((float) $line['quantity'] * 1000);
                    $widthMilli = isset($line['width']) ? (int) round((float) $line['width'] * 1000) : null;
                    $heightMilli = isset($line['height']) ? (int) round((float) $line['height'] * 1000) : null;
                    if ($service->pricing_method === 'measurement' && ($widthMilli === null || $heightMilli === null)) {
                        throw ValidationException::withMessages([
                            "job_lines.{$index}.width" => 'Enter both width and height for measurement-based pricing.',
                        ]);
                    }

                    $defaultRateCents = (int) round((float) $service->default_price * 100);
                    $rateCents = isset($line['unit_rate']) && $line['unit_rate'] !== ''
                        ? (int) round((float) $line['unit_rate'] * 100)
                        : $defaultRateCents;
                    if ($service->pricing_method === 'custom' && (! isset($line['unit_rate']) || $line['unit_rate'] === '')) {
                        throw ValidationException::withMessages([
                            "job_lines.{$index}.unit_rate" => 'Enter the agreed price for custom pricing.',
                        ]);
                    }
                    if ($rateCents <= 0) {
                        throw ValidationException::withMessages([
                            "job_lines.{$index}.unit_rate" => 'Set a positive catalog rate or enter an agreed price.',
                        ]);
                    }

                    $lineAmountCents = $service->pricing_method === 'measurement'
                        ? (int) round($rateCents * $quantityMilli * $widthMilli * $heightMilli / 1_000_000_000)
                        : (int) round($rateCents * $quantityMilli / 1000);
                    $discountCents = (int) round((float) ($line['discount_amount'] ?? 0) * 100);
                    if ($discountCents > $lineAmountCents) {
                        throw ValidationException::withMessages([
                            "job_lines.{$index}.discount_amount" => 'The line discount cannot exceed its calculated amount.',
                        ]);
                    }

                    $serviceAmountCents += $lineAmountCents;
                    $serviceDiscountCents += $discountCents;
                    $calculatedLines[] = [
                        'service' => $service,
                        'quantity' => $quantityMilli / 1000,
                        'width' => $widthMilli === null ? null : $widthMilli / 1000,
                        'height' => $heightMilli === null ? null : $heightMilli / 1000,
                        'unit_rate' => $rateCents / 100,
                        'line_amount' => $lineAmountCents / 100,
                        'discount_amount' => $discountCents / 100,
                        'line_total' => ($lineAmountCents - $discountCents) / 100,
                    ];
                }

                if ($serviceAmountCents - $serviceDiscountCents + (int) round((float) ($validated['additional_charge_amount'] ?? 0) * 100) <= 0) {
                    throw ValidationException::withMessages(['job_lines' => 'The service order needs a positive billable total.']);
                }

                if ($validated['customer_mode'] === 'existing') {
                    $customer = Customer::query()->lockForUpdate()->findOrFail($validated['customer_id']);
                } else {
                    $customer = $customerRegistration->registerOrReuse([
                        'name' => $validated['customer_name'],
                        'email' => $validated['customer_email'] ?? null,
                        'phone' => $validated['customer_phone'] ?? null,
                        'address' => $validated['customer_address'] ?? null,
                    ], $request);
                }

                $firstLine = $calculatedLines[0];
                $isImmediate = $validated['schedule_option'] === 'service_now';
                $job = ServiceJob::query()->create([
                    'job_number' => 'JOB-'.now()->format('Ymd').'-'.Str::upper((string) Str::ulid()),
                    'job_type' => 'service',
                    'customer_id' => $customer->id,
                    'service_id' => $firstLine['service']->id,
                    'service_category' => $firstLine['service']->category,
                    'customer_contact' => ($validated['customer_contact'] ?? null) ?: $customer->phone,
                    'device_type' => 'service',
                    'reported_problem' => ($validated['job_specifications'] ?? '') ?: 'Service order',
                    'requested_service' => collect($calculatedLines)->map(fn (array $line): string => $line['service']->name)->join(', '),
                    'service_price' => $serviceAmountCents / 100,
                    'service_discount' => $serviceDiscountCents / 100,
                    'additional_charge_description' => (float) ($validated['additional_charge_amount'] ?? 0) > 0
                        ? $validated['additional_charge_description']
                        : null,
                    'additional_charge_amount' => $validated['additional_charge_amount'] ?? 0,
                    'scheduled_at' => $validated['schedule_option'] === 'schedule_later' ? $scheduledAt : null,
                    'service_notes' => $validated['notes'] ?? null,
                    'status' => $isImmediate ? 'completed' : 'pending',
                    'payment_status' => 'unpaid',
                    'completed_at' => $isImmediate ? now() : null,
                    'completed_by' => $isImmediate ? $request->user()->id : null,
                    'created_by' => $request->user()->id,
                ]);

                foreach ($calculatedLines as $line) {
                    ServiceJobLine::query()->create([
                        'service_job_id' => $job->id,
                        'service_id' => $line['service']->id,
                        'job_type' => $line['service']->job_type,
                        'category' => $line['service']->category,
                        'service_code' => $line['service']->service_code,
                        'service_name' => $line['service']->name,
                        'pricing_method' => $line['service']->pricing_method,
                        'quantity' => $line['quantity'],
                        'width' => $line['width'],
                        'height' => $line['height'],
                        'unit_rate' => $line['unit_rate'],
                        'line_amount' => $line['line_amount'],
                        'discount_amount' => $line['discount_amount'],
                        'line_total' => $line['line_total'],
                    ]);
                }

                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => $job->status,
                    'notes' => $isImmediate ? 'Service completed at intake.' : 'Service job created.',
                    'metadata' => [
                        'service_lines' => collect($calculatedLines)->map(fn (array $line): array => [
                            'service_id' => $line['service']->id,
                            'service_code' => $line['service']->service_code,
                            'service_name' => $line['service']->name,
                            'job_type' => $line['service']->job_type,
                            'category' => $line['service']->category,
                            'pricing_method' => $line['service']->pricing_method,
                            'quantity' => $line['quantity'],
                            'width' => $line['width'],
                            'height' => $line['height'],
                            'unit_rate' => $line['unit_rate'],
                            'line_amount' => $line['line_amount'],
                            'discount_amount' => $line['discount_amount'],
                            'line_total' => $line['line_total'],
                        ])->all(),
                        'additional_charge_amount' => (float) ($validated['additional_charge_amount'] ?? 0),
                    ],
                ]);

                $attachmentStorage->storeMany($job, $uploadedAttachments, $request->user(), $storedPaths);
                ActivityLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'services.job_created',
                    'subject_type' => ServiceJob::class,
                    'subject_id' => $job->id,
                    'details' => [
                        'job_number' => $job->job_number,
                        'customer_id' => $customer->id,
                        'service_line_count' => count($calculatedLines),
                        'service_total' => $job->service_price,
                        'discount_total' => $job->service_discount,
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                if ($isImmediate) {
                    $sale = $billing->createOrder($job, $request->user(), $request->ip(), $request->userAgent());
                    if ($request->filled('payment_method')) {
                        $payments->recordPayment(
                            $sale,
                            $validated['payment_method'],
                            $validated['amount_tendered'],
                            $validated['reference_number'] ?? null,
                            $validated['idempotency_key'] ?? (string) Str::uuid(),
                            $request->user(),
                            $request->ip(),
                            $request->userAgent(),
                            $serviceFeeAccrual,
                        );
                    }
                }

                return $job;
            });
        } catch (Throwable $exception) {
            $attachmentStorage->deleteStoredPaths($storedPaths);
            throw $exception;
        }

        return redirect()
            ->route('services.show', $job)
            ->with('status', $job->status === 'completed'
                ? 'Service completed and recorded in sales.'
                : 'Service job created.');
    }

    public function show(Request $request, ServiceJob $serviceJob): View
    {
        $this->authorizeJobAccess($serviceJob, $request->user(), 'services.view');
        $serviceJob->load([
            'customer',
            'service',
            'serviceLines',
            'creator',
            'completedBy',
            'sale.payments.receivedBy',
            'installedUnits.product',
            'attachments.uploadedBy',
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

        $technicians = $request->user()->hasPermission('services.assign') && $serviceJob->job_type !== 'service'
            ? $this->serviceEmployeeRoster(
                $serviceJob->job_type === 'installation' ? 'INSTALLER' : 'TECHNICIAN',
                $serviceJob,
            )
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
        $customerServiceHistory = ServiceJob::query()
            ->where('customer_id', $serviceJob->customer_id)
            ->where('id', '!=', $serviceJob->id)
            ->with('service:id,name,category')
            ->latest('created_at')
            ->limit(10)
            ->get(['id', 'job_number', 'service_id', 'job_type', 'device_type', 'status', 'created_at']);
        $products = collect();
        if ($request->user()->hasPermission('services.parts.record')) {
            $products = Product::query()
                ->where('is_active', true)
                ->where('tracks_inventory', true)
                ->with([
                    'unit:id,name,abbreviation',
                    'inventoryBalances' => fn ($query) => $query->whereIn('location_id', $stockLocationIds),
                ])
                ->orderBy('name')
                ->get(['id', 'name', 'sku', 'unit_id', 'requires_serial_number', 'warranty_period_months']);
            $reservations = ServicePartUsed::query()
                ->whereIn('product_id', $products->modelKeys())
                ->whereIn('warehouse_location_id', $stockLocationIds)
                ->whereNull('inventory_movement_id')
                ->whereNull('removed_at')
                ->selectRaw('product_id, warehouse_location_id, SUM(quantity) as reserved_quantity')
                ->groupBy('product_id', 'warehouse_location_id')
                ->get()
                ->keyBy(fn (ServicePartUsed $part): string => $part->product_id.':'.$part->warehouse_location_id);

            foreach ($products as $product) {
                foreach ($product->inventoryBalances as $balance) {
                    $reservationKey = $product->id.':'.$balance->location_id;
                    $reservedQuantity = (float) ($reservations->get($reservationKey)?->reserved_quantity ?? 0);
                    $balance->quantity = max(0, (float) $balance->quantity - $reservedQuantity);
                }
            }
        }

        return view('services.show', [
            'job' => $serviceJob,
            'technicians' => $technicians,
            'stockLocations' => $stockLocations,
            'customerServiceHistory' => $customerServiceHistory,
            'hasActiveAssignment' => $hasActiveAssignment,
            'canUpdateJob' => $canUpdateJob,
            'statusOptions' => $this->statusOptions($serviceJob, $hasActiveAssignment),
            'products' => $products,
        ]);
    }

    public function assign(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        if ($serviceJob->job_type === 'service') {
            throw ValidationException::withMessages([
                'assignee' => 'Catalog service jobs do not require technician assignment.',
            ]);
        }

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
            $job->loadMissing('service');
            $assignmentErrorKey = $job->job_type === 'installation' ? 'assignees' : 'assignee';

            if (in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    $assignmentErrorKey => 'A closed service job cannot be reassigned.',
                ]);
            }

            $employees = Employee::query()
                ->where('status', 'active')
                ->whereHas('position', fn (Builder $query) => $query->where(
                    'code',
                    $job->job_type === 'installation' ? 'INSTALLER' : 'TECHNICIAN',
                ))
                ->whereKey($employeeIds)
                ->with(['serviceAssignments' => fn (HasMany $query) => $query
                    ->whereNull('ended_at')
                    ->where('service_job_id', '!=', $job->id)
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->whereNotIn('status', ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled']))
                    ->with('serviceJob.service')])
                ->lockForUpdate()
                ->get();

            if ($employees->count() !== count($employeeIds)) {
                throw ValidationException::withMessages([
                    $assignmentErrorKey => $job->job_type === 'installation'
                        ? 'Choose active employees with the Installer position.'
                        : 'Choose active employees with the Technician position.',
                ]);
            }

            $scheduledAt = $job->scheduled_at ?? now();
            $scheduleDate = $scheduledAt->copy()->setTimezone((string) config('app.business_timezone'));
            $job->loadMissing('service');
            $jobEndTime = $scheduleDate->copy()->addMinutes(max(1, (int) ($job->service?->estimated_minutes ?? 60)));
            $employeeLeave = LeaveRequest::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->whereDate('starts_on', '<=', $scheduleDate->toDateString())
                ->whereDate('ends_on', '>=', $scheduleDate->toDateString())
                ->exists();
            if ($employeeLeave) {
                throw ValidationException::withMessages([
                    $assignmentErrorKey => 'A selected employee has approved leave on the scheduled service date.',
                ]);
            }

            $unavailableEmployeeIds = Attendance::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('attendance_date', $scheduleDate->toDateString())
                ->whereIn('status', ['absent', 'on_leave'])
                ->pluck('employee_id');

            if ($unavailableEmployeeIds->isNotEmpty()) {
                $errorKey = $job->job_type === 'installation' ? 'assignees' : 'assignee';
                $message = $job->job_type === 'installation'
                    ? 'A selected installer is unavailable based on attendance for the scheduled date.'
                    : 'This technician is unavailable based on attendance for the scheduled date.';
                throw ValidationException::withMessages([
                    $errorKey => $message,
                ]);
            }

            foreach ($employees as $employee) {
                if (! $this->employeeMatchesSpecialization($employee, $job)) {
                    throw ValidationException::withMessages([
                        $assignmentErrorKey => $employee->fullName().' does not have a matching service specialization.',
                    ]);
                }

                $matchingSchedule = $employee->workSchedules()
                    ->where('weekday', $scheduleDate->dayOfWeekIso)
                    ->where(function (Builder $query) use ($scheduleDate): void {
                        $query->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $scheduleDate->toDateString());
                    })
                    ->where(function (Builder $query) use ($scheduleDate): void {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $scheduleDate->toDateString());
                    })
                    ->first();

                $hasScheduleConfiguration = $employee->workSchedules()
                    ->where(function (Builder $query) use ($scheduleDate): void {
                        $query->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $scheduleDate->toDateString());
                    })
                    ->where(function (Builder $query) use ($scheduleDate): void {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $scheduleDate->toDateString());
                    })
                    ->exists();
                if (! $hasScheduleConfiguration) {
                    throw ValidationException::withMessages([
                        $assignmentErrorKey => $employee->fullName().' does not have a configured work schedule.',
                    ]);
                }
                if ($matchingSchedule === null) {
                    throw ValidationException::withMessages([
                        $assignmentErrorKey => $employee->fullName().' is not scheduled to work on that date.',
                    ]);
                }

                if (! $this->fitsShift($matchingSchedule, $scheduleDate, $jobEndTime)) {
                    throw ValidationException::withMessages([
                        $assignmentErrorKey => $employee->fullName().' is outside their work schedule at the scheduled service time.',
                    ]);
                }
            }

            foreach ($employees as $employee) {
                $conflict = $this->conflictingServiceAssignment($employee, $scheduleDate, $jobEndTime);
                if ($conflict === null) {
                    continue;
                }

                $message = $employee->fullName().' has a conflicting service assignment'
                    .($conflict->scheduled_at === null ? ' with no schedule.' : ' at the selected time.');
                throw ValidationException::withMessages([
                    $assignmentErrorKey => $message,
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

            $employeeNames = $employees->map(fn (Employee $employee): string => $employee->fullName())->implode(', ');
            if ($job->status === 'pending') {
                $job->status = 'assigned';
                $job->save();
                if ($job->scheduled_at !== null) {
                    ServiceJobUpdate::query()->create([
                        'service_job_id' => $job->id,
                        'user_id' => $request->user()->id,
                        'status' => 'assigned',
                        'notes' => $validated['notes'] ?? 'Assigned to '.$employeeNames.'.',
                        'metadata' => ['employee_ids' => $employeeIds],
                    ]);
                    $job->status = 'scheduled';
                    $job->save();
                }
            }

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => $validated['notes'] ?? 'Assigned to '.$employeeNames.'.',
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

        return back()->with('status', 'Service employee assignments updated.');
    }

    public function scheduledAvailability(Request $request, ServiceJob $serviceJob): JsonResponse
    {
        $validated = $request->validate([
            'scheduled_at' => ['required', Rule::anyOf([['date'], [Rule::in(['now'])]])],
        ]);
        $timezone = (string) config('app.business_timezone');
        $date = Carbon::parse($validated['scheduled_at'], $timezone);
        if ($date->copy()->startOfMinute()->lt(now($timezone)->startOfMinute())) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose the current or a future service minute.']);
        }

        $employees = $this->serviceEmployeeRoster(
            $serviceJob->job_type === 'installation' ? 'INSTALLER' : 'TECHNICIAN',
            $serviceJob,
            $date,
        )->where('is_available', true)->map(fn (Employee $employee): string => $employee->fullName())->values();

        return response()->json(['employees' => $employees])->header('Cache-Control', 'private, no-store');
    }

    public function updateIntake(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        $validated = $request->validate([
            'customer_contact' => ['nullable', 'string', 'max:40'],
            'reported_problem' => ['required', 'string', 'max:5000'],
        ]);

        DB::transaction(function () use ($validated, $serviceJob, $request): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            if (! in_array($job->status, ['pending', 'assigned', 'scheduled', 'diagnosed', 'in_progress', 'waiting_for_parts'], true)) {
                throw ValidationException::withMessages(['reported_problem' => 'Intake details can only be edited while the job is open.']);
            }

            $job->update($validated);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'service_job.intake_updated',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
            ]);
        });

        return back()->with('status', 'Job order details updated.');
    }

    public function schedule(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        $request->mergeIfMissing([
            'schedule_option' => $request->filled('scheduled_at') ? 'schedule_later' : 'pending_schedule',
        ]);
        $validated = $request->validate([
            'schedule_option' => ['required', Rule::in(['service_now', 'schedule_later', 'pending_schedule'])],
            'scheduled_at' => ['exclude_unless:schedule_option,schedule_later', 'required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $businessTimezone = (string) config('app.business_timezone');
        $scheduledAt = match ($validated['schedule_option']) {
            'service_now' => now($businessTimezone)->utc(),
            'schedule_later' => Carbon::parse($validated['scheduled_at'], $businessTimezone)->utc(),
            default => null,
        };
        if ($validated['schedule_option'] === 'schedule_later'
            && $scheduledAt?->copy()->setTimezone($businessTimezone)->startOfMinute()->lt(now($businessTimezone)->startOfMinute())) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Choose the current or a future service minute.',
            ]);
        }

        DB::transaction(function () use ($validated, $serviceJob, $request, $scheduledAt): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);

            if (! in_array($job->status, ['pending', 'assigned', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'scheduled_at' => 'Only pending or assigned service jobs can be scheduled.',
                ]);
            }

            $assignments = $job->assignments()->whereNull('ended_at')->with('employee')->get();
            if ($scheduledAt === null) {
                $job->scheduled_at = null;
                $job->status = $assignments->isEmpty() ? 'pending' : 'assigned';
                $job->save();
                $this->recordScheduleUpdate($job, $request, $validated['notes'] ?? 'Schedule returned to pending.');

                return;
            }

            $job->loadMissing('service');
            $jobDuration = max(1, (int) ($job->service?->estimated_minutes ?? 60));
            Employee::query()->whereKey($assignments->pluck('employee_id')->filter()->unique()->values())
                ->orderBy('id')->lockForUpdate()->get(['id']);
            foreach ($assignments as $assignment) {
                $employee = $assignment->employee;
                if ($employee === null) {
                    continue;
                }

                $day = $scheduledAt->copy()->setTimezone((string) config('app.business_timezone'));
                $onLeave = $employee->leaveRequests()
                    ->where('status', 'approved')
                    ->whereDate('starts_on', '<=', $day->toDateString())
                    ->whereDate('ends_on', '>=', $day->toDateString())
                    ->exists();
                if ($onLeave) {
                    throw ValidationException::withMessages([
                        'scheduled_at' => $employee->fullName().' has approved leave on that date.',
                    ]);
                }

                $attendance = $employee->attendance()
                    ->whereDate('attendance_date', $day->toDateString())
                    ->first();
                if ($attendance !== null && in_array($attendance->status, ['absent', 'on_leave'], true)) {
                    throw ValidationException::withMessages([
                        'scheduled_at' => $employee->fullName().' is unavailable based on attendance.',
                    ]);
                }

                $workSchedule = $employee->workSchedules()
                    ->where('weekday', $day->dayOfWeekIso)
                    ->where(function (Builder $query) use ($day): void {
                        $query->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $day->toDateString());
                    })
                    ->where(function (Builder $query) use ($day): void {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $day->toDateString());
                    })
                    ->first();
                $hasScheduleConfiguration = $employee->workSchedules()
                    ->where(function (Builder $query) use ($day): void {
                        $query->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $day->toDateString());
                    })
                    ->where(function (Builder $query) use ($day): void {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $day->toDateString());
                    })
                    ->exists();
                if (! $hasScheduleConfiguration) {
                    throw ValidationException::withMessages([
                        'scheduled_at' => $employee->fullName().' does not have a configured work schedule.',
                    ]);
                }
                if ($workSchedule === null) {
                    throw ValidationException::withMessages([
                        'scheduled_at' => $employee->fullName().' is not scheduled to work on that date.',
                    ]);
                }
                if (! $this->fitsShift($workSchedule, $day, $day->copy()->addMinutes($jobDuration))) {
                    throw ValidationException::withMessages([
                        'scheduled_at' => $employee->fullName().' is outside their work schedule at that time.',
                    ]);
                }
            }

            $businessTimezone = (string) config('app.business_timezone');
            $scheduledLocal = $scheduledAt->copy()->setTimezone($businessTimezone);
            $proposedEnd = $scheduledLocal->copy()->addMinutes($jobDuration);
            foreach ($assignments as $assignment) {
                if ($assignment->employee === null) {
                    continue;
                }

                $otherAssignments = ServiceAssignment::query()
                    ->where('employee_id', $assignment->employee_id)
                    ->whereNull('ended_at')
                    ->where('service_job_id', '!=', $job->id)
                    ->with('serviceJob.service')
                    ->get();
                foreach ($otherAssignments as $otherAssignment) {
                    $otherJob = $otherAssignment->serviceJob;
                    if ($otherJob === null
                        || in_array($otherJob->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
                        continue;
                    }

                    if ($otherJob->scheduled_at === null) {
                        throw ValidationException::withMessages([
                            'scheduled_at' => $assignment->employee->fullName().' has another active, unscheduled service assignment.',
                        ]);
                    }

                    $otherStart = $otherJob->scheduled_at->copy()->setTimezone($businessTimezone);
                    if (! $otherStart->isSameDay($scheduledLocal)) {
                        continue;
                    }

                    $otherDuration = max(1, (int) ($otherJob->service?->estimated_minutes ?? 60));
                    $otherEnd = $otherStart->copy()->addMinutes($otherDuration);
                    if ($scheduledAt->lt($otherEnd) && $proposedEnd->gt($otherStart)) {
                        throw ValidationException::withMessages([
                            'scheduled_at' => $assignment->employee->fullName().' already has a service scheduled during that time.',
                        ]);
                    }
                }
            }

            $job->scheduled_at = $scheduledAt;
            $job->status = $assignments->isEmpty() ? 'pending' : 'scheduled';
            $job->save();

            $this->recordScheduleUpdate(
                $job,
                $request,
                $validated['notes'] ?? 'Service scheduled for '.$scheduledAt->setTimezone($businessTimezone)->format('M j, Y g:i A').'.',
            );
        });

        return back()->with('status', 'Service schedule updated.');
    }

    private function recordScheduleUpdate(ServiceJob $job, Request $request, string $notes): void
    {
        ServiceJobUpdate::query()->create([
            'service_job_id' => $job->id,
            'user_id' => $request->user()->id,
            'status' => $job->status,
            'notes' => $notes,
            'metadata' => ['scheduled_at' => $job->scheduled_at?->toIso8601String()],
        ]);
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => 'services.job_scheduled',
            'subject_type' => ServiceJob::class,
            'subject_id' => $job->id,
            'details' => [
                'scheduled_at' => $job->scheduled_at?->toIso8601String(),
                'status' => $job->status,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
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
                'assigned',
                'scheduled',
                'diagnosed',
                'in_progress',
                'waiting_for_parts',
                'service_finished',
                'completed',
                'sales_order_created',
                'closed',
                'released',
                'cancelled',
            ])],
            'notes' => ['required', 'string', 'max:2000'],
            'customer_signoff_confirmed' => ['nullable', 'boolean'],
            'customer_signoff_name' => ['nullable', 'string', 'max:255'],
            'customer_signoff_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $createdSaleNumber = null;
        DB::transaction(function () use ($validated, $serviceJob, $request, $serviceFeeAccrual, $billing, $stockLedger, &$createdSaleNumber): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user(), 'services.update');

            if ($validated['status'] !== $job->status
                && ! in_array($validated['status'], $this->statusTransitions($job)[$job->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => 'The service job cannot move from its current status to the selected status.',
                ]);
            }

            $isFinishingService = $validated['status'] === 'service_finished'
                && $job->status !== 'service_finished';
            $isCompletingCatalogService = $job->job_type === 'service'
                && $validated['status'] === 'completed'
                && $job->status !== 'completed';
            $activeAssignments = $job->assignments()->whereNull('ended_at')->get();
            if ($job->job_type !== 'service'
                && in_array($validated['status'], ['assigned', 'scheduled', 'diagnosed', 'in_progress', 'waiting_for_parts', 'service_finished'], true)
                && $activeAssignments->isEmpty()) {
                throw ValidationException::withMessages([
                    'status' => 'Assign at least one service employee before progressing this job.',
                ]);
            }

            if ($validated['status'] === 'scheduled' && $job->scheduled_at === null) {
                throw ValidationException::withMessages([
                    'status' => 'Set a service date and time before marking the job scheduled.',
                ]);
            }

            if ($isFinishingService && $job->job_type === 'installation') {
                $hasInstalledProduct = $job->partsUsed()
                    ->whereNull('removed_at')
                    ->where('usage_type', 'installed_product')
                    ->exists();
                if (! $hasInstalledProduct) {
                    throw ValidationException::withMessages([
                        'status' => 'Record at least one product to install before finishing this job.',
                    ]);
                }

                if (! ($validated['customer_signoff_confirmed'] ?? false)
                    && trim($validated['customer_signoff_name'] ?? '') === '') {
                    throw ValidationException::withMessages([
                        'customer_signoff_confirmed' => 'Record the customer sign-off name or confirm the sign-off checkbox.',
                    ]);
                }
            }

            if ($isFinishingService) {
                $employeeIds = $activeAssignments->pluck('employee_id')
                    ->filter()
                    ->map(fn ($id): int => (int) $id)
                    ->values()
                    ->all();
                $job->status = 'service_finished';
                $job->completed_at = now();
                $job->completed_by = $request->user()->id;
                if ($job->job_type === 'installation') {
                    $job->customer_signoff_confirmed = (bool) ($validated['customer_signoff_confirmed'] ?? false);
                    $job->customer_signoff_name = trim($validated['customer_signoff_name'] ?? '') ?: null;
                    $job->customer_signoff_notes = $validated['customer_signoff_notes'] ?? null;
                }
                $job->save();

                if ($job->job_type === 'repair') {
                    $serviceFeeAccrual->recordCompletedRepair($job, $request->user());
                }

                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => 'service_finished',
                    'notes' => $validated['notes'],
                    'metadata' => [
                        'employee_ids' => $employeeIds,
                        'customer_signoff_confirmed' => $job->customer_signoff_confirmed,
                        'customer_signoff_name' => $job->customer_signoff_name,
                    ],
                ]);

                $sale = $billing->createOrder(
                    $job,
                    $request->user(),
                    $request->ip(),
                    $request->userAgent(),
                );
                $createdSaleNumber = $sale->sale_number;
                $job->sale_id = $sale->id;
                $job->status = 'awaiting_payment';
                $job->payment_status = 'unpaid';
                $job->save();
                $job->assignments()->whereNull('ended_at')->update(['ended_at' => now()]);

                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => 'awaiting_payment',
                    'notes' => 'Sales order '.$sale->sale_number.' created; awaiting customer payment.',
                    'metadata' => ['sale_id' => $sale->id],
                ]);
            } else {
                $job->status = $validated['status'];
                if ($isCompletingCatalogService) {
                    $job->completed_at = now();
                    $job->completed_by = $request->user()->id;
                }
                $job->save();
            }

            if ($isCompletingCatalogService) {
                $sale = $billing->createOrder(
                    $job,
                    $request->user(),
                    $request->ip(),
                    $request->userAgent(),
                );
                $createdSaleNumber = $sale->sale_number;
                $job->sale_id = $sale->id;
                $job->payment_status = 'unpaid';
                $job->save();
                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => 'completed',
                    'notes' => 'Service completed; sales order '.$sale->sale_number.' created.',
                    'metadata' => ['sale_id' => $sale->id],
                ]);
            }

            if (! $isFinishingService && $job->status === 'cancelled') {
                $this->returnIssuedParts($job, $request, $stockLedger);
                $this->releaseUnissuedParts($job, $request);
                $job->assignments()->whereNull('ended_at')->update(['ended_at' => now()]);
            }

            if (! $isFinishingService && ! $isCompletingCatalogService) {
                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => $job->status,
                    'notes' => $validated['notes'],
                    'metadata' => $job->sale_id === null ? null : ['sale_id' => $job->sale_id],
                ]);
            }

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

        $redirect = redirect()->route('services.show', $serviceJob)->with(
            'status',
            $createdSaleNumber === null
                ? 'Service job updated.'
                : ($serviceJob->job_type === 'service'
                    ? 'Service completed. Sales order '.$createdSaleNumber.' is ready for payment.'
                    : 'Work marked finished. Sales order '.$createdSaleNumber.' is awaiting payment.'),
        );

        if ($createdSaleNumber !== null) {
            $redirect->with('serviceCompletion', true);
        }

        return $redirect;
    }

    public function updateBilling(Request $request, ServiceJob $serviceJob): RedirectResponse
    {
        $validated = $request->validate([
            'service_price' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'service_discount' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'additional_charge_amount' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'additional_charge_description' => [
                Rule::requiredIf(fn (): bool => is_numeric($request->input('additional_charge_amount'))
                    && (float) $request->input('additional_charge_amount') > 0),
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        if ((int) round((float) $validated['service_discount'] * 100)
            > (int) round((float) $validated['service_price'] * 100)) {
            throw ValidationException::withMessages([
                'service_discount' => 'The service discount cannot exceed the actual service fee.',
            ]);
        }

        DB::transaction(function () use ($validated, $serviceJob, $request): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            if ($job->sale_id !== null
                || in_array($job->status, [
                    'service_finished',
                    'awaiting_payment',
                    'completed',
                    'sales_order_created',
                    'closed',
                    'released',
                    'cancelled',
                ], true)) {
                throw ValidationException::withMessages([
                    'billing' => 'Billing can only be changed before the service is finished and its sales order is created.',
                ]);
            }

            $job->update([
                'service_price' => $validated['service_price'],
                'service_discount' => $validated['service_discount'],
                'additional_charge_description' => (float) $validated['additional_charge_amount'] > 0
                    ? $validated['additional_charge_description']
                    : null,
                'additional_charge_amount' => $validated['additional_charge_amount'],
            ]);

            ServiceJobUpdate::query()->create([
                'service_job_id' => $job->id,
                'user_id' => $request->user()->id,
                'status' => $job->status,
                'notes' => 'Actual service billing updated before completion.',
                'metadata' => [
                    'service_price' => $job->service_price,
                    'service_discount' => $job->service_discount,
                    'additional_charge_amount' => $job->additional_charge_amount,
                    'additional_charge_description' => $job->additional_charge_description,
                ],
            ]);
            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'services.billing_updated',
                'subject_type' => ServiceJob::class,
                'subject_id' => $job->id,
                'details' => [
                    'service_price' => $job->service_price,
                    'service_discount' => $job->service_discount,
                    'additional_charge_amount' => $job->additional_charge_amount,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()
            ->route('services.show', $serviceJob)
            ->with('status', 'Actual service charges saved.');
    }

    public function recordPart(
        Request $request,
        ServiceJob $serviceJob,
        StockLedger $stockLedger,
        QuantityPrecision $quantityPrecision,
    ): RedirectResponse {
        $request->mergeIfMissing([
            'usage_type' => in_array($serviceJob->job_type, ['installation', 'service'], true) ? 'material' : 'repair_part',
        ]);
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'warehouse_location_id' => ['required', 'integer', 'exists:warehouse_locations,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'notes' => ['required', 'string', 'max:1000'],
            'usage_type' => ['required', Rule::in(
                $serviceJob->job_type === 'installation'
                    ? ['installed_product', 'material']
                    : ($serviceJob->job_type === 'service' ? ['material'] : ['repair_part']),
            )],
            'serial_numbers' => ['nullable', 'string', 'max:4000'],
        ]);

        DB::transaction(function () use ($validated, $serviceJob, $request, $stockLedger, $quantityPrecision): void {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $this->authorizeJobAccess($job, $request->user());

            if (in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'product_id' => 'Parts cannot be added to a closed service job.',
                ]);
            }
            if (($job->job_type === 'installation' && ! in_array($validated['usage_type'], ['installed_product', 'material'], true))
                || ($job->job_type === 'service' && $validated['usage_type'] !== 'material')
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
            $stockMilliUnits = $stockLedger->availableForAllocationMilliUnits($product, $location);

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
                ? 'Installation stock reserved; consumption will be recorded when work is finished.'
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

            if (in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true)) {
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
        $sale = DB::transaction(function () use ($request, $serviceJob, $billing): Sale {
            $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
            $sale = $billing->createOrder(
                $job,
                $request->user(),
                $request->ip(),
                $request->userAgent(),
            );
            if ($job->status === 'service_finished') {
                $job->status = 'awaiting_payment';
                $job->payment_status = 'unpaid';
                $job->sale_id = $sale->id;
                $job->save();
                ServiceJobUpdate::query()->create([
                    'service_job_id' => $job->id,
                    'user_id' => $request->user()->id,
                    'status' => 'awaiting_payment',
                    'notes' => 'Sales order '.$sale->sale_number.' created; awaiting customer payment.',
                    'metadata' => ['sale_id' => $sale->id],
                ]);
            }

            return $sale;
        });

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

        if (! $hasActiveAssignment && $serviceJob->job_type !== 'service') {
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
        return match ($serviceJob->job_type) {
            'installation' => self::INSTALLATION_STATUS_TRANSITIONS,
            'service' => self::CATALOG_SERVICE_STATUS_TRANSITIONS,
            default => self::REPAIR_STATUS_TRANSITIONS,
        };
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

    private function releaseUnissuedParts(ServiceJob $serviceJob, Request $request): void
    {
        $serviceJob->partsUsed()
            ->whereNull('inventory_movement_id')
            ->whereNull('removed_at')
            ->lockForUpdate()
            ->get()
            ->each(function (ServicePartUsed $part) use ($request): void {
                $part->removed_at = now();
                $part->removed_by = $request->user()->id;
                $part->save();
            });
    }

    /**
     * @return Collection<int, Employee>
     */
    private function serviceEmployeeRoster(string $positionCode, ?ServiceJob $currentJob = null, ?Carbon $appointment = null): Collection
    {
        $currentJob?->loadMissing('service');
        $scheduleDate = ($appointment ?? $currentJob?->scheduled_at ?? now())
            ->copy()
            ->setTimezone((string) config('app.business_timezone'));
        $jobEndTime = $scheduleDate->copy()->addMinutes(
            max(1, (int) ($currentJob?->service?->estimated_minutes ?? 60)),
        );
        $terminalStatuses = [
            'service_finished',
            'awaiting_payment',
            'completed',
            'sales_order_created',
            'closed',
            'released',
            'cancelled',
        ];

        return Employee::query()
            ->where('status', 'active')
            ->whereHas('position', fn (Builder $query) => $query->where('code', $positionCode))
            ->withCount([
                'serviceAssignments as active_service_job_count' => fn (Builder $query) => $query
                    ->whereNull('ended_at')
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->whereNotIn('status', $terminalStatuses)
                        ->when($currentJob !== null, fn (Builder $jobs) => $jobs->where('id', '!=', $currentJob->id))),
                'serviceAssignments as completed_repairs_count' => fn (Builder $query) => $query
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->where('job_type', 'repair')
                        ->whereIn('status', ['completed', 'closed', 'released'])),
            ])
            ->with([
                'attendance' => fn (HasMany $query) => $query
                    ->whereDate('attendance_date', $scheduleDate->toDateString()),
                'workSchedules' => fn (HasMany $query) => $query
                    ->where(function (Builder $query) use ($scheduleDate): void {
                        $query->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $scheduleDate->toDateString());
                    })
                    ->where(function (Builder $query) use ($scheduleDate): void {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $scheduleDate->toDateString());
                    }),
                'leaveRequests' => fn (HasMany $query) => $query
                    ->where('status', 'approved')
                    ->whereDate('starts_on', '<=', $scheduleDate->toDateString())
                    ->whereDate('ends_on', '>=', $scheduleDate->toDateString()),
                'serviceAssignments' => fn (HasMany $query) => $query
                    ->whereNull('ended_at')
                    ->whereHas('serviceJob', fn (Builder $jobs) => $jobs
                        ->whereNotIn('status', $terminalStatuses)
                        ->when($currentJob !== null, fn (Builder $jobs) => $jobs->where('id', '!=', $currentJob->id)))
                    ->with('serviceJob.service'),
            ])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->each(function (Employee $employee) use ($scheduleDate, $jobEndTime, $currentJob): void {
                $attendanceStatus = $employee->attendance->first()?->status;
                $activeJobCount = (int) $employee->active_service_job_count;
                $workSchedule = $employee->workSchedules->firstWhere('weekday', $scheduleDate->dayOfWeekIso);
                $hasScheduleConfiguration = $employee->workSchedules->isNotEmpty();
                $isWithinWorkSchedule = $workSchedule !== null
                    && $this->fitsShift($workSchedule, $scheduleDate, $jobEndTime);
                $hasApprovedLeave = $employee->leaveRequests->isNotEmpty();
                $matchesSpecialization = $currentJob === null
                    || $this->employeeMatchesSpecialization($employee, $currentJob);
                $conflict = $this->conflictingServiceAssignment($employee, $scheduleDate, $jobEndTime);
                $isOnLeave = $hasApprovedLeave || $attendanceStatus === 'on_leave';
                $isAbsent = $attendanceStatus === 'absent';
                $isAvailable = ! $isOnLeave
                    && ! $isAbsent
                    && $conflict === null
                    && $isWithinWorkSchedule
                    && $matchesSpecialization;
                $availabilityStatus = 'Available';
                $availabilityReason = 'Matches the required specialization, schedule, and attendance.';

                if ($isOnLeave) {
                    $availabilityStatus = 'On Leave';
                    $availabilityReason = 'Approved leave or attendance leave is recorded for this date.';
                } elseif ($isAbsent) {
                    $availabilityStatus = 'Off Duty';
                    $availabilityReason = 'Attendance is marked absent for this date.';
                } elseif ($conflict !== null) {
                    $availabilityStatus = 'Busy';
                    $availabilityReason = $conflict->scheduled_at === null
                        ? 'Assigned to '.$conflict->job_number.' without a schedule.'
                        : 'Has an overlapping assignment for '.$conflict->job_number.'.';
                } elseif (! $matchesSpecialization) {
                    $availabilityStatus = 'Off Duty';
                    $availabilityReason = 'No matching service specialization is configured.';
                } elseif (! $isWithinWorkSchedule) {
                    $availabilityStatus = 'Off Duty';
                    $availabilityReason = ! $hasScheduleConfiguration
                        ? 'No work schedule is configured.'
                        : ($workSchedule === null
                            ? 'Not scheduled to work on this day.'
                            : 'Service time falls outside the employee work schedule.');
                }

                $employee->setAttribute(
                    'attendance_status_label',
                    $attendanceStatus === null
                        ? 'Not recorded'
                        : str($attendanceStatus)->replace('_', ' ')->title()->toString(),
                );
                $employee->setAttribute('availability_status', $availabilityStatus);
                $employee->setAttribute('availability_reason', $availabilityReason);
                $employee->setAttribute('is_available', $isAvailable);
            });
    }

    private function fitsShift(WorkSchedule $shift, Carbon $start, Carbon $end): bool
    {
        $shiftStart = $start->copy()->setTimeFromTimeString($shift->starts_at);
        $shiftEnd = $start->copy()->setTimeFromTimeString($shift->ends_at);
        if ($shiftEnd->lte($shiftStart)) {
            $shiftEnd->addDay();
        }

        return $start->gte($shiftStart) && $end->lte($shiftEnd);
    }

    private function conflictingServiceAssignment(
        Employee $employee,
        Carbon $scheduledStart,
        Carbon $scheduledEnd,
    ): ?ServiceJob {
        foreach ($employee->serviceAssignments as $assignment) {
            $assignedJob = $assignment->serviceJob;
            if ($assignedJob === null) {
                continue;
            }

            if (in_array($assignedJob->status, ['diagnosed', 'in_progress', 'waiting_for_parts'], true)
                || $assignedJob->scheduled_at === null) {
                return $assignedJob;
            }

            $businessTimezone = (string) config('app.business_timezone');
            $assignedStart = $assignedJob->scheduled_at->copy()->setTimezone($businessTimezone);
            $assignedDuration = max(1, (int) ($assignedJob->service?->estimated_minutes ?? 60));
            $assignedEnd = $assignedStart->copy()->addMinutes($assignedDuration);

            if ($scheduledStart->lt($assignedEnd) && $scheduledEnd->gt($assignedStart)) {
                return $assignedJob;
            }
        }

        return null;
    }

    private function employeeMatchesSpecialization(Employee $employee, ServiceJob $serviceJob): bool
    {
        $specializations = array_filter(
            array_map(
                fn (string $specialization): string => Str::lower(trim($specialization)),
                $employee->service_specializations ?? [],
            ),
        );

        if ($specializations === []) {
            return true;
        }

        $jobSpecializations = array_filter([
            Str::lower(trim((string) $serviceJob->installation_category)),
            Str::lower(trim((string) $serviceJob->service_category)),
            Str::lower(trim((string) $serviceJob->service?->category)),
            Str::lower(trim((string) $serviceJob->service?->name)),
        ]);

        return array_intersect($specializations, $jobSpecializations) !== [];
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
