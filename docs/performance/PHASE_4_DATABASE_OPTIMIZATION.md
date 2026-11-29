# Phase 4 — Database Query and Backend Performance Optimization

**Assessment date:** 2026-11-29 (Africa/Cairo)  
**Status:** **READY WITH LIMITATIONS**

## A. Environment and methodology

- Confirmed runtime: PHP 8.5, Laravel 13.35.0, Filament 5.10.1, Livewire 4.4.8, and Spatie Laravel Permission 8.3.0.
- Confirmed development database: MariaDB 10.4.32 on port 3307, database `fox_hema_pos`.
- Used Laravel Boost for read-only database metadata, row counts, and MariaDB `EXPLAIN` statements.
- Debugbar remained disabled for comparable profiling. No global query log or database server setting was changed.
- Selected the existing `GlobalQueryOptimizationTest` profiler because it records sanitized SQL fingerprints, duplicate executions, SQL time, backend wall time, peak memory, authorization attribution, and Livewire update requests without retaining bindings.
- The authenticated in-app browser execution interface was unavailable in this session.
- No development migration, DDL, real-account change, Redis change, cache-driver change, production operation, commit, or push was performed.

### Dataset

Read-only exact counts were: 1 user, 4 locations, 1 product, 3 variants, 10 sales orders, 2 purchase orders, 2 suppliers, 1 customer, 1 treasury account, 6 stock balances, and 19 stock movements. This dataset is not representative of production cardinality or index selectivity.

Only one current account was present. No separate branch-restricted account was available for profiling, and no real account was created or modified.

## B. Baseline query profile

No complete current Phase 4 route baseline is claimed.

Two safe isolated profiling attempts were made:

1. A fresh workspace-owned MariaDB instance on port 33316 stalled for more than nine minutes while committing an index DDL on an empty `location_user` table. The run was stopped before any request measurement, and its process and directory were removed.
2. The repository's existing isolated MariaDB instance on port 33326 started correctly. The profiler then failed during fixture creation because the disposable migration path did not provide document-numbering schema required by the current `PurchaseOrderService`. It did not reach a measured request.

The development database was not used as a fallback test database. Consequently, current Phase 4 query counts, duplicate counts, SQL time, backend duration, TTFB, peak memory, returned-record counts, and Livewire response sizes are marked **unavailable**, not estimated.

## C. Ranked findings

### 1. Profiling infrastructure drift

The existing profiler cannot currently build its disposable fixture because application code expects document-numbering schema that is absent from the profiler's migration registration. This blocks comparable authenticated route and Livewire measurements across the requested surfaces.

### 2. Stock Explorer search plan

`StockExplorerService::search()` uses exact substring semantics across product name, default SKU, variant SKU, and barcode, plus active/non-unallocated variant existence checks.

On the small current dataset, MariaDB reported:

- an `ALL` scan on `products`;
- a materialized active-variant existence subquery;
- a dependent variant subquery for combined substring search;
- `Using filesort` for product-name ordering.

Leading-wildcard predicates cannot be made index-seeking with ordinary BTREE indexes. Prefix or FULLTEXT search was not substituted because that would change visible behavior.

### 3. Stock availability aggregation plan

The Stock Explorer grouped availability query joins `stock_balances` to `product_variants`, filters authorized locations and page variant IDs, then groups by product and location.

MariaDB scanned all six local stock-balance rows and reported a block nested-loop join, temporary table, and filesort. Existing indexes already include unique `(variant_id, location_id)` and secondary `(location_id, variant_id)`. The six-row dataset does not justify another index or a rewrite.

### 4. Exact duplicate indexes

`INFORMATION_SCHEMA.STATISTICS` identified three exact duplicate definitions:

| Table | Duplicate indexes | Columns |
|---|---|---|
| `purchase_receipts` | `idx_receipts_order_status`, `purchase_receipts_purchase_order_id_status_index` | `(purchase_order_id, status)` |
| `suppliers` | `idx_suppliers_active_name`, `suppliers_is_active_name_index` | `(is_active, name)` |
| `vendor_bills` | `idx_bills_status_due_date`, `vendor_bills_status_due_date_index` | `(status, due_date)` |

These duplicates add storage and write amplification without adding a new leftmost prefix. They were not removed because representative read/write measurement, isolated migration testing, rollback testing, and production DDL-lock analysis could not be completed.

## D. Retained implementations

No application query rewrite, eager-loading change, authorization change, or index migration was retained. Available evidence did not satisfy the required standard for a safe measured before/after claim.

## E. Index changes

No index migration was created or applied.

Relevant existing indexes include:

- products: name, unique default SKU, `(brand_id, is_active)`, and `(category_id, is_active)`;
- product variants: unique SKU/barcode, `(product_id, is_active)`, and unique `(product_id, size_id, color_id)`;
- stock balances: unique `(variant_id, location_id)` and `(location_id, variant_id)`;
- product images: `(product_id, is_primary, sort_order)` and `(product_variant_id, is_primary, sort_order)`.

Removing the exact duplicates should be evaluated in a separately approved forward-only migration after representative write benchmarks. Production DDL could lock or rebuild the affected tables depending on MySQL 8 configuration and online-DDL support.

## F. Performance comparison

There is no valid before/after comparison because no implementation was retained. No speedup or query reduction is claimed.

## G. Correctness verification

- Authorization and branch checks were not bypassed or weakened.
- No financial, inventory, POS checkout, posting, costing, FIFO, AVCO, transaction, lock, idempotency, precision, or ownership logic changed.
- No development schema was migrated or altered.
- No test is claimed as passed.
- Restricted-user, POS, Stock Explorer, financial aggregate, inventory, and migration verification remain unavailable because the isolated fixture failed before executing a measured request.

## H. Rejected experiments

1. Fresh isolated MariaDB profiler: stopped after the empty-table index DDL did not progress.
2. Existing isolated MariaDB profiler: stopped after the current fixture hit missing document-numbering schema.
3. Development Stock Explorer service profiler: stopped at the real authorization boundary; permissions were not bypassed and the current account was not modified.
4. Additional indexes: rejected because the current cardinality and plans do not prove a benefit and added indexes would increase posting/import write cost.

## I. Remaining limitations

- No current complete route or Livewire interaction baseline.
- No authenticated browser TTFB run in this session.
- No representative restricted-user context.
- Development data is far below production scale.
- No MySQL 8 plan comparison or representative rows-examined runtime evidence.
- Duplicate-index cleanup remains pending isolated migration and write-cost verification.
- Redis opportunities remain deferred to Phase 5.
- POS initialization and offline opportunities remain deferred to Phase 6.
- Server configuration opportunities remain deferred to Phase 7.

## J. Final file scope

- Existing user changes were preserved.
- No unauthorized database modification, financial logic change, permission weakening, Redis change, production modification, import/export change, or frontend asset change occurred.
- Temporary profiling code and the fresh disposable database directory were removed.
- No commit or push was performed.
- Final `git diff --check` is recorded in the handoff.

## Final status

**READY WITH LIMITATIONS**

Phase 4 produced a read-only schema, index, and execution-plan investigation. It did not retain an optimization because comparable authenticated measurements and required correctness verification were blocked. No improvement is claimed without evidence.
