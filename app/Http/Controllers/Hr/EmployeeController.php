<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeServiceCompensationRate;
use App\Models\Position;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Hr\EmployeeDocumentStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class EmployeeController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'active', 'on_leave', 'terminated'])],
            'department' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $employees = Employee::query()
            ->with(['department', 'position'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('employee_number', 'like', '%'.$search.'%')
                        ->orWhere('first_name', 'like', '%'.$search.'%')
                        ->orWhere('middle_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when(isset($filters['department']), fn ($query) => $query->where('department_id', $filters['department']))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(15)
            ->withQueryString();

        return view('employees.index', [
            'employees' => $employees,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'search' => $search,
            'status' => $status,
            'departmentId' => $filters['department'] ?? '',
            'activeCount' => Employee::query()->where('status', 'active')->count(),
            'leaveCount' => Employee::query()->where('status', 'on_leave')->count(),
            'canViewSalary' => $request->user()->hasPermission('payroll.view'),
        ]);
    }

    public function create(Request $request): View
    {
        return view('employees.form', $this->formData($request, null));
    }

    public function store(Request $request, EmployeeDocumentStorage $documentStorage): RedirectResponse
    {
        $validated = $this->validateEmployee($request);
        $canManageSalary = $request->user()->hasPermission('payroll.manage');
        $workSchedules = $validated['work_schedules'] ?? null;
        $serviceCompensationRates = $validated['service_compensation_rates'] ?? null;
        $newDocuments = array_values(array_filter(
            $validated['new_documents'] ?? [],
            fn (array $document): bool => ($document['file'] ?? null) instanceof UploadedFile,
        ));
        unset($validated['work_schedules']);
        unset($validated['service_compensation_rates']);
        unset($validated['new_documents']);

        if (! $canManageSalary) {
            unset($validated['basic_salary']);
        }

        $storedPaths = [];
        try {
            $employee = DB::transaction(function () use ($validated, $request, $canManageSalary, $workSchedules, $serviceCompensationRates, $newDocuments, $documentStorage, &$storedPaths): Employee {
                $employee = Employee::query()->create($validated + [
                    'employee_number' => 'TMP-'.Str::uuid(),
                    'basic_salary' => $canManageSalary ? $validated['basic_salary'] : 0,
                ]);
                $employee->employee_number = 'EMP-'.str_pad((string) $employee->id, 5, '0', STR_PAD_LEFT);
                $employee->save();

                if (is_array($workSchedules)) {
                    $this->syncWorkSchedules($employee, $workSchedules);
                }

                if ($canManageSalary && is_array($serviceCompensationRates)) {
                    $this->syncServiceCompensationRates($employee, $serviceCompensationRates);
                }

                $documentStorage->storeMany($employee, $newDocuments, $request->user(), $storedPaths);

                ActivityLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'hr.employee_created',
                    'subject_type' => Employee::class,
                    'subject_id' => $employee->id,
                    'details' => ['employee_number' => $employee->employee_number],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return $employee;
            });
        } catch (Throwable $exception) {
            $documentStorage->deleteStoredPaths($storedPaths);
            throw $exception;
        }

        return redirect()
            ->route('employees.edit', $employee)
            ->with('status', 'Employee profile created.');
    }

    public function edit(Request $request, Employee $employee): View
    {
        return view('employees.form', $this->formData($request, $employee));
    }

    public function update(Request $request, Employee $employee, EmployeeDocumentStorage $documentStorage): RedirectResponse
    {
        $validated = $this->validateEmployee($request, $employee);
        $canManageSalary = $request->user()->hasPermission('payroll.manage');
        $workSchedules = $validated['work_schedules'] ?? null;
        $serviceCompensationRates = $validated['service_compensation_rates'] ?? null;
        $newDocuments = array_values(array_filter(
            $validated['new_documents'] ?? [],
            fn (array $document): bool => ($document['file'] ?? null) instanceof UploadedFile,
        ));
        unset($validated['work_schedules']);
        unset($validated['service_compensation_rates']);
        unset($validated['new_documents']);

        if (! $canManageSalary) {
            unset($validated['basic_salary']);
        }

        $storedPaths = [];
        try {
            DB::transaction(function () use ($validated, $employee, $request, $workSchedules, $serviceCompensationRates, $canManageSalary, $newDocuments, $documentStorage, &$storedPaths): void {
                $lockedEmployee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
                $lockedEmployee->update($validated);

                if (is_array($workSchedules)) {
                    $this->syncWorkSchedules($lockedEmployee, $workSchedules);
                }

                if ($canManageSalary && is_array($serviceCompensationRates)) {
                    $this->syncServiceCompensationRates($lockedEmployee, $serviceCompensationRates);
                }

                $documentStorage->storeMany($lockedEmployee, $newDocuments, $request->user(), $storedPaths);

                ActivityLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'hr.employee_updated',
                    'subject_type' => Employee::class,
                    'subject_id' => $lockedEmployee->id,
                    'details' => ['employee_number' => $lockedEmployee->employee_number],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            });
        } catch (Throwable $exception) {
            $documentStorage->deleteStoredPaths($storedPaths);
            throw $exception;
        }

        return back()->with('status', 'Employee profile updated.');
    }

    private function validateEmployee(Request $request, ?Employee $employee = null): array
    {
        $rules = [
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:254', Rule::unique('employees', 'email')->ignore($employee?->id)],
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('is_active', true),
                Rule::unique('employees', 'user_id')->ignore($employee?->id),
            ],
            'manager_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:40'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'position_id' => ['nullable', 'integer', 'exists:positions,id'],
            'service_specializations' => ['nullable', 'string', 'max:2000'],
            'employment_type' => ['required', Rule::in(['full_time', 'part_time', 'contract', 'temporary'])],
            'status' => ['required', Rule::in(['active', 'on_leave', 'terminated'])],
            'hired_at' => ['nullable', 'date'],
            'work_schedules' => ['nullable', 'array'],
            'work_schedules.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'work_schedules.*.enabled' => ['nullable', 'boolean'],
            'work_schedules.*.starts_at' => ['nullable', 'date_format:H:i'],
            'work_schedules.*.ends_at' => ['nullable', 'date_format:H:i'],
            'work_schedules.*.break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'new_documents' => ['nullable', 'array'],
            'new_documents.*' => ['array:document_type,file'],
            'new_documents.*.document_type' => ['nullable', 'required_with:new_documents.*.file', Rule::in(array_keys(EmployeeDocument::types()))],
            'new_documents.*.file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'extensions:pdf,jpg,jpeg,png,docx', 'max:10240'],
        ];

        if ($request->user()->hasPermission('payroll.manage')) {
            $rules['basic_salary'] = ['required', 'numeric', 'min:0', 'decimal:0,2'];
            $rules['service_fee_per_completed_repair'] = ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'];
            $rules['service_compensation_rates'] = ['nullable', 'array'];
            $rules['service_compensation_rates.*'] = ['required', 'array:service_id,amount'];
            $rules['service_compensation_rates.*.service_id'] = [
                'required',
                'integer',
                'distinct',
                Rule::exists('services', 'id')->where('job_type', 'installation')->where('is_active', true),
            ];
            $rules['service_compensation_rates.*.amount'] = [
                'nullable',
                'numeric',
                'min:0',
                'decimal:0,2',
                'max:999999999999.99',
            ];
        }

        $validated = $request->validate($rules);
        $positionCode = isset($validated['position_id'])
            ? Position::query()->whereKey($validated['position_id'])->value('code')
            : null;
        $serviceFee = $validated['service_fee_per_completed_repair'] ?? null;

        if ($serviceFee !== null && $positionCode !== 'TECHNICIAN') {
            throw ValidationException::withMessages([
                'service_fee_per_completed_repair' => 'A repair service fee can only be assigned to an employee with the Technician position.',
            ]);
        }

        if ($positionCode !== 'TECHNICIAN') {
            $validated['service_fee_per_completed_repair'] = null;
        }

        if ($positionCode !== null && ! in_array($positionCode, ['TECHNICIAN', 'INSTALLER'], true)) {
            $validated['service_specializations'] = null;
        } else {
            $validated['service_specializations'] = $this->normalizeSpecializations(
                $validated['service_specializations'] ?? null,
            );
        }

        if (isset($validated['service_compensation_rates']) && $positionCode !== 'INSTALLER') {
            throw ValidationException::withMessages([
                'service_compensation_rates' => 'Installation compensation rates can only be configured for an employee with the Installer position.',
            ]);
        }

        if (($validated['user_id'] ?? null) !== null
            && (int) $validated['user_id'] === (int) ($validated['manager_user_id'] ?? 0)) {
            throw ValidationException::withMessages([
                'manager_user_id' => 'An employee cannot be their own leave approver.',
            ]);
        }

        foreach ($validated['work_schedules'] ?? [] as $schedule) {
            if (! ($schedule['enabled'] ?? false)) {
                continue;
            }

            if (empty($schedule['starts_at']) || empty($schedule['ends_at'])) {
                throw ValidationException::withMessages([
                    'work_schedules' => 'Enter start and end times for each scheduled workday.',
                ]);
            }

            if ($schedule['starts_at'] === $schedule['ends_at']) {
                throw ValidationException::withMessages([
                    'work_schedules' => 'A scheduled workday cannot have identical start and end times.',
                ]);
            }
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Request $request, ?Employee $employee): array
    {
        $employee?->loadMissing([
            'workSchedules',
            'serviceCompensationRates',
            'documents' => fn ($query) => $query->orderByDesc('uploaded_at')->orderByDesc('id'),
        ]);
        $today = now()->toDateString();
        $workSchedulesByWeekday = ($employee?->workSchedules ?? collect())
            ->filter(fn (WorkSchedule $schedule): bool => ($schedule->effective_from === null || $schedule->effective_from->toDateString() <= $today)
                && ($schedule->effective_until === null || $schedule->effective_until->toDateString() >= $today))
            ->sortByDesc(fn (WorkSchedule $schedule): string => $schedule->effective_from?->toDateString() ?? '0000-00-00')
            ->groupBy('weekday')
            ->map(fn (Collection $schedules): WorkSchedule => $schedules->first());

        return [
            'employee' => $employee,
            'documentTypes' => EmployeeDocument::types(),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'positions' => Position::query()->where('is_active', true)->orderBy('title')->get(),
            'installationServices' => Service::query()
                ->where('job_type', 'installation')
                ->where('is_active', true)
                ->orderBy('category')
                ->orderBy('name')
                ->get(['id', 'service_code', 'name', 'category']),
            'serviceCompensationRatesByService' => ($employee?->serviceCompensationRates ?? collect())
                ->keyBy('service_id'),
            'userAccounts' => User::query()
                ->where('is_active', true)
                ->where(function (Builder $query) use ($employee): void {
                    $query->whereDoesntHave('employee');

                    if ($employee?->user_id) {
                        $query->orWhereKey($employee->user_id);
                    }
                })
                ->orderBy('name')
                ->get(),
            'managerUsers' => User::query()->where('is_active', true)->orderBy('name')->get(),
            'workSchedulesByWeekday' => $workSchedulesByWeekday,
            'canManageSalary' => $request->user()->hasPermission('payroll.manage'),
        ];
    }

    /**
     * @param  array<int, array{weekday: int|string, enabled?: bool|string, starts_at?: string|null, ends_at?: string|null, break_minutes?: int|string|null}>  $schedules
     */
    private function syncWorkSchedules(Employee $employee, array $schedules): void
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        WorkSchedule::query()
            ->where('employee_id', $employee->id)
            ->where(function (Builder $query) use ($today): void {
                $query->whereNull('effective_from')->orWhereDate('effective_from', '<', $today);
            })
            ->where(function (Builder $query) use ($today): void {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today);
            })
            ->update(['effective_until' => $yesterday, 'updated_at' => now()]);

        WorkSchedule::query()
            ->where('employee_id', $employee->id)
            ->whereDate('effective_from', $today)
            ->delete();

        foreach ($schedules as $schedule) {
            if (! ($schedule['enabled'] ?? false)) {
                continue;
            }

            WorkSchedule::query()->create([
                'employee_id' => $employee->id,
                'weekday' => $schedule['weekday'],
                'starts_at' => $schedule['starts_at'],
                'ends_at' => $schedule['ends_at'],
                'break_minutes' => $schedule['break_minutes'] ?? 0,
                'effective_from' => $today,
            ]);
        }
    }

    /**
     * @param  array<int|string, array{service_id: int|string, amount?: string|float|int|null}>  $rates
     */
    private function syncServiceCompensationRates(Employee $employee, array $rates): void
    {
        foreach ($rates as $rate) {
            $serviceId = (int) $rate['service_id'];
            $amount = trim((string) ($rate['amount'] ?? ''));
            $query = EmployeeServiceCompensationRate::query()
                ->where('employee_id', $employee->id)
                ->where('service_id', $serviceId);

            if ($amount === '') {
                $query->delete();

                continue;
            }

            $query->updateOrCreate(
                ['employee_id' => $employee->id, 'service_id' => $serviceId],
                ['amount' => $amount],
            );
        }
    }

    /**
     * @return list<string>|null
     */
    private function normalizeSpecializations(?string $specializations): ?array
    {
        $values = collect(preg_split('/[\r\n,]+/u', $specializations ?? '') ?: [])
            ->map(fn (string $specialization): string => trim($specialization))
            ->filter()
            ->map(fn (string $specialization): string => mb_substr($specialization, 0, 80))
            ->unique(fn (string $specialization): string => mb_strtolower($specialization))
            ->values()
            ->all();

        return $values === [] ? null : $values;
    }
}
