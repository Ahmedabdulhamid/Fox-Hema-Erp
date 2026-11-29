# Shared infrastructure performance fix - Phase B1

## Result

The blank Filament shell fell from **304 to 61 queries** (79.9% fewer), navigation-tagged queries from **287 to 52** (81.9% fewer), and exact repeats from **245 to 2**. Suppliers fell from **1,193 to 74 queries** (93.8% fewer). These are measured query reductions; request duration did not improve on every target.

The changes address shared authorization inputs used by navigation, global search, policies and resource actions. All existing policies, Gate callbacks, module restrictions and branch checks remain in place. This phase introduces no persistent permission cache, Redis, schema changes, dependency changes, financial posting changes, or individual resource-table optimizations. Nothing was committed, pushed or deployed. Preexisting unrelated working-tree changes are excluded from this report.

`AGENTS.md` and `GLOBAL_PERFORMANCE_AUDIT.md` were read before editing. `.ai/rules` is absent. The referenced testing-best-practices skill was unavailable in the installed skills; existing isolated PHPUnit conventions were followed.

## Root causes and implementation

The audit's actual SQL and call stacks show this repeated path:

`NavigationManager::mountNavigation()` -> resource navigation registration -> `canViewAny()` -> Gate -> the AccessManagement Gate-before callback -> `ModuleAccess::deniesPermission()` -> schema/inactive-module reads. The policy then calls its module access helper -> `ModuleAccess::authorize()` -> module activation, permission membership, another inactive-module lookup, and `User::isGlobalSuperAdmin()`. Row URLs and composed action policies multiply this work. Global search and the topbar also evaluate resource access.

The same six SQL families were reproduced before editing:

| SQL family | Shell before | Shell final | Actual source |
| --- | ---: | ---: | --- |
| Global role assignment exists | 75 | 2 | `AccessManagement/Models/User.php::isGlobalSuperAdmin()` |
| modules_permissions schema existence | 65 | 1 | `AccessManagement/Services/ModuleAccess.php::deniesPermission()` |
| Inactive-module permission join | 65 | 23 | `ModuleAccess::deniesPermission()` |
| Module code + active flag | 32 | 7 | `ModuleAccess::isActive()` |
| Active user exists, including soft-delete scope | 31 | 1 | Eight shared module access services |
| Module-to-permission membership | 31 | 22 | `ModuleAccess::authorize()` |

Distinct inputs remain separate. Two global-administrator queries remain because the permission team changes from NULL to the selected branch during middleware initialization; the key deliberately includes the team. The other exact shell repeat is active-location validation, which remains fresh.

### SQL fingerprints

The following exact templates come from the pre-change shell trace. Exact duplication means the same template **and bound-value hash**; raw bindings are not exported.

```sql
select exists(select * from `model_has_roles` as `assignments` inner join `roles` as `roles` on `roles`.`id` = `assignments`.`role_id` where `assignments`.`model_type` = ? and `assignments`.`model_id` = ? and `assignments`.`location_id` is null and `roles`.`location_id` is null and `roles`.`name` = ? and `roles`.`guard_name` = ?) as `exists`
```

```sql
select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'modules_permissions' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
```

```sql
select exists(select * from `modules_permissions` inner join `modules` on `modules`.`id` = `modules_permissions`.`module_id` inner join `permissions` on `permissions`.`id` = `modules_permissions`.`permission_id` where `permissions`.`guard_name` = ? and `permissions`.`name` = ? and `modules`.`is_active` = ?) as `exists`
```

```sql
select exists(select * from `modules` where `code` = ? and `is_active` = ?) as `exists`
```

```sql
select exists(select * from `users` where `users`.`id` = ? and `is_active` = ? and `users`.`deleted_at` is null) as `exists`
```

```sql
select exists(select * from `modules` where `code` = ? and exists (select * from `permissions` inner join `modules_permissions` on `permissions`.`id` = `modules_permissions`.`permission_id` where `modules`.`id` = `modules_permissions`.`module_id` and `permissions`.`name` = ? and `guard_name` = ?)) as `exists`
```

Baseline traces include the original application/vendor source line numbers; final traces include the new resolver frames. For example, the global administrator query originates at baseline `User.php:213`; navigation's Gate-before path reaches `ModuleAccess::deniesPermission()`, and resource policies reach the same method again through module helpers. The original audit documents the complete shared stack and row-action amplification. Full B1 traces remain in `storage/framework/testing/performance-audit/b1-before-*.json` and `b1-after-*.json`.

### Scope and invalidation

`RequestAuthorizationFacts` stores boolean database facts on the current HTTP request's attributes. It has no singleton or static cache array. It never memoizes a final policy/Gate decision, branch membership or record eligibility. Keys include exact inputs, actor identity where applicable, permission team, database name and PDO identity. SQL predicates remain unchanged, including guard, NULL-location, soft-delete and collation semantics.

`BeginAuthorizationRequest` creates a fresh scope and removes it in `finally`, including exception paths. It is attached both to the web group and explicitly to the Filament panel middleware stack, which does not inherit that group. Livewire update requests receive the web scope. Tracked user objects have loaded roles/permissions cleared on invalidation and completion, preventing this mechanism from carrying those relations between reused requests.

Laravel connection write events conservatively invalidate facts, covering ORM, query-builder, pivot and raw SQL writes. Transaction begin/commit/rollback also invalidate them. Authorization reads in transactions nested after the HTTP entry boundary bypass memoization, preserving fresh transactional service reads. The ambient profiler/test transaction is treated as the entry boundary. Outside HTTP scope, including CLI workers/jobs, every resolver executes afresh. Direct PDO writes bypass Laravel events and must not be used to mutate authorization within a scoped request; none were introduced. Changes made concurrently elsewhere become visible at the next request, rather than promising cross-process mid-request invalidation.

`ModuleRegistry::register()` was inspected and deliberately left unchanged: explicit setup/registration is outside the measured render path. Activation lookups are optimized at their actual shared consumer, `ModuleAccess`. Registry mutations invalidate facts through the write listener. No persistent registry cache was added.

### Exact files changed by this phase

1. `app/Modules/AccessManagement/Services/RequestAuthorizationFacts.php` -> new request-local fact storage, invalidation and actor cleanup.
2. `app/Http/Middleware/BeginAuthorizationRequest.php` -> new HTTP lifetime boundary.
3. `bootstrap/app.php` -> web scope registration.
4. `app/Providers/Filament/AdminPanelProvider.php` -> panel scope registration.
5. `app/Modules/AccessManagement/Providers/AccessManagementServiceProvider.php` -> write/transaction invalidation listeners; existing Gate guard preserved.
6. `app/Modules/AccessManagement/Services/ModuleAccess.php` -> reuse schema, activation and permission-mapping facts.
7. `app/Modules/AccessManagement/Models/User.php` -> reuse global administrator assignment lookup.
8. `app/Modules/Products/Services/ProductsAccess.php` -> shared active actor fact.
9. `app/Modules/Inventory/Services/InventoryAccess.php` -> shared active actor fact.
10. `app/Modules/Purchasing/Services/PurchasingAccess.php` -> shared active actor fact.
11. `app/Modules/Purchasing/Services/VendorPaymentAccess.php` -> shared active actor fact.
12. `app/Modules/Sales/Services/SalesAccess.php` -> shared active actor fact.
13. `app/Modules/Taxes/Services/DefinitionAccess.php` -> shared active actor fact for Taxes/Discounts.
14. `app/Modules/Payments/Services/PaymentsAccess.php` -> shared active actor fact.
15. `app/Modules/Treasury/Services/TreasuryAccess.php` -> shared active actor fact.
16. `tests/Feature/SharedAuthorizationPerformanceTest.php` -> authorization, mutation and request-lifetime regressions.
17. `SHARED_INFRASTRUCTURE_PERFORMANCE_FIX.md` -> this requested report.

Some touched helpers were already untracked from earlier work; only their narrow shared-actor edits belong to this phase. Other preexisting modifications, including ModuleRegistry and module UI work, are not claimed here.

## Benchmark method and results

Reused the audit's read-only harness against the real MariaDB 10.4.32 database: existing actor 1 / branch 2, READ ONLY transaction plus SQL write guard, no login events, array sessions/cache transport, disabled Debugbar and source-stack capture. No records/grants were fabricated. Versions were confirmed: PHP 8.5, Laravel 13.35.0, Filament 5.10.1, Livewire 4.4.7, Spatie Permission 8.3.0.

Captured all 27 targets before production edits and after each optimization:

- **Stage 1:** HTTP scope/invalidation and ModuleAccess fact reuse.
- **Final / stage 2:** global administrator and active actor reuse across shared helpers.

GET requests use fresh PHP processes. Livewire targets first open the page and then measure only its signed `$refresh` POST; initial GET and refresh are separate rows. The Treasury CLI proxy intentionally has no HTTP scope. Actor lookup/framework bootstrap are excluded, matching the audit. The blank route exists only inside the harness, not the application web routes.

Each cell below is **queries / exact duplicate executions / SQL ms / request ms**. All HTTP targets returned 200 at all stages. The Treasury proxy has no HTTP status. These are single-pass instrumented diagnostics, not medians, production latency or p95.

| Target and request mode | Before | Stage 1 | Final |
| --- | ---: | ---: | ---: |
| allocation-create (get) | 677 / 605 / 322.91 / 805.63 | 348 / 276 / 274.64 / 854.21 | 88 / 16 / 77.98 / 582.34 |
| brands-index (get) | 575 / 501 / 257.15 / 686.52 | 275 / 201 / 218.43 / 589.75 | 76 / 2 / 57.88 / 530.30 |
| brands-refresh (livewire) | 277 / 253 / 146.15 / 289.28 | 122 / 98 / 107.49 / 262.11 | 26 / 2 / 18.64 / 82.79 |
| categories-edit (get) | 567 / 491 / 281.49 / 667.16 | 285 / 209 / 230.72 / 613.50 | 86 / 10 / 73.09 / 502.08 |
| discount-create (get) | 329 / 267 / 195.58 / 531.23 | 176 / 114 / 153.35 / 653.13 | 64 / 2 / 52.76 / 365.14 |
| discount-index (get) | 346 / 283 / 212.18 / 584.86 | 183 / 120 / 157.99 / 826.16 | 65 / 2 / 57.80 / 445.88 |
| inventory-overview (get) | 574 / 495 / 446.11 / 932.81 | 306 / 227 / 513.36 / 1007.50 | 93 / 14 / 435.66 / 891.08 |
| inventory-refresh (livewire) | 269 / 237 / 331.92 / 473.65 | 153 / 121 / 304.58 / 437.57 | 46 / 14 / 218.66 / 301.44 |
| invoice-create (get) | 341 / 275 / 162.81 / 506.67 | 184 / 118 / 129.39 / 473.25 | 68 / 2 / 68.37 / 491.46 |
| invoices-index (get) | 715 / 631 / 376.81 / 906.20 | 349 / 265 / 251.84 / 763.04 | 119 / 35 / 100.44 / 798.21 |
| invoices-refresh (livewire) | 417 / 383 / 214.63 / 483.97 | 196 / 162 / 136.13 / 288.40 | 69 / 35 / 49.83 / 192.29 |
| module-edit (get) | 315 / 253 / 170.09 / 492.63 | 171 / 109 / 115.42 / 475.80 | 64 / 2 / 53.07 / 394.16 |
| modules-index (get) | 479 / 416 / 211.54 / 733.60 | 239 / 176 / 203.03 / 732.31 | 65 / 2 / 50.72 / 508.73 |
| po-create (get) | 505 / 425 / 233.98 / 675.40 | 268 / 189 / 202.79 / 715.79 | 89 / 10 / 158.52 / 888.07 |
| product-create (get) | 631 / 539 / 303.33 / 765.69 | 334 / 242 / 263.80 / 694.88 | 102 / 10 / 83.09 / 576.08 |
| product-edit (get) | 948 / 848 / 373.87 / 925.37 | 475 / 375 / 356.95 / 906.85 | 132 / 32 / 102.08 / 614.63 |
| sales-order-edit (get) | 656 / 541 / 356.79 / 910.55 | 366 / 251 / 301.86 / 998.84 | 153 / 38 / 159.70 / 852.73 |
| shell (get) | 304 / 245 / 116.46 / 537.10 | 164 / 105 / 142.29 / 516.33 | 61 / 2 / 71.69 / 682.80 |
| stock-index (get) | 450 / 372 / 425.48 / 875.14 | 244 / 166 / 222.80 / 629.51 | 83 / 5 / 102.81 / 636.97 |
| supplier-edit (get) | 396 / 329 / 204.39 / 554.58 | 205 / 138 / 162.27 / 508.37 | 69 / 2 / 63.25 / 416.69 |
| supplier-index (get) | 1193 / 1121 / 572.52 / 1238.54 | 498 / 426 / 370.71 / 1012.25 | 74 / 2 / 58.71 / 509.24 |
| tax-create (get) | 329 / 267 / 193.66 / 555.69 | 176 / 114 / 143.48 / 591.52 | 64 / 2 / 52.32 / 391.29 |
| tax-index (get) | 618 / 439 / 783.56 / 1280.74 | 366 / 187 / 1019.84 / 1516.66 | 194 / 15 / 1185.51 / 1918.68 |
| treasury (service) | 118 / 94 / 64.30 / 115.36 | 118 / 94 / 113.55 / 219.14 | 118 / 94 / 73.49 / 125.90 |
| user-create (get) | 333 / 264 / 199.90 / 693.08 | 184 / 115 / 161.62 / 728.17 | 71 / 2 / 67.15 / 693.72 |
| vendor-payment-create (get) | 365 / 295 / 229.50 / 607.88 | 199 / 129 / 168.33 / 502.80 | 73 / 3 / 53.89 / 497.55 |
| vendor-payments-index (get) | 405 / 342 / 162.33 / 499.05 | 210 / 147 / 182.06 / 540.26 | 65 / 2 / 50.58 / 387.18 |

Shell navigation queries: **287 -> 151 -> 52**. Shell exact repeats: **245 -> 105 -> 2**. Final confirmation after lifecycle cleanup reproduced shell 61, Brands GET 76, and Brands refresh 26 queries.

Timings varied materially with host contention and stack-collection overhead. Even the main pass shows shell request time 537.10 -> 682.80 ms, Taxes 1,280.74 -> 1,918.68 ms, and PO create 675.40 -> 888.07 ms despite query reductions. A concurrent-test confirmation recorded shell SQL 838.87 ms / request 2,509 ms with the same 61 queries. No universal latency improvement is claimed; stable idle-host profiling is still needed.

### Coverage of every active module

| Active module | B1 representative surfaces, before -> final queries | Coverage limits |
| --- | --- | --- |
| AccessManagement | Modules list 479 -> 65; Module edit 315 -> 64; User create 333 -> 71 | Existing grants only for benchmarks. |
| Products | Brands list 575 -> 76; Product create 631 -> 102; Product edit 948 -> 132; Category edit 567 -> 86 | Brands refresh 277 -> 26. |
| Inventory | Overview 574 -> 93; Stock Balances 450 -> 83; Allocation create 677 -> 88 | Overview refresh 269 -> 46. Existing allocation is not editable. |
| Inventory Costing | Embedded Category edit 567 -> 86 and Product forms | No standalone route; overlaps Products. |
| Purchasing | Suppliers list 1,193 -> 74; Supplier edit 396 -> 69; PO create 505 -> 89; Vendor Payments list 405 -> 65; create 365 -> 73 | No draft PO/bill available for edit; Supplier edit provides edit coverage. |
| Sales | Invoices list 715 -> 119; Invoice create 341 -> 68; draft Order edit 656 -> 153 | Invoice refresh 417 -> 69. |
| Taxes | Tax list 618 -> 194; create 329 -> 64 | Significant reference/schema inspection remains. |
| Discounts | Discount list 346 -> 65; create 329 -> 64 | No existing discount to edit. |
| Payments | Embedded Vendor Payments list 405 -> 65; create 365 -> 73 | No standalone resource or payment methods in dataset. |
| Treasury | CLI account/balance/history proxy 118 -> 118; embedded Vendor Payment create 365 -> 73 | CLI deliberately fresh; no standalone resource or financial posting benchmark. |
| POS | No registered module resource or page route | Page benchmarks N/A; shared registry/access paths inspected. |
| Stock Transfers | No registered module resource or page route | Page benchmarks N/A; no UI fabricated. |

The existing ordinary actor still receives Brands 403 (29 final queries). The audit's 80-query denial is historical corroboration, not a newly captured B1 ordinary-user baseline. Authorized normal users are exercised in isolated tests instead of modifying real grants.

Artifacts: `storage/framework/testing/performance-audit/b1-targets.json`, `b1-comparison.json`, `b1-before-*`, `b1-stage1-*`, and `b1-after-*`. This is ignored diagnostic storage. Reproduce a target with `php storage/framework/testing/performance-audit.php get /admin/brands b1-recheck-brands`; use `livewire` instead of `get` for refresh. The complete target paths/modes are the `value` arrays in `b1-targets.json`.

## Authorization regression results

Tests used existing isolated MySQL on loopback port 33316 with disposable safety-prefixed schemas, separate from the real MariaDB benchmark database. Their normal isolated migration/setup cleanup did not target the development schema.

| Check | Result |
| --- | --- |
| AccessManagement, ModulesPermissions, access-scope UI, ERP setup, location/user management and first 12 new regression cases | **114 passed, 833 assertions** |
| Treasury suite | **62 passed, 340 assertions** |
| Inventory Pages and NavbarLocationScope, correct inventory workspace configuration | **11 passed, 123 assertions** |
| Products, Taxes/Discounts, Payments, Vendor Payments, Treasury Settlement, Sales Confirmation | **168 passed of 169; 1 fixture error; 1,364 assertions** |
| Actual Filament GET, signed Livewire refresh, revoke permission, denied refresh/GET | **1 passed, 8 assertions** |

The module group is not entirely green: `ProductsManagementTest::test_each_business_reference_blocks_identity_changes_and_deletion` with `sales_return_items` fails while creating its factory graph, before reaching the authorization behavior under test. Its stack is unchanged `SalesDeliveryItemFactory.php:21` -> `SalesDelivery.php:44`, where the financial guard rejects delivery identity/status changes. Neither file was modified; that guard was not weakened.

An earlier mixed Purchasing/Sales/Inventory run had 42 passes, one skip and 11 inventory schema-prefix guard errors caused by the wrong test configuration. All 11 inventory tests subsequently passed with `phpunit.inventory-workspace.xml`; the guard remained intact. Counts from overlapping runs should not be added as unique tests.

New tests cover: repeated SQL facts while Gate/policies still run; normal and global administrator users; branch-local roles named super_admin; inactive/unmapped modules; activation/mapping writes; role/direct permission grant and revocation; actor/membership changes; Treasury view-all versus operate-all; reused application/user/request lifetimes; exceptions; nested transaction/rollback freshness; no CLI reuse; SQL collation semantics; and real panel/Livewire denial after revocation.

For the HTTP revocation test the original branch team is explicitly selected before revoking its permission: existing middleware clears that team after each request. Livewire per-request state is flushed between simulated HTTP update requests in the reused PHPUnit application.

Final rerun of `SharedAuthorizationPerformanceTest` after formatting: **13 passed, 86 assertions**. This overlaps the 12 cases in the AccessManagement group and includes the actual panel/Livewire case. Required `php vendor/bin/pint --dirty --format agent` completed successfully.

## Remaining hotspots and next phase

1. **Global architecture:** shell still has 23 different inactive-permission inputs and 22 module-permission membership inputs. Next investigate request-local batched module metadata while preserving guard, collation and multi-module deny semantics. Final policy decisions must keep running.
2. **Filament/Livewire rendering:** component rendering and composed policy/action evaluation remain. Lower SQL counts do not prove lower CPU/render duration. Profile stable idle-host wall/CPU time and lazy child requests before further changes.
3. **Module reference/schema checks:** Taxes remains 194 queries, including repeated information_schema column reads across reference tables. Product edit remains 132, including eight existence checks each for taxes, product_taxes, discounts and discount_products. Investigate shared reference/schema inspection in a separate phase.
4. **Branch/document duplication:** Invoices remains 119 queries, including 33 location-type existence reads and repeated document-number reads; its refresh remains 69. Future batching must preserve fresh membership and operation restrictions.
5. **Inventory read assembly:** Overview remains 93 queries / 435.66 SQL ms; refresh 46 / 218.66 SQL ms in the main pass. It includes five sales_delivery_items existence checks, five inventory_cost_states column probes and repeated product loads. Trace those paths before touching costing/inventory logic.
6. **Database/indexing:** no missing index was established as the cause of remaining duration. Keep schema unchanged here; obtain stable timings and EXPLAIN remaining expensive business SELECTs on representative data before proposing indexes.

Prioritize the remaining shared module metadata and rendering profile, then shared reference inspection and branch reads. Persistent permission caching is unnecessary for the measured improvements in this phase.
