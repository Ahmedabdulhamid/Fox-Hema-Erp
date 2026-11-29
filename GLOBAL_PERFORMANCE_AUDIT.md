# Project-wide database performance audit

Date: 25 October 2026. Scope: all 12 registered and active modules, the shared Filament admin panel, resource lists/forms, and non-mutating Livewire updates. **Investigation only: no application fixes, caching, migrations, permission changes, or business-data changes were implemented.**

## Executive finding

The excessive query count is an application-wide authorization and rendering architecture problem, not an Inventory-only problem.

A diagnostic page with the normal Filament panel, navigation and topbar, but **no module data or widgets**, executes **304 queries**. Three independent requests reproduced exactly 304. Of these, **287 occur while navigation is being built**, and **301 match the core access-check query families**. Only ten SQL shapes are involved. Counting SQL plus bound-value fingerprints gives 59 distinct executions and **245 exact repeat executions** in that one request. These figures describe duplication; they are not a promised post-optimization query budget.

The same infrastructure is amplified by row-action authorization. A simple Brands list executes 346 queries with no matching rows, 423 with one matching row, and 575 with three rows. Ten Categories require 1,178 queries; eleven Suppliers require 1,193. These are small datasets, so the main issue is repeated application work rather than a large inventory dataset.

Existing real-browser Debugbar captures independently confirm the problem: Brands 576, Modules 480, Sales Invoices 717, Sales Invoice create 343, and Inventory Overview 560–576. Fresh read-only probes reproduce nearly identical counts with Debugbar disabled, so the Debugbar collector is not the cause of the query explosion.

## Measurement method and boundaries

- Installed stack: PHP 8.5; Laravel 13.35.0; Filament 5.10.1; Livewire 4.4.7; Spatie Permission 8.3.0; Debugbar 4.4.4. The application's actual database server is **MariaDB 10.4.32**, accessed through Laravel's MySQL driver. This audit did not use the earlier Phase 4 disposable MySQL server.
- Inspected module discovery, all 28 registered Filament resources, registered custom pages, module state, shared middleware, policies, access services, navigation, topbar hooks, form callbacks, and reference-checking services.
- Benchmarked **63 resource index/create/edit requests: 59 successful and four correctly denied**. Custom dashboard, Inventory Overview, Product Inventory and Profitability requests were measured separately. Forms were opened only; no save, post, allocation, reversal, login or financial action was executed.
- Fresh GET measurements use separate PHP processes and the real Laravel HTTP kernel. An existing active global administrator is used at existing branch context 2. No user or permissions were created. The existing ordinary user returns 403 on Brands after 80 queries; a fully authorized non-admin comparison cannot be made without changing existing grants, which was deliberately avoided.
- The diagnostic connection runs in a MariaDB READ ONLY transaction. A before-execution guard additionally rejects SQL other than SELECT/SHOW/EXPLAIN/WITH, and the transaction is rolled back. Authentication is set in memory without firing login events. Sessions, cache transport and mail transport are process-local; Debugbar is disabled for fresh measurements. These are diagnostic process settings, not changes to application configuration or an optimization cache.
- Actor lookup, route/catalog setup and framework bootstrap before the request measurement are excluded. Database-backed session reads/writes and persistent permission-cache effects are consequently not directly comparable to the browser captures. Counts are validated against those captures; durations are instrumented CLI measurements, not browser latency, p95, or production load-test results. Call-stack collection adds overhead and timings varied materially between runs.
- Query listeners record SQL templates, source call stacks and, for detailed repeats, hashes of bound values. Raw bindings are not exported in the new diagnostic traces. A temporary blank-shell route exists only inside the profiler process; it is not registered in the application's source or running web server.
- Dashboard widgets and other lazy child components can generate later requests. Initial GET counts do not imply the entire interactive page session is complete. Explicit refresh-only Livewire measurements are listed below.

## Benchmark table: every active module

Counts below are fresh HTTP queries unless marked as an embedded or service proxy. An active registry flag does not imply that the module has its own UI.

| Active module | Representative index / read surface | Create surface | Edit surface / coverage limit |
| --- | --- | --- | --- |
| AccessManagement | Modules **479**; Users **378**; Locations **374** | Users **333**; Locations **310** | Module **315**; User **365**; Location **335** |
| Products | Products **628**; Brands **575**; Categories **1,178**; Colors/Sizes **1,107** each | Product **631**; Brand **329**; Category **438** | Product **948**; Brand **374**; Category **567** |
| Inventory | Overview **574**; Stock Balances **450**; Movements **467**; Quarantine **453**; Size Allocations **600** | Size Allocation **677** | Existing allocation is posted: edit correctly returns **403 / 36 queries**. Product Inventory read page **528**. |
| Inventory Costing | Embedded in Category/Product surfaces; **no standalone resource or route** | Category form **438**, including costing controls | Category edit **567**; 172 calls have a costing-related stack. This overlaps Products and is not an independent page total. |
| Purchasing | Purchase Orders **709**; Receipts **1,031**; Suppliers **1,193**; Bills **615**; Payments **405** | PO **505**; Supplier **329**; Bill **355**; Payment **365** | Supplier **396**. Existing receipt is not editable: **403 / 34 queries**. No draft PO or bill exists for a successful edit benchmark. |
| Sales | Orders **826**; Deliveries **545**; Invoices **715**; Returns **465**; Credits **493**; Profitability **425** | Order **578**; Delivery **343**; Invoice **341**; Return **343**; Credit **352** | Draft order **656**. Credit example correctly denies editing: **403 / 34**. No draft delivery/invoice/return was available. |
| Taxes | Taxes **618** | Tax **329** | Tax **629** |
| Discounts | Discounts **346** | Discount **329** | No existing discount to edit; no fabricated record was created. |
| Payments | No standalone Filament resource or route. Shared approved-method selector is exercised by Purchasing Payment list/create (**405 / 365**, overlapping Purchasing). | Same Purchasing payment form | No payment methods are present in this dataset; method-dependent account-selection interaction cannot be measured with current records. |
| Treasury | No standalone Filament resource or route. Account visibility plus balance/history reads for four existing accounts: **118 queries** (service proxy, no panel shell). | Shared Purchasing payment form **365**, overlapping Purchasing | No posted vendor payment exists; no recovery/posting benchmark was performed. No financial evidence or funds were fabricated. |
| POS | Active registry/module models, but **zero registered admin resources and no module page routes** | N/A | N/A: no page exists to benchmark. Its navigation opportunity and shared module activation paths were inspected. |
| Stock Transfers | Active registry/module models, but **zero registered admin resources and no module page routes** | N/A | N/A: no page exists to benchmark. No transfer was created to invent a UI benchmark. |

The complete resource-page measurements, including query time, rendered row counts and HTTP status, appear in the appendix. Counts of zero HTML table rows on Inventory workspaces do not mean no inventory data: these screens default to product cards. The dataset contains two products, eight variants, 55 stock movements and three sales invoices. It has no payment methods, vendor payments or Treasury entries, and four existing Treasury accounts.

## Baseline before page-specific data

There are two different baselines; subtracting one arbitrary number from all pages would be misleading.

1. **Shared shell cost: 304 queries**, including navigation/topbar and excluding module data entirely. Navigation accounts for 287. This work is present throughout the successful full-page probes and is not restricted to Inventory.
2. **Early request prefix before the first main list query:** Modules 10 queries, Brands 16, Suppliers 37, Sales Invoices 40. These are zero-based counts before the first main table/count SELECT, including legitimate route/page authorization. Much of the 304-query shell is rendered later, so the early prefix does not represent the full global overhead.

### Exact shared-shell query families

| Source | Calls | Distinct bound-value sets | Evidence |
| --- | ---: | ---: | --- |
| `User::isGlobalSuperAdmin()` | 75 | 1 | `app/Modules/AccessManagement/Models/User.php:202–213` |
| `Schema::hasTable('modules_permissions')` | 65 | 1 | `app/Modules/AccessManagement/Services/ModuleAccess.php:19` |
| Inactive-module permission mapping lookup | 65 | 23 | `ModuleAccess.php:21–26` |
| Module activation lookup | 32 | 7 | `ModuleAccess.php:12–14` |
| Current actor active-row existence check | 31 | 1 | `ProductsAccess.php:15`, `InventoryAccess.php:18`, `SalesAccess.php:17`, and analogous access services |
| Module-to-permission membership lookup | 31 | 22 | `ModuleAccess.php:32` |

The six families above account for 299 queries. Location validation and permission/role relation loading account for the remaining shell queries. The 245 exact repeats are measured under this read-only request snapshot; not all distinct permissions or locations can be collapsed into one boolean safely.

## Ranked findings

### A. Global architectural bottlenecks — highest application-wide impact

**1. Database I/O is embedded in primitive access checks.**

`User::isGlobalSuperAdmin()` always queries the global role assignment, even when checking the same persisted actor repeatedly. Every access helper separately rechecks the active user. `ModuleAccess::authorize()` reads activation, permission membership and inactive mappings repeatedly. On the three-row Brands list, the same global-admin lookup executes **139 times**, user-active checks **63 times**, and the module-table existence probe **118 times**. This is shared infrastructure multiplied by pages and rows.

**2. A Gate-before callback duplicates part of the service authorization path.**

Concrete call stack:

`Filament resource canViewAny/getAuthorizationResponse` → `Gate::inspect` → `AccessManagementServiceProvider.php:39–40` → `ModuleAccess::deniesPermission()` → schema existence + inactive mapping queries.

The resource's policy then calls its module access helper → `ModuleAccess::authorize()` → activation + mapping membership + **another** `deniesPermission()` + actor/admin checks. The Gate guard and the service guard have important security purposes; the problem is redundant database access for their shared inputs, not the presence of backend authorization.

**3. Navigation evaluates access across the whole panel on every full page.**

`vendor/filament/filament/src/Navigation/NavigationManager.php:185` (`mountNavigation`) walks registered pages and resources → `Resource::registerNavigationItems()` / `Page::registerNavigationItems()` → policies → access graph above. This produces **287 shared queries even on the blank shell**. Inventory resources additionally call `canAccess()` in their `getNavigationItems()` overrides, after registration has already required access checks. See `Inventory/Filament/Resources/{SizeAllocations,StockBalances,StockMovements}/*Resource.php`.

Global-search eligibility also calls resource authorization through `FilamentManager::isGlobalSearchEnabled()` → `HasGlobalSearch::canGloballySearch()` → `canAccess()`; eight baseline query calls are tagged with that path. The topbar separately invokes `AuthEventResource::canViewAny()` and loads role names in `resources/views/components/topbar-user.blade.php`.

**4. Repeated policy composition turns small table rows into hundreds of queries.**

A typical policy's `update()` calls `view()`/`viewAny()` and then authorizes update again. Table row links, View/Edit/Delete actions, visibility and action rendering call those policies. Sources include `Products/Policies/CatalogPolicy.php:15–36`, `Purchasing/Policies/SupplierPolicy.php`, and the Sales policies/actions. Filament's `Resources/Pages/ListRecords.php:161–206` also resolves per-record links through access checks. This explains the measured Brands growth: **346 → 423 → 575** for **0 → 1 → 3** rows. Treat this as a global access/rendering amplification problem, distinct from missing relationship eager loading.

### B. Module-specific bottlenecks

**Products and category costing.** Product create/edit execute 631/948 queries. Product assignment controls repeatedly check definition availability and authorization (`Products/Services/ProductAssignmentManager.php:69`); 32 queries on Product edit originate at that availability line. Category edit has 172 queries carrying costing-related stack frames through `InventoryCosting/Services/CategoryCostingManager::{available,canView,canUpdate}` and its form callbacks. These overlap the global authorization families; do not add them twice when estimating savings.

**Actual row-scaled reference checks.** `Products/Services/ProductCatalogManager.php:194–200` checks `products()->exists()`, category children, valuation settings or variants while deciding whether each row can be deleted. Brands makes three product-reference queries for three rows; Categories makes ten product checks, eight child checks and six valuation-setting checks for ten rows. `Sales/Models/SalesOrder.php:126–132` checks downstream deliveries/items/invoices/returns/POS evidence from row-action policies; the five-row Orders list includes 24 calls originating at line 132. These are real per-record business reads, in addition to authorization duplication. Existing `counts()`/eager loading does not automatically satisfy relationship-builder `exists()` calls.

**Taxes, inherited by Discounts.** `Taxes/Services/TaxReferenceChecker.php:40–64` scans every table's schema, checks columns, then reads historical commercial snapshots and related variants. `DiscountReferenceChecker` inherits it. On Tax edit, **190 metadata calls originate at line 42**, ten at line 48, and 26 calls at line 60; total metadata queries are **300**, including shared authorization probes. The same historical snapshot SELECTs run twice. This is rendering a reference/immutability guard through policy/form paths, not a shortage of rows in Taxes. No populated Discount exists, so its worst-case inherited scan is a code-confirmed risk, not a measured populated-page result.

**Inventory.** Overview's 574 queries include 539 matching core access-query shapes and 287 navigation queries; its large joins are not the explanation for the query count. The read path is `InventoryOverview::inventory()` → `InventoryInsights::{query,summary}` / `InventoryProductPresentation::paginate()`. Repeated business reads include the same product batch three times, image batches twice and brand batches twice across main rows, pool presentation and filter options. Many queries at `InventoryProductPresentation.php:102` are legitimate separate eager-load relation queries; five statements at that line do **not** prove five executions of the entire computed property. There is already `#[Computed]` and batched eager loading, so indiscriminately adding more caching/eager loading would not address the main cause. Workspace cards also run separate aggregates, notably quarantine/allocation status cards in `InventoryWorkspace.php:113–127`; consolidate only semantically compatible reads after the shared access problem.

**Purchasing and Sales.** Their list/create/edit examples show the same global patterns, even before money or stock operations execute. Supplier list reaches 1,193 queries with eleven rows; Invoices 715 with three rows. Backend location validation and lifecycle checks are substantive ERP rules and must remain authoritative. Payments and Treasury inherit these shared costs through Purchasing and their own `*Access` services; they do not have separate admin page implementations to optimize.

### C. Database and indexing findings

The dominant global queries already have useful indexes. Read-only EXPLAIN of the inactive-module lookup chooses `permissions_name_guard_name_unique`, `modules_permissions_permission_id_foreign`, then the Modules primary key, with estimates of one row. The global-admin lookup uses `model_has_roles_role_model_type_unique` and the Roles primary key, again with one-row estimates. `modules.code` is uniquely indexed, and actor lookups are by primary key.

**No demonstrated missing index explains 300–1,200 query executions per page.** Adding indexes cannot eliminate 65 identical schema probes or 75 identical admin lookups. The database problem proven here is metadata/snapshot work being requested repeatedly by application code. Historical JSON snapshot scans and Inventory aggregate joins remain scaling risks requiring their own representative execution plans and larger-volume measurements after duplicate calls are removed. This report does not label an unmeasured index as missing or propose speculative migrations.

### D. Livewire / Filament rendering overhead

Read-only `$refresh` update requests, with no business mutation:

| Component | Initial GET queries | Refresh queries | Refresh DB ms | Instrumented refresh wall ms |
| --- | ---: | ---: | ---: | ---: |
| Brands list | 575 | 277 | 282.28 | 484.76 |
| Inventory Overview | 574 | 269 | 456.87 | 594.94 |
| Sales Invoices list | 715 | 417 | 363.30 | 612.99 |

The refresh measurements use the real signed component snapshot and HTTP update endpoint, following an initial GET in the same profiler process. They therefore measure update lifecycle/rendering with an initialized component, not a new-process cold-request latency distribution. Persistent middleware revalidates account/location state (`AccessManagementServiceProvider.php:46–50`). Filament reauthorizes resources and restores records on updates; these checks must not be removed. The panel shell is not normally rerendered in these component-only refreshes, yet hundreds of queries remain: row policies, visibility callbacks and module access compose again.

`ResetLocationPermissionContext` is attached to the web stack and the panel stack; `SetLocationPermissionContext` invokes `LocationContext::{initializeFor,setFor}`, checks active location and membership, and unsets role/permission relations. `SalesAccess`, `VendorPaymentAccess`, `PaymentsAccess` and `TreasuryAccess` also explicitly unset role/permission relations. Some resets intentionally protect tenant/team boundaries. Their repeated relation reloads are a secondary audit target, not authorization that can simply be disabled. Global requests already show the explosion; a permitted multi-role ordinary-user matrix remains an additional validation requirement before any fix.

## Optimization strategy — shared infrastructure first, no changes applied

| Priority | Proposed investigation/design step | Reach and expected effect | Required invariant |
| --- | --- | --- | --- |
| P0 | Separate acquisition of actor/module/permission facts from pure access decisions; define one coherent read-request access evaluation path shared by Gate, services and navigation. Resolve duplicate schema probes and duplicate `deniesPermission` traversal first. | Every successful panel page and many component requests; targets the measured shared floor and row amplification. | Include actor, permission team/location, module and operation in the dependency graph. Keep inactive-module denial and Global Super Admin semantics. |
| P1 | Make row link/action authorization reuse coherent request inputs rather than recursively repeating view and operation database reads. Audit navigation overrides, topbar and search eligibility against the same path. | All resource tables and forms; especially long lists. | Each action remains independently authorized. Record-specific ownership/status checks cannot be replaced by a module-wide allow flag. |
| P2 | Define bounded metadata/reference read plans for Taxes/Discounts and Product/category reference guards; batch row evidence where safe. | Definition lists/edit pages and product/catalog tables. | Preserve historical financial settings and deletion restrictions; mutation services must recheck references under their existing transaction/locks. |
| P3 | Reuse compatible form option/visibility inputs; remove duplicated batch loads and consolidate compatible Inventory card aggregates. | Products, costing controls, Purchasing/Sales selectors and Inventory workspaces. | Preserve active-record filtering, EGP exact arithmetic, stock provenance, allocation and location scope. |
| P4 | Profile remaining expensive SQL with actual plans and representative larger data; only then choose justified indexes or read-model changes. | Remaining module data queries after global duplication is removed. | No ledger balance manipulation, posting changes, weakened locking, async dual writes or changed reversal meaning. |

No optimization cache has been introduced. Request-bound reuse is a future design option only after its dependency/freshness boundaries are specified. Cross-request caching is not the first recommendation. Financial/stock mutations and permission/module/location changes require fresh checks at the existing locked service boundary, even if a later rendering optimization reuses read-request facts. Long-lived-worker, team-switch and revocation tests are mandatory before accepting such a design.

Before implementation, establish query budgets for a blank shell, empty/one/many-row lists, create/edit forms and Livewire refreshes. Validate identical authorization decisions, module deactivation, inactive users, branch membership changes, cross-location view-versus-operate permissions, global administrators, and immutable posted documents. This audit supplies the baseline; it does not claim an optimized budget or percentage reduction without implementing and verifying a design.

## Artifacts and completion

- Diagnostic harness: `storage/framework/testing/performance-audit.php` (ignored; not loaded by application routes/providers).
- Full per-request SQL templates and call stacks: `storage/framework/testing/performance-audit/*.json`.
- Sanitized aggregate data: `storage/framework/testing/performance-audit/summary.json` and `benchmarks.csv`.
- Existing browser evidence: `storage/debugbar/*.json`; e.g. Brands `01M5S6N74AVBSPGPRGEM30NE7W.json`, Modules `01M5S6TASAKWWJGA6V0WXCW129.json`, Sales Invoices `01M5S6MNQZWQMN1QW7C8KJ6Y3Z.json`.

No production PHP, Blade, database schema, dependency, cache configuration, permissions or ERP transaction was changed for this audit. No application cache was cleared. There was no commit, push or deployment. The next authorized phase would be an infrastructure design/fix with invariant-focused regression tests; no such fixes are included here.

## Appendix: all resource index/create/edit probes

The table below contains the first complete catalog pass. Edit URLs are shown as templates to avoid embedding record identities. Four denied pages are intentionally retained as denials, not counted as successful edit benchmarks. Missing draft records or absent resource pages are coverage limits, not invented measurements.

| Module / resource | Page | HTTP | Queries | DB ms | Instrumented wall ms | HTML table rows |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| AccessManagement / AuthEventResource | index | 200 | 436 | 336.87 | 851.48 | 10 |
| AccessManagement / DatabaseSessionResource | index | 200 | 317 | 261.21 | 693.59 | 1 |
| AccessManagement / LocationResource | create | 200 | 310 | 190.32 | 704.29 | 0 |
| AccessManagement / LocationResource | edit | 200 | 335 | 218.46 | 682.14 | 0 |
| AccessManagement / LocationResource | index | 200 | 374 | 166.81 | 916.34 | 4 |
| AccessManagement / ModuleResource | edit | 200 | 315 | 183.23 | 511.83 | 0 |
| AccessManagement / ModuleResource | index | 200 | 479 | 351.79 | 878.65 | 10 |
| AccessManagement / PermissionResource | index | 200 | 399 | 265.78 | 688.02 | 11 |
| AccessManagement / RoleResource | create | 200 | 320 | 207.90 | 617.54 | 0 |
| AccessManagement / RoleResource | edit | 403 | 9 | 9.04 | 51.51 | 0 |
| AccessManagement / RoleResource | index | 200 | 460 | 293.67 | 800.49 | 9 |
| AccessManagement / UserResource | create | 200 | 333 | 172.05 | 592.06 | 0 |
| AccessManagement / UserResource | edit | 200 | 365 | 212.73 | 663.83 | 0 |
| AccessManagement / UserResource | index | 200 | 378 | 318.06 | 847.29 | 2 |
| Discounts / DiscountResource | create | 200 | 329 | 355.83 | 919.31 | 0 |
| Discounts / DiscountResource | index | 200 | 346 | 275.52 | 840.66 | 0 |
| Inventory / QuarantineReceiptResource | index | 200 | 453 | 346.39 | 891.87 | 0 |
| Inventory / SizeAllocationResource | create | 200 | 677 | 511.12 | 1204.85 | 0 |
| Inventory / SizeAllocationResource | edit | 403 | 36 | 32.68 | 116.09 | 0 |
| Inventory / SizeAllocationResource | index | 200 | 600 | 553.89 | 1530.17 | 0 |
| Inventory / StockBalanceResource | index | 200 | 450 | 343.48 | 956.72 | 0 |
| Inventory / StockMovementResource | index | 200 | 467 | 303.46 | 835.95 | 0 |
| Products / BrandResource | create | 200 | 329 | 355.54 | 1022.34 | 0 |
| Products / BrandResource | edit | 200 | 374 | 263.12 | 707.41 | 0 |
| Products / BrandResource | index | 200 | 575 | 330.34 | 844.03 | 3 |
| Products / CategoryResource | create | 200 | 438 | 284.95 | 666.39 | 0 |
| Products / CategoryResource | edit | 200 | 567 | 392.55 | 868.72 | 0 |
| Products / CategoryResource | index | 200 | 1178 | 823.87 | 1566.04 | 10 |
| Products / ColorResource | create | 200 | 329 | 321.82 | 1011.54 | 0 |
| Products / ColorResource | edit | 200 | 374 | 240.97 | 648.27 | 0 |
| Products / ColorResource | index | 200 | 1107 | 722.90 | 1487.84 | 10 |
| Products / ProductResource | create | 200 | 631 | 406.41 | 982.42 | 0 |
| Products / ProductResource | edit | 200 | 948 | 591.11 | 1257.79 | 0 |
| Products / ProductResource | index | 200 | 628 | 419.34 | 1026.52 | 2 |
| Products / SizeResource | create | 200 | 329 | 198.57 | 713.52 | 0 |
| Products / SizeResource | edit | 200 | 391 | 307.98 | 771.86 | 0 |
| Products / SizeResource | index | 200 | 1107 | 816.89 | 1639.46 | 10 |
| Purchasing / PurchaseOrderResource | create | 200 | 505 | 1954.42 | 3193.32 | 0 |
| Purchasing / PurchaseOrderResource | index | 200 | 709 | 1217.73 | 2467.40 | 9 |
| Purchasing / PurchaseReceiptResource | edit | 403 | 34 | 35.21 | 153.77 | 0 |
| Purchasing / PurchaseReceiptResource | index | 200 | 1031 | 734.13 | 1715.98 | 11 |
| Purchasing / SupplierResource | create | 200 | 329 | 230.31 | 680.55 | 0 |
| Purchasing / SupplierResource | edit | 200 | 396 | 239.94 | 693.17 | 0 |
| Purchasing / SupplierResource | index | 200 | 1193 | 740.98 | 1585.77 | 11 |
| Purchasing / VendorBillResource | create | 200 | 355 | 205.34 | 632.02 | 0 |
| Purchasing / VendorBillResource | index | 200 | 615 | 392.44 | 917.49 | 3 |
| Purchasing / VendorPaymentResource | create | 200 | 365 | 226.79 | 608.49 | 0 |
| Purchasing / VendorPaymentResource | index | 200 | 405 | 264.31 | 762.94 | 0 |
| Sales / SalesCreditNoteResource | create | 200 | 352 | 287.46 | 991.17 | 0 |
| Sales / SalesCreditNoteResource | edit | 403 | 34 | 20.24 | 131.53 | 0 |
| Sales / SalesCreditNoteResource | index | 200 | 493 | 282.12 | 856.45 | 1 |
| Sales / SalesDeliveryResource | create | 200 | 343 | 259.59 | 836.32 | 0 |
| Sales / SalesDeliveryResource | index | 200 | 545 | 430.31 | 1109.75 | 4 |
| Sales / SalesInvoiceResource | create | 200 | 341 | 371.16 | 1242.71 | 0 |
| Sales / SalesInvoiceResource | index | 200 | 715 | 806.81 | 1958.81 | 3 |
| Sales / SalesOrderResource | create | 200 | 578 | 459.94 | 1090.22 | 0 |
| Sales / SalesOrderResource | edit | 200 | 656 | 481.44 | 1199.50 | 0 |
| Sales / SalesOrderResource | index | 200 | 826 | 1066.23 | 2409.45 | 5 |
| Sales / SalesReturnResource | create | 200 | 343 | 273.45 | 934.36 | 0 |
| Sales / SalesReturnResource | index | 200 | 465 | 272.37 | 711.61 | 2 |
| Taxes / TaxResource | create | 200 | 329 | 201.81 | 620.26 | 0 |
| Taxes / TaxResource | edit | 200 | 629 | 2610.19 | 3303.03 | 0 |
| Taxes / TaxResource | index | 200 | 618 | 967.76 | 1501.13 | 2 |
