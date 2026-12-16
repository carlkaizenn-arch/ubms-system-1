# Predictive Analytics in UBMS

## Running locally

Use an isolated local SQLite database for demo data. Start with these commands from the application root.

```sh
npm ci
npm run build
php artisan migrate
php artisan analytics:generate
```

For realistic fictional transactions in a disposable local database, run `php artisan db:seed --class=LocalAnalyticsDemoSeeder` before generating. The demo seeder is opt-in, refuses production and non-SQLite databases, and skips a dataset already present. Use your existing local administrator to sign in. The fictional cashier is inactive.

Open **Predictive Analytics** from the sidebar. **Refresh predictions** is available to users with settings management permission. It adds a job to the dedicated database queue. To process it locally, run:

```sh
php artisan queue:work analytics --queue=analytics --stop-when-empty --timeout=600 --tries=2
```

## Render and Supabase

Migrate the intended database through the approved deployment process and use the same Supabase database, business timezone, app key and database cache for the web service and cron services. Supply credentials through Render environment settings. The console commands run against the application database and replace only analytics snapshot rows.

- **Nightly generation.** Create a Docker Cron Job from the UBMS repository and the `panel-revisions` branch. Select `Dockerfile.render`. Set the advanced Docker Command to `analytics-generate` and use `0 18 * * *` for 02:00 Asia/Manila. Render schedules use UTC. Set an equivalent UTC time if the business timezone changes. The command calls the same generator registered in Laravel's scheduler. If a separate host already runs `php artisan schedule:run` every minute, use only one nightly trigger. [Render Cron Jobs](https://render.com/docs/cronjobs)
- **Manual refresh jobs.** Run the local worker command above from a trusted worker deployment, or create a second Render Docker Cron Job with Docker Command `analytics-queue` on a schedule such as `*/5 * * * *`. The queued button can take that long to start when using the cron option. Review compute charges before creating either service. Render documents a monthly minimum per cron service. [Render Cron Jobs billing](https://render.com/docs/cronjobs#compute-plans-and-billing)
- **Release checks.** Run one approved generation, confirm the generated time and alert links, then check the cron runs and failed jobs. Confirm accuracy with representative PostgreSQL data. Existing production application rows and columns are untouched by the analytics migration. No production deployment or database change was executed during development.

## What each module reads

| Module | Source and saved result |
| --- | --- |
| Sales/POS and Sales Report | Completed sales and their business dates yield daily points and weekly and 30-day rollups, plus 7-, 28-, 30-, and 90-day totals. The Sales Report chart separates actuals from the dashed forecast. |
| Inventory | Negative sales and service-part movements estimate average daily usage. Stock on hand gives estimated stockout days. Historical first receipts for a purchased item provide lead time. Suggested reorder quantity is expected demand during lead time plus the product reorder level used as a buffer, less current stock. Products without receipt history can still show stockout days. |
| Purchasing/Suppliers | Gaps between purchase order dates estimate the next order. First receipts compared with expected delivery dates estimate late deliveries. Open order totals are displayed as commitments. UBMS has no supplier payment ledger to determine the exact amount owed. |
| Finance | Completed customer payments, COGS and approved expenses drive the operating-flow baseline. Open supplier orders and their terms estimate commitments through the forecast period. Category spending gets a projected 30-day total and, where history supports it, a percentage change. Refunds and actual supplier payments are unavailable in these records. The result is a partial operating forecast and does not include opening cash balances. |
| Customers/Payments | Sales totals less completed payments give unpaid balances. Where past settlement dates provide enough history, the risk score compares invoice age with the customer's observed settlement time. The seven-day exposure shows balances whose age could exceed that baseline. Contractual due dates are unavailable in the schema. |
| Refunds | The existing Refunds page and full analytics page show that refund rates are unavailable. There is no refund or line-level return ledger in the current schema. Void and cancellation records do not supply refund amounts or units. Refund-rate forecasts and refund alerts require that source data. |
| Technician Jobs | Completion timestamps give expected hours by job type. Historical assignments estimate workload, and existing bookings show scheduled jobs for the coming calendar week. Linked jobs point to their sales order when the viewer has Sales access. Overdue open jobs generate alerts from expected completion dates. |

The generator uses a 28-observation moving average. Daily flow series fill calendar gaps after the first observation. Event series use dates with observations. Forecasts require at least 14 observed dates. MAE and MAPE compare one-step estimates with the last 14 calendar days when enough earlier training data and holdout observations exist. Zero actual values contribute to MAE and are omitted from MAPE. Bounds where shown are error-based planning ranges. Inventory accuracy validates usage, customer accuracy validates settlement time, and finance accuracy validates the operating baseline. Factual metrics such as balances and booked workloads have no forecast error score.

Every page reads the most recent committed snapshot. Page queries use indexed columns, bounded reads and a 10-second application cache. The dashboard has four forecast slots and hides restricted modules. The full page polls the alert list and generated time when visible. Only designated settings managers can enqueue generation. The database cache lock and transaction prevent a scheduled and manual run from publishing overlapping or partially written snapshots.

## Files added or changed for this feature

- Schema and execution. `database/migrations/2026_12_15_000003_create_predictive_analytics_tables.php`, `app/Jobs/GenerateAnalytics.php`, `config/queue.php`, `routes/console.php`, `routes/web.php`, `Dockerfile.render`, `docker/render-entrypoint.sh`.
- Analytics services in `app/Services/Analytics`. `AnalyticsGenerator.php`, `AlertService.php`, `ForecastMath.php`, `ForecastSnapshot.php`, `PredictionReader.php`, `SalesForecastService.php`, `InventoryForecastService.php`, `PurchasingForecastService.php`, `FinanceForecastService.php`, `CustomerRiskService.php`, `RefundAnalysisService.php`, `TechnicianForecastService.php`.
- Controllers. `app/Http/Controllers/AnalyticsController.php`, `DashboardController.php`, `Purchasing/SupplierController.php`, `Sales/CustomerController.php`, and `Services/ServiceJobController.php`.
- Views in `resources/views`. `analytics/index.blade.php`, `components/analytics/{cards,chart,module}.blade.php`, `layouts/app.blade.php`, `dashboard.blade.php`, `reports/sales/index.blade.php`, `inventory/products/index.blade.php`, `purchasing/{suppliers,orders}/index.blade.php`, `finance/overview.blade.php`, `finance/{payments,purchases,refunds}/index.blade.php`, `customers/index.blade.php`, and `services/index.blade.php`.
- Assets. `resources/js/app.js`, `public/css/ubms.css`, `package.json`, and `package-lock.json`. The charts use the existing Vite build and load Chart.js on chart pages.
- Tests and data. `tests/Feature/PredictiveAnalyticsTest.php`, `tests/Feature/DashboardForecastTest.php`, `tests/Unit/PredictiveForecastMathTest.php`, and `database/seeders/LocalAnalyticsDemoSeeder.php`.
