# Fox & Hema - Advanced Performance Follow-up

Date: 27 October 2026. Read `FOX_HEMA_GLOBAL_QUERY_OPTIMIZATION.md` and `FOX_HEMA_FULL_AUDIT.md` before changes. PHP 8.5, Laravel 13.35.0, Filament 5.10.1, Livewire 4.4.7, Spatie Permission 8.3.0, PHPUnit 12.5.38, native MySQL 8.0.43. FH-01 through FH-08 and the previous request-scoped authorization improvements are preserved; FH-09 is untouched.

## Measurement boundaries

The new `tests/Feature/AdvancedPerformanceFollowupTest.php` records three samples per dataset/mode for the requested pages. It separates middleware-disabled component initialization, parent Product GET, a test-only authenticated relation-manager GET through production web/location middleware, signed Livewire refresh, and signed barcode modal actions. The latter can return Livewire 4 partial effects rather than a complete `effects.html`; the actual response is asserted to contain the selected barcode.

The fixture has three branches and one warehouse, an ordinary Branch 1 reader with registered module permissions excluding all-location grants, and a global Super Admin used for controlled fixture creation. Variant datasets contain 1/20/100 distinct size/color combinations, unique SKU/barcode values, a brand, reference/selling prices, and stock balances. Normal variant pagination remains ten rows. Separate minimal fixtures reproduce the original diagnostic numbers. The list fixture has 20 draft orders with items, 20 draft invoices, a product/variant, and 1/20/100 distinct Treasury accounts with draft operations created through `TreasuryService`. Treasury updates explicitly render all own rows with `tableRecordsPerPage=100`; initial GETs preserve the existing page size and session behavior. Draft-only Treasury fixtures isolate list authorization/rendering from financial posting; separate regressions exercise real posted money and stock.

Metrics include SQL count, SQL-plus-binding fingerprints, cumulative SQL time and maximum individual execution time, first application stack per SQL template, total HTTP-kernel wall time, total and additional peak PHP allocated memory, Gate evaluation counts, Blade view call counts/inclusive/self wall time, and Livewire's built-in debug lifecycle timings. Bindings are hashed. Blade self time subtracts nested instrumented Blade execution, but can still include SQL and other work; it is not pure CPU time. `outside_sql_ms = wall_ms - sql_ms` is an elapsed-time estimate containing PHP, filesystem/framework work and instrumentation, not a hardware CPU measurement. Lifecycle and nested view timings overlap and must not be summed as independent totals.

Every GET and signed update is measured separately. Each HTTP label represents one kernel request; component diagnostics represent no real browser request. Actual browser automatic request counts, network latency, FPM throughput and production SLOs were not measured. No JavaScript loading or frontend request behavior changed. Before/after runs use equivalent fixtures, scope, engine and instrumentation; the report uses three-sample medians for comparisons, never historical 110-query Sales Order counts.

Raw JSON and logs are under ignored `storage/framework/testing/advanced-baseline/`, `advanced-after/`, and `advanced-*.log`. All changes are local. Each process uses the existing default fail-closed bootstrap and a random disposable `codex_public_ids_test_*` schema on a newly initialized, task-owned loopback MySQL instance. No development schema or data was read, migrated, reset or modified. No dependency, production migration, financial posting service, commit, push or deployment changed.

## Variants: validate the original numbers first

The minimal fixture reproduces **622 / 1,530 / 1,530 SQL queries** for 1/20/100 variants in the direct `Livewire::test()` harness. This is intentional diagnostic evidence, not the production request baseline. The installed `vendor/livewire/livewire/src/Features/SupportTesting/InitialRender.php` calls `RequestBroker::temporarilyDisableExceptionHandlingAndMiddleware()`, which disables middleware and creates another request. Beginning authorization facts on the preceding request does not make them available to that new request. `RequestAuthorizationFacts::scoped()` correctly refuses reuse there, preserving fresh service/console checks.

Repeated diagnostic fingerprints originate in `ModuleAccess` module-schema/mapping reads, `User::isGlobalSuperAdmin()`, actor-active checks and Products/Inventory/definition authorization. The plateau at 20 versus 100 variants reflects the existing ten-row page, not 100 rendered rows. The realistic fixture also loads size, color, brand and barcodes, so its diagnostic totals differ slightly from the bare fixture; compare like fixtures only. The previous phase's final middleware-backed results were already 19/20 on its simpler dataset, and are not equivalent to 622/1,530.

The real GET and signed refresh are measured independently below. There is no confirmed database N+1 in those variant rows: `VariantsRelationManager::table()` already eager-loads product images, variant images, size and color. Brand loading is shared through the one owner product. Stock/valuation services are not called once per variant during the normal list: reference profitability uses pure arithmetic, while inventory/valuation panels are opened through their explicit actions. Barcode SVGs and normal table/action rendering are measured with actual distinct barcode values. Relationship definitions, SKU/barcode generation, pagination, stock visibility, costing algorithms and the relation manager's modal behavior remain unchanged. Reusing authorization globally just to improve a middleware-disabled test would be unsafe and was rejected.

Three-run medians from the matching saved fixtures (`advanced-baseline/` versus `advanced-after/`):

| Variants / request | Queries before / after | SQL ms before / after | Kernel wall ms before / after |
| --- | ---: | ---: | ---: |
| 1 variant, GET | 22 / 22 | 22.45 / 36.06 | 372.72 / 452.24 |
| 20 variants, GET | 22 / 22 | 25.15 / 35.80 | 726.18 / 881.17 |
| 100 variants, GET | 22 / 22 | 25.46 / 21.90 | 513.33 / 502.05 |
| 1 variant, signed refresh | 23 / 23 | 27.07 / 46.14 | 354.08 / 473.63 |
| 20 variants, signed refresh | 23 / 23 | 32.40 / 36.19 | 785.68 / 687.23 |
| 100 variants, signed refresh | 23 / 23 | 26.11 / 25.81 | 473.45 / 574.36 |

The fixture uses the normal ten-row page. Query counts remain flat as the backing dataset grows; these measurements do not show a query-count reduction for variants. SQL and wall-time differences vary between samples and should not be read as a repeatable speedup. The barcode action and SKU assertions are covered by the saved profiling run.

## Treasury Operations: persisted ownership in one scoped batch

Before this change the 20-row render used 83 queries and the 100-row render used 323, including repeated account lookups from `TreasuryWorkspace::authorizeOperation()`. The previous broader 98-query page used a different mix of operations/accounts; it is historical context, not this dataset's baseline.

`ListTreasuryOperations::table()` now adds an Eloquent `afterQuery` callback to the already scoped table query. Only that retrieved page's IDs are submitted to `TreasuryWorkspace::primeOperationOwnership()`. A second scoped query joins each persisted operation to its source and destination accounts and reads their stored locations. Both account sides must satisfy the existing visibility scope. No loaded relationship, caller-supplied account ID, location attribute, connection name, amount or status populates this lookup.

`RequestAuthorizationFacts` now has a separate scalar read-fact store. Keys include database/PDO identity, team, actor identity and operation ID. Its read-boundary token includes a unique request scope, revision, database/PDO and team. Existing Laravel write and begin/commit/rollback listeners clear this store and advance the revision; request completion clears it too. A resolver or scoped batch whose boundary changes during resolution is discarded. Different transaction depth, absence of the managed request, or an unprimed ID uses a fresh database query. No final policy result, balance, posting eligibility or lifecycle decision is cached.

`authorizeOperation()` uses only the supplied operation's primary key. Its fallback joins the persisted operation and accounts before checking **each** stored location through the existing access service. This also closes the caller-mutated-header trust pattern exercised by the new regression: before the fix, a cloned foreign operation claiming an own-branch account passed this service check; afterward it is denied, even with a caller-selected connection or loaded relation. This is service-boundary evidence, not a demonstrated HTTP exploit. A missing persisted identity fails closed. Destination removal on a supplied transfer cannot hide the stored second side. Read-all permission still does not grant cross-branch or central spending.

No posting service, transaction boundary, financial amount calculation, ledger guard or idempotency rule changed. Only list rendering primes the scoped ownership batch. Unprimed detail/service checks remain fresh, and nested posting transactions cannot consume a page-render snapshot.

Three-run medians from matching Treasury Operations fixtures:

| Own operations rendered | Queries before / after | SQL ms before / after | Kernel wall ms before / after |
| ---: | ---: | ---: | ---: |
| 1 | 26 / 24 | 51.77 / 33.49 | 442.34 / 281.79 |
| 20 | 83 / 24 | 156.20 / 25.71 | 1,726.22 / 569.05 |
| 100 | 323 / 24 | 422.57 / 43.00 | 5,349.79 / 2,954.70 |

The 20- and 100-row query reductions are respectively 59 and 299 queries. The measured query total stays at 24 for all three after-change cases; the saved 20/100-row Livewire updates explicitly requested up to 100 rows. Timings are local instrumented kernel measurements, not browser latency or a production throughput result.

## PHP rendering: remove redundant row-modal discovery

Blade profiling places most residual elapsed time in `vendor/filament/tables/resources/views/index.blade.php`. In the baseline, 100 Treasury account rows retained only 20 SQL queries but generated 1,522 Gate evaluations. `ListRecords::makeTable()` installs a default `recordAction` resolver that repeatedly examines View/Edit actions, sets their record, evaluates visibility/authorization, and checks URLs. For the affected resources, these actions already navigate to dedicated pages, so that resolver always returns `null`. The table separately resolves the row URL and renders/authorizes the visible action buttons.

The localized fix explicitly configures `recordAction(null)` on Treasury Accounts/Operations, Sales Orders/Invoices and Products. It removes redundant modal-action discovery while preserving the existing row URL resolver, View/Edit button authorization, posting/cancellation actions, filters, pagination, resource scopes and service checks. It does not memoize a final Gate decision. Navigation tests require null row-modal actions, non-null authorized row links, and visible View/Edit actions. This is deliberately **not** applied to `VariantsRelationManager`, whose Edit/modal actions have different behavior.

The saved paired-control run rendered 20 Products and 20 Sales Invoices, with three samples per default-versus-explicit row-action discovery mode. Median Gate evaluations were:

| Page / request | Default resolver | `recordAction(null)` | Query count, default / explicit |
| --- | ---: | ---: | ---: |
| Products GET | 333 | 233 | 42 / 42 |
| Products signed update | 327 | 227 | 41 / 41 |
| Sales Invoices GET | 538 | 438 | 26 / 26 |
| Sales Invoices signed update | 532 | 432 | 25 / 25 |

The 100-evaluation reduction per sample is consistent across the measured GET/update pairs; the query counts are unchanged. The control test also asserts that the product row remains present. These are isolated samples and do not establish production rendering latency.

No vendor template, package, global Gate rule or component architecture was rewritten. Remaining table rendering is real work proportional to rendered cells, formatting and authorized actions. Further changes to pagination, lazy loading, authorization semantics or the UI were not justified merely to lower a timer.

## Exact changed files and references

The eight production files changed for this follow-up are:

- `app/Modules/AccessManagement/Services/RequestAuthorizationFacts.php` — scalar read facts and request/transaction context.
- `app/Modules/Treasury/Services/TreasuryWorkspace.php` — persisted operation ownership batch and authoritative fallback.
- `app/Modules/Treasury/Filament/Resources/TreasuryOperations/Pages/ListTreasuryOperations.php` — page-scoped ownership priming and row-action configuration.
- `app/Modules/Treasury/Filament/Resources/TreasuryAccounts/TreasuryAccountResource.php` — row-action configuration.
- `app/Modules/Treasury/Filament/Resources/TreasuryOperations/TreasuryOperationResource.php` — Treasury operation table configuration.
- `app/Modules/Products/Filament/Resources/Products/Tables/ProductsTable.php`
- `app/Modules/Sales/Filament/Resources/SalesOrders/Tables/SalesOrdersTable.php`
- `app/Modules/Sales/Filament/Resources/SalesInvoices/Tables/SalesInvoicesTable.php` — explicit non-modal record-action handling.

The added focused test is `tests/Feature/AdvancedPerformanceFollowupTest.php`. Existing workspace changes outside these files are not attributed to this follow-up.

## Safety and regression evidence

Saved local run summaries (not rerun for this report):

| Log | Result recorded |
| --- | --- |
| `storage/framework/testing/advanced-after.log` | 5 tests passed; 174 assertions. Profiling/scaling run. |
| `storage/framework/testing/advanced-ownership-tests.log` | 2 tests passed; 50 assertions. Ownership and bounded-query regression run. |
| `storage/framework/testing/advanced-render-control.log` | 1 test passed; 32 assertions. Paired row-action discovery control. |

These are separate saved invocations and may overlap in exercised methods; do not sum them as unique tests. `advanced-after/` contains the per-measurement JSON used for the medians above. The test class contains six test methods, including the middleware-disabled diagnostic, which is not a production request benchmark. No full test suite, browser test, or production-load benchmark is claimed here.

The new ownership tests cover altered account attributes, loaded relations and caller connection; both transfer sides; foreign/central denial; view-all without operate-all; permission revocation; actor/global-admin separation; team changes during and after resolution; draft updates; nested transaction rollback; request completion; and bounded query growth. They update only disposable draft fixtures to test stale-data defenses and never delete financial history. Existing suites provide the invoice/payment/refund, ledger, reservation, FIFO and AVCO verification rather than duplicating their business fixtures here.

The saved run logs identify randomly named `codex_public_ids_test_treasury_*` schemas. The report's run notes record a separately initialized MySQL instance bound to `127.0.0.1:33317`, using the existing fail-closed PHPUnit bootstrap and disposable schemas. The same run notes state that no development schema/data was read, migrated, reset, or modified. Evidence logs are `storage/framework/testing/advanced-after.log`, `advanced-ownership-tests.log`, and `advanced-render-control.log`; measurement JSON is in the ignored `advanced-baseline/` and `advanced-after/` directories. This is recorded local test isolation, not a claim that the current application's development database was reset.

## Reproduction and limits

Start a dedicated disposable MySQL instance as documented in the Phase 3 addendum of `FOX_HEMA_FULL_AUDIT.md`, then run from the project root:

```powershell
$env:TREASURY_TEST_PORT = '33317'
$env:ADVANCED_PROFILE_PHASE = 'local'
php vendor/bin/phpunit tests/Feature/AdvancedPerformanceFollowupTest.php --no-progress
```

The default bootstrap creates/drops its own random schema, overrides inherited DB URLs/sockets/configuration, and fails closed if the dedicated server is unavailable. Do not replace it with a development database. The original baseline byte snapshot is local ignored evidence, not a supported rollback mechanism. Benchmarks and concurrent-worker regression batches must run separately to avoid contaminating timings or exhausting existing worker timeouts.

Limitations: these are local instrumented kernel/component measurements, three samples per measured page mode, not a browser or production load test. Variants keep ten-row pagination; Treasury updates render all 100 requested rows. Draft invoice/list fixtures do not prove 100-line posted document performance. Complete financial/stock behavior comes from the selected regression cases, not every possible interleaving or deployed role. Peak allocated memory depends on process reuse and the existing PHP allocation pool; both absolute and additional peaks are reported. The benchmark's Blade wrapper and lifecycle hooks are test-only and present on both sides. MariaDB verification from earlier audit phases remains historical; this follow-up uses native MySQL. FH-09, development reconciliation and unrelated workspace work remain outside scope.
