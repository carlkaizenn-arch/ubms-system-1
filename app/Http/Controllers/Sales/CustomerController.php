<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Sales\CustomerRegistrationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'customer' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim($filters['search'] ?? '');

        return view('customers.index', [
            'customers' => Customer::query()
                ->when(isset($filters['customer']), fn (Builder $query) => $query->whereKey($filters['customer']))
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%')
                            ->orWhere('customer_number', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%');
                    });
                })
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString(),
            'search' => $search,
        ]);
    }

    public function store(Request $request, CustomerRegistrationService $customerRegistration): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $customer = DB::transaction(function () use ($validated, $request, $customerRegistration): Customer {
            return $customerRegistration->registerOrReuse($validated, $request);
        });

        return redirect()
            ->route('customers.index')
            ->with('status', $customer->wasRecentlyCreated
                ? 'Customer added.'
                : 'An existing customer matched these details; no duplicate record was created.');
    }
}
