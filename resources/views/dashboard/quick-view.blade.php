<div data-dashboard-quick-view>
    <h3>{{ ['sales' => "Today's sales", 'employees' => 'Active employees', 'products' => 'Active products', 'low-stock' => 'Low and out-of-stock products', 'profit' => 'Net profit details', 'jobs' => 'Open service jobs'][$card] }}</h3>

    @if ($card === 'profit')
        <p>Selected period: {{ $period->from->format('M j, Y') }} – {{ $period->to->format('M j, Y') }}</p>
        @if ($profit['recorded'])
            <dl class="dashboard-quick-totals">
                <div><dt>Revenue before VAT</dt><dd>₱{{ number_format($profit['revenue'], 2) }}</dd></div>
                <div><dt>Cost of goods sold</dt><dd>{{ $profit['cogs'] === null ? 'Unavailable' : '₱'.number_format($profit['cogs'], 2) }}</dd></div>
                <div><dt>Approved expenses</dt><dd>₱{{ number_format($profit['expenses'], 2) }}</dd></div>
                <div><dt>Net profit</dt><dd>{{ $profit['net'] === null ? 'Unavailable: missing product costs' : '₱'.number_format($profit['net'], 2) }}</dd></div>
            </dl>
            @if ($profit['missing_costs'] > 0)<p>Profit cannot be calculated accurately while {{ $profit['missing_costs'] }} product cost entries are missing or unconfirmed.</p>@endif
        @else
            <p class="empty-state compact">No sales or approved expenses for this period.</p>
        @endif
        <a class="button button-secondary" href="{{ route('finance.overview') }}">View finance</a>
    @elseif ($card === 'jobs')
        <p>{{ number_format($activeCount) }} active service jobs</p>
        <div class="table-scroll"><table class="data-table"><thead><tr><th>Job</th><th>Customer</th><th>Type</th><th>Status</th><th>Details</th></tr></thead><tbody>
            @forelse ($rows as $job)
                <tr><td>{{ $job->job_number }}</td><td>{{ $job->customer?->name ?? '—' }}</td><td>{{ str($job->job_type)->headline() }}</td><td>{{ str($job->status)->replace('_', ' ')->headline() }}</td><td><a class="table-action" href="{{ route('services.show', $job) }}">View job</a></td></tr>
            @empty
                <tr><td colspan="5">No open service jobs.</td></tr>
            @endforelse
        </tbody></table></div>
        <a class="button button-secondary" href="{{ route('services.index') }}">View all service jobs</a>
    @elseif ($card === 'sales')
        <dl class="dashboard-quick-totals">
            <div><dt>Total sales today</dt><dd>₱{{ number_format((float) $totals->total, 2) }}</dd></div>
            <div><dt>Completed transactions</dt><dd>{{ number_format((int) $totals->transactions) }}</dd></div>
            <div><dt>Product sales</dt><dd>₱{{ number_format((float) $totals->product_sales, 2) }}</dd></div>
            <div><dt>Service job revenue</dt><dd>₱{{ number_format((float) $totals->total - (float) $totals->product_sales, 2) }}</dd></div>
        </dl>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Transaction</th><th>Customer</th><th>Payment</th><th>Amount</th><th>Time</th><th>Details</th></tr></thead>
                <tbody>
                    @forelse ($rows as $sale)
                        <tr>
                            <td>{{ $sale->sale_number }}</td><td>{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                            <td>{{ $sale->payments->pluck('method')->unique()->map(fn ($method) => str($method)->headline())->join(', ') ?: 'Unrecorded' }}</td>
                            <td>₱{{ number_format((float) $sale->total, 2) }}</td>
                            <td>{{ $sale->completed_at?->setTimezone($timezone)->format('g:i A') }}</td>
                            <td><a class="table-action" href="{{ route('sales.show', $sale) }}">View transaction details</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No completed transactions today.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <a class="button button-secondary" href="{{ route('sales.index') }}">View all sales</a>
    @elseif ($card === 'employees')
        <dl class="dashboard-quick-totals">
            <div><dt>Active employment</dt><dd>{{ $activeCount }}</dd></div>
            <div><dt>Present today (includes late)</dt><dd>{{ $counts->only(['present', 'late'])->sum() }}</dd></div>
            <div><dt>Late today</dt><dd>{{ $counts->get('late', 0) }}</dd></div>
            <div><dt>Recorded absent today</dt><dd>{{ $counts->get('absent', 0) }}</dd></div>
        </dl>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Employee</th><th>Position</th><th>Time in</th><th>Time out</th><th>Attendance today</th><th>Current service assignments</th></tr></thead>
                <tbody>
                    @forelse ($rows as $employee)
                        @php $attendance = $employee->attendance->first(); @endphp
                        <tr>
                            <td>{{ $employee->fullName() }}</td><td>{{ $employee->position?->title ?? '—' }}</td>
                            <td>{{ $attendance?->time_in?->format('g:i A') ?? '—' }}</td>
                            <td>{{ $attendance?->time_out?->format('g:i A') ?? '—' }}</td>
                            <td>{{ $attendance ? str($attendance->status)->headline() : 'Unrecorded' }}</td>
                            <td>
                                @foreach ($employee->serviceAssignments as $assignment)
                                    <div>{{ $assignment->serviceJob->job_number }} · {{ $assignment->serviceJob->job_type === 'installation' ? 'Installer' : 'Technician' }}</div>
                                @endforeach
                                @if ($employee->serviceAssignments->isEmpty()) — @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No active employees.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <a class="button button-secondary" href="{{ route('employees.index') }}">View all employees</a>
    @else
        @php $low = $card === 'low-stock'; @endphp
        @unless ($low)
            <p>{{ number_format($activeCount) }} active products</p>
            <form method="GET" action="{{ route('dashboard.quick-view', $card) }}" class="inventory-filters" data-dashboard-quick-filter>
                <label class="form-field"><span>Search products</span><input type="search" name="search" value="{{ $search }}" placeholder="Name or SKU"></label>
                <label class="form-field"><span>Category</span>
                    <select name="category"><option value="">All categories</option>
                        @foreach ($categories as $option)
                            <option value="{{ $option->id }}" @selected((string) $category === (string) $option->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="button button-secondary" type="submit">Filter</button>
            </form>
        @endunless
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Product</th><th>SKU</th><th>Category</th><th>{{ $low ? 'On hand' : 'Available stock' }}</th><th>{{ $low ? 'Minimum stock' : 'Selling price' }}</th><th>Status</th>@if ($low)<th>Action</th>@endif</tr></thead>
                <tbody>
                    @foreach ($rows as $product)
                        @php
                            $quantity = (float) $product->stock_on_hand;
                            $available = $low ? $quantity : max(0, $quantity - (float) $reserved->get($product->id, 0));
                            $out = $product->tracks_inventory && $available <= 0;
                            $below = $product->tracks_inventory && $available <= (float) $product->reorder_level;
                        @endphp
                        <tr>
                            <td>{{ $product->name }}</td><td>{{ $product->sku }}</td><td>{{ $product->category?->name ?? '—' }}</td>
                            <td>{{ $product->tracks_inventory ? rtrim(rtrim(number_format($available, 3), '0'), '.').' '.$product->unit?->abbreviation : 'Not tracked' }}</td>
                            <td>{{ $low ? rtrim(rtrim(number_format((float) $product->reorder_level, 3), '0'), '.') : '₱'.number_format((float) $product->selling_price, 2) }}</td>
                            <td><span @class(['stock-badge', 'stock-out' => $out, 'stock-low' => $below && ! $out])>{{ $out ? 'Out of stock' : ($below ? 'Low stock' : 'Active') }}</span></td>
                            @if ($low)
                                <td>
                                    @if (auth()->user()->hasPermission('purchasing.manage'))
                                        <a class="table-action" href="{{ route('purchasing.orders.create', ['product' => $product->id]) }}">Restock</a>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    @if ($rows->isEmpty())
                        <tr><td colspan="{{ $low ? 7 : 6 }}">{{ $low ? 'No low or out-of-stock products.' : 'No active products match these filters.' }}</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
        <a class="button button-secondary" href="{{ route('inventory.products.index', $low ? ['stock' => 'low'] : []) }}">{{ $low ? 'View inventory' : 'View all products' }}</a>
    @endif

    @if ($rows instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $rows->hasPages())
        <nav class="pagination-wrap" aria-label="Quick view pages">
            @if ($rows->previousPageUrl())<a class="page-button" data-dashboard-quick-page href="{{ $rows->previousPageUrl() }}">Previous</a>@endif
            <span class="page-count">Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}</span>
            @if ($rows->nextPageUrl())<a class="page-button" data-dashboard-quick-page href="{{ $rows->nextPageUrl() }}">Next</a>@endif
        </nav>
    @endif
</div>
