@extends('layouts.app')

@section('title', 'Request cash advance')

@section('content')
    <div class="finance-page">
        <section class="page-heading">
            <div>
                <p class="eyebrow">FINANCE · EMPLOYEE RECEIVABLES</p>
                <h1>Request cash advance</h1>
                <p>Requests require Admin approval and release before any funds are recorded.</p>
            </div>
            <a class="button button-secondary" href="{{ route('finance.cash-advances.index') }}">← Cash Advances</a>
        </section>

        @if ($errors->any())
            <div class="notice notice-error" role="alert">
                <span class="notice-title">The request could not be saved.</span>
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        <section class="panel payroll-edit-panel">
            <div class="panel-heading">
                <div><span class="panel-kicker">REQUEST DETAILS</span><h2>Employee and repayment terms</h2></div>
            </div>
            <form method="POST" action="{{ route('finance.cash-advances.store') }}" class="payroll-form" enctype="multipart/form-data">
                @csrf
                <div class="payroll-form-grid">
                    <label>Reference number
                        <input type="text" value="Generated when submitted" readonly>
                    </label>
                    <label>Employee
                        <select name="employee_id" id="cash-advance-employee" required>
                            <option value="">Choose employee</option>
                            @foreach ($employees as $employee)
                                <option
                                    value="{{ $employee->id }}"
                                    data-department="{{ $employee->department?->name ?? 'Unassigned' }}"
                                    @selected((string) old('employee_id') === (string) $employee->id)
                                >{{ $employee->employee_number }} · {{ $employee->fullName() }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Department
                        <input type="text" id="cash-advance-department" value="" readonly placeholder="Populated from employee">
                    </label>
                    <label>Request date
                        <input type="date" name="request_date" value="{{ old('request_date', now()->toDateString()) }}" required>
                    </label>
                    <label>Requested amount (₱)
                        <input type="number" name="requested_amount" min="0.01" step="0.01" value="{{ old('requested_amount') }}" required>
                    </label>
                    <label>Repayment method
                        <select name="repayment_method" id="cash-advance-method" required>
                            <option value="payroll" @selected(old('repayment_method', 'payroll') === 'payroll')>Payroll deduction</option>
                            <option value="direct" @selected(old('repayment_method') === 'direct')>Direct repayment</option>
                        </select>
                    </label>
                    <label class="cash-advance-payroll-field">Deduction per payday (₱)
                        <input type="number" name="deduction_per_payday" id="cash-advance-deduction" min="0.01" step="0.01" value="{{ old('deduction_per_payday') }}">
                    </label>
                    <label class="cash-advance-payroll-field">Deduction start date
                        <input type="date" name="deduction_start_date" value="{{ old('deduction_start_date') }}">
                    </label>
                </div>

                <p class="muted-copy" id="cash-advance-payday-estimate" role="status">Estimated paydays: —</p>

                <label>Reason
                    <textarea name="reason" rows="3" maxlength="1000" required>{{ old('reason') }}</textarea>
                </label>
                <label>Supporting document <span class="optional">(optional · PDF, JPG, or PNG · up to 10 MB)</span>
                    <input type="file" name="supporting_document" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                </label>
                <label>Remarks <span class="optional">(optional)</span>
                    <textarea name="remarks" rows="3" maxlength="2000">{{ old('remarks') }}</textarea>
                </label>

                <div class="form-actions">
                    <a class="button button-secondary" href="{{ route('finance.cash-advances.index') }}">Cancel</a>
                    <button class="button button-primary" type="submit">Submit request for approval</button>
                </div>
            </form>
        </section>

        <script>
            const employeeSelect = document.getElementById('cash-advance-employee');
            const departmentInput = document.getElementById('cash-advance-department');
            const methodSelect = document.getElementById('cash-advance-method');
            const deductionInput = document.getElementById('cash-advance-deduction');
            const requestedAmountInput = document.querySelector('[name="requested_amount"]');
            const paydayEstimate = document.getElementById('cash-advance-payday-estimate');
            const payrollFields = document.querySelectorAll('.cash-advance-payroll-field');

            const updateDepartment = () => {
                departmentInput.value = employeeSelect.selectedOptions[0]?.dataset.department ?? '';
            };

            const updateRepaymentMethod = () => {
                const usesPayroll = methodSelect.value === 'payroll';
                payrollFields.forEach((field) => {
                    field.hidden = !usesPayroll;
                    const input = field.querySelector('input');
                    input.required = usesPayroll;
                    if (!usesPayroll) {
                        input.value = '';
                    }
                });
                updatePaydayEstimate();
            };

            const updatePaydayEstimate = () => {
                const requestedAmount = Number(requestedAmountInput.value);
                const deductionAmount = Number(deductionInput.value);
                const paydays = requestedAmount > 0 && deductionAmount > 0
                    ? Math.ceil(requestedAmount / deductionAmount)
                    : null;
                paydayEstimate.textContent = methodSelect.value === 'payroll'
                    ? `Estimated paydays: ${paydays ?? '—'}`
                    : 'Estimated paydays: Direct repayment';
            };

            employeeSelect.addEventListener('change', updateDepartment);
            methodSelect.addEventListener('change', updateRepaymentMethod);
            requestedAmountInput.addEventListener('input', updatePaydayEstimate);
            deductionInput.addEventListener('input', updatePaydayEstimate);
            updateDepartment();
            updateRepaymentMethod();
        </script>
    </div>
@endsection
