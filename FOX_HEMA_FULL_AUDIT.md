# Fox & Hema POS — Full Project Audit

Audit date: 27 October 2026 (Africa/Cairo). The initial audit made no production fixes. The subsequently authorized Phase 1 implements FH-06, FH-01, and FH-02; Phase 2 implements FH-03, FH-04, and FH-05; Phase 3 implements only FH-07 and FH-08. No development database modification/reset, commit, push, deployment, dependency change, or permission change was performed.

**Current status: FH-01 through FH-08 fixed and verified. FH-09 remains outside scope.** The original reproductions and execution ledger below remain historical audit evidence. See the Phase 1, Phase 2, and Phase 3 verification addenda for current engine-specific results.

## 1. Executive summary

The application has substantial financial safeguards: explicit module permissions, location checks in business services, atomic posting, retry fingerprints, inventory reservations, exact decimal arithmetic, and database protection of Treasury history. Phase 1 now verifies fresh and partial-schema migrations on native MySQL 8.0.43 and MariaDB 10.4.32. The two affected migrations use explicitly validated numbering predicates; engine-generated metadata is never executed as SQL. Invoice summaries now reload the persisted invoice before authorization and financial calculation.

Initial confirmed findings: **0 Critical, 1 High, 7 Medium, 1 Low**. Phase 1 closes the High migration defect (FH-06) and two Medium invoice-read defects (FH-01/FH-02). Phase 2 closes three Medium reporting/query defects (FH-03/FH-04/FH-05). Phase 3 closes the Medium default-runner defect (FH-07) and Low concurrency-fixture defect (FH-08); **1 Medium finding (FH-09) remains outside scope**. The original ownership test demonstrated a direct PHP service boundary weakness; **an exploitable HTTP/Livewire path was not demonstrated**. Do not describe it as a proven external cross-branch breach. The dependency advisory likewise does not establish an exploitable application path.

The remaining audit priority is the dependency advisory. Phase 2 corrects reporting and query growth; Phase 3 provides a supported disposable default test connection and scopes concurrency assertions to their own financial entities, preserving earlier safeguards.

This is a broad architecture and selected adversarial workflow audit, not certification of every file, role assignment, browser interaction, or possible interleaving. Findings below distinguish executed tests, static evidence, intentional behavior, and untested areas.

### Architecture discovered

Verified versions: PHP 8.5; Laravel 13.35.0; Filament 5.10.1; Livewire 4.4.7; Spatie Permission 8.3.0; PHPUnit 12.5.38; Pint 1.32.1; Brick Math 1.0.0. Composer direct dependency versions and Boost application metadata were inspected. JS package declarations include Tailwind 4 and Vite 8; no frontend API changes were made.

The application implements modular code under `app/Modules`, registered by `ModuleDiscovery`, `ModuleRegistry`, and a dependency-ordered `ModuleMigrator`. Composer also declares a `Modules/` namespace; the audited application code uses `App\Modules`. There is one discovered Filament panel, `admin`, registered by `app/Providers/Filament/AdminPanelProvider.php`, with 35 resource classes.

| Module | Responsibility and surfaces inspected | Critical dependencies |
| --- | --- | --- |
| AccessManagement | Users, roles, permissions, locations, sessions, authentication events, module activation; 7 resources; login/profile/dashboard; location switching | Spatie teams use `location_id`; global Super Admin is an explicit null-location role assignment |
| Products | Shared catalog, brands, categories, sizes, colors; 5 resources; variant relation manager and valuation Livewire panel | Pricing resolver, product references, taxes/discounts, inventory/costing visibility |
| Inventory | Stock balances/movements, size allocations, quarantine; 4 resources; overview/product pages and allocation component | Atomic `InventoryPostingService`, explicit actor location, posting command fingerprints |
| InventoryCosting | FIFO, AVCO, Standard Cost, receipt/issue/return valuation and estimated profitability | Physical/location cost-state agreement; exact FIFO residual evidence; effective standard revisions |
| Purchasing | Suppliers, purchase orders, receipts, vendor bills/payments; 5 resources; supplier finance/history | Receipt valuation, supplier allocations, Payments method governance, Treasury funding |
| Sales | Orders, deliveries, invoices, returns, credit notes; 5 resources; profitability; invoice/credit PDFs | Reservations, issue/return costing, delivery/invoice matching, customer payment/refund orchestration |
| Payments | Methods, customers, receipts, allocations, refunds; 5 resources; customer history | Sales invoice ownership and credits; original receipt; Treasury receipt/disbursement links |
| Treasury | Accounts and operations; 2 resources; dashboard/history | Append-only ledger, explicit location/central ownership, separate all-location view/operate permissions |
| Taxes / Discounts | One resource each; definition managers, applicability windows, product assignment, historical references | Commercial line calculator and document pricing snapshots |
| StockTransfer | Transfer, shipment, receipt models/factories/migrations and persistence tests | Composite parent FKs and positive quantity checks; no implemented transfer service/panel discovered |
| POS | Device/session/transaction/tender/cash movement models and persistence infrastructure | No operational POS panel or sale/sync posting endpoint discovered |

Core workflow map:

```text
Purchase order -> receipt -> stock movement + receipt valuation -> receipt-matched vendor bill
Supplier payment -> Treasury disbursement -> bill allocations / supplier advance
Sales order -> confirmation + reservation -> delivery + stock issue/COGS -> invoice
Invoice payment -> receipt + allocation + Treasury receipt
Return approval -> quantity claim -> posted disposition + costing -> credit -> bounded refund
```

`routes/web.php` and `php artisan route:list --except-vendor --no-interaction` were inspected. Document/PDF and barcode routes use authentication/account-security middleware; PDF controllers initialize location context. No application REST API or implemented POS sync route was discovered. Financial resource global search is explicitly disabled in inspected Sales, customer-payment, and vendor-payment resources. No export actions were discovered in the application search. User bulk delete/restore actions request individual authorization. These observations do not certify extensions that are not in this tree.

Application providers register model policies and customer/payment/Treasury observers. `RequestAuthorizationFacts` caches facts within request and transaction context, and provider listeners invalidate facts after writes and transaction boundaries. Account security, location permission context, and module checks are registered as persistent Livewire middleware. No application `*Job.php` implementation or scheduled financial/stock job was discovered; `routes/console.php` contains the example inspire command. Product image cleanup uses after-commit/rollback callbacks. Console/system stock posting has a configured actor allowlist and checks console execution and active Inventory.

## 2. Branch security matrix

The seeder creates `cashier` and `stock_manager` role records per existing location, without assigning business permissions in that seeder. Global `super_admin` is separately provisioned. Central Administration, Branch Manager, Warehouse Staff, and Purchasing Staff are **test permission profiles**, not claims about deployed role names or permission grants. All new users, branch records, warehouse records, and assignments were created only in disposable schemas.

New fixture matrix: `tests/Feature/FoxHemaAuditTest.php`, `test_explicit_permission_profiles_cannot_cross_locations` plus `test_global_super_admin_has_explicit_cross_branch_scope`.

| Tested profile | Own active scope | Other branch sales / inventory / purchasing | Central Treasury | Posting rights |
| --- | --- | --- | --- | --- |
| Super Admin | Both branches; explicit global role | Authorized by global scope, subject to module activation | Authorized | Existing module/lifecycle checks still apply |
| Branch Manager | Explicit Sales view, Inventory balances, Purchasing order view, Treasury view in Branch 1 | Denied | Denied | No posting permission is implied by these view grants |
| Branch Cashier | Sales order view in Branch 1 | Denied | Denied | Administrative and finance rights not granted by fixture |
| Warehouse Staff | Inventory balances at the central warehouse | Denied | Denied | No sale or purchasing access from inventory permission alone |
| Purchasing Staff | Purchase order view at the central warehouse | Denied | Denied | No Treasury access from purchasing permission alone |
| Central Administration | Treasury view + explicit view-all permission from its assigned active scope | Denied in modules lacking corresponding grants | Read allowed; POST denied | Read-all does not grant operate-all |

Other evidence includes existing authorization tests for direct URLs, foreign account IDs, payment/receipt selection, permission revocation, inactive actors/modules, and late posting retries. The final execution ledger records which of these completed. Ordinary business service checks use both active permission scope and location membership. Treasury and payment all-location visibility are separately guarded; Sales/Purchasing writes remain location-bound for ordinary users.

**Intentional convention requiring business confirmation:** `UserLocationManager::canManage()` permits a manager with user-update authority in the current scope to attach/detach an employee at another location assigned to the manager. It does not require `users.update` in the destination scope. Existing `UserLocationRelationManagersTest::test_scoped_manager_can_manage_owned_locations_and_preserve_other_assignments` explicitly expects this. A new characterization test preserves that behavior. Decide whether membership alone should convey this delegation authority; this is not counted as a confirmed security bug.

## 3. Confirmed findings

The five original expected-behavior regressions have group `audit-defect`. All five now pass after the approved Phase 1 and Phase 2 fixes. Reproductions and original actual results below describe the pre-fix audit baseline, not changes to development data.

### FH-01 — Financial read authorizes a supplied model's location, not persisted invoice ownership

**Phase 1: fixed and verified.** The supplied model supplies only its primary key. A new authoritative query uses the configured Sales invoice connection, retains the optional posting lock, and authorizes both Payments and Sales against persisted ownership before financial aggregates are read.

- **Severity / class:** Medium; service-layer authorization weakness. External exploitability unproven.
- **Module / evidence:** `app/Modules/Payments/Services/CustomerFinancials.php:32` (authorization at lines 34–35; related aggregate reads at 36–37).
- **Reproduction:** Use a Branch 1 actor without Branch 2 invoice-view authority. Load a Branch 2 invoice, change only the in-memory `location_id` to Branch 1, and call `CustomerFinancials::invoice($actor, $invoice)`. The regression first confirms the actor cannot view the real Branch 2 location.
- **Expected:** Re-fetch by identity, authorize the stored branch, and deny with 403.
- **Actual:** The call returns financial information without denial; no exception is thrown. Aggregates use the foreign invoice ID while authorization uses the changed location attribute.
- **Impact:** A caller that reconstructs or mutates a model before this read can defeat the service's ownership boundary. Current normal route binding was not shown to provide that capability. No financial mutation is demonstrated.
- **Root cause:** Authorization and financial reads use different authorities: object attributes versus persisted related records. `available()` has the same trust pattern and needs review, but was not separately reproduced.
- **Smallest proposed fix:** Reload invoice identity from the default connection before checking location and calculating totals; use a locked current read when requested by an enclosing transaction. Apply the same principle to other financial read entry points after focused tests. Do not weaken Sales/Payments checks.
- **Regression:** `FoxHemaAuditTest::test_fh01_financial_read_checks_persisted_invoice_ownership`.

### FH-02 — Invoice balance trusts altered/stale in-memory totals

**Phase 1: fixed and verified.** The reloaded invoice header supplies the total; posted non-cancelled credits and active allocations from posted payments remain database queries. Exact decimal arithmetic and existing posting locks are preserved. Tests include a stored total of 100, credit of 20, and payment of 40 while the supplied model claims 999: outstanding remains 40.

- **Severity / class:** Medium; confirmed financial presentation bug, related to FH-01.
- **Module / evidence:** `app/Modules/Payments/Services/CustomerFinancials.php:32` and calculation at line 38.
- **Reproduction:** Persist a posted EGP 100 invoice in the actor's branch; change its in-memory `total_amount` to 999 without saving; request its financial summary.
- **Expected / actual:** Outstanding should remain `100.0000`; actual is `999.0000`.
- **Impact:** Stale or modified model instances can produce incorrect outstanding/payment-status summaries while allocations and credits are read from current database records. This is a read defect; no overpayment was demonstrated through locked posting services.
- **Root cause / proposed fix:** Read authoritative invoice header and related evidence together, as in FH-01. Consider a consistent read transaction for multi-query customer summaries. Preserve exact decimal arithmetic.
- **Regression:** `FoxHemaAuditTest::test_fh02_invoice_financial_read_uses_stored_amounts`.

### FH-03 — All-customer history offers invoice/credit filters but excludes those events

**Phase 2: fixed and verified.** Linked invoice and credit events now participate for all authorized customers. The query intersects Payments customer scope with the existing Sales invoice scope and matches document/customer branches. Payments view-all does not grant Sales access. Customer statements still use this service through a registered, navigation-hidden page; no Payments page was reactivated. See the Phase 2 addendum for authorization and dependency evidence.

- **Severity / class:** Medium; confirmed reporting/workflow bug.
- **Module / evidence:** `app/Modules/Payments/Services/CustomerFinancials.php:89`; `app/Modules/Payments/Resources/views/history.blade.php` type selector includes invoice and credit regardless of customer selection.
- **Reproduction:** Link one posted invoice to an authorized customer. Query history with kind `invoice`: selecting that customer returns one row; leaving customer unset returns zero rows.
- **Expected:** Invoice events remain discoverable when selecting all authorized customers, or unavailable filter choices are not offered.
- **Actual / impact:** An available filter silently hides real linked invoices. The same conditional excludes credit events; the invoice case is the executed regression.
- **Root cause:** Invoice/credit union branches are added only when `customerId !== null`, while the UI exposes these event kinds globally.
- **Smallest proposed fix:** Include appropriately scoped invoice/credit events for the all-customer report, with the necessary Sales permissions, or explicitly restrict those filters to statements. Do not expand visibility merely because Payments view-all exists.
- **Regression:** `FoxHemaAuditTest::test_fh03_all_customer_history_can_filter_linked_invoices`.

### FH-04 — FIFO panel recomputes nominal value instead of exact residual value

**Phase 2: fixed and verified.** Both the aggregate and individual layer rows use `FifoLayerValue::remaining()`. The confirmed residual reports `49.6667` and reconciles; legacy layers retain nominal multiplication with four-decimal HalfUp rounding. Invalid stored residuals raise validation errors. Posting, consumption, layer ordering, stock balances, and costing primitives were not changed.

- **Severity / class:** Medium; confirmed valuation display/reconciliation bug.
- **Module / evidence:** `app/Modules/Products/Services/VariantInventoryValuation.php:85` and comparison at line 108; authoritative residual calculation is `app/Modules/InventoryCosting/Services/FifoLayerValue.php`.
- **Reproduction:** Exact layer: original quantity 300, initial value 100.0000, nominal six-decimal unit cost 0.333333, remaining quantity 149, exact remaining value 49.6667. Match physical and cost-state quantity/value to that residual. The primitive validates the residual as `49.6667`.
- **Expected / actual:** Panel reports reconciled FIFO. Actual aggregate is `49.6666`, setting `fifo_mismatch=true`.
- **Impact:** Valid exact layers appear corrupted and displayed carrying value differs from the valuation primitive. No posting corruption was demonstrated.
- **Root cause:** `SUM(ROUND(remaining_qty * unit_cost, 4))` discards exact `initial_value`/`remaining_value` semantics.
- **Smallest proposed fix:** Use validated exact residual values for exact layers and the existing legacy calculation only for legacy layers. Keep invalid residual evidence visible rather than silently accepting it. Align displayed FIFO chronology with `COALESCE(available_at, received_at)` after a separate ordering test.
- **Regression:** `FoxHemaAuditTest::test_fh04_fifo_panel_respects_exact_layer_residual_value`.

### FH-05 — Customer balance executes two SUM queries per linked posted invoice

**Phase 2: fixed and verified.** Customer summaries fetch eligible linked invoice headers once, authorize their distinct locations before aggregates, group posted/non-cancelled credits and active posted-payment allocations by invoice, and use the same BigDecimal balance calculation as individual invoice reads. Payment advances and unrecovered posted refunds are grouped by customer payment IDs as well. At 1/6/50 invoices, invoice aggregate queries are now 2/2/2, versus measured baseline 2/12/100. Individual posting reads retain persisted-header reloads and existing locks.

- **Severity / class:** Medium; measured N+1 reporting problem.
- **Module / evidence:** `app/Modules/Payments/Services/CustomerFinancials.php:46`, invoice loop at 51; per-invoice sums at 36–37.
- **Reproduction:** Link six posted EGP 100 invoices to one authorized customer; capture database queries only during `customer()` and count actual `SUM(` queries. Validate the resulting outstanding remains 600.0000.
- **Expected:** A bounded aggregate plan across eligible invoice IDs.
- **Actual:** Twelve invoice aggregate queries for six invoices; additional authorization, link, and payment queries are outside this count. See final test output for the measured assertion.
- **Impact:** Statement balance latency increases with customer history. No production-sized wall-clock performance claim is made.
- **Root cause:** Eager-loading invoice models does not eliminate credits/allocation queries inside `invoice()`.
- **Smallest proposed fix / expected benefit:** Group credits and active posted-payment allocations by invoice and combine with scoped invoice totals in bulk. This removes roughly `2 × invoice_count` aggregate round trips, replacing them with a bounded query set. Preserve customer/location checks, cancelled-credit rules, and advance/excess-allocation handling.
- **Regression:** `FoxHemaAuditTest::test_fh05_customer_balance_aggregates_do_not_grow_per_invoice` (query-budget assertion deliberately fails).

### FH-06 — Native MySQL financial-numbering migrations fail on CHECK metadata

**Phase 1: fixed and verified on MySQL 8.0.43 and MariaDB 10.4.32.** Both affected migrations delegate to `FinancialNumberingConstraints`. It recognizes only the known historical ownership grammar and whitelisted financial types, validates existing rows before DDL, preserves the union of supported existing types, and emits fixed predicates. Replacement uses one engine-compatible ALTER per CHECK; missing checks can be restored after an interrupted older migration. Unknown predicates/types or invalid rows fail closed without rewriting records. Existing customer-settlement schema repair and payment-method identity protections remain intact.

- **Severity / class:** High; confirmed migration/install/upgrade correctness defect.
- **Module / evidence:** `app/Modules/Treasury/Database/Migrations/2026_10_26_030528_repair_missing_phase_seven_customer_settlement_schema.php:233` and `:238`; `app/Modules/Treasury/Database/Migrations/2026_10_26_032802_add_payment_method_document_numbering.php:18` and `:28`.
- **Reproduction:** Run the existing disposable Treasury bootstrap against native MySQL 8.0.43 and execute a migration-backed feature test. Normal fresh migration fails in the repair migration. Run `CustomerSettlementSchemaRepairTest` on a separate fresh native schema: its alternate migration sequence exposes the payment-method migration failure independently.
- **Expected:** Existing constraints are widened safely, financial rows retained, and migrations complete on the project's stated database engine.
- **Actual:** SQLSTATE 42000 / MySQL 1064. Generated SQL contains metadata fragments such as `_utf8mb4\'TA\'` inside a newly assembled CHECK statement. The raw expression and substring checks do not behave like MariaDB metadata. Native runs did not reach business assertions.
- **Impact:** A clean native MySQL database cannot finish migrations. Upgrade/repair paths can also stop after earlier DDL has committed; this audit did not run an upgrade against development data or establish existing-data corruption.
- **Root cause:** Engine-rendered `CHECK_CLAUSE` text is treated as portable executable SQL, with literal substring detection that also misses encoded forms.
- **Smallest proposed fix:** Replace the known financial-numbering predicates with explicit, reviewed engine-compatible definitions after validating existing constraint shape and rows. Preserve the location/global exclusivity and complete allowed financial type set. Handle both migrations and idempotent retry without clearing sequences, dropping financial data, or removing checks. Test fresh and partial-schema paths on both engines before approval.
- **Regression evidence:** Existing `CustomerSettlementSchemaRepairTest::test_forward_repair_handles_missing_schema_partial_columns_and_preserves_financial_evidence` errors on native MySQL and passes on MariaDB; migration-backed `FoxHemaAuditTest` exposes the ordinary fresh path. Existing tests are sufficient to reproduce this; no production fix is included.

### FH-07 — Default SQLite test configuration cannot migrate the application

**Phase 3: fixed and verified.** The default PHPUnit configuration now uses the guarded disposable MySQL/MariaDB bootstrap. It generates a fresh schema, overrides inherited database settings, isolates cached configuration, and fails before application boot if the dedicated server is unavailable. `composer test` invokes PHPUnit directly without clearing application configuration. Production migrations and constraints remain unchanged. Local setup and commands are documented in the Phase 3 addendum.

- **Severity / class:** Medium; confirmed verification/configuration defect.
- **Evidence:** `phpunit.xml:26` selects SQLite and `:27` selects `:memory:`; `app/Modules/Purchasing/Database/Migrations/2026_10_04_000010_create_vendor_payment_allocations_table.php:47` issues `ALTER TABLE ... ADD CONSTRAINT ... CHECK` unconditionally. StockTransfer migrations contain further examples.
- **Reproduction:** Force APP_ENV=testing, SQLite `:memory:`, empty DB_URL, and a nonexistent test-only APP_CONFIG_CACHE; run AccessManagement, RetailSalesPayments, SalesRetailRefund, and SharedAuthorizationPerformance feature files with default configuration.
- **Expected / actual:** Isolated tests reach assertions. Actual: all 43 error during schema setup near `CONSTRAINT`, with zero assertions.
- **Impact:** The default test command cannot verify normal database-backed features; a failing setup must not be reported as a business regression or successful security coverage.
- **Root cause / proposed fix:** Align the documented/default feature runner with an explicitly isolated supported MySQL/MariaDB bootstrap, or deliberately support SQLite migrations and test semantic differences. Never fall back to the development database and never remove financial constraints to obtain green tests.
- **Regression reference:** Existing `AccessManagementTest` setup and the four-file command in the execution ledger; no extra script is necessary.

### FH-08 — Financial concurrency fixtures contaminate later test classes

**Phase 3: fixed and verified.** The original three-file failure was reproduced on MySQL: eight passes and a false payment-count failure (three shared rows versus one expected). The sales refund test now counts only its invoice/payment/credit/account, verifies winning refund replay identity, and snapshots earlier financial rows to ensure they remain unchanged. Combined runs pass on both engines without deleting financial fixtures or changing workers, posting services, locks, or ledger guards.

- **Severity / class:** Low; confirmed test isolation weakness, not duplicate business posting.
- **Evidence:** `tests/Feature/SalesRetailRefundConcurrencyTest.php:75` migrates a shared schema without clearing earlier classes' records; global count assertion at `:299` expects exactly one payment. The Treasury bootstrap creates one schema per PHPUnit process, not per class.
- **Reproduction:** Run `TreasuryConcurrencyTest`, `CustomerSettlementConcurrencyTest`, and `SalesRetailRefundConcurrencyTest` together using `phpunit.treasury.xml`. Eight tests pass; the final case observes three payment rows instead of one. Run the refund class alone in a fresh disposable schema: it passes all 18 assertions.
- **Expected / actual:** A class's invariant should hold regardless of unrelated earlier fixtures. Actual global counts include prior class records.
- **Impact:** False failure reports can be mistaken for duplicate payments and obscure concurrency findings.
- **Root cause / smallest proposed fix:** Use fresh class-level disposable schemas or scope assertions to the sale/payment under test. Do not delete append-only financial evidence to clean fixtures; do not weaken idempotency assertions.
- **Regression reference:** Existing three-file combined run and standalone refund concurrency run. No financial production change is recommended from this failure.

### FH-09 — Installed Livewire version is in a published authorization-advisory range

- **Severity / class:** Medium; confirmed affected dependency version; application exploitability not established.
- **Evidence:** `composer.lock:3398`, `livewire/livewire` version 4.4.7; `composer audit --locked --no-dev --format=json` reports PKSA-xhv3-nr94-h8db / GHSA-mhf7-xp6r-6qrc. The [maintainer advisory](https://github.com/livewire/livewire/security/advisories/GHSA-mhf7-xp6r-6qrc) identifies affected releases 4.3.0 through versions below 4.4.8, fixed in 4.4.8.
- **Reproduction / actual:** Run the read-only Composer audit against the current lockfile: one moderate Livewire advisory, nonzero exit. No package changes were made.
- **Expected / impact:** Use a patched version. The advisory concerns `#[Authorize]` model-parameter ordering and authorization timing for `#[Json]` methods. Search of application PHP and installed Filament found no use of these attributes, so an affected business action was not demonstrated. Authorization inside methods is outside the advisory's stated affected cases.
- **Root cause / proposed fix:** The lockfile predates the patch. After dependency-change approval, update to a compatible patched release and rerun authorization/Livewire tests and Composer audit. No upgrade is authorized by this audit alone.
- **Regression reference:** Composer advisory audit and attribute-use search; no artificial application exploit test was added.

## 4. Business logic scenarios and safeguards

The execution ledger below is authoritative for pass/fail status. Code-reviewed safeguards are listed separately from unexecuted operational features.

| Scenario | Evidence and expected business effect |
| --- | --- |
| Repeated customer invoice payment / changed retry / overpayment | `RetailSalesPaymentsTest`: original key replays once; changed payload or excess outstanding rolls back payment, allocation, and Treasury records |
| Foreign cashbox, inactive method, cash/card/bank mismatch | Customer/Vendor payment tests exercise service validation; source ownership is checked independently of purchase receiving location |
| Warehouse bill funded centrally | `VendorTreasurySettlementTest::test_central_administration_pays_a_warehouse_bill_from_the_central_cashbox_once`; explicit all-location operating rights are required |
| Supplier advance, partial payment, multiple allocations | `VendorPaymentsTest`: amount caps, separate immutable tranches, release/recovery, supplier/location consistency, exactly-once financial effects |
| Draft money / insufficient funds / duplicate source | `TreasuryFoundationTest`: drafts cannot fund withdrawals; source identity and request keys prevent duplicate ledger evidence |
| Same-account/internal transfer and rollback | Treasury validation rejects invalid account pairs and commits equal/opposite entries atomically; recovery is compensating evidence |
| Concurrent withdrawals / allocations / refunds | Treasury and customer concurrency workers use separate processes and start barriers; standalone retail refund test checks one competing refund wins and replay remains once-only |
| Final available stock / concurrent deductions / immutable movement | Inventory posting/concurrency coverage passed; stock invariant checks enforce nonnegative on-hand/reserved and consistent available quantities |
| Sales confirmation / reservation / repeated confirmation / cancellation | `SalesOrderConfirmationTest`; current stock is rechecked under locks, reservations aggregate repeated variants, cancellation preserves evidence |
| Delivery / invoice / return / credit | Targeted posting suites exercise quantities, matching, immutable snapshots, return claims and costing. Native JSON-specific paths remain blocked by FH-06 |
| Receive above ordered / duplicate posting | `PurchaseReceiptService` locks order/receipt evidence, caps aggregate received quantity, and posts stock plus valuation in one transaction; focused receipt tests selected |
| FIFO / AVCO / Standard Cost | Posting services reconcile physical and valued quantities, FIFO quantity/value totals, effective standard revisions, and method history; the FIFO panel has FH-04 independently of posting |
| Excess return/refund / insufficient refund cash | Return quantity claims and original credit/payment checks bound operations; insufficient funds rolls back allocation adjustments and Treasury/payment evidence |
| Price/tax/discount manipulation | Service calculators reject controlled totals/snapshots and unsupported calculation policies; draft inputs are validated server-side, and historical document snapshots remain authoritative |
| Duplicate SKU/barcode / referenced product changes | Variant identifier and catalog tests selected; reference checkers prevent destructive historical reclassification/deletion |
| Privilege escalation | AccessManagement tests cover unowned permission delegation, system role protection, self-escalation, scope switching, and inactive accounts; new profile tests exercise direct service checks |

**Business rules needing clarification, not confirmed defects:**

1. Sales normally settle immediately, but customer cash/credit/mixed terms and partial payments are intentionally implemented. Decide whether retail completion must require full immediate payment; do not retroactively classify permitted partial payment as a bug.
2. Supplier payments may be legitimate advances above current billed debt. Allocation is capped by bill/payment balances; an advance itself is not an overpayment defect.
3. Catalog, tax, discount, and supplier definitions are shared data. Branch permission scopes govern operations; shared definitions are not automatically branch-owned.
4. Destination membership management follows the explicit existing convention described in the security matrix. Decide whether it should require destination-scoped user administration.
5. Fixed/stackable discounts and fixed/included taxes exist as definitions, but `CommercialLineCalculator` deliberately rejects unsupported document calculations until a policy is agreed. This is an explicit supported-workflow limit.
6. StockTransfer and POS have persistence scaffolding but no completed operational workflow in the inspected tree. Partial transfer receipt persistence is not proof of stock conservation, shipping authorization, transit costing, or POS offline-sync idempotency. Those remain unimplemented/untested operational capabilities.

## 5. Database and financial integrity

Boost read-only schema inspection covered the complete table overview and detailed vendor-payment allocation/Treasury-entry constraints in the configured development schema. Only metadata was read; no development records were reset, seeded, or changed. Disposable tests independently migrated empty schemas.

Verified metadata safeguards:

- `vendor_payment_allocations`: positive amount CHECK; unique UUID, operation key and release key; composite `(vendor_payment_id, supplier_id)` and `(vendor_bill_id, supplier_id)` foreign keys with restrictive deletion; bill/payment lookup indexes.
- `treasury_entries`: unique `(operation_id, account_id)`, `(account_id, id)` ledger index, restrictive operation/account/location FKs; CHECK for positive EGP amounts and consistent central/location ownership; triggers reject UPDATE/DELETE and appending to posted operations.
- `stock_balances`: unique variant/location pair. Posting locks the pair and validates on-hand/reserved/available invariants rather than trusting submitted balances.
- `stock_movements`: unique idempotency identity and reversal linkage; posting payload evidence; compensating reversals rather than rewriting movements.
- Transfer persistence: composite shipment/transfer/item and receipt/shipment FKs, positive quantity checks and distinct source/destination locations. Aggregate shipped/received caps need an implemented operational service; they are not established by these row constraints alone.
- Money uses decimal columns (commonly 20,4); stock 18,4; valuation unit costs 18,6; services use BigDecimal. The nominal/exact FIFO distinction matters, as FH-04 demonstrates.
- Nullable lifecycle metadata permits legacy records; inspected financial services fail closed on ambiguous ownership or incomplete evidence rather than silently importing legacy balances.
- Posting services hold document/account/balance locks, recheck actor/module rights, and wrap cross-module writes in transactions. Global `ModuleRegistryLock` serializes many workflows; this is an intentional correctness safeguard. No throughput change is recommended without measurement.

Confirmed risks are FH-06 migration compatibility and FH-01/FH-02 read-authority mismatch. No evidence established a missing FK that permits an externally reachable financial write across suppliers/branches. No destructive migration, rollback, `migrate:fresh`, or development-data cleanup was run.

## 6. Performance findings

**Measured bottleneck:** FH-05 counts actual SQL aggregate executions with six linked invoices. It isolates report execution from setup and validates financial output. Replace per-invoice sums with grouped scoped aggregates; expected benefit is removal of linearly increasing round trips. This is a query-count result, not a production latency benchmark.

Existing `SharedAuthorizationPerformanceTest` checks repeated permission/module facts, request invalidation, transaction-boundary invalidation, and revoked permissions through panel/Livewire requests. Its query-count assertions are included in the focused financial/security run. Prior performance documents were present but were not treated as fresh measurements.

Static review also observed broad eager loads in the invoice resource, full customer/account option lists in some selectors, per-row credit details queries, and global posting serialization. These are **unmeasured candidates**, not confirmed performance findings. Obtain realistic 3-branch/warehouse cardinalities, query plans, and page timings before changing them. No speculative indexes, caches, or lock removals were implemented.

## 7. Test coverage and reproduction ledger

### Database isolation and execution conditions

Default sandbox process initialization failed. Commands ran through reviewed shell access. Git ownership was handled per command/process, without changing global Git configuration. The existing worktree already contained extensive modified/untracked work and was not reset.

Used separate temporary database servers bound to `127.0.0.1`: MariaDB 10.4.32 on port 33316, native MySQL 8.0.43 on port 33317. Existing bootstraps generated random `codex_public_ids_test_*` schemas and verified test environment/identity. The MariaDB server initially stalled in native asynchronous I/O; affected runs were discarded as infrastructure failures and it was restarted with native AIO disabled. No development server or development database was restarted or migrated.

At completion both audit-created servers were stopped and their exact temporary data directories removed after checking process identity and resolved paths. No audit database service was left running.

The required `testing-best-practices` skill was not found in project or installed skill directories. The user explicitly authorized using existing test conventions and database safety guards. The new audit file follows the guarded `Tests\Concerns\RefreshDatabase` convention, not Laravel's destructive default fresh-migration path.

### Commands

Run each command against the stated isolated server only. These bootstraps create/drop their own random test schemas. They must not be replaced with development connection settings.

```powershell
# New adversarial cases and six permission profiles; intentional red regressions:
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/FoxHemaAuditTest.php --no-progress

# Existing security/payment/Treasury coverage:
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/AccessManagement/AccessManagementTest.php tests/Feature/RetailSalesPaymentsTest.php tests/Feature/SalesRetailRefundTest.php tests/Feature/SharedAuthorizationPerformanceTest.php tests/Feature/VendorPaymentsTest.php tests/Feature/VendorTreasurySettlementTest.php tests/Feature/TreasuryFoundationTest.php tests/Feature/TreasuryWorkspaceTest.php --no-progress

# Run classes separately if asserting global counts (FH-08):
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/TreasuryConcurrencyTest.php tests/Feature/CustomerSettlementConcurrencyTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/SalesRetailRefundConcurrencyTest.php --no-progress

# Stock posting / final-unit concurrency / adjustment drafts:
php vendor/bin/phpunit -c phpunit.treasury.xml --bootstrap tests/Support/InventoryMysqlBootstrap.php tests/Feature/InventoryPostingTest.php tests/Feature/InventoryConcurrencyTest.php tests/Feature/InventoryAdjustmentDraftTest.php --no-progress

# Native MySQL migration reproduction, using a new random schema:
$env:TREASURY_TEST_PORT='33317'
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/CustomerSettlementSchemaRepairTest.php --no-progress
# Remove-Item Env:TREASURY_TEST_PORT after this isolated run.
```

The audit also selected focused Sales confirmation/delivery/invoice/return/credit, TaxesDiscountsManagement, ProductVariantIdentifiers, PurchaseOrderManagement, PurchaseReceiptManagement, VendorBillManagement/Posting, SupplierFinancialOverview, StockTransferPersistence, and PosDevicePersistence files. Results and limitations are recorded below rather than inferred from test presence.

### Execution results

| Final scenario set / engine | Cases | Passed | Failed assertions | Setup errors | Skipped |
| --- | ---: | ---: | ---: | ---: | ---: |
| Existing access/payment/refund/query-count/vendor/Treasury cases, MariaDB | 138 | 138 | 0 | 0 | 0 |
| New audit file, final revision, MariaDB | 13 | 8 | 5 | 0 | 0 |
| Inventory posting, concurrency, adjustment drafts, MariaDB | 41 | 41 | 0 | 0 | 0 |
| Treasury + customer settlement concurrency, MariaDB | 8 | 8 | 0 | 0 | 0 |
| Retail refund concurrency, isolated class, MariaDB | 1 | 1 | 0 | 0 | 0 |
| Forward schema repair, MariaDB | 1 | 1 | 0 | 0 | 0 |
| Sales lifecycle / tax-discount / variant identifiers, MariaDB | 184 | 183 | 1 | 0 | 0 |
| Purchasing / receipt / bill / supplier / transfer / POS persistence, MariaDB | 140 | 136 | 3 | 0 | 1 |
| Default SQLite four-file attempt | 43 | 0 | 0 | 43 | 0 |
| Native MySQL initial focused financial/security batch | 149 | 0 | 0 | 149 | 0 |
| Native MySQL Sales/catalog batch | 184 | 0 | 0 | 184 | 0 |
| Native MySQL financial concurrency batch | 9 | 0 | 0 | 9 | 0 |
| Native MySQL focused schema-repair reproduction | 1 | 0 | 0 | 1 | 0 |

The 138 existing financial/security passes are separated from the 12 audit cases in the combined 150-case run (146 passed, four audit assertions failed at that revision). The final standalone audit revision supersedes its earlier audit results, including the corrected SUM-query measurement. Do not add those repeated cases to obtain a unique coverage total.

MariaDB purchasing exceptions: `VendorBillPostingTest` has two cases that explicitly require a native `json` column and fail because MariaDB reports `longtext`; those cases remain unverified on native MySQL because of FH-06. `SupplierFinancialOverviewTest::test_settle_bill_action_posts_and_allocates_once_and_displays_validation` fails the required `treasury_account_id` field even though test data includes the account. Its helper places the source before `payment_method_id`; `VendorPaymentResource` intentionally clears source when method changes. The new `test_supplier_bill_settlement_works_when_method_precedes_source_selection` passes with method-first input: it allocates once and reduces EGP 200 funds to EGP 100. This identifies test-input ordering rather than an unusable settlement action. One purchasing case was explicitly skipped by its own test conditions.

The Sales batch's one failure is `SalesDeliveryPostingTest::test_standard_hardening_concurrent_receipt_and_issue_preserve_the_committed_target`, in the worker-success assertion at line 784, before quantity/value assertions. `PurchaseReceiptWorker.php:13` accepts only `codex_public_ids_test_purchasing_*`, while this broad MariaDB batch used the Treasury prefix accepted by the other Sales worker. This is an audit-runner mismatch, not evidence of cost/stock corruption. The focused rerun with the purchasing-prefixed disposable bootstrap **passed all 15 assertions**: receipt and delivery posted, remaining quantity was 2.0000, cost-state/aggregate value was 0.6667, reservations were zero, and four cost entries existed. The worker guard was not changed.

Across the final selected MariaDB scenarios, replacing that worker-prefix failure with its valid focused result yields **626 cases: 617 passed, 8 failed assertions, 0 setup errors, 1 skipped**. The eight retained assertion failures are five deliberate new defect regressions, two native-JSON assertions run on MariaDB, and the existing settle-bill test-input ordering failure. These are scenario counts after superseded audit revisions/duplicate reruns are removed, not the sum of all historical attempts. SQLite's 43 setup errors and native MySQL's 343 setup errors are listed separately; they must not be interpreted as hundreds of independent application defects.

An earlier combined nine-case concurrency run had eight passes and one fixture-count failure (FH-08). The standalone refund case passed 18 assertions and the MariaDB schema-repair case passed 44 assertions. Native Inventory bootstrap also failed before PHPUnit cases began, at the same FH-06 repair migration. Initial server-I/O failures and corrected new-test fixture mistakes are excluded from the final scenario results.

The final audit file contains five grouped defect regressions, six role/profile checks, a characterization of the existing membership convention, and a focused supplier-settlement form-order check: 13 cases, 56 assertions, eight passes and five expected regression failures. Final `php -l` passed. Required Pint `--dirty --format agent` was run, followed by explicit-file formatting; the new audit file was retested after edits. No production PHP file was edited.

Read-only dependency verification: Composer audit returned one moderate Livewire advisory (FH-09), zero abandoned production packages. This is separate from PHPUnit pass/fail counts.

No full-suite run or coverage percentage was produced. Repeated infrastructure/migration failures are not counted as distinct business defects. Successful posting tests establish the scenarios they execute, not all possible concurrent interleavings.

### Areas not fully verified

- A full deployed-role permission matrix: fixture profiles use explicit grants, not production user records.
- Every resource's direct URL, every selector and every bulk action with every role combination.
- Browser-level JavaScript behavior, actual downloads/rendered PDFs, network replay capture, external integrations, real-user exports, or external security testing.
- Operational POS sales/offline sync, stock transfer dispatch/receive/cost conservation, and asynchronous posting jobs not implemented in this tree.
- Native MySQL workflow behavior beyond migration failures; MariaDB results are not a substitute for native JSON round-trip and engine-specific checks.
- Production-scale data volumes, EXPLAIN plans, page timings, load tests, and all costing edge combinations.
- Integrity reconciliation of existing financial data, which was intentionally left untouched.

## 8. Recommended improvement roadmap

| Priority | Proposed work | Acceptance evidence |
| --- | --- | --- |
| P0 — security/data integrity | Reload and authorize persisted financial read identities (FH-01); preserve posting locks, immutable ledgers, source ownership, idempotency and inactive-module checks | Foreign-ID and altered-model service probes deny; existing URL/Livewire and posting tests remain green |
| P1 — business correctness | Repair both native MySQL numbering migrations (FH-06) before any upgrade; correct authoritative totals (FH-02), history filters (FH-03), exact FIFO display (FH-04); approve a patched Livewire dependency (FH-09) | Fresh and partial-schema migrations on both engines preserve rows/sequences; behavior regressions pass without weakening constraints; dependency advisory clears and authorization tests pass |
| P2 — performance/usability | Bulk customer aggregates (FH-05); align default safe DB runner (FH-07); isolate concurrency fixtures (FH-08) | Stable bounded report query count, identical decimal balances, isolated setup, standalone and combined concurrency runs agree |
| P3 — optional enhancements | Decide immediate retail settlement and destination membership policy; implement StockTransfer/POS workflows only when requested; add measured page/query baselines | Written business decisions, explicit permission design, conservation/rollback/concurrency coverage for new operations |

Only the explicitly authorized Phase 1, Phase 2, and Phase 3 fixes were applied. FH-09 remains outside scope. Keep defect regressions visible; do not skip them merely to make the suite green. The original roadmap above is historical; verified completion is recorded in the phase addenda.

## 9. Phase 1 verification addendum — 27 October 2026

### Implemented scope

- **FH-06:** Updated only `2026_10_26_030528_repair_missing_phase_seven_customer_settlement_schema.php` and `2026_10_26_032802_add_payment_method_document_numbering.php`, with shared validation in `app/Modules/Treasury/Services/FinancialNumberingConstraints.php`. The fixed predicates retain local/global sequence exclusivity and all twelve supported financial types. The payment-method migration explicitly includes the preceding customer-settlement types, including recovery when both CHECKs are missing. Metadata is parsed solely to validate known historical rules and recover supported types; it is never concatenated into executable SQL. A failing replacement leaves an existing CHECK protected by the single ALTER operation. Separate table alterations are deliberately rerunnable after interruption; the migration does not claim cross-table transactional DDL.
- **FH-01/FH-02:** `CustomerFinancials::invoice()` reloads by primary key using a new authoritative model query, optionally `lockForUpdate()`. Persisted location is checked against both existing permission gates before credit/allocation queries. The persisted total and existing filtered database credit/allocation records determine balances. Caller-mutated attributes, connection names, and loaded relations do not supply financial facts. Missing persisted identities fail closed. Posting callers (`CustomerAllocations`, `CustomerRefunds`) retain their transactions and locking mode; customer summaries delegate to the corrected invoice read. Other financial entry points were not changed.
- Added `tests/Feature/PhaseOneFinancialFixesTest.php` and `tests/Feature/PhaseOneNumberingMigrationTest.php`. Original adversarial regressions were read before changes and retained without skips or expectation changes. FH-03/FH-04/FH-05 and other audit findings were not fixed in this phase.

### Isolation and verified results

All writes and migration execution used newly initialized disposable servers bound to `127.0.0.1`: native MySQL **8.0.43** on port **33317**, and MariaDB **10.4.32** on port **33316**. `phpunit.treasury.xml` uses the existing guarded `TreasuryDatabaseBootstrap.php`, which creates a new random `codex_public_ids_test_treasury_*` schema per process and drops that schema at shutdown. No repair, migration, reset, financial fixture, or test cleanup ran against the development database. Concurrent worker cases ran separately to avoid the previously documented shared-fixture problem.

| Engine | Focused coverage | Cases passed | Assertions |
| --- | --- | ---: | ---: |
| MySQL 8.0.43 | `PhaseOneNumberingMigrationTest` | 9 / 9 | 33 |
| MySQL 8.0.43 | `CustomerSettlementSchemaRepairTest` | 1 / 1 | 44 |
| MySQL 8.0.43 | `PhaseOneFinancialFixesTest` | 6 / 6 | 10 |
| MySQL 8.0.43 | Original FH-01/FH-02 regressions and six explicit branch/global authorization profiles | 8 / 8 | 39 |
| MySQL 8.0.43 | `RetailSalesPaymentsTest`, `CustomerSettlementTest`, `SalesRetailRefundTest`, `PaymentMethodManagementTest` | 33 / 33 | 377 |
| MySQL 8.0.43 | Standalone `CustomerSettlementConcurrencyTest` | 1 / 1 | 27 |
| MySQL 8.0.43 | Standalone `SalesRetailRefundConcurrencyTest` | 1 / 1 | 18 |
| MariaDB 10.4.32 | `PhaseOneNumberingMigrationTest` | 9 / 9 | 33 |
| MariaDB 10.4.32 | `CustomerSettlementSchemaRepairTest` | 1 / 1 | 44 |

Phase 1 totals: **59 native MySQL cases / 548 assertions**, plus **10 MariaDB cases / 77 assertions**, all passing. These are distinct engine/scenario counts; repeated runs after fixture correction or formatting are not added again. The corrected new credit-note fixture follows the existing settlement suite's direct persisted-fixture convention because ordinary Eloquent credit writes are intentionally forbidden. No production guard was changed to make a fixture pass.

The migration regressions cover fresh complete migration, partial-schema repair, repeated execution, missing either/both CHECKs after interruption, historical OR-extended metadata, all twelve financial types, valid local numbering, invalid ownership rejection, and refusal of unknown/conflicting rules or invalid existing rows. Snapshots compare numbering/payment/allocation/refund records, indexes, and foreign keys before/after reruns. Existing sequence values of 73 are retained and the next generated receipt number is 74. The existing partial-schema suite additionally verifies its preserved financial evidence. Neither engine's constraints were weakened or disabled to pass migrations.

Reproduction commands, with only the disposable servers running on these ports:

```powershell
$env:TREASURY_TEST_PORT = '33317' # Native MySQL disposable instance
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/PhaseOneNumberingMigrationTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/CustomerSettlementSchemaRepairTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/PhaseOneFinancialFixesTest.php tests/Feature/FoxHemaAuditTest.php --filter='PhaseOneFinancialFixesTest|test_fh01|test_fh02|test_explicit_permission_profiles|test_global_super_admin' --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/RetailSalesPaymentsTest.php tests/Feature/CustomerSettlementTest.php tests/Feature/SalesRetailRefundTest.php tests/Feature/PaymentMethodManagementTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/CustomerSettlementConcurrencyTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/SalesRetailRefundConcurrencyTest.php --no-progress
$env:TREASURY_TEST_PORT = '33316' # MariaDB disposable instance
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/PhaseOneNumberingMigrationTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/CustomerSettlementSchemaRepairTest.php --no-progress
```

Required Pint `--dirty --format agent` and explicit-file formatting completed; an unrelated formatter change was restored byte-for-byte from its pre-format snapshot. All six changed PHP files passed syntax checks. The new migration suites and financial/authorization regressions were rerun after formatting. The wider original audit ledger above remains historical, including original engine failures and out-of-scope defects; this phase does not claim a full-suite pass, production-data reconciliation, or verification of every native-JSON workflow.

Cleanup verified: neither disposable server retained any test schemas after the successful runs. Both task-created servers were shut down and their exact temporary data directories removed after process/path validation. The development server and its data directory were left untouched.

## 10. Phase 2 verification addendum — 27 October 2026

### Implemented scope and dependency analysis

- **FH-03 — fixed:** `history()` previously added invoice/credit union branches only for a selected customer. Those branches now apply to all customer selections, intersecting the existing Payments customer scope with `SalesAccess::scopeInvoices()`. Invoice and credit branches must also match their customer's location. Existing selected-customer authorization still fails closed; an all-customer Payments reader without Sales invoice permission sees payment events only. Payments view-all never expands Sales scope. Only explicitly linked invoices participate: unnamed/retail invoices without a registered customer remain outside customer statements, and customers without invoices contribute no invoice/credit events. The unique `sales_invoice_id` link constraint and unchanged event keys prevent duplicate invoice events. Date/search/type filters, running-balance window, chronological `(event_date, event_key)` ordering, and pagination remain in place.
- **History UI dependency evidence:** `php artisan route:list --path=customer-payment-history --no-interaction` confirms the page is still registered. `CustomerPaymentHistory::$shouldRegisterNavigation` is false; `ViewCustomer::getHeaderActions()` still links its statement action to this page, whose `getViewData()` calls both `history()` and `customer()`. Active customer infolists call `customer()`; Sales invoice infolists, PDFs, allocations, and refunds use other `CustomerFinancials` methods. Treasury has its own history service; no direct Treasury caller of this `history()` method was found. No navigation/page was reactivated. **Separate cleanup recommendation:** if customer statements are intentionally retired later, remove their header action, registered page, view, and now-unused history method together after confirming external/direct links. Hiding the navigation alone does not establish dead code, so this phase removes none of them.
- **FH-04 — fixed:** the panel aggregate and Blade layer-row value both multiplied remaining quantity by nominal unit cost. They now use `FifoLayerValue::remaining()` and exact BigDecimal addition. Exact residual evidence is validated against original quantity/value and availability; legacy layers retain the primitive's existing four-decimal HalfUp calculation. The confirmed quantity 300 / value 100.0000 / remaining quantity 149 fixture now reports **49.6667**, with `fifo_mismatch=false`. Mixed exact/legacy layers report **55.0000** at quantity **162.0000**; a cost-state difference of 0.0001 correctly sets the mismatch flag. A stored residual of 49.6666 is rejected with `ValidationException`; missing residual/availability metadata is rejected by the existing database CHECK before reporting. Fully consumed layers contribute zero. A rendered layer with remaining quantity 149.9849 reports exact 49.9950 as **EGP 50.00**, avoiding the old nominal row's **EGP 49.99**. Full stored precision and existing two-decimal display conventions are preserved. Layer pagination/order, FIFO posting/consumption, stock movements, balances, and costing primitives are unchanged. Existing FIFO order/provenance tests pass; no chronology change was needed for this value defect.
- **FH-05 — fixed:** invoice headers are fetched once for only the requested customer's linked, posted, non-cancelled invoices. Their distinct locations are authorized through Payments and Sales before reading grouped financial aggregates. Posted/non-cancelled credit totals and unreleased allocations from posted payments are grouped by eligible invoice IDs. A shared exact `invoiceBalance()` calculation retains outstanding clamping, excess allocation, and payment status. Posted customer payments receive grouped allocation and posted/unrecovered refund totals as well, preserving advances, released allocations, refunds, and recovery without another per-payment aggregate loop. Individual invoice reads still reload persisted headers and keep optional current-read locks; posting transactions and Treasury safeguards are untouched. Foreign Sales invoices continue to deny customer summaries even when Payments view-all is granted.

### Measured query growth

The same new query-budget test was run against the original `customer()` body and the final implementation on native MySQL 8.0.43. Only that method was temporarily restored for the baseline; a `finally` block restored the fixed file before final integration runs. Query logging covers only `customer()`, after fixture construction. Each case includes an unrelated customer's invoice to verify isolation; the measured customer has no receipts in this particular query-growth fixture. Exact outstanding values are 100.0001 / 600.0006 / 5000.0050.

| Linked posted invoices | Before invoice SUM queries | After invoice SUM queries | Before all SQL queries | After all SQL queries |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 2 | 2 | 82 | 79 |
| 6 | 12 | 2 | 322 | 79 |
| 50 | 100 | 2 | 2434 | 79 |

MariaDB reproduced the final **79 total / 2 SUM** queries at each size. Total counts include existing authorization queries; this is a bounded-query result, not a production latency or constant-row-processing claim. The intentionally restored baseline fails all three budgets; balances still match. Separate regression fixtures compare grouped totals with individual authoritative invoice/available-payment reads through partial payment, full payment, excess credit allocation, release/reallocation, refund, and recovery. Cancelled/draft credits and cancelled/draft invoices are excluded according to existing rules.

### Isolated engine results and reproduction

New disposable data directories were initialized for native MySQL **8.0.43** and MariaDB **10.4.32**, bound to `127.0.0.1` ports **33317** and **33316** respectively. Every test process used an existing guarded bootstrap with a randomly generated `codex_public_ids_test_*` schema and shutdown cleanup. No development records, seed data, database configuration, migrations, permissions, dependencies, or workflows were changed. Test fixtures and any seeding invoked by existing suites ran only inside these disposable schemas.

| Engine | Final focused run | Cases passed | Assertions |
| --- | --- | ---: | ---: |
| MySQL 8.0.43 | Complete financial batch below, including final Phase 2 regressions | 67 / 67 | 414 |
| MySQL 8.0.43 | FIFO delivery/return posting and six-decimal precision filter | 9 / 9 | 74 |
| MariaDB 10.4.32 | Existing audit, Phase 1, settlement, retail payments/refunds, costing models | 54 / 54 | 345 |
| MariaDB 10.4.32 | Final Phase 2 regressions | 13 / 13 | 69 |
| MariaDB 10.4.32 | FIFO delivery/return posting and six-decimal precision filter | 9 / 9 | 74 |

**Final totals: 76 cases / 488 assertions on each engine; 152 engine/scenario cases / 976 assertions overall, all passing.** No failures, setup errors, or skips remain in these selected final runs. MariaDB's financial coverage ran in two fresh-schema processes; the reproduction command below combines the same files. Superseded runs and the intentionally failing before-fix query measurements are not counted again.

Financial batch: `PhaseTwoFinancialReportingTest`, `FoxHemaAuditTest`, `PhaseOneFinancialFixesTest`, `CustomerSettlementTest`, `RetailSalesPaymentsTest`, `SalesRetailRefundTest`, and `InventoryCostingModelsTest`. The original adversarial tests are unchanged and pass, including all five `audit-defect` cases and explicit branch/global authorization profiles. The additional Phase 2 suite covers invoice/credit filters, linked/unlinked/empty customers, chronology, running balances, search/date filters, pagination, missing Sales authority, Payments view-all versus Sales scope, exact/legacy/consumed layers, invalid residuals, reconciliation, and query budgets. Cross-branch and missing-permission cases pass without changing role definitions.

Reproduction commands require disposable servers on the stated ports; do not substitute development connection settings:

```powershell
$env:TREASURY_TEST_PORT = '33317'
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/PhaseTwoFinancialReportingTest.php tests/Feature/FoxHemaAuditTest.php tests/Feature/PhaseOneFinancialFixesTest.php tests/Feature/CustomerSettlementTest.php tests/Feature/RetailSalesPaymentsTest.php tests/Feature/SalesRetailRefundTest.php tests/Feature/InventoryCostingModelsTest.php --no-progress
$env:PURCHASE_ORDER_TEST_MYSQL_PORT = '33317'
php vendor/bin/phpunit -c phpunit.treasury.xml --bootstrap tests/Support/PurchaseOrderMySqlBootstrap.php tests/Feature/SalesDeliveryPostingTest.php tests/Feature/SalesReturnPostingTest.php --filter='fifo|fractional_quantities_and_six_decimal_costs' --no-progress
$env:TREASURY_TEST_PORT = '33316'
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/PhaseTwoFinancialReportingTest.php tests/Feature/FoxHemaAuditTest.php tests/Feature/PhaseOneFinancialFixesTest.php tests/Feature/CustomerSettlementTest.php tests/Feature/RetailSalesPaymentsTest.php tests/Feature/SalesRetailRefundTest.php tests/Feature/InventoryCostingModelsTest.php --no-progress
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/SalesDeliveryPostingTest.php tests/Feature/SalesReturnPostingTest.php --filter='fifo|fractional_quantities_and_six_decimal_costs' --no-progress
```

### Exact changed files and limits

1. `app/Modules/Payments/Services/CustomerFinancials.php`
2. `app/Modules/Products/Services/VariantInventoryValuation.php`
3. `resources/views/components/variant-inventory-valuation.blade.php`
4. `tests/Feature/PhaseTwoFinancialReportingTest.php`
5. `FOX_HEMA_FULL_AUDIT.md`

Required Pint `--dirty --format agent` and explicit-file formatting completed, and all three changed PHP files passed syntax checks. An unrelated dirty-file formatter touch was restored to its historical contents and line endings. The missing optional testing skill was explicitly waived by the user; existing PHPUnit conventions and isolation guards were followed. Early new-test fixture failures (missing product categories and missing exact metadata correctly blocked by the existing CHECK) were corrected without weakening production constraints, then rerun. These attempts and repeated runs are excluded from final scenario totals.

FH-07, FH-08, and FH-09 remain unmodified. This phase makes no full-suite, production-data reconciliation, browser-wide, concurrency-wide, or production-volume performance claim. Exact FIFO reporting must inspect each positive residual layer, so it streams those layers for validation instead of using a nominal SQL SUM; production-scale latency was not benchmarked. Phase 1 migration changes and all original adversarial expectations remain intact. No commit, push, or deployment was performed.

Cleanup verified: both disposable servers had zero remaining `codex_public_ids_test_*` schemas. Their process command lines were checked against this task's unique temporary data directory before graceful shutdown. Both processes stopped; the exact resolved temporary directory was validated and removed. The development server and data directory were untouched.

## 11. Phase 3 verification addendum — 27 October 2026

### FH-07: supported and fail-closed default runner

The default `phpunit.xml` previously selected SQLite `:memory:` despite production migrations using MySQL/MariaDB CHECK, foreign-key, JSON, and ALTER syntax. The original audit's 43 setup errors were infrastructure failures, not business assertions. Production constraints have not been weakened to accommodate SQLite.

The default configuration now uses the existing `tests/Support/TreasuryDatabaseBootstrap.php`. The bootstrap always creates a new `codex_public_ids_test_treasury_<pid>_<random>` schema; it never accepts an inherited `DB_DATABASE`. Before Laravel boots, it overwrites `APP_ENV`, database driver/host/port/name/credentials, `DB_URL`, `DB_SOCKET`, and cached-configuration location in the process, `$_ENV`, and `$_SERVER`. The configuration-cache path is unique to the generated schema and must not already exist. Only loopback hosts and numeric ports 1–65535 are accepted. Explicit port `0` is rejected rather than interpreted as an empty/default value. Connection failure raises an explicit error with a three-second PDO connection timeout; there is no SQLite or development-database fallback. Shutdown cleanup captures and drops only the generated schema.

The PHPUnit environment forces testing-safe cache/session/mail/queue settings and a test application key. `composer test` now invokes PHPUnit directly; it no longer boots Artisan to clear application configuration before the isolated bootstrap. No application config cache needs to be cleared. Only the Composer test script changed in this phase; dependencies and the pre-existing lockfile changes were preserved.

`IsolatedDatabaseBootstrapTest` launches real child PHP processes against the bootstrap selected by the default XML. It supplies conflicting production-like database variables and a normal config-cache path, then verifies the configured and actual connected schema identities, MySQL driver, testing environment, cleared URL/socket, and uncached per-run configuration. Two launches must choose distinct schemas and both must be absent after shutdown. Other cases reject a remote host, DSN injection in the port, zero/out-of-range ports, and an unavailable local endpoint before application boot. No case connects to a development database or converts an unavailable server into a skip.

### FH-08: reproduction and minimal isolation fix

The original combined command was rerun unchanged on disposable MySQL 8.0.43:

```powershell
$env:TREASURY_TEST_PORT = '33317'
php vendor/bin/phpunit -c phpunit.treasury.xml tests/Feature/TreasuryConcurrencyTest.php tests/Feature/CustomerSettlementConcurrencyTest.php tests/Feature/SalesRetailRefundConcurrencyTest.php --no-progress
```

Result: **9 tests, 8 passed, 1 failed**. The final sales-refund test expected a global payment count of one but observed three: its sale receipt plus two legitimate customer-settlement receipts. Its global refund and Treasury-entry counts had the same invalid assumption. This was not duplicate business posting.

Concurrency fixtures must commit so independent workers can read them. Treasury assertions already scope to their source/destination accounts or operation keys; customer-settlement assertions scope to their customer/payment/invoice/account. The smallest fix is to give the sales-refund assertions the same entity scope, rather than deleting committed financial history or wrapping it in an invisible parent transaction. It now requires exactly one payment for the invoice UUID and idempotency key, one refund for the payment and credit note, and exactly two ledger entries for its account. Concurrent winning refund retries must return the original winning refund ID. Snapshots verify every payment, refund, and Treasury entry left by earlier cases remains byte-for-byte equal as serialized database rows.

The schema remains disposable per PHPUnit process, and entities within it are scoped by their own identities. Earlier committed fixtures intentionally remain available; they cannot affect later counts and are not erased for isolation. Concurrent worker processes, start barriers, snapshot handshakes, existing 30/45/60-second worker timeouts, one-winner/one-rejection checks, exact balances, and append-only ledger guards are unchanged. No financial posting service, model, production migration, or production constraint changed.

### Local setup and default commands

Use PHP 8.5 with `pdo_mysql` and the installed Composer dependencies. Run from the application root. Start a **dedicated local MySQL/MariaDB test server**, with credentials allowed to create/drop disposable schemas. No `.env` edit, manual test-schema creation, production seed, or config-clear command is needed.

Bootstrap settings are `TREASURY_TEST_HOST` (default `127.0.0.1`), `TREASURY_TEST_PORT` (default `33316`), `TREASURY_TEST_USER` (default `root`), and `TREASURY_TEST_PASSWORD` (default empty). MySQL 8.0.43 was tested on port 33317; MariaDB 10.4.32 on 33316. Both use PDO's `mysql` driver. Each invocation creates and drops its own random schema. The bootstrap refuses remote hosts; stopping the selected test server must make the command fail, even if ordinary `DB_*` variables point elsewhere.

For a fresh Windows native MySQL server using the installed binary location, the setup used in verification is reproducible as follows (adjust the binary base directory if installed elsewhere):

```powershell
$mysqlBase = 'C:\Program Files\MySQL\MySQL Server 8.0'
$testData = Join-Path $env:TEMP ('fox-hema-mysql-tests-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $testData | Out-Null
& "$mysqlBase\bin\mysqld.exe" --no-defaults --initialize-insecure "--basedir=$mysqlBase" "--datadir=$testData" --console
$testProcess = Start-Process -FilePath "$mysqlBase\bin\mysqld.exe" -ArgumentList @(
    '--no-defaults', ('--basedir="' + $mysqlBase + '"'), ('--datadir="' + $testData + '"'),
    '--port=33317', '--bind-address=127.0.0.1', '--mysqlx=OFF', '--skip-log-bin'
) -WorkingDirectory $testData -WindowStyle Hidden -PassThru
& "$mysqlBase\bin\mysqladmin.exe" --no-defaults --host=127.0.0.1 --port=33317 --user=root ping
```

Wait until the final command reports that the server is alive. This creates a fresh loopback-only test server with an empty-password local root; it does not reuse a development data directory or options file. At the end, stop this specific server with `mysqladmin --no-defaults --host=127.0.0.1 --port=33317 --user=root shutdown`, and wait for `$testProcess` to exit before removing its exact temporary directory.

Then select the test endpoint and run the default configuration:

```powershell
$env:TREASURY_TEST_HOST = '127.0.0.1'
$env:TREASURY_TEST_PORT = '33317'
$env:TREASURY_TEST_USER = 'root'
$env:TREASURY_TEST_PASSWORD = ''

# Canonical default command for an individual database-backed feature file:
php vendor/bin/phpunit tests/Feature/CustomerSettlementTest.php --no-progress

# Equivalent Composer entry point, with normal PHPUnit arguments forwarded:
composer test -- tests/Feature/CustomerSettlementTest.php --no-progress

# Bootstrap safety and actual native schema-initialization checks:
composer test -- tests/Unit/IsolatedDatabaseBootstrapTest.php --no-progress
composer test -- tests/Feature/PhaseOneNumberingMigrationTest.php --filter=test_fresh_schema_and_repeated_migrations_preserve_financial_evidence_and_sequence_values --no-progress

# Each standalone command receives a fresh schema:
php vendor/bin/phpunit tests/Feature/TreasuryConcurrencyTest.php --no-progress
php vendor/bin/phpunit tests/Feature/CustomerSettlementConcurrencyTest.php --no-progress
php vendor/bin/phpunit tests/Feature/SalesRetailRefundConcurrencyTest.php --no-progress

# Together in one process/schema, with committed fixtures preserved:
php vendor/bin/phpunit tests/Feature/TreasuryConcurrencyTest.php tests/Feature/CustomerSettlementConcurrencyTest.php tests/Feature/SalesRetailRefundConcurrencyTest.php --no-progress

# Branch access, financial idempotency, and append-only Treasury guards:
php vendor/bin/phpunit tests/Feature/FoxHemaAuditTest.php tests/Feature/TreasuryFoundationTest.php tests/Feature/CustomerSettlementTest.php --no-progress
```

For an already running **dedicated** MariaDB test server on loopback port 33316, set `$env:TREASURY_TEST_PORT = '33316'` and use the same commands. A new Windows MariaDB data directory can be initialized with `C:\xampp\mysql\bin\mysql_install_db.exe --datadir=<new-test-directory>` and served by that installation's `mysqld.exe --no-defaults --basedir=C:/xampp/mysql --datadir=<new-test-directory> --port=33316 --bind-address=127.0.0.1 --innodb-use-native-aio=0 --console`, using that directory as the working directory. Reuse neither the XAMPP development data directory nor a development options file.

Legacy suites that explicitly require a purchasing prefix or an already prepared UI schema retain their existing configurations and preconditions; for example, native Sales/Purchasing regressions use `phpunit.sales-mysql.xml` with `PURCHASE_ORDER_TEST_MYSQL_PORT` and its own disposable bootstrap. This phase does not rewrite those fixture conventions or claim every legacy file can be mixed into the financial-concurrency process. The default no-argument command still discovers the existing Unit and Feature suites; this is a safe database configuration, not a claim of a full-repository green run. Do not disable those guards to mix incompatible runners.

### Verification ledger and limits

| Engine | Final focused execution | Tests passed | Assertions |
| --- | --- | ---: | ---: |
| MySQL 8.0.43 | Default bootstrap safety via `composer test` | 6 / 6 | 49 |
| MySQL 8.0.43 | Native fresh-schema/repeated-migration evidence via `composer test` | 1 / 1 | 14 |
| MySQL 8.0.43 | Standalone `TreasuryConcurrencyTest` | 7 / 7 | 49 |
| MySQL 8.0.43 | Standalone `CustomerSettlementConcurrencyTest`, without competing batches | 1 / 1 | 27 |
| MySQL 8.0.43 | Standalone `SalesRetailRefundConcurrencyTest` | 1 / 1 | 24 |
| MySQL 8.0.43 | Three financial concurrency classes together | 9 / 9 | 100 |
| MySQL 8.0.43 | `FoxHemaAuditTest`, `TreasuryFoundationTest`, `CustomerSettlementTest` | 63 / 63 | 314 |
| MariaDB 10.4.32 | Default bootstrap safety | 6 / 6 | 49 |
| MariaDB 10.4.32 | Three financial concurrency classes together | 9 / 9 | 100 |

**All selected final executions pass, with no skips or setup errors.** Standalone and combined rows intentionally repeat the same concurrency scenarios to verify isolation; they are not presented as distinct additional coverage. The native financial batch covers all original adversarial tests, explicit branch/global profiles, idempotent posting and conflicting/source duplicates, compensating reversals, immutable model/bulk-write/delete guards, customer allocations, credits, refunds, and recovery. Native fresh initialization preserves sequence values and financial evidence across repeated migration execution with the production constraints intact.

The real default PHPUnit command was also pointed at closed loopback port 1 while ordinary inherited `DB_*` variables named a non-test sentinel database. It exited nonzero in the bootstrap with `Disposable test database unavailable` / `No development database fallback is allowed`, before executing any tests. The unit probes separately verify actual connected identity and per-process schema cleanup, including two independent child schemas on each engine. Test processes use the dedicated task-only data directories; no development schema is selected or queried for validation.

All selected final runs use the default XML; bootstrap and initialization checks also exercise the Composer entry point. Earlier failures and superseded attempts are retained here as evidence and excluded from final passing results: the deliberately reproduced global-count failure, the initial zero-port regression that led to stricter validation, a Windows MariaDB process crash during migration setup (Application Error 0x80000003), and a settlement snapshot-worker timeout during simultaneous heavy validation. The MariaDB instance was restarted in its own temporary working directory with captured console logs; its exact abandoned disposable schema was removed after server identity verification and the combined suite then passed. The standalone settlement case passed when rerun without competing validation; worker timeouts were not increased and no race check was skipped. These infrastructure incidents mean timing on an overloaded local host is not guaranteed; the underlying server crash was not attributed to business code.

Changed files in this phase:

1. `phpunit.xml`
2. `composer.json` — test script only; existing dependency edits retained.
3. `tests/Support/TreasuryDatabaseBootstrap.php`
4. `tests/Feature/SalesRetailRefundConcurrencyTest.php`
5. `tests/Unit/IsolatedDatabaseBootstrapTest.php`
6. `FOX_HEMA_FULL_AUDIT.md`

Pint `--dirty --format agent` and explicit-file formatting completed. Non-target dirty PHP files were snapshotted and restored byte-for-byte after formatting; no unrelated formatter changes remain. All three changed PHP files passed syntax checks. No dependency, role, posting service, worker, production migration, or financial constraint was changed. FH-09 remains unmodified. No development data modification, commit, push, or deployment was performed.

Final cleanup verified zero remaining disposable test schemas on both servers. Their command lines matched this task's unique temporary data directory before graceful shutdown; both processes stopped and the exact resolved temporary directory was validated and removed. Development services and data directories were left untouched. The documented commands require starting a dedicated test server again after this cleanup; an unavailable endpoint deliberately fails closed.
