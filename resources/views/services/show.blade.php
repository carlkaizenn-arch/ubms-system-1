@extends('layouts.app')

@section('title', 'Service job')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">{{ $job->job_type === 'installation' ? 'INSTALLATION SERVICE' : 'REPAIR SERVICE' }}</p>
            <h1>{{ $job->job_number }}</h1>
            <p>{{ $job->customer->name }} · {{ $job->service?->name ?? $job->device_type }} · {{ str($job->status)->replace('_', ' ')->title() }}</p>
        </div>
        <a class="button button-secondary" href="{{ route('services.index') }}">Back to jobs</a>
    </section>

    @if ($customerServiceHistory->isNotEmpty())
        <section class="panel service-history-panel">
            <h2>Customer service history</h2>
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>Job</th><th>Service / device</th><th>Type</th><th>Status</th><th>Created</th></tr></thead>
                    <tbody>
                        @foreach ($customerServiceHistory as $historyJob)
                            <tr>
                                <td><a class="table-action" href="{{ route('services.show', $historyJob) }}">{{ $historyJob->job_number }}</a></td>
                                <td>{{ $historyJob->service?->name ?? $historyJob->device_type }}</td>
                                <td>{{ str($historyJob->job_type)->title() }}</td>
                                <td>{{ str($historyJob->status)->replace('_', ' ')->title() }}</td>
                                <td>{{ $historyJob->created_at->setTimezone(config('app.business_timezone'))->format('M j, Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if (auth()->user()->hasPermission('services.assign') && in_array($job->status, ['pending', 'assigned', 'scheduled'], true))
        <section class="panel service-history-panel">
            <h2>Service schedule</h2>
            <form method="POST" action="{{ route('services.schedule', $job) }}" class="service-action-form">
                @csrf
                @method('PUT')
                <label class="form-field"><span>Scheduled date and time</span><input name="scheduled_at" type="datetime-local" min="{{ now(config('app.business_timezone'))->format('Y-m-d\TH:i') }}" value="{{ old('scheduled_at', $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('Y-m-d\TH:i')) }}" required></label>
                <label class="form-field"><span>Scheduling note</span><input name="notes" maxlength="2000"></label>
                <button class="button button-secondary" type="submit">Save schedule</button>
            </form>
        </section>
    @endif

    @if (session('status'))
        <div class="notice notice-success" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="notice notice-error" role="alert">
            <span class="notice-title">Service job action could not be saved.</span>
            <span>{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="service-detail-grid">
        <div class="panel service-detail-card">
            <h2>{{ $job->job_type === 'installation' ? 'Installation details' : 'Device &amp; issue' }}</h2>
            <dl>
                <div><dt>Customer</dt><dd>{{ $job->customer->name }}</dd></div>
                <div><dt>Contact</dt><dd>{{ $job->customer_contact ?? '—' }}</dd></div>
                @if ($job->service)
                    <div><dt>Configured service</dt><dd>{{ $job->service->name }} · {{ $job->service->category }}</dd></div>
                @elseif ($job->service_category)
                    <div><dt>Service category</dt><dd>{{ str($job->service_category)->replace('_', ' ')->title() }}</dd></div>
                @endif
                @if ($job->job_type === 'installation')
                    <div><dt>Installation type</dt><dd>{{ str($job->installation_category)->replace('_', ' ')->title() }}</dd></div>
                    <div><dt>Product or equipment</dt><dd>{{ $job->device_type }}</dd></div>
                    <div><dt>Installation address</dt><dd>{{ $job->installation_address }}</dd></div>
                    <div><dt>Site requirements</dt><dd>{{ $job->site_requirements ?: '—' }}</dd></div>
                    <div><dt>Scheduled</dt><dd>{{ $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? '—' }}</dd></div>
                    <div><dt>Notes</dt><dd>{{ $job->service_notes ?: '—' }}</dd></div>
                    <div><dt>Labor fee</dt><dd>₱{{ number_format((float) $job->service_price, 2) }}</dd></div>
                    @if ((float) $job->service_discount > 0)
                        <div><dt>Service discount</dt><dd>₱{{ number_format((float) $job->service_discount, 2) }}</dd></div>
                    @endif
                    <div><dt>Customer sign-off</dt><dd>{{ $job->customer_signoff_name ?: ($job->customer_signoff_confirmed ? 'Confirmed' : 'Pending') }}</dd></div>
                    @if ($job->customer_signoff_notes)
                        <div><dt>Sign-off notes</dt><dd>{{ $job->customer_signoff_notes }}</dd></div>
                    @endif
                @else
                    <div><dt>Device</dt><dd>{{ trim($job->device_brand.' '.$job->device_model) ?: $job->device_type }}</dd></div>
                    <div><dt>Serial number</dt><dd>{{ $job->serial_number ?? '—' }}</dd></div>
                    <div><dt>Device condition</dt><dd>{{ $job->device_condition ?: '—' }}</dd></div>
                    <div><dt>Accessories received</dt><dd>{{ $job->accessories_received ?: '—' }}</dd></div>
                    <div><dt>Reported problem</dt><dd>{{ $job->reported_problem }}</dd></div>
                    <div><dt>Requested service</dt><dd>{{ $job->requested_service ?: '—' }}</dd></div>
                    <div><dt>Diagnosis</dt><dd>{{ $job->diagnosis ?: '—' }}</dd></div>
                    <div><dt>Quoted price</dt><dd>₱{{ number_format((float) $job->service_price, 2) }}</dd></div>
                    @if ((float) $job->service_discount > 0)
                        <div><dt>Service discount</dt><dd>₱{{ number_format((float) $job->service_discount, 2) }}</dd></div>
                    @endif
                    <div><dt>Expected completion</dt><dd>{{ $job->expected_completion_at?->setTimezone(config('app.business_timezone'))->format('M j, Y') ?? '—' }}</dd></div>
                    <div><dt>Repair appointment</dt><dd>{{ $job->scheduled_at?->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') ?? '—' }}</dd></div>
                @endif
                @if ((float) $job->additional_charge_amount > 0)
                    <div><dt>Additional charge</dt><dd>{{ $job->additional_charge_description }} · ₱{{ number_format((float) $job->additional_charge_amount, 2) }}</dd></div>
                @endif
                @if ($job->service_notes && $job->job_type === 'repair')
                    <div><dt>Notes</dt><dd>{{ $job->service_notes }}</dd></div>
                @endif
                <div><dt>Payment status</dt><dd>{{ str($job->payment_status)->replace('_', ' ')->title() }}</dd></div>
                @if ($job->completed_at)
                    <div><dt>Completed by</dt><dd>{{ $job->completedBy?->name ?? '—' }} · {{ $job->completed_at->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</dd></div>
                @endif
            </dl>
        </div>

        <div class="panel service-detail-card">
            <h2>Assignment history</h2>
            @forelse ($job->assignments as $assignment)
                <div class="service-history-item">
                    <strong>{{ $assignment->employee?->fullName() ?? $assignment->technician?->name ?? 'Former employee' }}</strong>
                    <span>{{ $assignment->assigned_at->format('M j, Y g:i A') }}{{ $assignment->ended_at ? ' – '.$assignment->ended_at->format('M j, Y g:i A') : ' · Active' }}</span>
                </div>
            @empty
                <p class="muted-copy">No service employee has been assigned.</p>
            @endforelse
            @if (auth()->user()->hasPermission('services.assign') && ! in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true))
                <form method="POST" action="{{ route('services.assignments.store', $job) }}" class="service-action-form">
                    @csrf
                    <label class="form-field"><span>Assign or reassign {{ $job->job_type === 'installation' ? 'installers' : 'technician' }}</span>
                        @if ($job->job_type === 'installation')
                            <select name="assignees[]" multiple required size="5">
                                @foreach ($technicians as $technician)
                                    <option
                                        value="{{ $technician->id }}"
                                        @selected($job->assignments->whereNull('ended_at')->contains('employee_id', $technician->id))
                                        @disabled(! $technician->is_available && ! $job->assignments->whereNull('ended_at')->contains('employee_id', $technician->id))
                                    >{{ $technician->fullName() }} — {{ $technician->availability_status }} · {{ $technician->active_service_job_count }} active jobs</option>
                                @endforeach
                            </select>
                            <small>Use Ctrl (Windows) or Command (Mac) to select multiple installers for a larger project.</small>
                        @else
                            <select name="assignee" required>
                                <option value="" disabled selected hidden>Choose technician</option>
                                @foreach ($technicians as $technician)
                                    <option
                                        value="employee:{{ $technician->id }}"
                                        @selected($job->assignments->whereNull('ended_at')->contains('employee_id', $technician->id))
                                        @disabled(! $technician->is_available && ! $job->assignments->whereNull('ended_at')->contains('employee_id', $technician->id))
                                    >{{ $technician->fullName() }} — {{ $technician->availability_status }} · {{ $technician->active_service_job_count }} active jobs · {{ $technician->completed_repairs_count }} completed repairs</option>
                                @endforeach
                            </select>
                        @endif
                    </label>
                    <label class="form-field"><span>Assignment note</span><input name="notes" maxlength="2000"></label>
                    <p class="muted-copy">Availability checks attendance, approved leave, work schedules, specialization, and active assignments.</p>
                    <button class="button button-secondary" type="submit">Save assignment</button>
                </form>
            @endif
        </div>
    </section>

    @if (in_array($job->status, ['service_finished', 'awaiting_payment', 'completed'], true) && $job->sale_id === null && auth()->user()->hasPermission('services.bill'))
        <section class="panel service-history-panel">
            <h2>Create linked sales order</h2>
            <p>This finished job does not yet have an order. Stock already deducted will not be charged to inventory twice.</p>
            <form method="POST" action="{{ route('services.orders.store', $job) }}">
                @csrf
                <button class="button button-primary" type="submit">Create sales order</button>
            </form>
        </section>
    @endif

    @if ($job->installedUnits->isNotEmpty())
        <section class="panel service-history-panel">
            <h2>Installed units and warranty</h2>
            <div class="table-scroll">
                <table class="data-table"><thead><tr><th>Product</th><th>Serial number</th><th>Customer</th><th>Warranty start</th><th>Warranty period</th></tr></thead><tbody>
                    @foreach ($job->installedUnits as $unit)
                        <tr>
                            <td>{{ $unit->product->name }}</td>
                            <td>{{ $unit->serial_number }}</td>
                            <td>{{ $job->customer->name }}</td>
                            <td>{{ $unit->warranty_started_at->format('M j, Y') }}</td>
                            <td>{{ $unit->warranty_period_months === null ? '—' : $unit->warranty_period_months.' months' }}</td>
                        </tr>
                    @endforeach
                </tbody></table>
            </div>
        </section>
    @endif

    @if ($job->sale && auth()->user()->hasPermission('sales.view'))
        <section class="panel service-history-panel">
            <h2>Linked sales order</h2>
            <p>{{ $job->sale->sale_number }} · Total ₱{{ number_format((float) $job->sale->total, 2) }} · {{ str($job->sale->payment_status)->replace('_', ' ')->title() }}</p>
            <a class="button button-secondary" href="{{ route('sales.show', $job->sale) }}">View order and payments</a>
            @if ($job->job_type === 'repair'
                && $job->status === 'completed'
                && $job->payment_status === 'paid'
                && auth()->user()->hasPermission('services.bill'))
                <form method="POST" action="{{ route('services.release', $job) }}" class="service-action-form">
                    @csrf
                    <button class="button button-primary" type="submit">Release repaired device</button>
                </form>
            @endif
        </section>
    @endif

    <section class="service-work-grid">
        @if ($canUpdateJob && ! in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true))
            <form method="POST" action="{{ route('services.updates.store', $job) }}" class="panel service-action-panel">
                @csrf
                <h2>Update job</h2>
                <label class="form-field"><span>Status</span><select name="status" id="service-job-status" required>@foreach ($statusOptions as $value => $label)<option value="{{ $value }}" @selected($job->status === $value)>{{ $label }}</option>@endforeach</select></label>
                @if (isset($statusOptions['service_finished']) && $job->job_type === 'repair')
                    <p class="muted-copy">Finishing the repair creates its linked sales order and releases the technician. The transaction remains open until the customer pays the balance in full.</p>
                @elseif (isset($statusOptions['service_finished']))
                    <p class="muted-copy">Finishing the installation records the customer sign-off, consumes the reserved stock, creates one linked sales order, and releases assigned installers. The job completes only after full payment.</p>
                @else
                    <p class="muted-copy">
                        @if ($job->status !== 'in_progress')
                            Progress the job through assignment, scheduling, diagnosis, and in-progress work.
                        @endif
                        @if (! $hasActiveAssignment)
                            Assign an available service employee.
                        @endif
                        Work cannot be finished without an active assignment.
                    </p>
                @endif
                @if ($job->job_type === 'installation' && isset($statusOptions['service_finished']))
                    <div id="installation-signoff-fields" hidden>
                        <label class="form-field"><span>Customer sign-off name (or confirm below)</span><input name="customer_signoff_name" maxlength="255"></label>
                        <label class="role-options"><input type="checkbox" name="customer_signoff_confirmed" value="1"> Customer sign-off confirmed</label>
                        <label class="form-field"><span>Sign-off notes</span><textarea name="customer_signoff_notes" rows="2" maxlength="2000"></textarea></label>
                    </div>
                @endif
                <label class="form-field"><span>Work notes</span><textarea name="notes" rows="4" maxlength="2000" required></textarea></label>
                <button class="button button-primary" type="submit">Save update</button>
            </form>
        @endif

        @if (auth()->user()->hasPermission('services.parts.record') && ! in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true))
            <form method="POST" action="{{ route('services.parts.store', $job) }}" class="panel service-action-panel">
                @csrf
                <h2>{{ $job->job_type === 'installation' ? 'Reserve products and materials' : 'Reserve repair parts' }}</h2>
                <label class="form-field">
                    <span>Inventory item</span>
                    <select name="product_id" id="service-part-product" required>
                        <option value="">Choose part</option>
                        @foreach ($products as $product)
                            @php($stockByLocation = $product->inventoryBalances->mapWithKeys(fn ($balance) => [(string) $balance->location_id => (float) $balance->quantity])->toJson())
                            <option
                                value="{{ $product->id }}"
                                data-stock="{{ $stockByLocation }}"
                                data-unit="{{ $product->unit->abbreviation }}"
                                data-requires-serial="{{ $product->requires_serial_number ? 'true' : 'false' }}"
                                @selected((string) old('product_id') === (string) $product->id)
                            >{{ $product->name }} · {{ $product->sku }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="form-field">
                    <span>Source location</span>
                    <select name="warehouse_location_id" id="service-part-warehouse" required>
                        <option value="">Choose location</option>
                        @foreach ($stockLocations as $location)
                            <option
                                value="{{ $location->id }}"
                                data-location-name="{{ $location->name }}"
                                @selected((string) old('warehouse_location_id') === (string) $location->id)
                            >{{ $location->name }}</option>
                        @endforeach
                    </select>
                </label>
                <p class="muted-copy" aria-live="polite">
                    <span id="service-part-stock-message">Select a product to check location stock.</span>
                    <span>Available: <strong id="service-part-available">—</strong></span>
                    <span>Remaining after use: <strong id="service-part-remaining">—</strong></span>
                </p>
                @if ($job->job_type === 'installation')
                    <label class="form-field"><span>Line type</span>
                        <select name="usage_type" required>
                            <option value="installed_product">Product to install</option>
                            <option value="material">Installation material</option>
                        </select>
                    </label>
                    <label class="form-field" id="installation-serial-field" hidden><span>Serial numbers (one per unit)</span><textarea name="serial_numbers" rows="3" maxlength="4000" placeholder="Enter one serial number per line"></textarea></label>
                @endif
                <label class="form-field"><span>Quantity</span><input name="quantity" id="service-part-quantity" type="number" min="0.001" step="0.001" value="{{ old('quantity') }}" required></label>
                <label class="form-field"><span>Usage note</span><input name="notes" maxlength="1000" required></label>
                <button class="button button-primary" id="service-part-submit" type="submit">Reserve inventory</button>
            </form>
        @endif
    </section>

    @if ($job->partsUsed->isNotEmpty())
        <section class="panel service-history-panel">
            <h2>Parts used</h2>
            <div class="table-scroll">
                <table class="data-table"><thead><tr><th>Product / material</th><th>Type</th><th>Source location</th><th>Quantity</th><th>Unit cost</th><th>Serial numbers</th><th>Status</th><th>Note</th><th>Action</th></tr></thead><tbody>
                    @foreach ($job->partsUsed as $part)
                        <tr>
                            <td>{{ $part->product->name }}</td>
                            <td>{{ str($part->usage_type)->replace('_', ' ')->title() }}</td>
                            <td>{{ $part->warehouseLocation?->name ?? $part->inventoryMovement?->fromLocation?->name ?? '—' }}</td>
                            <td>{{ number_format((float) $part->quantity, 3) }}</td>
                            <td>₱{{ number_format((float) $part->unit_cost, 2) }}</td>
                            <td>{{ $part->serial_numbers ? implode(', ', $part->serial_numbers) : '—' }}</td>
                            <td>
                                @if ($part->removed_at)
                                    Removed{{ $part->return_inventory_movement_id ? ' · Stock returned' : '' }}
                                @elseif ($part->inventory_movement_id)
                                    Consumed
                                @else
                                    Reserved
                                @endif
                            </td>
                            <td>{{ $part->notes }}</td>
                            <td>
                                @if (! $part->removed_at
                                    && auth()->user()->hasPermission('services.parts.record')
                                    && ! in_array($job->status, ['service_finished', 'awaiting_payment', 'completed', 'sales_order_created', 'closed', 'released', 'cancelled'], true))
                                    <form method="POST" action="{{ route('services.parts.destroy', [$job, $part]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button class="button button-secondary" type="submit">Remove</button>
                                    </form>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody></table>
            </div>
        </section>
    @endif

    <section class="panel service-history-panel">
        <h2>Supporting attachments</h2>
        @if ($job->attachments->isNotEmpty())
            <div class="table-scroll">
                <table class="data-table">
                    <thead><tr><th>File</th><th>Size</th><th>Uploaded by</th><th>Date</th><th>Action</th></tr></thead>
                    <tbody>
                        @foreach ($job->attachments as $attachment)
                            <tr>
                                <td>{{ $attachment->original_name }}</td>
                                <td>{{ number_format($attachment->size_bytes / 1024, 1) }} KB</td>
                                <td>{{ $attachment->uploadedBy?->name ?? 'System' }}</td>
                                <td>{{ $attachment->uploaded_at->setTimezone(config('app.business_timezone'))->format('M j, Y g:i A') }}</td>
                                <td><a class="table-action" href="{{ route('services.attachments.download', [$job, $attachment]) }}">Download</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted-copy">No attachments have been uploaded.</p>
        @endif
        @if ($canUpdateJob)
            <form method="POST" action="{{ route('services.attachments.store', $job) }}" enctype="multipart/form-data" class="service-action-form">
                @csrf
                <label class="form-field"><span>Add documents or device photos (up to 5 files, 10 MB each)</span><input name="attachments[]" type="file" accept=".pdf,.jpg,.jpeg,.png,.docx" multiple required></label>
                <button class="button button-secondary" type="submit">Upload attachments</button>
            </form>
        @endif
    </section>

    <section class="panel service-history-panel">
        <h2>Job timeline</h2>
        @forelse ($job->updates as $update)
            <div class="service-history-item">
                <strong>{{ $update->status ? str($update->status)->replace('_', ' ')->title() : 'Job note' }}</strong>
                <span>{{ $update->user?->name ?? 'System' }} · {{ $update->created_at->format('M j, Y g:i A') }}</span>
                <p>{{ $update->notes }}</p>
            </div>
        @empty
            <p class="muted-copy">No updates have been recorded.</p>
        @endforelse
    </section>

    <script>
        const serviceJobStatus = document.querySelector('#service-job-status');
        const installationSignoffFields = document.querySelector('#installation-signoff-fields');
        if (serviceJobStatus && installationSignoffFields) {
            const updateSignoffVisibility = () => {
                const isCompleting = serviceJobStatus.value === 'service_finished';
                installationSignoffFields.hidden = !isCompleting;
                installationSignoffFields.querySelectorAll('input, textarea').forEach((input) => {
                    input.disabled = !isCompleting;
                });
            };
            serviceJobStatus.addEventListener('change', updateSignoffVisibility);
            updateSignoffVisibility();
        }

        const servicePartProduct = document.querySelector('#service-part-product');
        const servicePartWarehouse = document.querySelector('#service-part-warehouse');
        const servicePartQuantity = document.querySelector('#service-part-quantity');
        const servicePartUsageType = document.querySelector('select[name="usage_type"]');
        const installationSerialField = document.querySelector('#installation-serial-field');
        const installationSerialInput = installationSerialField?.querySelector('textarea[name="serial_numbers"]');
        const servicePartAvailable = document.querySelector('#service-part-available');
        const servicePartRemaining = document.querySelector('#service-part-remaining');
        const servicePartStockMessage = document.querySelector('#service-part-stock-message');
        const servicePartSubmit = document.querySelector('#service-part-submit');

        if (servicePartProduct && servicePartWarehouse && servicePartQuantity
            && servicePartAvailable && servicePartRemaining && servicePartStockMessage && servicePartSubmit) {
            const formatQuantity = (quantity) => quantity.toLocaleString('en-PH', {
                    minimumFractionDigits: 0,
                    maximumFractionDigits: 3,
                });

            const selectedProductData = () => {
                const option = servicePartProduct.selectedOptions[0];
                if (!option?.value) {
                    return null;
                }

                return {
                    stockByLocation: JSON.parse(option.dataset.stock || '{}'),
                    unit: option.dataset.unit || '',
                    requiresSerial: option.dataset.requiresSerial === 'true',
                };
            };

            const updateSerialInput = () => {
                if (!installationSerialField || !installationSerialInput) {
                    return;
                }
                const productData = selectedProductData();
                const requiresSerial = servicePartUsageType?.value === 'installed_product'
                    && productData?.requiresSerial === true;
                installationSerialField.hidden = !requiresSerial;
                installationSerialInput.disabled = !requiresSerial;
                installationSerialInput.required = requiresSerial;
            };

            const locationOptions = () => Array.from(servicePartWarehouse.options)
                .filter((option) => option.value !== '');

            const stockAtLocation = (option, productData) => Number(productData.stockByLocation[option.value] || 0);

            const updateLocationLabels = (productData) => {
                locationOptions().forEach((option) => {
                    const locationName = option.dataset.locationName;
                    if (!productData) {
                        option.textContent = locationName;
                        return;
                    }

                    const available = formatQuantity(stockAtLocation(option, productData));
                    option.textContent = `${locationName} (${available}${productData.unit ? ` ${productData.unit}` : ''})`;
                });
            };

            const updateStockPreview = () => {
                const productData = selectedProductData();
                const requestedQuantity = Number(servicePartQuantity.value);
                const hasValidQuantity = servicePartQuantity.value.trim() !== ''
                    && Number.isFinite(requestedQuantity)
                    && requestedQuantity > 0;
                const selectedLocation = locationOptions().find((option) => option.value === servicePartWarehouse.value);

                if (!productData) {
                    servicePartAvailable.textContent = '—';
                    servicePartRemaining.textContent = '—';
                    servicePartStockMessage.textContent = 'Select a product to check location stock.';
                    servicePartSubmit.disabled = true;
                    return;
                }

                const available = selectedLocation ? stockAtLocation(selectedLocation, productData) : 0;
                const totalStock = locationOptions()
                    .reduce((total, option) => total + stockAtLocation(option, productData), 0);
                servicePartAvailable.textContent = selectedLocation
                    ? `${formatQuantity(available)}${productData.unit ? ` ${productData.unit}` : ''}`
                    : '—';
                servicePartRemaining.textContent = hasValidQuantity && selectedLocation && available >= requestedQuantity
                    ? `${formatQuantity(available - requestedQuantity)}${productData.unit ? ` ${productData.unit}` : ''}`
                    : '—';

                if (totalStock <= 0) {
                    servicePartStockMessage.textContent = 'Out of stock in all locations.';
                } else if (!hasValidQuantity) {
                    servicePartStockMessage.textContent = 'Enter a quantity greater than zero.';
                } else if (!selectedLocation) {
                    servicePartStockMessage.textContent = 'Insufficient stock at every location for this quantity.';
                } else if (available < requestedQuantity) {
                    servicePartStockMessage.textContent = `Insufficient stock at ${selectedLocation.dataset.locationName}.`;
                } else {
                    servicePartStockMessage.textContent = `${selectedLocation.dataset.locationName} selected.`;
                }

                servicePartSubmit.disabled = !hasValidQuantity
                    || !selectedLocation
                    || available < requestedQuantity;
            };

            const selectLocation = (preserveCurrentSelection) => {
                const productData = selectedProductData();
                updateLocationLabels(productData);

                if (!productData) {
                    servicePartWarehouse.value = '';
                    updateStockPreview();
                    return;
                }

                const requestedQuantity = Number(servicePartQuantity.value);
                const hasValidQuantity = servicePartQuantity.value.trim() !== ''
                    && Number.isFinite(requestedQuantity)
                    && requestedQuantity > 0;
                const availableLocations = locationOptions()
                    .map((option) => ({ option, available: stockAtLocation(option, productData) }))
                    .filter((location) => location.available > 0);
                const currentLocation = availableLocations.find(
                    (location) => location.option.value === servicePartWarehouse.value,
                );

                if (preserveCurrentSelection
                    && currentLocation
                    && (!hasValidQuantity || currentLocation.available >= requestedQuantity)) {
                    updateStockPreview();
                    return;
                }

                const candidates = availableLocations
                    .filter((location) => !hasValidQuantity || location.available >= requestedQuantity)
                    .sort((left, right) => right.available - left.available
                        || left.option.dataset.locationName.localeCompare(right.option.dataset.locationName));

                servicePartWarehouse.value = candidates[0]?.option.value || '';
                updateStockPreview();
            };

            servicePartProduct.addEventListener('change', () => {
                selectLocation(false);
                updateSerialInput();
            });
            servicePartUsageType?.addEventListener('change', updateSerialInput);
            servicePartQuantity.addEventListener('input', () => selectLocation(true));
            servicePartWarehouse.addEventListener('change', updateStockPreview);
            servicePartProduct.closest('form').addEventListener('submit', (event) => {
                updateStockPreview();
                if (servicePartSubmit.disabled) {
                    event.preventDefault();
                }
            });
            selectLocation(true);
            updateSerialInput();
        }
    </script>
@endsection
