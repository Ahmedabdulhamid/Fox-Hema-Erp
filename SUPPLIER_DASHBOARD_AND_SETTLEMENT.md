# Phase 5: Supplier dashboard and purchase settlement

## Implementation plan

1. Preserve the existing uncommitted Phase 1–4 and performance work. Reuse VendorPaymentService, VendorPaymentAllocationService, VendorPaymentAccess, PaymentMoney and Treasury orchestration.
2. Add a scoped, batched supplier financial read service with exact decimal totals, bounded document lists and a paginated chronological statement. Derive balances from bills, payments and allocation evidence; never store supplier balance counters.
3. Add settlement orchestration that composes existing posting/allocation services in one transaction. Existing advances allocate without Treasury writes. Retain immutable operation keys and all service authorization checks.
4. Add nullable commercial terms and planned immediate amount to bills through an additive migration. Validate cash/credit/mixed intent separately from paid status, preserve unknown historical terms, and leave receipt posting independent.
5. Integrate overview/statement and settlement actions into existing supplier, bill and payment resources with Arabic/English labels and independently enforced read/write permissions.
6. Verify on the existing isolated native MySQL server and disposable safety-prefixed schemas. Run focused financial/UI tests, existing module regressions and representative request benchmarks. Do not migrate application data, commit, push or deploy.

## Financial conventions

Positive position means money owed to the supplier; negative means a supplier advance. Posted bills increase position; posted payments decrease it; valid reversal/recovery increases it. Allocation and release events change document settlement only and have zero position movement.

The recognition timestamp is the actual posting timestamp, not a potentially backdated document date. Statements show both. Cutoffs include events recognized by the end of the selected date. Date-range statements retain the opening balance from all earlier recognized events; pagination calculates running balances before slicing pages.

## Architecture and reused services

`SupplierFinancialOverview` is a read service, not another ledger. It joins the existing posted vendor bills to purchase orders for explicit supplier/location ownership, reads posted vendor payments and immutable allocation tranches, and derives exact decimal aggregates. The financial queries share a repeatable-read transaction. Authorization and the permitted location set are resolved before entering that read snapshot, so reporting does not disable the shared HTTP authorization-fact optimization for its access checks. No financial read acquires the financial registry write lock in this new reporting service.

`PurchaseSettlement::pay()` composes `VendorPaymentService::createDraft()`, `post()` and `VendorPaymentAllocationService::allocateMany()` within one transaction with three deadlock attempts. The existing registry lock, method/source validation, PaymentMoney, fingerprints, row locks, permissions, Treasury disbursement and audit boundaries remain authoritative. An allocation failure rolls back the new payment, movement, entries and audit rows. Existing payments are allocated/released directly through the original allocation service; these actions do not invoke Treasury. Recovery remains the Phase 4 verified full recovery workflow.

### Formulas

- Bill paid = valid allocations recognized by the cutoff, not released by that cutoff, from payments posted and not yet reversed at that cutoff.
- Bill outstanding = posted bill total minus bill paid.
- Gross open invoices = sum of bill outstanding.
- Active posted payments = sum of posted payment amounts not reversed by the cutoff.
- Unallocated advances = active posted payments minus their valid allocations.
- Net supplier balance = gross open invoices minus unallocated advances. This also equals recognized bills minus recognized payments plus recognized reversals/recoveries.
- Overdue = outstanding amount on bills with due date earlier than the cutoff date. Bills due on the cutoff date are not overdue yet.

Calculations use SQL DECIMAL and Brick BigDecimal, with four decimal places and no float conversion. Aggregates may legitimately exceed one document's precision. Negative document outstanding/advance amounts fail closed. Unknown legacy ownership, absent posting evidence and inconsistent allocation ownership produce a reconciliation message instead of silently assigning a location or displaying incomplete totals. Managed historical payments without a Treasury link remain visible and are never adopted or deducted again.

### Statement details

Bill events have positive movement; original payment events have negative movement. Valid reversals and recoveries retain the original payment event and add a positive correction at `voided_at`. Allocations and releases show their activity amount with zero position movement. A payment event can represent an advance whether or not a bill already exists; remaining advances are separately displayed in the overview.

Order is `(recognized_at, event_order, event_id)`, where event order is bill, payment, allocation, release, reversal/recovery. Thus identical timestamps have stable ordering and no duplicated event keys. The SQL window sum executes over all recognized events before the date-range filter and page limit. Opening balance includes movements before the selected start date; closing balance is the dashboard position at the same cutoff, including when the selected range is empty. Statement pages contain 25 rows. Only recognized events through the cutoff are included; backdating a document date does not rewrite the recognition history. For historical allocations without `allocated_at`, the existing `created_at` is displayed; no historical payment location or payment timestamp is fabricated.

## Commercial terms and migration

Additive migration: `app/Modules/Purchasing/Database/Migrations/2026_10_25_191518_add_settlement_terms_to_vendor_bills.php`.

It adds nullable `settlement_terms` and nullable DECIMAL(20,4) `planned_immediate_amount` to vendor bills. Existing rows retain NULL values. No update, financial backfill, default payment source or automatic allocation is performed. Rollback deliberately refuses to discard commercial evidence. The migration has been exercised only in disposable test schemas and remains unapplied to the application database.

Cash requires the planned immediate amount to equal the saved bill total. Credit requires zero and a due date on/after the bill date. Mixed requires a strictly positive amount below the total and a due date on/after the bill date. Values use the existing strict exact-decimal calculator, rejecting floats, excess precision and overflow. Both fields may remain NULL for unspecified/legacy terms. Supplying an amount without terms is rejected. Validation runs on draft creation, editing and posting; posted bill history remains immutable. Actual paid amounts are derived exclusively from posted payments and valid allocations. Purchase orders and receipt posting do not acquire a new dependency on settlement.

## UI and authorization

- Supplier view gains **Supplier financial overview**, opening a page within the existing Supplier resource. It shows supplier identity/status, seven financial measures, up to 25 bills ordered by outstanding amount, latest 25 available advances, ten recent financial events, and the paginated statement. Location, date-range and cutoff filters use the same reporting scope. No navigation resource is duplicated.
- Posted bill views show paid/outstanding status, commercial terms, **Allocate existing advance**, and **Settle bill**. Settlement defaults to the current outstanding amount, requires an explicit source, and permits a smaller payment. Normal service validation rejects overpayment or a supplier/location mismatch and rolls back the new cash movement.
- Payment views show allocated/unallocated amounts and provide **Allocate to bills** for one or multiple bills plus **Release allocation** with a required reason. Bill and allocation searches are bounded and supplier/location scoped. The existing new-payment resource continues to create a standalone supplier advance before any bill exists.
- All new labels follow the existing Arabic/English JSON localization pattern. Exact EGP amounts retain four decimals. Frontend assets were rebuilt with the existing Vite configuration.

No permissions or grants were added. Supplier page admission continues to use Supplier policy; its financial data additionally requires `purchasing.payments.view`. The existing VendorPaymentAccess location scope controls all totals, lists and statement events. Global Super Admin retains authorized global visibility; ordinary users require an active selected location and membership. All-location read permission can expand visibility but cannot authorize mutations outside the selected location. Bill document links retain the destination resource's independent bill-view policy.

Actions separately require the existing create/post/allocate/reverse permissions, and service calls always reload durable records and authorize again. New payment posting also retains every existing Treasury source/action permission. Permission revocation and module deactivation deny subsequent reads; signed Livewire requests reauthorize rather than trusting a restored model. No persistent cache or authorization decision cache was added.

## Changed files

New files:

- `app/Modules/Purchasing/Services/SupplierFinancialOverview.php`
- `app/Modules/Purchasing/Services/PurchaseSettlement.php`
- `app/Modules/Purchasing/Services/PurchaseSettlementTerms.php`
- `app/Modules/Purchasing/Filament/SettlementActions.php`
- `app/Modules/Purchasing/Filament/Resources/Suppliers/Pages/SupplierFinance.php`
- `app/Modules/Purchasing/Resources/views/supplier-finance.blade.php`
- The additive migration listed above.
- `tests/Feature/SupplierFinancialOverviewTest.php`
- This requested report.

Existing files extended: VendorBill model and service; SupplierResource and ViewSupplier; ViewVendorBill, VendorBillForm and VendorBillInfolist; ViewVendorPayment and VendorPaymentResource; `lang/en.json`, `lang/ar.json`; VendorBillManagementTest; `phpunit.vendor-payments.xml`. The mandatory dirty-file Pint command also sorted existing imports in the already-modified SalesOrderManagementTest; no Sales behavior was changed. All other pre-existing Phase 1–4 and performance work remains outside this phase's claimed changes.

## Verification

The server was verified using `SELECT VERSION(), @@port, @@datadir`: native MySQL 8.0.43, loopback port 33316, workspace-local `storage/framework/testing/phase4-mysql`. Every destructive test used the established bootstrap and a unique `codex_public_ids_test_*` schema with automatic shutdown cleanup. The MariaDB application database on port 3307 was not used for destructive tests. The unavailable testing-best-practices skill was skipped as expressly allowed by the task.

Focused Phase 5 coverage passes 20 cases / 142 assertions. The actual bill create/update/post commercial-terms workflow separately passes 1 case / 7 assertions and is included in the broader Purchasing suite. Final verification results:

| Suite | Passed | Failed | Skipped | Assertions |
| --- | ---: | ---: | ---: | ---: |
| Vendor payments, Phase 5, Treasury integration and real-process concurrency | 69 | 0 | 0 | 428 |
| Treasury foundation, migrations, seeders and concurrency | 62 | 0 | 0 | 340 |
| Purchasing, Payments Foundation and access regressions | 244 | 0 | 1 | 2380 |
| Shared authorization freshness and request isolation | 15 | 0 | 0 | 92 |
| Full Sales MySQL regression | 261 | 1 | 0 | 2176 |
| Total, excluding overlapping focused reruns | 651 | 1 | 1 | 5416 |

The existing skip is retained from the broader Purchasing selection. The full regression set is **not entirely green**: `SalesOrderConfirmationTest::test_mysql_json_round_trip_confirms_saved_taxes_and_discounts_from_both_actions` fails its expected success-notification assertion at line 549. It reproduces unchanged when run alone in a fresh isolated schema (one failed case, 19 assertions).

Inspection points to the pre-existing Sales table optimization: `SalesOrdersTable::modifyQueryUsing()` loads `withRowActionFacts()`, adding six computed `withExists` attributes to the model. The unchanged `SalesOrderService::revision()` hashes every model attribute, while the unchanged confirmation service reloads a plain record before comparing revisions. Thus presentation attributes can produce a stale-revision rejection on the table action. These optimized Sales files were already modified in the initial working tree; Phase 5 did not introduce or change this logic. Sales business behavior is deliberately not rewritten under this phase's restriction against unrelated module changes. Treat that existing regression as a separate fix before claiming a fully green application release.

Exact failing-case reproduction, using the established isolated bootstrap:

```powershell
$env:PURCHASE_ORDER_TEST_MYSQL_PORT='33316'
php vendor/bin/phpunit -c phpunit.sales-mysql.xml tests/Feature/SalesOrderConfirmationTest.php --filter=test_mysql_json_round_trip_confirms_saved_taxes_and_discounts_from_both_actions
```

Other final commands were `php vendor/bin/phpunit -c phpunit.vendor-payments.xml`, `-c phpunit.treasury.xml`, `-c phpunit.purchasing-regression.xml`, and `-c phpunit.sales-mysql.xml tests/Feature/SharedAuthorizationPerformanceTest.php`, each with its documented test-port environment variable set to 33316. The complete Sales run used `-c phpunit.sales-mysql.xml` without a file/filter. Required `php vendor/bin/pint --dirty --format agent`, all 17 task-file PHP syntax checks, both translation JSON files, registered supplier routes, `git diff --check`, and `npm.cmd run build` passed. No test assertion was weakened to suppress the Sales failure.

The requested scenarios are covered across the new tests and the reused regression suites: empty/unpaid/settled/partial suppliers; multiple payments and bills; advances, release, legacy reversal and evidenced recovery; exclusion of drafts/cancelled/voided active amounts; cash/credit/mixed intent; supplier/location rejection and atomic rollback; branch/global visibility, branch switching, actor isolation and revocation; existing independent-process allocation/posting/recovery races; idempotent retries; legacy preservation; cutoff/opening reconciliation; deterministic multi-page running totals; and absence of Treasury entries on allocation/release. New tests also exercise actual Filament settlement actions and signed HTTP Livewire pagination/revocation.

Pint, frontend compilation, registered resource routes, translation JSON validation and whitespace checks are part of final verification. Vite reports its existing optional fontaine fallback notice; no dependency was added.

## Performance measurements

The isolated Phase 5 test captures SQL queries/bindings, duplicate executions, SQL duration and wall duration after fixture creation. The dataset has one supplier, one active payment, and 31 posted bills. The GET uses the real Filament HTTP route; pagination uses its signed Livewire snapshot and actual HTTP update endpoint. The benchmark output is `storage/framework/testing/phase5-benchmarks.json` (ignored diagnostic storage). These are single-pass local diagnostics, not production latency percentiles; simultaneous regression migrations caused host contention.

| Surface | Queries | Duplicate executions | SQL ms | Wall ms |
| --- | ---: | ---: | ---: | ---: |
| Read service, one bill | 45 | 23 | 62.41 | 99.34 |
| Read service, 31 bills/page 2 | 45 | 23 | 74.97 | 116.78 |
| Supplier overview GET | 89 | 64 | 91.23 | 614.31 |
| Signed statement page-2 request | 75 | 49 | 89.17 | 334.07 |

The CLI-style service probe intentionally gets fresh authorization facts; the ordinary-user HTTP probes include branch membership and resource/action policy checks. Those checks remain authoritative. The row-growth assertion confirms financial read query count stays constant from one to 31 bills. No per-row financial aggregation, permission lookup, metadata introspection or unbounded statement hydration was introduced. SQL window work still scales with supplier history at the database, even though application memory and page size remain bounded. Further indexing or very-large-history optimization should follow representative execution plans rather than speculative indexes or persistent caching.

## Limits and Phase 6 boundaries

Recognition is based on recorded posting timestamps, not a reconstructed historical accounting period. Ownership-ambiguous or missing-evidence history requires an explicit reconciliation process; it is never automatically adopted. Bill advance selection shows the newest 25 available payments; older payments remain accessible through the canonical paginated Vendor Payments resource and its bill-allocation action. Financial overview links do not grant additional access to their target documents.

Phase 4 recovery remains full amount into the original active account, with an operator-supplied evidence reference. Partial recoveries, bank verification, a different refund destination, supplier credit notes, Accounting periods, GL/journals, exports and automated bank/POS reconciliation remain outside this phase. Terms are stored at the payable bill, not inferred onto historical purchase orders.

Recommended Phase 6 work: define explicit reconciliation/cutover for ambiguous legacy ownership; design supplier credit-note and partial-recovery workflows with durable evidence; add statement export with the same scope/cutoff/window rules if requested; profile larger supplier histories with EXPLAIN before adding justified indexes. Any future Accounting integration must consume these authoritative documents without creating a second cash movement or mutating posted evidence.

No application migration, financial data backfill, commit, push or deployment was performed.

All schemas created by this task were removed by their test bootstraps. The single pre-existing `codex_public_ids_test_purchasing_90476_d82d744a` schema, present before server startup, was preserved. The isolated MySQL server started for this task was shut down cleanly after verification.
