# Module-Level Performance Optimization — Phase B2

Date: 25 October 2026

## Summary

Phase B2 makes one targeted change to the shared tax/discount historical-reference checker. The B1 trace showed repeated schema-column inspections as the dominant measured SQL cost on the Tax index page. On MySQL/MariaDB, the checker now batches the relevant column metadata into one read per invocation. The existing historical reference queries, snapshot inspection, and authorization/business-rule checks remain in place. Other database drivers retain the previous schema-builder behavior.

The focused reference regressions pass on the restored isolated MySQL server. The same read-only Tax page benchmark was rerun three times against the same MariaDB 10.4.32 application dataset used for B1. Query count and SQL time improved substantially; request time varied widely between runs, so wall-time improvement should be treated as indicative rather than a stable latency guarantee.

## Sales regression diagnosis

The previously reported failure is:

`ProductsManagementTest::test_each_business_reference_blocks_identity_changes_and_deletion`, data set `sales_return_items`.

The test fails during fixture creation, before the product-variant reference assertion. The factory chain is:

1. `SalesReturnItemFactory` creates a `SalesDeliveryItem`.
2. `SalesDeliveryItemFactory` creates a `SalesDelivery`.
3. The default `SalesOrderFactory` creates a `draft` order.
4. `SalesDelivery::save()` requires its order to be `confirmed` or `partially_fulfilled`, with confirmation evidence, and throws `ValidationException` otherwise.

The isolated MySQL reproduction fails with the existing validation error: **“Delivery identity and lifecycle are controlled by Sales workflows. Only drafts can be edited.”** The rejection is from the existing sales lifecycle guard, not the performance optimization. The involved factories, model, and test were not changed by B1 or B2. This is a pre-existing fixture/factory incompatibility; no production lifecycle logic or test was changed.

### Reproduction and environment evidence

- The default isolated SQLite run could not reach the test body: an existing MySQL-specific migration fails on SQLite at `ALTER TABLE vendor_payment_allocations ADD CONSTRAINT ...`.
- The `phpunit.sales-mysql.xml` test bootstrap uses local MySQL port `33316`. Its existing MySQL 8.0.43 instance had shut down normally; its data directory contained only MySQL system schemas.
- The other previously assumed endpoint, port `3306`, is not the XAMPP MariaDB port. XAMPP's `my.ini` configures `3307` and `C:\xampp\mysql\data`. The `mysql` Windows service responds on `3307` and its logs refer to the application schema; it was not used for destructive tests or migrations.
- Docker Desktop was stopped. The previously used custom MariaDB test service on port `3320` was also not running.
- MySQL 8.0.43 was restarted on `127.0.0.1:33316` with the existing dedicated data directory `D:\PointSale\app\storage\framework\testing\phase4-mysql`. The directory contained only `mysql`, `performance_schema`, and `sys`; MySQL reports that exact `@@datadir`. The PHPUnit bootstrap created a random `codex_public_ids_test_purchasing_*` schema per process and dropped it at shutdown. A post-test schema query found no remaining test schemas.
- The fixture test was then freshly reproduced against that isolated MySQL server. It failed at `SalesDelivery.php:44`, called by `SalesDeliveryItemFactory.php:21`, while the test was setting up `sales_return_items`; the product-variant authorization assertion was not reached.

The failure is therefore classified as a **pre-existing fixture/factory issue**, not a B1 regression or a product-authorization failure. It remains for the owning Sales fixture work to address.

## Modules and pages optimized

| Module / surface | Phase B2 change |
| --- | --- |
| Taxes — Tax index (`GET /admin/taxes`) | Batch MySQL/MariaDB table-column metadata used by `TaxReferenceChecker`. |
| Discounts — shared definition reference checks | Inherits the same checker; its column and pivot configuration are unchanged. The same batching applies. |

No other module page was modified in this batch. The code path also supports the edit/delete guards that call the same checker; the recorded B1 measurement below is for the Tax index request.

## Root cause and implementation

The checker examined all tables and repeatedly called `Schema::hasColumn()` for `tax_id`, `commercial_snapshot`, and `variant_id`. On Laravel's MySQL driver, each call performs a query against `information_schema.columns`. Filament's record-action authorization reached the reference checker repeatedly while rendering the Tax table.

The B1-after trace contained **108 `information_schema.columns` statements** consuming **1,076.93 ms** of the request's **1,185.51 ms** measured SQL time. A broader stack-frame count in the earlier investigation was 113 metadata-related calls; the SQL fingerprint aggregation is the direct statement count used for before/after comparison. These lookups were not application data queries; they repeatedly inspected schema metadata.

The implementation now:

- Retrieves the existing table list as before.
- On MySQL/MariaDB, selects the relevant column names for those tables from `information_schema.columns` in one batched query per `hasHistoricalReferences()` call.
- Uses the batched map only to answer the same column-presence checks.
- Keeps every reference-existence query, commercial snapshot scan, product/variant relationship query, and short-circuit unchanged.
- Keeps `Schema::hasColumn()` for non-MySQL/MariaDB drivers.
- Adds no request/persistent cache, migration, schema change, or financial/business-rule change.

The first MySQL validation exposed that `information_schema` returned uppercase result labels, while the initial implementation expected lowercase PHP object properties. The selected columns now have explicit lowercase aliases. The focused tests pass with this correction.

### Exact pre-change SQL and originating stack

One representative query from the B1-after Tax index trace was:

```sql
select column_name as `name`, data_type as `type_name`, column_type as `type`,
collation_name as `collation`, is_nullable as `nullable`, column_default as `default`,
column_comment as `comment`, generation_expression as `expression`, extra as `extra`
from information_schema.columns
where table_schema = schema() and table_name = 'auth_events'
order by ordinal_position asc
```

Recorded call stack:

Pre-change stack: `TaxReferenceChecker.php:42` → `TaxReferenceChecker::hasHistoricalReferences()` → `DefinitionManager::canDelete()` → `TaxPolicy::delete()` → Filament row-action authorization.

The table name varied for each inspection. The B2 trace now records one batched statement:

```sql
select table_name AS table_name, column_name AS column_name
from `information_schema`.`columns`
where `table_schema` = ? and `table_name` in (...)
and `column_name` in (?, ?, ?)
```

Its stack is `TaxReferenceChecker.php:54` → `TaxReferenceChecker::hasHistoricalReferences()`. The three B2 timings for this statement were **78.59 ms, 43.07 ms, and 22.59 ms**.

## Before/after measurements

The profiler's stored measurements are for the initial Tax index GET with two rendered rows. B1-after and B2-after used the same MariaDB 10.4.32 application dataset, existing actor/branch context, profiler, and route. The B2 GET was repeated three times. B1-before is included for historical context, but the meaningful Phase B2 comparison is B1-after against the B2 median.

| Measurement | Before B1 | B1-after / B2-before | B2-after (3 runs) |
| --- | ---: | ---: | ---: |
| Total SQL queries | 618 | 194 | **87 each** |
| Exact duplicate queries | 439 | 15 | **2 each** |
| SQL execution time | 783.56 ms | 1,185.51 ms | **median 172.04 ms** (113.53–562.78) |
| Request wall time | 1,280.74 ms | 1,918.68 ms | **median 1,420.36 ms** (690.78–2,629.55) |
| `information_schema.columns` statements | Not separately counted | 108 | **1 each** |
| Metadata statement SQL time | Not separately counted | 1,076.93 ms | **median 43.07 ms** (22.59–78.59) |
| Rendered table rows | 2 | 2 | **2 each** |

Against B1-after, B2 reduced total queries by **107 (55.2%)**, duplicate executions by **13**, SQL time by **1,013.47 ms (85.5% versus the B2 median)**, and metadata inspection statements by **107 (99.1%)**. The median request wall time was **498.32 ms (26.0%) lower**, but the B2 range is wide and one run exceeded the B1 wall time.

The profiler records aggregate SQL time and request wall time, not isolated PHP execution time. The rough wall-minus-SQL remainder was **733.17 ms** at B1-after and **1,248.32 ms** at the B2 median, ranging from **577.25 to 2,066.77 ms** across B2 runs. Since query count and rendered output were identical in all three B2 runs while request time varied by almost fourfold, remaining latency is not explained by the batched SQL alone. The current evidence points to variable non-SQL request/host time; a stable PHP profiler or idle-host measurement is needed before attributing it to a specific application component. No further optimization batch was started.

The B2 profiler output files are `storage/framework/testing/performance-audit/b2-after-tax-index.json`, `b2-after-tax-index-rerun2.json`, and `b2-after-tax-index-rerun3.json`. Each returned HTTP 200 with no error, the same response size, and two table rows. Every captured statement began with `SELECT`; the audit script sets the session transaction to read-only, blocks non-read SQL, and rolls the transaction back.

## Exact files changed

1. `app/Modules/Taxes/Services/TaxReferenceChecker.php` — batched MySQL/MariaDB schema-column metadata lookup.
2. `MODULE_LEVEL_PERFORMANCE_OPTIMIZATION.md` — this report.

No Sales files, tests, migrations, financial models, or persistent-cache configuration were changed.

## Regression test results

### Phase B1 results already recorded

The existing B1 report records:

- AccessManagement and related authorization regressions: **114 passed, 833 assertions**.
- Treasury: **62 passed, 340 assertions**.
- Inventory Pages and branch-scope coverage: **11 passed, 123 assertions**.
- Products/Taxes/Discounts/Payments/Vendor Payments/Treasury Settlement/Sales Confirmation group: **168 passed of 169**, with the pre-existing fixture error described above.
- Shared authorization performance regression cases: **13 passed, 86 assertions**.

These results are historical B1 results and are not represented as B2 reruns.

### Phase B2 validation

- `php -l app/Modules/Taxes/Services/TaxReferenceChecker.php`: **passed**.
- Pint on the changed PHP file: **passed**.
- `CommercialSelectionTest::test_unassigned_snapshot_references_prevent_definition_deletion_and_financial_changes`: **1 passed, 4 assertions** on isolated MySQL 8.0.43.
- `TaxesDiscountsManagementTest::test_services_crud_preserves_identity_and_ignores_forged_identifiers`: **2 passed, 14 assertions**, covering Tax and Discount CRUD/unreferenced deletion on isolated MySQL 8.0.43.
- `ProductsManagementTest::test_each_business_reference_blocks_identity_changes_and_deletion` with data set `sales_return_items`: **reproduced the pre-existing fixture error** on isolated MySQL 8.0.43. The failing process exited as expected and its generated safety-prefixed schema was removed by the bootstrap shutdown handler.
- Tax index GET, `storage/framework/testing/performance-audit.php get /admin/taxes ...`: **3 successful read-only runs** on the same MariaDB 10.4.32 data used for B1.

Tests and migrations were run only on randomly named `codex_public_ids_test_purchasing_*` schemas on port 33316. The app-database performance probe was not a test or migration: its existing profiler enforces a read-only transaction, a SELECT-only SQL guard, and rollback. It made no writes. No financial records or development database schemas were changed.

## Remaining performance bottlenecks

These are measured B1-after results or audit findings, not B2 measurements:

- **Taxes:** The post-B2 Tax index is 87 queries / 172.04 ms median SQL / 1,420.36 ms median request. Wall time ranged from 690.78 to 2,629.55 ms, so non-SQL request/host latency still requires stable profiling.
- **Sales:** Sales Invoice index was 119 queries; Invoice Livewire refresh was 69; draft Sales Order edit was 153. Sales Order list baseline was 826 queries, but no B1-after list result was recorded in the B1 comparison.
- **Inventory:** Overview was 93 queries / 435.66 ms SQL; refresh was 46 queries / 218.66 ms SQL. The audit calls out repeated product, image, and brand reads for further trace-based work.
- **Products:** Product edit remained 132 queries; remaining reference and assignment checks need separate call-stack confirmation before optimization.
- **Purchasing:** Purchase Order create was 89 queries; Supplier index 74; Vendor Payments index 65.
- **Shared shell:** 61 queries after B1, with 52 tagged to navigation and 2 exact repeats. Rendering and authorization work still contribute latency beyond database time.

## Recommended next steps

1. Continue using the existing isolated MySQL data directory on port 33316 for MySQL-specific tests. The manual start command used was:

   ```powershell
   & 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqld.exe' --no-defaults --basedir='C:\Program Files\MySQL\MySQL Server 8.0' --datadir='D:\PointSale\app\storage\framework\testing\phase4-mysql' --port=33316 --bind-address=127.0.0.1 --mysqlx=0 --console
   ```

   The service was cleanly shut down after verification; rerun that command before isolated tests. Do not use XAMPP's port 3307 for test migrations.
2. The exact focused Tax regression command was:

   ```powershell
   $env:PURCHASE_ORDER_TEST_MYSQL_HOST='127.0.0.1'
   $env:PURCHASE_ORDER_TEST_MYSQL_PORT='33316'
   vendor\bin\phpunit --configuration phpunit.sales-mysql.xml --filter 'test_unassigned_snapshot_references_prevent_definition_deletion_and_financial_changes' tests\Feature\CommercialSelectionTest.php
   ```

3. The Tax/Discount CRUD and unreferenced-deletion regression command was:

   ```powershell
   $env:PURCHASE_ORDER_TEST_MYSQL_HOST='127.0.0.1'
   $env:PURCHASE_ORDER_TEST_MYSQL_PORT='33316'
   vendor\bin\phpunit --configuration phpunit.sales-mysql.xml --filter 'test_services_crud_preserves_identity_and_ignores_forged_identifiers' tests\Feature\TaxesDiscountsManagementTest.php
   ```

4. The Sales fixture reproduction command was:

   ```powershell
   $env:PURCHASE_ORDER_TEST_MYSQL_HOST='127.0.0.1'
   $env:PURCHASE_ORDER_TEST_MYSQL_PORT='33316'
   vendor\bin\phpunit --configuration phpunit.sales-mysql.xml --filter 'test_each_business_reference_blocks_identity_changes_and_deletion.*sales_return_items' tests\Feature\ProductsManagementTest.php
   ```

5. The exact read-only benchmark commands were:

   ```powershell
   php storage\framework\testing\performance-audit.php get /admin/taxes b2-after-tax-index
   php storage\framework\testing\performance-audit.php get /admin/taxes b2-after-tax-index-rerun2
   php storage\framework\testing\performance-audit.php get /admin/taxes b2-after-tax-index-rerun3
   ```

   They use the configured MariaDB application dataset to preserve comparability; the profiler enforces a read-only transaction and SQL guard and rolls back. Do not use that dataset for tests or migrations.
   The isolated MySQL server was then stopped cleanly with:

   ```powershell
   & 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqladmin.exe' --no-defaults --protocol=TCP --host=127.0.0.1 --port=33316 --user=root shutdown
   ```

6. Profile Sales Invoice/Order and Inventory Overview/refresh separately. Follow their measured SQL time and originating stacks rather than optimizing only for query count. Continue without persistent caching or financial/schema changes; use `EXPLAIN` only if remaining business SELECTs show material SQL cost.
