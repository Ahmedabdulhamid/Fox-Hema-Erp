# Fox & Hema - Global Query Optimization

Date: 27 October 2026. Local measurements on PHP 8.5, Laravel 13.35.0, Filament 5.10.1, Livewire 4.4.7, Spatie Permission 8.3.0, PHPUnit 12.5.38, and native MySQL 8.0.43.

## Scope and measurement method

Read `FOX_HEMA_FULL_AUDIT.md` before making changes. This work preserves the FH-01 through FH-08 fixes and does not address FH-09. The workspace already contained substantial unrelated changes; the file list below describes this task's changes, not the entire Git diff.

All fixtures and requests used randomly named, disposable `codex_public_ids_test_*` schemas on a separately initialized MySQL instance listening only on `127.0.0.1:33317`. The default fail-closed PHPUnit bootstrap supplied the connection. No development schema or financial history was touched. Production migrations, posting service files, and dependencies were unchanged. No commit, push, or deployment was performed.

`tests/Feature/GlobalQueryOptimizationTest.php` records SQL counts, SQL templates, SQL-plus-binding fingerprints, repeated executions, cumulative SQL time, PHP request wall time, peak additional allocated memory, and application call stacks. Bindings are hashed rather than exported. Statements are ranked by cumulative SQL execution time; the artifact also retains the first execution's time. Each GET and signed Livewire update is measured separately. Each such measurement represents one server request; service measurements are explicitly distinguished. These are instrumented Laravel HTTP-kernel measurements, not browser network, FPM throughput, or production latency measurements. No frontend request batching or refresh behavior was changed.

The main dataset contains three branches and one warehouse, an ordinary Branch 1 reader with explicit module permissions and no all-location grants, 20 products/variants, 20 suppliers, 20 purchase/receipt cycles with genuine posted FIFO/AVCO receipt valuation, 20 posted vendor payments, 20 customer invoices/receipts, draft documents for editing, and a complete posted sales/delivery/invoice/return/credit cycle. Some list-volume invoice and bill fixtures use posted headers without commercial lines, following existing financial test conventions; they are not evidence of large-document line performance. Account scaling separately renders 1, 20, and 100 accounts, with a foreign account that must remain hidden. Variant scaling uses 1, 20, and 100 variants with normal 10-row pagination through a test-only web route with authentication and the production request/location middleware; it excludes parent-panel navigation. Warm benchmarks use 30 draft orders and suppliers and three independent request samples per mode. Posting benchmarks perform three transfers and replay each command.

Baseline and optimized measurements use the same test code, actor scope, fixture shape, engine, and instrumentation. Baselines were captured with the eight production files restored to their exact starting bytes, followed by restoration of the optimized files. The account growth test deliberately fails before the fix and passes afterward. Three-sample medians are used where indicated; the broad page sweep is one sample per page and mode. Timings are observations on this workstation and include instrumentation and view-rendering cost. Query counts are the more stable comparison; individual response times can vary substantially.

There are 180 paired measurement labels per implementation: 114 representative page/report modes plus scaling, warm-request, action, selector, posting/replay, variant, and explicit call-site samples. All 164 HTTP samples per implementation returned 200; the other 16 are service measurements. These are measured modes/samples, not 180 distinct application pages.

Raw per-workflow evidence is in ignored local artifacts `storage/framework/testing/global-query-baseline/` and `storage/framework/testing/global-query-after/`. Each `<label>.json` contains the summary and fingerprint/call-site detail. `query-plans.json` contains native EXPLAIN output. Test logs are in `storage/framework/testing/global-query-*.log`. The test class recreates current measurements; the baseline byte snapshot is local evidence, not a supported production rollback mechanism.

## Ranked bottlenecks and fixes

1. **Treasury Accounts:** 920 queries on the representative index GET and 4,079 queries on a 100-row Livewire render. The 920-query request executed the same active-location existence check 453 times, membership check 226 times, and direct-permission relation query 226 times. There were only 13 SQL-plus-binding fingerprints. Account balances were already batched; repeated authorization dominated the workload.
2. **Treasury Operations:** 723 queries on the index GET. Repeated authorization facts and forced permission relation reloads amplified each row's policy checks. The remaining authoritative account ownership reads are described below.
3. **Customers and Suppliers:** respectively 446 and 393 index GET queries. Suppliers alone repeated active-location checks about 190 times and membership checks 189 times. These repeated checks came from per-row actions and column visibility invoking the access helpers.
4. **Vendor Payments, Customer Payments, and Products:** respectively 301, 281, and 248 index GET queries, with the same shared access-check amplification.
5. **Variants:** a dedicated middleware-backed HTTP probe renders the relation manager separately from the product page and profiles signed Livewire refreshes. It isolates catalog/definition/inventory authorization during row rendering without conflating the parent page and relation-manager requests.

The confirmed sources are `ProductsAccess::authorize`, `PurchasingAccess::authorize`, `InventoryAccess::authorize`, `DefinitionAccess::authorize`, `PaymentsAccess::authorize`, `TreasuryAccess::authorize`, and `VendorPaymentAccess::authorize`. Explicit repeated-helper measurements capture their stacks without the request-entry `LocationContext` check masking the first occurrence. Page artifacts retain the first stack for each SQL template, so a shared template's first stack alone does not identify every repeated caller.

Implemented eight localized production-file changes:

- Extend the existing `RequestAuthorizationFacts` with `locationIsActive()` and `actorHasLocation()`. They execute the same original predicates and reuse only the resulting request facts. Keys include connection/database identity, team, actor identity where applicable, and target location.
- Add `refreshPermissionRelations()` for Payments, Treasury, and Vendor Payment authorization. Previously every authorization cleared `roles` and `permissions`, making Spatie reload direct grants repeatedly during table rendering. Fresh relations can now survive repeated checks in the same request/team/connection. A per-object WeakMap records the **last** context, so A-to-B-to-A team switches reload each time rather than reusing a previously visited team's relations. First access also clears preloaded stale relations.
- Reuse these helpers in the seven access services. Policies, Gate checks, module activation checks, permissions, ownership checks, and lifecycle eligibility still execute. This does not cache a final allow/deny policy result or financial data.
- Preserve existing write and begin/commit/rollback invalidation. All tracked actors' permission relations and new contexts clear on invalidation and at request completion. Outside the middleware-managed request, or inside a different transaction depth, access facts resolve afresh and permission relations reload. Explicit inventory posting checks remain intact.

Current implementation references: `app/Modules/AccessManagement/Services/RequestAuthorizationFacts.php:99` (location fact), `:105` (membership), `:114` (permission relations), `:136` (reset), and `:146` (transaction/connection boundary). Callers: `ProductsAccess.php:13`, `PurchasingAccess.php:15`, `InventoryAccess.php:17`, `DefinitionAccess.php:13`, `PaymentsAccess.php:12`, `TreasuryAccess.php:12`, and `VendorPaymentAccess.php:12`, under the module service paths in the exact file list. `InventoryAccess.php:62` retains the explicit posting check; `TreasuryWorkspace.php:79` retains persisted account authorization.

No new indexes or migrations were introduced. The hot queries are repeated indexed identity/membership/grant lookups; reducing their execution frequency is the measured improvement. Native query-plan evidence is recorded below.

| Predicate | Native MySQL plan |
| --- | --- |
| Active location by ID | `locations`: `const`, `PRIMARY`, one estimated row |
| Actor/location membership | `locations`: `const`/`PRIMARY`; `location_user`: `const`/`location_user_user_id_location_id_unique`, one estimated row each |
| Direct permission relation | `model_has_permissions`: `ref`/`model_has_permissions_model_id_model_type_index`, 141 estimated grants for the fixture actor; `permissions`: `eq_ref`/`PRIMARY`, one row per grant |

These are indexed identity lookups. The grant query still reads the actor's grants when required; the fix avoids rereading them hundreds of times. A new index would not remove repeated authorization executions. The plans use equivalent relation predicates on the disposable schema, not development statistics.

## Before/after page measurements

Queries and times refer to one GET or one Livewire update, never their sum. SQL and HTTP-kernel wall times are milliseconds. A zero reduction or slower individual sample is reported as measured, rather than claimed as an improvement. Sales Orders uses its historical optimized baseline of approximately **27**, not the earlier 110; the current representative request measured **26** before and after this change.

| Workflow / mode | Queries before | After | Reduction | SQL ms before | After | Wall ms before | After |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| BrandResource-create-get | 21 | 17 | 19.0% | 37.65 | 36.66 | 515.11 | 514.47 |
| BrandResource-edit-get | 33 | 19 | 42.4% | 47.04 | 36.68 | 439.56 | 544.00 |
| BrandResource-index-get | 146 | 23 | 84.2% | 224.43 | 54.03 | 2456.00 | 3623.59 |
| BrandResource-index-refresh | 45 | 19 | 57.8% | 52.86 | 37.21 | 324.72 | 375.41 |
| BrandResource-view-get | 31 | 19 | 38.7% | 46.89 | 26.53 | 429.72 | 503.63 |
| CategoryResource-create-get | 55 | 23 | 58.2% | 67.59 | 51.09 | 480.29 | 588.69 |
| CategoryResource-edit-get | 92 | 30 | 67.4% | 103.03 | 78.35 | 591.99 | 648.05 |
| CategoryResource-index-get | 82 | 26 | 68.3% | 92.59 | 56.74 | 579.68 | 753.67 |
| CategoryResource-index-refresh | 81 | 25 | 69.1% | 92.78 | 53.48 | 397.38 | 497.18 |
| CategoryResource-view-get | 65 | 25 | 61.5% | 87.24 | 43.87 | 502.88 | 583.00 |
| ColorResource-create-get | 21 | 17 | 19.0% | 35.56 | 23.82 | 442.78 | 343.50 |
| ColorResource-edit-get | 33 | 19 | 42.4% | 39.82 | 33.68 | 437.41 | 426.38 |
| ColorResource-index-get | 46 | 20 | 56.5% | 53.90 | 27.51 | 525.34 | 593.35 |
| ColorResource-index-refresh | 45 | 19 | 57.8% | 56.34 | 39.68 | 388.33 | 432.58 |
| ColorResource-view-get | 30 | 18 | 40.0% | 50.16 | 23.47 | 489.04 | 454.92 |
| CustomerPaymentHistory-get | 32 | 22 | 31.2% | 109.00 | 66.93 | 716.32 | 492.88 |
| CustomerPaymentHistory-refresh | 32 | 22 | 31.2% | 71.61 | 40.39 | 439.11 | 198.39 |
| CustomerPaymentResource-index-get | 281 | 22 | 92.2% | 280.48 | 28.47 | 1665.58 | 725.88 |
| CustomerPaymentResource-index-refresh | 280 | 22 | 92.1% | 285.64 | 29.29 | 1661.13 | 466.20 |
| CustomerPaymentResource-view-get | 52 | 25 | 51.9% | 54.81 | 25.96 | 375.26 | 327.39 |
| CustomerResource-create-get | 27 | 18 | 33.3% | 24.95 | 23.65 | 209.82 | 394.27 |
| CustomerResource-edit-get | 41 | 18 | 56.1% | 40.23 | 21.02 | 314.21 | 296.15 |
| CustomerResource-index-get | 446 | 19 | 95.7% | 500.47 | 20.81 | 2936.57 | 578.38 |
| CustomerResource-index-refresh | 445 | 19 | 95.7% | 532.16 | 28.22 | 3405.74 | 569.04 |
| CustomerResource-view-get | 107 | 28 | 73.8% | 98.58 | 40.64 | 621.49 | 350.36 |
| InventoryOverview-get | 107 | 45 | 57.9% | 252.96 | 133.60 | 1107.98 | 716.63 |
| InventoryOverview-refresh | 104 | 44 | 57.7% | 231.96 | 102.14 | 908.80 | 482.97 |
| PaymentMethodResource-create-get | 26 | 17 | 34.6% | 40.95 | 20.74 | 403.82 | 259.94 |
| PaymentMethodResource-edit-get | 36 | 18 | 50.0% | 56.19 | 22.09 | 644.65 | 437.71 |
| PaymentMethodResource-index-get | 79 | 19 | 75.9% | 105.63 | 25.78 | 844.93 | 390.23 |
| PaymentMethodResource-index-refresh | 78 | 18 | 76.9% | 158.19 | 16.79 | 1335.38 | 199.57 |
| PaymentMethodResource-view-get | 60 | 18 | 70.0% | 101.05 | 21.19 | 844.63 | 316.05 |
| ProductResource-create-get | 117 | 33 | 71.8% | 126.05 | 47.41 | 763.43 | 655.70 |
| ProductResource-edit-get | 219 | 61 | 72.1% | 241.43 | 91.25 | 916.26 | 685.82 |
| ProductResource-index-get | 248 | 24 | 90.3% | 313.13 | 34.58 | 1577.28 | 1028.96 |
| ProductResource-index-refresh | 247 | 23 | 90.7% | 279.85 | 27.05 | 1311.33 | 768.03 |
| ProductResource-view-get | 197 | 73 | 62.9% | 228.04 | 95.08 | 1011.99 | 675.73 |
| Profitability-get | 27 | 23 | 14.8% | 168.51 | 112.11 | 768.51 | 584.36 |
| Profitability-refresh | 26 | 22 | 15.4% | 121.70 | 69.13 | 480.20 | 252.07 |
| PurchaseOrderResource-create-get | 86 | 38 | 55.8% | 67.42 | 48.41 | 364.16 | 590.35 |
| PurchaseOrderResource-edit-get | 136 | 74 | 45.6% | 115.67 | 67.89 | 443.37 | 600.71 |
| PurchaseOrderResource-index-get | 207 | 33 | 84.1% | 194.38 | 33.43 | 957.31 | 968.85 |
| PurchaseOrderResource-index-refresh | 206 | 32 | 84.5% | 139.27 | 40.15 | 555.61 | 879.38 |
| PurchaseOrderResource-view-get | 90 | 52 | 42.2% | 61.94 | 60.86 | 308.00 | 567.50 |
| PurchaseReceiptResource-edit-get | 58 | 46 | 20.7% | 39.65 | 63.25 | 248.55 | 606.43 |
| PurchaseReceiptResource-index-get | 243 | 45 | 81.5% | 191.35 | 56.10 | 851.49 | 1068.56 |
| PurchaseReceiptResource-index-refresh | 242 | 44 | 81.8% | 206.61 | 57.93 | 729.57 | 1110.01 |
| PurchaseReceiptResource-view-get | 71 | 43 | 39.4% | 53.98 | 47.31 | 274.29 | 512.36 |
| QuarantineReceiptResource-index-get | 61 | 29 | 52.5% | 76.60 | 63.99 | 487.71 | 437.39 |
| QuarantineReceiptResource-index-refresh | 60 | 28 | 53.3% | 87.96 | 38.98 | 351.72 | 271.94 |
| SalesCreditNoteResource-create-get | 24 | 24 | 0.0% | 29.01 | 32.36 | 230.30 | 448.30 |
| SalesCreditNoteResource-index-get | 34 | 34 | 0.0% | 33.37 | 45.27 | 308.64 | 577.52 |
| SalesCreditNoteResource-index-refresh | 33 | 33 | 0.0% | 30.76 | 36.54 | 194.14 | 362.66 |
| SalesCreditNoteResource-view-get | 150 | 49 | 67.3% | 153.93 | 55.18 | 929.89 | 648.53 |
| SalesDeliveryResource-create-get | 21 | 21 | 0.0% | 26.53 | 31.45 | 290.43 | 437.74 |
| SalesDeliveryResource-index-get | 34 | 34 | 0.0% | 37.08 | 42.80 | 483.52 | 527.01 |
| SalesDeliveryResource-index-refresh | 33 | 33 | 0.0% | 39.86 | 52.83 | 325.37 | 518.15 |
| SalesDeliveryResource-view-get | 46 | 46 | 0.0% | 41.49 | 60.87 | 358.89 | 540.45 |
| SalesInvoiceResource-create-get | 21 | 21 | 0.0% | 24.67 | 27.91 | 228.15 | 378.66 |
| SalesInvoiceResource-edit-get | 27 | 27 | 0.0% | 27.85 | 38.80 | 285.28 | 496.48 |
| SalesInvoiceResource-index-get | 34 | 34 | 0.0% | 32.56 | 48.26 | 1976.20 | 2814.09 |
| SalesInvoiceResource-index-refresh | 33 | 33 | 0.0% | 30.85 | 34.76 | 1321.59 | 2165.47 |
| SalesInvoiceResource-view-get | 194 | 61 | 68.6% | 193.05 | 83.86 | 1162.43 | 747.19 |
| SalesOrderResource-create-get | 71 | 41 | 42.3% | 96.50 | 57.12 | 789.16 | 644.71 |
| SalesOrderResource-edit-get | 118 | 88 | 25.4% | 150.54 | 92.03 | 949.82 | 693.71 |
| SalesOrderResource-index-get | 26 | 26 | 0.0% | 26.36 | 35.93 | 1879.58 | 2581.75 |
| SalesOrderResource-index-refresh | 25 | 25 | 0.0% | 44.75 | 32.45 | 2711.97 | 2171.35 |
| SalesOrderResource-view-get | 76 | 68 | 10.5% | 91.00 | 76.03 | 717.15 | 663.06 |
| SalesReturnResource-create-get | 23 | 23 | 0.0% | 36.21 | 23.96 | 397.63 | 350.95 |
| SalesReturnResource-index-get | 33 | 33 | 0.0% | 48.70 | 38.82 | 671.68 | 534.61 |
| SalesReturnResource-index-refresh | 32 | 32 | 0.0% | 40.19 | 38.01 | 319.46 | 314.85 |
| SalesReturnResource-view-get | 68 | 62 | 8.8% | 85.27 | 52.24 | 628.19 | 529.87 |
| SizeAllocationResource-create-get | 131 | 37 | 71.8% | 99.77 | 48.32 | 465.78 | 539.96 |
| SizeAllocationResource-index-get | 99 | 25 | 74.7% | 168.15 | 69.46 | 750.59 | 561.83 |
| SizeAllocationResource-index-refresh | 30 | 16 | 46.7% | 32.53 | 19.55 | 162.69 | 188.39 |
| SizeResource-create-get | 21 | 17 | 19.0% | 33.07 | 45.35 | 328.84 | 575.98 |
| SizeResource-edit-get | 33 | 19 | 42.4% | 32.85 | 30.94 | 281.75 | 521.00 |
| SizeResource-index-get | 46 | 20 | 56.5% | 47.51 | 29.39 | 470.17 | 368.13 |
| SizeResource-index-refresh | 45 | 19 | 57.8% | 41.74 | 25.59 | 278.66 | 335.91 |
| SizeResource-view-get | 30 | 18 | 40.0% | 22.62 | 63.75 | 217.47 | 445.45 |
| StockBalanceResource-index-get | 65 | 35 | 46.2% | 63.24 | 56.60 | 356.34 | 587.60 |
| StockBalanceResource-index-refresh | 64 | 34 | 46.9% | 71.43 | 50.82 | 270.87 | 428.91 |
| StockMovementResource-index-get | 73 | 37 | 49.3% | 60.90 | 46.18 | 367.62 | 533.03 |
| StockMovementResource-index-refresh | 72 | 36 | 50.0% | 63.05 | 35.15 | 241.91 | 359.86 |
| SupplierFinance-get | 71 | 42 | 40.8% | 169.60 | 104.25 | 1314.88 | 687.70 |
| SupplierFinance-refresh | 71 | 42 | 40.8% | 189.39 | 84.59 | 1220.20 | 484.63 |
| SupplierResource-create-get | 21 | 17 | 19.0% | 23.07 | 25.77 | 199.72 | 424.42 |
| SupplierResource-edit-get | 38 | 18 | 52.6% | 28.60 | 25.90 | 229.10 | 425.68 |
| SupplierResource-index-get | 393 | 19 | 95.2% | 610.85 | 20.56 | 2224.70 | 1491.66 |
| SupplierResource-index-refresh | 392 | 18 | 95.4% | 312.37 | 23.02 | 1289.45 | 1242.98 |
| SupplierResource-view-get | 52 | 19 | 63.5% | 56.57 | 34.26 | 377.61 | 533.28 |
| TreasuryAccountResource-create-get | 34 | 18 | 47.1% | 37.89 | 49.38 | 349.70 | 699.38 |
| TreasuryAccountResource-edit-get | 58 | 20 | 65.5% | 70.66 | 42.85 | 476.15 | 549.34 |
| TreasuryAccountResource-index-get | 920 | 20 | 97.8% | 1539.42 | 33.17 | 12837.78 | 2190.77 |
| TreasuryAccountResource-index-refresh | 919 | 20 | 97.8% | 1744.45 | 40.69 | 14661.48 | 2562.66 |
| TreasuryAccountResource-view-get | 85 | 19 | 77.6% | 106.42 | 35.60 | 835.24 | 568.20 |
| TreasuryDashboard-get | 65 | 22 | 66.2% | 114.39 | 40.08 | 1109.05 | 511.82 |
| TreasuryDashboard-refresh | 64 | 22 | 65.6% | 97.75 | 35.07 | 628.54 | 282.25 |
| TreasuryHistory-get | 62 | 23 | 62.9% | 96.48 | 41.36 | 1067.88 | 730.49 |
| TreasuryHistory-refresh | 62 | 23 | 62.9% | 100.68 | 36.06 | 1004.65 | 521.90 |
| TreasuryOperationResource-create-get | 35 | 18 | 48.6% | 33.23 | 27.33 | 281.74 | 346.13 |
| TreasuryOperationResource-index-get | 723 | 98 | 86.4% | 704.96 | 148.36 | 3892.72 | 1890.86 |
| TreasuryOperationResource-index-refresh | 722 | 98 | 86.4% | 746.26 | 123.58 | 4282.18 | 1383.21 |
| VendorBillResource-create-get | 31 | 21 | 32.3% | 31.80 | 33.10 | 255.27 | 363.71 |
| VendorBillResource-edit-get | 66 | 42 | 36.4% | 62.53 | 44.16 | 325.34 | 427.66 |
| VendorBillResource-index-get | 203 | 25 | 87.7% | 191.67 | 33.38 | 1010.96 | 960.57 |
| VendorBillResource-index-refresh | 202 | 24 | 88.1% | 188.12 | 27.84 | 877.54 | 698.63 |
| VendorBillResource-view-get | 145 | 55 | 62.1% | 170.24 | 60.09 | 898.24 | 597.64 |
| VendorPaymentResource-create-get | 38 | 23 | 39.5% | 40.82 | 37.41 | 325.04 | 434.79 |
| VendorPaymentResource-index-get | 301 | 22 | 92.7% | 335.79 | 24.50 | 2084.31 | 796.38 |
| VendorPaymentResource-index-refresh | 300 | 22 | 92.7% | 355.64 | 33.17 | 2250.74 | 609.19 |
| VendorPaymentResource-view-get | 189 | 70 | 63.0% | 202.86 | 87.60 | 1089.65 | 619.40 |
| valuation-avco | 41 | 21 | 48.8% | 54.73 | 20.77 | 194.96 | 100.94 |
| valuation-fifo | 51 | 33 | 35.3% | 76.51 | 39.95 | 240.56 | 157.10 |

### Fingerprint concentration in the highest-impact requests

SQL templates ignore bindings; fingerprints combine SQL and a hash of actual bindings. Repeated executions equal total queries minus distinct fingerprints. Complete details for every workflow are retained in the artifacts named above.

| GET workflow | SQL templates before / after | Fingerprints before / after | Repeated before / after |
| --- | ---: | ---: | ---: |
| TreasuryAccountResource-index-get | 13 / 13 | 13 / 13 | 907 / 7 |
| TreasuryOperationResource-index-get | 17 / 17 | 30 / 30 | 693 / 68 |
| CustomerResource-index-get | 12 / 12 | 12 / 12 | 434 / 7 |
| SupplierResource-index-get | 12 / 12 | 12 / 12 | 381 / 7 |
| VendorPaymentResource-index-get | 15 / 15 | 15 / 15 | 286 / 7 |
| CustomerPaymentResource-index-get | 15 / 15 | 15 / 15 | 266 / 7 |
| ProductResource-index-get | 17 / 17 | 17 / 17 | 231 / 7 |
| SalesOrderResource-index-get | 19 / 19 | 19 / 19 | 7 / 7 |

### Slowest cumulative SQL families

These are total time across executions of one SQL-plus-binding fingerprint, not a claim about the slowest individual execution. Full statements and first captured stacks are in the JSON artifacts.

| Request / family | Executions before / after | Cumulative SQL ms before / after |
| --- | ---: | ---: |
| Treasury Accounts: direct permission relation | 226 / 2 | 783.68 / 6.05 |
| Suppliers: active location | 191 / 4 | 356.79 / 2.69 |
| Treasury Operations: largest single account lookup fingerprint after the fix | 36 after | 46.48 after |
| Inventory Overview: five column-metadata reads after the fix | 5 after | 19.15 after |

The optimized account list also retains its grouped ledger-balance query (5.17 ms in this sample). The operation count query took 15.06 ms. Inventory Overview still performs real stock aggregates (18.38 ms for the overview summary in this sample). Those authoritative/batched reads were preserved.

### Three-run medians and scaling

The account update explicitly renders every own account through `tableRecordsPerPage=100`; foreign account visibility is asserted on every sample. Query-growth coverage compares 100 rows with 20 plus a small allowance rather than asserting a universal page query count. Peak memory is additional PHP allocated memory relative to the beginning of that sample, including the collector; zero means the existing allocation pool sufficed.

| Workflow / mode (three samples) | Median queries before / after | Median SQL ms before / after | Median wall ms before / after | Median extra MiB before / after |
| --- | ---: | ---: | ---: | ---: |
| accounts-1-get | 120 / 20 | 251.48 / 34.09 | 2431.69 / 720.26 | 0.0 / 2.0 |
| accounts-1-all | 119 / 20 | 221.79 / 24.61 | 1835.37 / 421.46 | 0.0 / 2.0 |
| accounts-20-get | 880 / 20 | 1599.97 / 30.80 | 14465.08 / 2375.33 | 2.0 / 2.0 |
| accounts-20-all | 879 / 20 | 1345.90 / 32.89 | 11597.76 / 1360.61 | 0.0 / 0.0 |
| accounts-100-get | 4080 / 20 | 5997.84 / 22.60 | 48059.29 / 4499.79 | 10.0 / 10.0 |
| accounts-100-all | 4079 / 20 | 6765.90 / 29.65 | 56956.31 / 6900.53 | 6.0 / 6.0 |
| warm-sales-orders-get | 26 / 26 | 30.37 / 32.15 | 1837.34 / 1600.19 | 4.0 / 4.0 |
| warm-sales-orders-refresh | 25 / 25 | 24.77 / 23.98 | 1299.10 / 1264.64 | 0.0 / 0.0 |
| warm-suppliers-get | 483 / 19 | 556.31 / 19.17 | 2829.97 / 1019.52 | 0.0 / 0.0 |
| warm-suppliers-refresh | 482 / 18 | 527.39 / 19.17 | 2285.11 / 752.14 | 0.0 / 0.0 |
| warm-products-get | 85 / 23 | 91.91 / 21.54 | 645.57 / 294.70 | 0.0 / 0.0 |
| warm-products-refresh | 84 / 22 | 81.23 / 23.25 | 436.10 / 198.14 | 0.0 / 0.0 |
| warm-treasury-get | 62 / 19 | 103.44 / 35.29 | 882.71 / 457.54 | 0.0 / 0.0 |
| warm-treasury-refresh | 61 / 19 | 90.54 / 34.16 | 826.40 / 251.22 | 0.0 / 0.0 |

| Variant dataset / isolated relation-manager request | Queries before / after | SQL ms before / after | Wall ms before / after |
| --- | ---: | ---: | ---: |
| 1 variants, default 10-row page, GET | 109 / 19 | 167.10 / 19.82 | 1587.97 / 474.81 |
| 1 variants, default 10-row page, Livewire refresh | 110 / 20 | 170.28 / 20.37 | 673.28 / 207.99 |
| 20 variants, default 10-row page, GET | 235 / 19 | 325.94 / 16.82 | 1376.35 / 407.16 |
| 20 variants, default 10-row page, Livewire refresh | 236 / 20 | 296.32 / 18.01 | 1237.27 / 394.02 |
| 100 variants, default 10-row page, GET | 235 / 19 | 277.05 / 17.20 | 1181.58 / 279.09 |
| 100 variants, default 10-row page, Livewire refresh | 236 / 20 | 276.12 / 22.78 | 1162.75 / 374.55 |

The test-only authenticated web route renders the real relation manager through the production web/request/location middleware and then submits its signed snapshot to the real Livewire update endpoint. It excludes parent-panel navigation; compare it with itself, not a full product-page GET. Visible SKU assertions run after recording stops.

| Twenty repeated authorization calls in one request | Queries before / after |
| --- | ---: |
| products | 46 / 8 |
| purchasing | 46 / 8 |
| inventory | 46 / 8 |
| definitions | 46 / 8 |
| payments | 85 / 8 |
| treasury | 85 / 8 |
| vendors | 85 / 8 |

### Separate actions and financial posting

Search, sort, pagination, and filter actions are signed Livewire POSTs. The product selector is a service measurement with a search term and the existing 50-option bound. Transfer posting/replay are service measurements inside real transactions, with the ordinary actor and request scope. Each posted transfer must have exactly two ledger entries; retries return the original operation, and the three transfers leave source/destination balances exactly `925.0000` and `75.0000`.

| Action / service | Queries before / after | SQL ms before / after | Wall ms before / after |
| --- | ---: | ---: | ---: |
| sales-orders-search | 25 / 25 | 28.15 / 24.21 | 1308.65 / 1338.98 |
| sales-orders-sort | 25 / 25 | 22.37 / 24.19 | 1240.18 / 1306.77 |
| sales-orders-pagination | 25 / 25 | 26.62 / 26.04 | 358.01 / 411.63 |
| sales-orders-filter | 25 / 25 | 23.85 / 23.63 | 1256.83 / 1874.09 |
| product-search-selector | 10 / 10 | 15.24 / 20.06 | 79.01 / 70.09 |
| treasury-post (median of three) | 133 / 133 | 182.76 / 148.33 | 600.07 / 362.55 |
| treasury-replay (median of three) | 125 / 125 | 203.19 / 135.73 | 620.18 / 365.58 |

The posting/replay query counts intentionally retain transactional fresh reads. No locks, persisted financial ownership checks, duplicate detection, or retry validation were removed for a lower number.

## Verification and isolation

| Focused run | Result | Assertions | Evidence log |
| --- | --- | ---: | --- |
| Shared authorization, Phase 1 financial ownership/totals, Phase 2 reporting/FIFO, audit branch profiles, default-bootstrap safety, Treasury foundation/workspace, customer settlement, retail receipts/refunds, vendor payments/Treasury settlement, costing models | 184 passed | 1,060 | `global-query-regressions.log` |
| Inventory pages and atomic stock posting | 34 passed | 210 | `global-query-inventory-regressions.log` |
| Native fresh schema/repeated financial migrations plus selected delivery/return FIFO, AVCO, reservation, and posting authorization cases | 15 passed | 139 | `global-query-sales-costing-regressions.log` |
| Main profiling, 1/20/100 account growth, new authorization safety case, warm actions/transfers | 4 passed | 223 | `global-query-after.log` |
| Corrected middleware-backed variant profiling and plans | 1 passed | 31 | `global-query-variant-after.log` |
| Combined Treasury/customer settlement/sales refund concurrency, run alone | 9 passed | 100 | `global-query-concurrency.log` |
| Strengthened authorization case: repeated team round trips without intervening writes | 1 passed (rerun of the safety case above) | 13 | `global-query-final-safety.log` |

The five new profiling/safety cases passed across the main four-case run and final variant run; the strengthened safety case also passed separately. Together with the other batches, this verifies 247 distinct selected cases. Repeated warm/safety runs are not counted again. No selected test was disabled or artificially skipped. The first combined concurrency attempt, run alongside other regression batches, passed eight cases and timed out waiting for the Treasury repeatable-read worker's readiness within its existing 60-second limit. The unchanged suite subsequently passed all nine cases when run alone; the initial result remains in `global-query-concurrency-initial-parallel.log`. No timeout or race assertion was weakened. A preliminary direct Livewire component harness was replaced because the installed Livewire test helper explicitly disables middleware; those diagnostic counts are excluded from final HTTP comparisons.

The main batch includes `IsolatedDatabaseBootstrapTest` (inherited connection/URL/socket/cache overrides, random schema cleanup, unavailable/unsafe server failures) and the three FH-05 provider cases. All 1-, 6-, and 50-invoice customer reads still measured **79 queries and 2 aggregate queries** with exact balances. Native financial numbering initialization/repeated migration evidence is covered by the separate fresh-schema case in the costing batch.

Additional regression commands used, on the dedicated instance (run benchmarks and worker-based concurrency separately from competing test batches):

```powershell
$env:TREASURY_TEST_PORT = '33317'
$financialRegressionFiles = @(
    'tests/Feature/SharedAuthorizationPerformanceTest.php',
    'tests/Feature/PhaseOneFinancialFixesTest.php',
    'tests/Feature/PhaseTwoFinancialReportingTest.php',
    'tests/Feature/FoxHemaAuditTest.php',
    'tests/Unit/IsolatedDatabaseBootstrapTest.php',
    'tests/Feature/TreasuryFoundationTest.php',
    'tests/Feature/TreasuryWorkspaceTest.php',
    'tests/Feature/CustomerSettlementTest.php',
    'tests/Feature/RetailSalesPaymentsTest.php',
    'tests/Feature/SalesRetailRefundTest.php',
    'tests/Feature/VendorPaymentsTest.php',
    'tests/Feature/VendorTreasurySettlementTest.php',
    'tests/Feature/InventoryCostingModelsTest.php'
)
php vendor/bin/phpunit @financialRegressionFiles --no-progress
$env:INVENTORY_TEST_MYSQL_PORT = '33317'
php vendor/bin/phpunit -c phpunit.inventory-workspace.xml tests/Feature/InventoryPagesTest.php tests/Feature/InventoryPostingTest.php --no-progress
$env:PURCHASE_ORDER_TEST_MYSQL_PORT = '33317'
php vendor/bin/phpunit --bootstrap tests/Support/PurchaseOrderMySqlBootstrap.php tests/Feature/PhaseOneNumberingMigrationTest.php tests/Feature/SalesDeliveryPostingTest.php tests/Feature/SalesReturnPostingTest.php --filter='fresh_schema_and_repeated_migrations|fifo|avco|partial_then_multiple_deliveries|full_delivery_posts|posting_requires_inventory' --no-progress
```

PHP formatting: required `vendor/bin/pint --dirty --format agent` completed with process-local Git trust; unrelated preexisting dirty PHP files were preserved byte-for-byte. The changed test file was also formatted explicitly after harness corrections.

The new safety case exercises foreign branches and central Treasury denial, team switches including A-to-B-to-A, stale preloaded grants, permission revoke/regrant, location deactivation, membership detach/reattach, and nested transaction rollback. Existing authorization tests additionally cover Gate/policy reevaluation, role/module/user mutations, request completion, next requests, and real signed Livewire revocation. Audit tests cover branch Sales and stock isolation, central Treasury grants, and authorized global Super Admin visibility.

Financial regression coverage checks persisted invoice ownership and totals, exact grouped customer balances, customer/vendor allocations and advances, refunds/recovery, Treasury transfer/reversal/append-only behavior, and idempotency. Inventory coverage checks FIFO residuals, AVCO carrying value, quantity/reservation behavior, branch-hidden balances, and posting/replay. The FH-05 50-invoice aggregate check remains part of the focused verification.

Dedicated-server evidence in `storage/framework/testing/global-query-isolation.log` records MySQL `8.0.43`, port `33317`, and datadir `C:/Users/ahmed/AppData/Local/Temp/fox-hema-query-1cfd35f4613c4e098a29fa6e5a225509/mysql/`. The instance was initialized specifically for this task and started hidden, bound to loopback, with `--no-defaults`, MySQL X disabled, and binary logging disabled.

Representative independent schemas observed in test logs:

- Broad financial/security checks: `codex_public_ids_test_treasury_117048_074f8c26`.
- Final combined concurrency: `codex_public_ids_test_treasury_102948_e8e99875`.
- Inventory: `codex_public_ids_test_inventory_110004_d5222930`.
- Native schema/FIFO/AVCO: `codex_public_ids_test_purchasing_73800_73cf80fc`.
- Final variant request benchmark: `codex_public_ids_test_treasury_103652_849fee1f`.

The bootstrap checks the selected connection, and child workers verify live database identity and the dedicated schema prefix. Child-process safety tests deliberately supply hostile inherited development-like settings and verify they are overridden, fail closed for an unavailable/unsafe server, and verify automatic schema removal. No development connection was queried or migrated. Existing production database constraints and append-only ledger protections were exercised unchanged.

After all tests completed, a fresh `SHOW DATABASES` contained only `information_schema`, `mysql`, `performance_schema`, and `sys`: no test schemas remained. The exact executable, PID `110344`, and unique temporary datadir were verified before `mysqladmin --no-defaults --host=127.0.0.1 --port=33317 --user=root shutdown`. Process exit was confirmed; the resolved cleanup path was checked against the exact owned directory before removing it. The temporary datadir is gone. Other database processes and development data were not targeted.

## Reproducing safely

Use a **dedicated disposable** local MySQL/MariaDB instance, never an ordinary development schema or development server credentials. The Phase 3 addendum in `FOX_HEMA_FULL_AUDIT.md` documents isolated server initialization and shutdown. Default PHPUnit creates and drops a unique schema and overrides inherited DB settings, URLs, sockets, and cached configuration; an unavailable server fails with no fallback. The dedicated instance used for these measurements was temporary and is shut down after verification.

PowerShell, after starting the dedicated instance on its chosen port:

```powershell
$env:TREASURY_TEST_PORT = '33317'
$env:QUERY_PROFILE_PHASE = 'local'
php vendor/bin/phpunit tests/Feature/GlobalQueryOptimizationTest.php --no-progress
php vendor/bin/phpunit tests/Feature/SharedAuthorizationPerformanceTest.php tests/Feature/PhaseOneFinancialFixesTest.php tests/Feature/PhaseTwoFinancialReportingTest.php tests/Feature/FoxHemaAuditTest.php tests/Unit/IsolatedDatabaseBootstrapTest.php --no-progress
php vendor/bin/phpunit tests/Feature/TreasuryConcurrencyTest.php tests/Feature/CustomerSettlementConcurrencyTest.php tests/Feature/SalesRetailRefundConcurrencyTest.php --no-progress
```

The bootstrap's default dedicated port is 33316; set the override to match the isolated instance. It also accepts `TREASURY_TEST_HOST`, `TREASURY_TEST_USER`, and `TREASURY_TEST_PASSWORD`. The native purchasing and inventory regression configurations have their own isolated bootstrap variables; use the commands in the verification ledger. Do not substitute `DB_DATABASE` with a development database.

## Exact changed files

- `app/Modules/AccessManagement/Services/RequestAuthorizationFacts.php`
- `app/Modules/Products/Services/ProductsAccess.php`
- `app/Modules/Purchasing/Services/PurchasingAccess.php`
- `app/Modules/Inventory/Services/InventoryAccess.php`
- `app/Modules/Taxes/Services/DefinitionAccess.php`
- `app/Modules/Payments/Services/PaymentsAccess.php`
- `app/Modules/Treasury/Services/TreasuryAccess.php`
- `app/Modules/Purchasing/Services/VendorPaymentAccess.php`
- `tests/Feature/GlobalQueryOptimizationTest.php`
- `FOX_HEMA_GLOBAL_QUERY_OPTIMIZATION.md`

## Remaining limitations and next improvements

- Treasury Operations still performs fresh account ownership reads through `TreasuryWorkspace::authorizeOperation()` for each row/action. The representative optimized request has 98 queries, including repeated account lookups. Replacing these with caller-supplied models or skipping authorization would repeat the kind of trust-boundary mistake fixed by FH-01. Any future batch should establish persisted ownership from a scoped authoritative query and prove write/transaction invalidation independently.
- Rendering 100 rows still costs PHP/Blade time and memory even after SQL query growth is bounded. Profile view/action evaluation before changing pagination or frontend behavior; these measurements do not establish browser latency or throughput.
- Existing product selectors are searchable and capped; some supplier selection lists still load all eligible suppliers. At this dataset size they are not the dominant workload. Introduce bounded server-side supplier search only after measuring realistic high-cardinality option payloads and preserving selected-value hydration and branch authorization.
- Broad profiling covers registered index/create/view/edit surfaces when a permitted representative record exists, dashboards/history/finance pages, and FIFO/AVCO readers. Not every document has 100 lines, not every filter combination or relation tab was exercised, and not every module outside the requested business surfaces was exhaustively benchmarked. Colors/sizes are present in the product fixtures and their registered forms/lists are measured; variant rows have separate middleware-backed HTTP and Livewire measurements.
- Timing samples are local, instrumented, and sensitive to workstation load. Repeated medians supplement single-page samples, but this is not a production SLO, production-sized EXPLAIN study, or an exhaustive concurrency proof. Native MySQL is the engine used for this optimization pass; prior audit verification on MariaDB remains historical evidence.
- Request-scoped facts deliberately do not observe an external process's permission change between two reads in the same request. They expire at request completion and invalidate on this process's writes and transaction boundaries. No persistent authorization or financial cache was introduced.
- FH-09 and unrelated existing workspace work remain outside scope. No architecture rewrite or speculative index was needed for the confirmed bottlenecks.
