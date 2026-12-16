# UBMS panel audit

| Panel recommendation | Initial status | Evidence |
| --- | --- | --- |
| Cashier and Admin only, limited cashier, no storefront | PARTIAL | `routes/web.php` exposes internal workflows. `RolePermissionSeeder.php` also defines HR accounts. |
| Automatic VAT and discounts | DONE | `SaleController.php`, `VatCalculator.php`, `PointOfSaleCheckoutTest.php` |
| Categories without statuses and practical units | PARTIAL | `CategoryController.php` and the category form still expose active status. `ReferenceDataSeeder.php` supplies default units. |
| Named warehouse dropdowns, separate store, valid transfers | DONE | `StockTransferController.php`, `inventory/transfers/form.blade.php`, `StockLedger.php` |
| Remove redundant warehouse unit cost | PARTIAL | Stock movement and purchase documents carry ledger costs. Warehouse screens require a field-by-field review. |
| Auto-fill approver | PARTIAL | Transfers and attendance use the signed-in user. Payroll has an individual payment transition in `PayrollController.php`. |
| Remove irrelevant customer and service request fields | PARTIAL | `customers/index.blade.php`, `services/create.blade.php`; service intake varies by job type. |
| Technician repair history, payments and automatic order | PARTIAL | `ServiceJobController.php` and `ServiceJobBillingService.php` already handle order creation. History and payments are distributed across job and finance screens. |
| Daily sales, profit and income from transactions | PARTIAL | `SalesReportController.php` uses sales and payments. Profit is calculated separately in `FinanceSummaryService.php`. |
| Sales, profit, inventory and fast or slow movers | PARTIAL | `app/Services/Analytics` includes sales, cash-flow and stockout forecasts. Standalone profit and product movement rankings require additional work. |
| Existing records visible | DONE | `routes/web.php` exposes authenticated indexes across business modules. |
| Procurement without warehouse selection while buying | DONE | `PurchaseOrderController.php` assigns the destination on receipt. |
| Payroll statutory contributions and withholding | DONE | `PayrollCalculationService.php`, `PayrollController.php`, and payroll tests exercise configured calculations. Current statutory rates require separate verification. |
| Eager loading, indexes, caching and pagination | DONE | Dashboard, reports and list controllers use these patterns. See `PERFORMANCE_AUDIT.md` for local measurements. |
| Autofill, related records and fewer duplicate forms | PARTIAL | Sales, receipts and service orders have existing transactional side effects. Manual attendance still requires repeated input. |
| Same-page AJAX CRUD dialogs across modules | MISSING | Blade index forms and edit links normally perform full navigation. |
| One-click attendance, schedule metrics, correction reason and HR counts | PARTIAL | `AttendanceController.php` stores manual punches. `AttendancePayrollCalculator.php` already derives time, deductions and approved overtime from schedules and attendance. |
| Payroll bulk generation, preview, approval and payslips | PARTIAL | `PayrollController.php` generates drafts for eligible employees and provides payslips and individual payment recording. A separate bulk approval step requires workflow changes. |
| Duplicate payroll prevention | DONE | Payroll schema and generation logic enforce employee/period uniqueness. |

## Follow-up status

| Recommendation | Status after changes | Files and outcome |
| --- | --- | --- |
| Cashier and Admin logins | PARTIAL | `Admin/UserController.php` and `admin/users/index.blade.php` limit new assignments to Admin and Cashier. Existing HR accounts keep their assigned roles. Completing the transition requires deciding who should retain HR responsibilities. |
| VAT, discounts and linked transaction records | DONE | Existing POS, receipt and service-order paths cover the requested transaction updates. |
| Category statuses and default units | DONE | `CategoryController.php`, `ProductController.php`, `inventory/references`, and `ReferenceDataSeeder.php` remove editable category status, include previously inactive categories in product selection, and add Lot. The legacy status column remains for data compatibility. |
| Warehouse fields and transfers | DONE | Warehouse and transfer forms use names and quantities. Recorded procurement costs remain on purchase documents and in the inventory ledger. |
| Approver identity | DONE | Existing transfer approvals and the new attendance correction and payroll approval actions record the signed-in reviewer. |
| Customer and service intake fields | PARTIAL | `customers/index.blade.php` uses a compact customer modal. Service intake still has separate repair and installation forms with their existing optional fields. |
| Technician repair and payment history | DONE | `ServiceJobController.php` and `services/index.blade.php` link to filtered repair history and show recorded service fees and payroll payment state to users with payroll access. Existing service completion creates the sales order. |
| Daily sales, profit and income | DONE | `SalesReportController.php` and `reports/sales/index.blade.php` show per-day gross profit and completed collections from stored transactions. Gross profit excludes approved operating expenses. |
| Sales, gross profit, inventory and movement forecasts | DONE | `FinanceForecastService.php`, `InventoryForecastService.php`, and the shared analytics module display saved gross profit projections and rank the fastest and slowest items with sufficient observed usage. Run `php artisan analytics:generate` to publish the new fields. |
| Existing records, procurement and loading | DONE | Existing indexes, filters, pagination and purchase destination behavior were retained. Technician fee history is paginated and eager-loads its job and payroll. |
| Autofill and less repetitive work | PARTIAL | The attendance kiosk records business time and looks up the effective shift. Existing transactions retain their automatic links. A whole-system field-by-field duplicate-form consolidation remains open. |
| AJAX dialogs throughout the system | PARTIAL | `public/js/workspace.js` supports category and unit Add/Edit, customer Add, attendance corrections, and payroll generation/approval. Existing workflows outside these dialogs still use their existing pages and confirmations. |
| Attendance and payroll integration | PARTIAL | `AttendanceController.php` and the attendance register provide kiosk punches, hours, late and undertime displays, recorded overtime and reviewable corrections. The payroll calculator still distinguishes missing punches from explicit absences and requires approved overtime for payment. Employee self-service and automatic absence reconciliation are pending. |
| Payroll generation, approval, payslips and statutory deductions | PARTIAL | `PayrollController.php` and `payroll/index.blade.php` provide generation, preview, administrator approval metadata and individual payment and payslips. The legacy payment endpoint still supports its existing preflight workflow without a separate approval step. Statutory rates were not independently revalidated. |
| Duplicate payroll | DONE | Existing unique employee-and-period constraint and generation checks remain in place. |

### Rollout

The panel changes add no schema migration. Install the existing workspace migrations if they are pending, run `php artisan db:seed --class=ReferenceDataSeeder` to add Lot, then run `php artisan analytics:generate` after release. The rollout requires the earlier Predictive Analytics migration and workspace JavaScript if they have not been deployed yet.

### Files modified for the panel follow-up

- Controllers under `app/Http/Controllers`: `Admin/UserController.php`, `Hr/AttendanceController.php`, `Hr/PayrollController.php`, `Inventory/CategoryController.php`, `Inventory/ProductController.php`, `Reports/SalesReportController.php`, and `Services/ServiceJobController.php`.
- Forecast services under `app/Services/Analytics`: `FinanceForecastService.php` and `InventoryForecastService.php`.
- Views under `resources/views`: `admin/users/index.blade.php`, `attendance/index.blade.php`, `components/analytics/module.blade.php`, `customers/index.blade.php`, `inventory/references/categories.blade.php`, `inventory/references/categories-form.blade.php`, `inventory/references/units.blade.php`, `payroll/index.blade.php`, `reports/sales/index.blade.php`, and `services/index.blade.php`.
- Shared UI and routing: `public/css/ubms.css`, `public/js/workspace.js`, and `routes/web.php`.
- Seed and regression coverage: `database/seeders/ReferenceDataSeeder.php` and the Attendance Management, Payroll Management, Inventory Warehouse Management, Sales Reporting, Service Job Workflow, and User Administration feature tests.
