# UBMS performance audit

December 15, 2026 · Local `panel-revisions` working tree

## Results

The largest measured bottleneck was dashboard PHP work on a cache miss. It fetched individual sales and created Eloquent models to produce daily totals. The dashboard now aggregates sales by business date in the database on PostgreSQL and SQLite wherever the engine can handle the configured timezone. The local median dropped from **813.63 ms to 32.72 ms**. The feature adjusts the query bounds to the stored timezone, and a regression test covers transactions just before and after midnight in Manila.

| Route | SQL queries before → after | Local median before → after |
| --- | ---: | ---: |
| Dashboard | 8 → 8 | 813.63 → 32.72 ms |
| Service jobs | 10 → 7 | 48.40 → 34.80 ms |
| Service status refresh | 7 → 4 | 12.61 → 9.27 ms |
| Finance overview | 12 → 10 | 29.40 → 29.42 ms |
| Finance summary refresh | 7 → 5 | 7.23 → 6.94 ms |
| Sales report | 4 → 3 | 31.41 → 24.96 ms |
| Sales report refresh | 4 → 3 | 12.56 → 8.23 ms |
| Attendance | 4 → 2 | 23.69 → 21.19 ms |
| Sales and POS list | 5 → 4 | 33.11 → 24.83 ms |

Each benchmark ran 19 successful authenticated requests per route and discarded the first four. Both versions used the same local in-memory SQLite fixture with 3,600 sales, 1,800 jobs and a fixed clock. The transaction-based test bypassed analytics caching, and the measurements cover Laravel request handling and HTML or JSON generation. They exclude network transfer, browser rendering, real PostgreSQL plans and Render startup. Treat small timing differences as noise. The finance page retained nearly the same local median despite saving two round trips.

The same sweep exercised inventory products, payroll, leave, employees, customers, purchasing, user administration and settings. Those sampled routes had unchanged query counts. Customer and purchasing timings varied between runs on the same query counts, so no speed improvement is attributed to them. The application has no room or reservation routes. Authentication, storage and other existing workflows are covered by the application's functional suite where tests exist.

## Changes

| Area | Bottleneck and implementation |
| --- | --- |
| Dashboard | `DashboardController` returns one sales total per business day to PHP. Unsupported driver or timezone combinations use a query-builder cursor and PHP date grouping. |
| Service jobs and attendance | `ServiceJobController` and `AttendanceController` calculate their headline counts in a grouped query. The same service counts feed the initial page and status refresh. |
| Sales and reporting | `SaleController` combines today's count and total and uses a timestamp range that can use the existing index. `SalesReportController` reuses daily grouped sales for totals and the weighted average. |
| Finance | `FinanceSummaryService` groups cash-advance releases, repayments and reversals in one query. The existing short-lived analytics cache and invalidation rules still apply. |
| Live refresh | `public/js/workspace.js` and the finance, sales report and service list views pause polling and abort pending refreshes on hidden tabs. Foreground polling starts at 10 seconds and backs off to 30 seconds for unchanged data and failed requests. Unchanged report responses leave the table in place. An Edge test verified three report requests in the first unchanged minute, compared with six under the former schedule, one table update, no hidden-tab requests and a refresh on return. External updates may take up to 30 seconds to appear during an idle foreground session. |
| Services and warehouse transfers | The service creation and inventory transfer forms cancel superseded availability requests. Stock controls clear stale constraints while a new lookup runs. Server-side stock and assignment validation remain authoritative. |
| Shared navigation and forms | The new deferred script provides feedback for sidebar navigation and POST submit controls and prevents a duplicate submission while the original page is leaving. Browser back navigation clears pending state. Existing links, filters, form payloads and permissions are preserved. |

## Remaining work

- **Measure real users and staging.** Record cold and warm TTFB separately. Collect LCP, INP, CLS and navigation and interaction timings before assessing the requested targets. Local fixture results cannot verify those targets on Render or Supabase.
- **Inspect production-scale queries.** Initial views already paginate most large lists. Profile deep pages, wildcard search, large customer and product selection lists, analytics and service rosters with representative PostgreSQL data. Inspect query statistics and plans before proposing new indexes or replacing paginated totals. No migration or RLS change is included. The application talks to PostgreSQL through Laravel, and no browser-side Supabase Realtime subscriptions were found in the reviewed assets. [Supabase database inspection](https://supabase.com/docs/guides/database/inspect)
- **Verify regions and pool behavior.** Check the actual Render service and Supabase database regions, then compare connection and query timings. The Blueprint specifies the PostgreSQL session-pooler port and database-backed sessions and cache. Measure connection pressure before changing the pooling mode, cache store or session design. [Supabase connection options](https://supabase.com/docs/guides/database/connecting-to-postgres) · [Render regions](https://render.com/docs/regions)
- **Separate hosting startup from application latency.** The Blueprint declares the free tier. Render documents idle spin-down for free services, which can dominate the first visit after inactivity. The existing image already configures OPcache, static compression and caching, and the entrypoint caches Laravel configuration, routes and views. Measure actual service startup before revisiting those steps. No keep-alive traffic, plan upgrade or hosting change was made. [Render Free service limits](https://render.com/docs/free)

## Verification and release status

All 203 local tests passed with 1,763 assertions. The production asset build, PHP formatting check, JavaScript syntax check and integration checks in Edge passed. The audit made local changes only. No GitHub push, production migration, production data change or infrastructure change was performed.
