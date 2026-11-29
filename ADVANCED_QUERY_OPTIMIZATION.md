# Advanced Query Optimization — Phase B3

Date: 25 October 2026

## Summary

Phase B3 repaired the confirmed Sales test-fixture incompatibility and reduced shared Filament-shell authorization reads. The module-access optimization batches module activation and permission-to-module facts into a request-local joined snapshot. It preserves live Gate/policy checks and is reset on authorization-fact invalidation, transaction-scope changes, and request end.

The blank-shell benchmark consistently fell from 61 to 10 SQL statements across five runs. Median SQL execution time fell from 168.89 ms to 38.90 ms. Total request time did not improve reliably: its median moved from 830.73 ms to 918.94 ms, with wider variance after the change. The existing profiler does not separately instrument PHP execution and Filament rendering, so the wall-time variance cannot be attributed to either layer.

No financial workflow, migration, financial schema, persistent cache, or Sales production behavior was changed. Phase B1/B2 changes remain intact.

## Sales regression diagnosis and fixture correction

The reproduced regression was `ProductsManagementTest::test_each_business_reference_blocks_identity_changes_and_deletion`, data set `sales_return_items`. The failure was a `ValidationException` during fixture creation, before the product-reference assertion: the delivery-item factory chain created a delivery for a draft order, while `SalesDelivery::save()` requires a confirmed or partially fulfilled order with confirmation evidence.

This was a pre-existing test-fixture incompatibility, not a Phase B1/B2 regression. The fixture now creates an active product and branch stock balance, creates the order with `SalesOrderService`, confirms it with `SalesOrderConfirmationService`, then creates the delivery and return item. The supported Sales lifecycle guard and all production Sales behavior remain unchanged.

Evidence:

- The original isolated-MySQL reproduction failed while creating the `sales_return_items` fixture, before the assertion ran.
- The corrected `ProductsManagementTest` passes on the isolated MySQL server.
- The full configured Sales MySQL suite passes: 260 tests and 2,170 assertions.

## Shared infrastructure optimized

| Surface | Root cause | Change |
| --- | --- | --- |
| Filament shell/navigation authorization | `ModuleAccess` repeatedly queried module activation and permission mappings while Filament evaluated resources, global search, and navigation. The same authorization render made 23 inactive-module permission checks, 22 permission-to-module mapping checks, and 7 module activation checks. | Read module codes, activation flags, and web-guard permission mappings with one left-joined query; reuse the facts only within the current authorization request. |
| Module permission schema check | `Schema::hasTable('modules_permissions')` ran repeatedly during one request. | Reuse the read-only schema-presence fact request-locally. When the mapping table is absent, `isActive()` retains its independent module query instead of attempting the joined snapshot. |
| Sales reference regression fixture | The delivery factory's implicit order was draft, which violates the supported delivery lifecycle. | Build a valid confirmed order through the existing Sales services in the test fixture only. |

The shared facts are not policy or authorization decisions. Gate and policy evaluation still run. Existing invalidation clears the snapshot after database writes and transaction-scope changes; request middleware starts and clears the facts per request. Tests cover module activation and mapping changes, permission/role revocation, branch changes, request actor isolation, and case-normalized ASCII identifiers. The isolated MySQL test schema uses `utf8mb4_unicode_ci`; an uppercase permission/module lookup regression confirms the in-memory lowercase keys match that collation's case-insensitive behavior for the application's dotted ASCII identifiers.

### SQL fingerprints and call path

The before trace contained 61 queries, 59 distinct SQL-plus-binding fingerprints, and 2 excess executions from exact duplicates. The 52 removed `ModuleAccess` executions included:

- 23 checks shaped as `SELECT EXISTS` over `modules_permissions`, `modules`, and `permissions`, filtering a permission name and inactive module.
- 22 checks shaped as `SELECT EXISTS` over `modules` with a `permissions`/`modules_permissions` relationship subquery.
- 7 checks shaped as `SELECT EXISTS` over `modules` by `code` and `is_active`.

The traces lead to `ModuleAccess::deniesPermission()`, `ModuleAccess::authorize()`, and `ModuleAccess::isActive()`, invoked during Filament resource authorization and global-search/navigation rendering. One `information_schema.tables` presence check remains cached for the request. The 52 removed calls are replaced with one joined read of `modules.code`, `modules.is_active`, and web-guard `permissions.name`, for a net reduction of 51 queries.

After the change, each shell request contains 10 queries, 8 distinct fingerprints, and the same 2 excess duplicate executions. The remaining duplicate fingerprints are a global-super-admin role lookup and a location-active lookup; these are outside this batch's module-map snapshot.

## Measured shell results

Five sequential requests per group targeted the same read-only shell route and actor. All requests returned HTTP 200 with the same response body size. The profiler reports total executed SQL duration and total request wall time.

| Metric | Before (5 runs) | After (5 runs) | Change |
| --- | --- | --- | --- |
| Queries per request | 61 every run | 10 every run | 51 fewer (83.6%) |
| Distinct SQL-plus-binding fingerprints | 59 every run | 8 every run | 51 fewer |
| Excess duplicate executions | 2 every run | 2 every run | No change |
| SQL time, median (range) | 168.89 ms (110.09–237.68) | 38.90 ms (18.32–120.26) | 77.0% lower median |
| Request wall time, median (range) | 830.73 ms (713.47–1,287.90) | 918.94 ms (523.67–1,831.78) | No demonstrated improvement |

The wall-time ranges are broad and overlap. The SQL improvement is measurable; a response-latency improvement is not. These measurements cover the initial shell `GET` only; they do not include Livewire AJAX requests. The profiler captures SQL and total wall time only; it does not split PHP, Filament rendering, or profiler overhead into separate measurements. Debugbar/profiler-specific overhead was not independently measured.

## Modules and pages covered

- **Shared Filament shell/navigation:** module activation and permission mapping reads across resources are consolidated request-locally.
- **AccessManagement authorization:** mapping/activation freshness and role/permission/branch isolation are covered by authorization regressions.
- **Sales:** only the broken `sales_return_items` test fixture was corrected; no Sales resource or production service was optimized.
- **Products, Inventory, Purchasing, Payments, Treasury, and Inventory Costing:** no module-specific production query changes were made in this batch. Their existing page-level bottlenecks remain candidates for measured follow-up.

The historic B1/B2 Tax result remains 87 queries with a median 172.04 ms SQL time; it is not a B3 remeasurement. The earlier audit's high-query Sales list pages also need fresh post-B1 measurements before ranking the next module-level change.

## Changed files

- `app/Modules/AccessManagement/Services/ModuleAccess.php` — request-local module/access snapshot and the missing-mapping-table fallback.
- `app/Modules/AccessManagement/Services/RequestAuthorizationFacts.php` — storage and reset of the joined module/access facts.
- `tests/Feature/SharedAuthorizationPerformanceTest.php` — joined-query reuse, freshness, and missing-table fallback coverage.
- `tests/Feature/ProductsManagementTest.php` — valid confirmed-order fixture for `sales_return_items`.
- `ADVANCED_QUERY_OPTIMIZATION.md` — this report.

## Test and environment evidence

Testing used the dedicated local MySQL 8.0.43 server at `127.0.0.1:33316`, backed by `storage/framework/testing/phase4-mysql`. The `phpunit.sales-mysql.xml` bootstrap created random `codex_public_ids_test_*` databases; Purchasing, Inventory, Treasury, and Vendor Payment bootstraps applied their own isolated schema prefixes. After the suites, no `codex_public_ids_test_*` schemas remained. The application XAMPP MariaDB endpoint on port 3307 was not used for destructive tests or migrations. The shell profiler used its existing read-only transaction and rollback behavior against the application dataset.

The five before runs used the same profiler invocation with output labels `b3-shell-1` through `b3-shell-5`; the uncontended after runs used `b3-shell-final-1` through `b3-shell-final-5`:

```powershell
php storage\framework\testing\performance-audit.php shell /admin/performance-audit-shell "b3-shell-final-1.json"
```

The harness appends `.json` to the supplied label. The corresponding before labels and all five generated traces remain under `storage\framework\testing\performance-audit\`.

The isolated regression commands were:

```powershell
# Sales and Product fixture: PurchaseOrderMySqlBootstrap; host 127.0.0.1, port 33316.
$env:PURCHASE_ORDER_TEST_MYSQL_HOST='127.0.0.1'; $env:PURCHASE_ORDER_TEST_MYSQL_PORT='33316'; $env:PURCHASE_ORDER_TEST_MYSQL_USER='root'; $env:PURCHASE_ORDER_TEST_MYSQL_PASSWORD=''
vendor\bin\phpunit --configuration=phpunit.sales-mysql.xml
vendor\bin\phpunit --configuration=phpunit.sales-mysql.xml tests\Feature\ProductsManagementTest.php
vendor\bin\phpunit --configuration=phpunit.sales-mysql.xml tests\Feature\SharedAuthorizationPerformanceTest.php

# Inventory: InventoryMysqlBootstrap; unique codex_public_ids_test_inventory_* database.
$env:INVENTORY_TEST_MYSQL_HOST='127.0.0.1'; $env:INVENTORY_TEST_MYSQL_PORT='33316'; $env:INVENTORY_TEST_MYSQL_USER='root'; $env:INVENTORY_TEST_MYSQL_PASSWORD=''
vendor\bin\phpunit --configuration=phpunit.inventory-workspace.xml
vendor\bin\phpunit --configuration=phpunit.inventory-workspace.xml tests\Feature\InventoryCostingModelsTest.php

# Treasury: TreasuryDatabaseBootstrap; unique codex_public_ids_test_treasury_* database.
$env:TREASURY_TEST_HOST='127.0.0.1'; $env:TREASURY_TEST_PORT='33316'; $env:TREASURY_TEST_USER='root'; $env:TREASURY_TEST_PASSWORD=''
vendor\bin\phpunit --configuration=phpunit.treasury.xml

# Purchasing, access, payments, and vendor settlement: VendorPaymentDatabaseBootstrap;
# unique codex_public_ids_test_purchasing_vendor_payments_* database.
$env:VENDOR_PAYMENT_TEST_HOST='127.0.0.1'; $env:VENDOR_PAYMENT_TEST_PORT='33316'; $env:VENDOR_PAYMENT_TEST_USER='root'; $env:VENDOR_PAYMENT_TEST_PASSWORD=''
vendor\bin\phpunit --configuration=phpunit.purchasing-regression.xml
vendor\bin\phpunit --configuration=phpunit.vendor-payments.xml
```

| Regression | Result |
| --- | --- |
| Full Sales MySQL suite | 260 passed; 2,170 assertions |
| `ProductsManagementTest.php` | 54 passed; 550 assertions |
| `SharedAuthorizationPerformanceTest.php` | 15 passed; 92 assertions |
| Treasury suite (`phpunit.treasury.xml`) | 62 passed; 340 assertions |
| Purchasing/access/payments regression (`phpunit.purchasing-regression.xml`) | 243 passed, 1 skipped; 2,373 assertions |
| Vendor payments and Treasury settlement (`phpunit.vendor-payments.xml`) | 49 passed; 286 assertions |
| Inventory workspace suite (`phpunit.inventory-workspace.xml`) | 122 passed; 1,164 assertions |
| Inventory Costing models (`InventoryCostingModelsTest.php`) | 9 passed; 59 assertions |
| PHP syntax, Pint, and scoped `git diff --check` | Passed |

The first concurrent Inventory workspace bootstrap timed out while applying fixture migrations; the sequential retry passed. The isolated Inventory Costing model suite also passed. The timeout did not target the application database.

## Remaining bottlenecks and next steps

1. Capture a fresh, comparable inventory of module page requests after B3. Select the highest total-cost active page (including its Livewire refresh), then record query count, SQL duration, and wall duration over multiple runs before changing it.
2. Investigate the two remaining exact shell duplicates (super-admin role existence and active-location existence) only if measured latency and authorization freshness tests justify another shared change.
3. For the next module batch, inspect current Sales/Purchasing/Inventory page traces and their Livewire requests. Prior audit query counts are historical and must not be treated as current baselines.
4. Add independent PHP/Filament timing only if the repository's established profiler can support it without materially changing the measured request. Do not infer a rendering bottleneck from the current SQL/wall delta.

No persistent caching, schema changes, commits, pushes, or deployment were performed.
