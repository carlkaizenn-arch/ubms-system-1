<?php

namespace App\Http\Controllers\Services;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ServiceCatalogController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'job_type' => ['nullable', 'string', 'max:80'],
        ]);
        $search = trim($filters['search'] ?? '');
        $jobType = $filters['job_type'] ?? 'all';
        $services = Service::query()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('service_code', 'like', '%'.$search.'%')
                    ->orWhere('category', 'like', '%'.$search.'%');
            }))
            ->when($jobType !== 'all', fn (Builder $query) => $query->where('job_type', $jobType))
            ->orderBy('job_type')
            ->orderBy('category')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        return view('services.catalog.index', [
            'services' => $services,
            'search' => $search,
            'jobType' => $jobType,
            'jobTypes' => Service::query()->distinct()->orderBy('job_type')->pluck('job_type'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->mergeIfMissing(['pricing_method' => 'fixed']);
        $validated = $request->validate($this->rules());

        $service = DB::transaction(function () use ($validated, $request): Service {
            $service = Service::query()->create($validated);
            $this->logChange($request, 'services.catalog_created', $service);

            return $service;
        });

        return back()->with('status', "Service category {$service->name} created.");
    }

    public function update(Request $request, Service $service): RedirectResponse
    {
        $request->mergeIfMissing(['pricing_method' => $service->pricing_method ?: 'fixed']);
        $validated = $request->validate($this->rules($service));

        DB::transaction(function () use ($validated, $service, $request): void {
            $lockedService = Service::query()->lockForUpdate()->findOrFail($service->id);
            $lockedService->update($validated);
            $this->logChange($request, 'services.catalog_updated', $lockedService);
        });

        return back()->with('status', 'Service category and rates updated.');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(?Service $service = null): array
    {
        return [
            'service_code' => [
                'required',
                'string',
                'max:60',
                Rule::unique('services', 'service_code')->ignore($service?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:80'],
            'job_type' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'default_price' => ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999999.99'],
            'pricing_method' => ['required', Rule::in(['fixed', 'per_piece', 'per_page', 'measurement', 'custom'])],
            'estimated_minutes' => ['nullable', 'integer', 'between:1,10080'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    private function logChange(Request $request, string $action, Service $service): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => Service::class,
            'subject_id' => $service->id,
            'details' => [
                'service_code' => $service->service_code,
                'name' => $service->name,
                'job_type' => $service->job_type,
                'category' => $service->category,
                'default_price' => $service->default_price,
                'pricing_method' => $service->pricing_method,
                'is_active' => $service->is_active,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
