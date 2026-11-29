# Phase 4 integration design

VendorPayment remains the Purchasing document; TreasuryOperation and TreasuryEntry remain the only money ledger. The Payments Foundation DTO and unbound gateway contract remain foundation-only. No generic Payment is fabricated.

New drafts require an explicit immutable treasury_account_id, included in the draft fingerprint. Existing unlinked posted payments remain historical evidence and are never adopted or debited. Existing unlinked drafts cannot post: recreate them through the new workflow. Treasury-disabled installations fail closed for new settlement.

Treasury gains an additive unique vendor_payment_id foreign key, in a Treasury-scoped migration after its foundation tables (the module migrator runs Purchasing before Treasury). A controlled vendor disbursement entry point validates durable Purchasing evidence, then uses the existing Treasury draft/post engine. Posting locks the module registry, vendor document, method/supplier evidence, Treasury operation and accounts; the registry lock serializes all financial writes. One shared transaction with three deadlock attempts commits both lifecycles, links, entries and audits. Stable draft UUID identifies the Treasury operation; fingerprints bind amount, account, date, actor and document. Allocation remains Purchasing-only.

Only cash methods with branch/central cashboxes and bank_transfer methods with bank accounts are supported. Cards, wallets, other methods and generic location cashboxes fail closed. Location-owned accounts must match the payment location unless the actor has explicit Treasury cross-location operation authority; central accounts require that authority as well. Treasury view-all permission alone never permits spending. Existing Treasury authorization, EGP, active-account and nonnegative balance rules apply.

An ordinary business void must never return money. Treasury-backed payments reject the old reverse entry point. A separate full verified-recovery workflow requires a nonempty recovery evidence reference, reason, Purchasing reversal authority and Treasury reversal/post authority. It appends the existing Treasury compensating reversal and marks the document void atomically; original allocations remain immutable and stop affecting balances under the existing void policy. Recovery must be to the original active account and for the full amount. Partial recoveries, recovery to another account and unpaid-document correction require a future separately approved workflow. Generic Treasury reversal of linked vendor disbursements is blocked outside this orchestration.

Inspection found no vendor-payment Filament resource or payment actions in the existing Purchasing UI. Add one canonical resource within the existing Purchasing resource structure, using the existing services, rather than a parallel payment implementation. Posted fields are read-only. Linked movement evidence is shown only after both Purchasing and Treasury viewing authorization.

Pre-integration regressions: investigate strict JSON-object ordering in purchase-order retry comparisons and price clearing in the product/mode reset callback. Confirm both on an isolated native MySQL schema before production changes. No application database migration, seeding, balance change, commit, push or deployment is authorized.

## Implementation report

1. Both Purchasing regressions were real production defects, reproduced on native MySQL 8.0.43. Purchase-order creation compared JSON objects with strict insertion order, although MySQL reorders object keys. Reuse the existing recursive snapshot normalization, preserving list order and scalar types. Product/mode switching explicitly reset unit_price; remove that reset while retaining variant, discount and tax resets. The original two tests passed before integration began. Conflicting prices remain rejected under the same submission identity.

2. VendorPaymentService now orchestrates synchronous Treasury posting. VendorPaymentTreasury validates sources, authorizes movement viewing and recovery, and restricts Treasury compensation to the controlled Purchasing workflow. TreasuryService reuses its draft/post/reverse machinery for the reserved vendor_payment source. The existing TreasuryPaymentGateway/PostedPaymentReference contract remains unchanged, and no generic Payment is created.

3. Additive migration: app/Modules/Treasury/Database/Migrations/2026_10_25_121117_add_vendor_settlement_links.php. It adds nullable vendor_payments.treasury_account_id and recovery_reference, plus nullable unique treasury_operations.vendor_payment_id. Both foreign keys restrict deletion. No historical row is assigned an account or movement. Rollback refuses automatic destruction of settlement evidence.

4. Lifecycle: validate exact draft amount and ownership; require explicit account; fingerprint the immutable draft; save draft. Posting reloads and locks the document, rechecks Purchasing and Treasury authority, activation and method compatibility, verifies its fingerprint, marks it posted and posts its Treasury disbursement inside one transaction. Any error rolls back both modules and their audit events. Authorized retries return the same vendor document and check its original linked movement.

5. Sources: active EGP branch cashbox/central cashbox with cash, or bank account with bank_transfer. Treasury requires current active actor/team membership, active locations, account-view and action permissions. Central/other-location accounts additionally require Treasury all-location viewing and operation authority. Purchasing mutation remains constrained to its existing location policy. Cards, wallets, other methods and generic warehouse/location cashboxes are rejected. No default account is selected.

6. Idempotency: immutable vendor UUID and idempotency key, canonical draft/Treasury fingerprints, unique vendor link, unique Treasury source identity and unique reversal link. Account balance is read from the existing posted ledger under locks; bank and cash balances cannot go negative. The shared registry lock serializes financial and access changes, existing account locks are deterministic, and outer transactions retry deadlocks three times. No queues or best-effort dual writes are introduced. Existing Treasury fingerprints exclude the new vendor link when it is null, preserving pre-Phase-4 fingerprints.

7. Allocations: no allocation service or balance-engine change. Posting creates the supplier advance regardless of allocation. Later allocations, partial/multiple invoice settlement and immutable tranche releases create no additional Treasury entries. Existing void semantics exclude original allocation tranches from live balances without deleting or rewriting their evidence.

8. Recovery: reverse() rejects Treasury-backed payments. recover(actor, payment, UUID, reason, recoveryReference) records a full verified return to the original account. It requires both Purchasing reversal and Treasury reversal/post permissions, a reason and a nonempty evidence reference. Treasury appends one compensating entry before Purchasing records void/recovery actor, time, reference and fingerprint. Original posting and allocation evidence remain. Generic Treasury reversal cannot independently reverse a vendor disbursement. Recovery races and conflicting retries cannot create a second return of funds.

9. Legacy: posted unlinked records are never reposted, backfilled or deducted. Existing managed supplier history and allocation rules continue to work without inventing Treasury evidence. Unlinked drafts must be recreated with an explicit source before posting. Older ownership-ambiguous records retain their existing fail-closed reconciliation rules. Legacy bookkeeping reversal remains the existing unlinked workflow and never credits a Treasury account.

10. Filament: inspection found no prior vendor-payment resource. The new canonical resource lives under Purchasing/Filament/Resources/VendorPayments and uses the existing payment services. Its list/create/view pages provide source selection, currency and authorized balances, posting confirmation, linked disbursement/recovery UUIDs, historical/unlinked filtering and an explicit verified-recovery action. There is no edit/delete route or bulk mutation. Arabic/English labels and panel admission for the existing payment-view permission are included. PaymentMutation presents business and permission errors without exposing implementation details.

11. Authorization: a VendorPaymentPolicy is registered through AppServiceProvider. Service checks remain authoritative regardless of UI policy. Draft creation requires Purchasing view/create and Treasury account view/create; posting additionally requires Purchasing post and Treasury post. Recovery requires Purchasing reverse and Treasury reverse/post. Movement viewing reloads durable payment ownership and checks both modules. Balance display independently requires Treasury balance permission. Ordinary users receive no new grants; global administrator behavior remains under the existing module access services.

12. Changed production files: PurchaseOrderService; PurchaseOrderForm; VendorPayment; VendorPaymentService; new VendorPaymentTreasury; TreasuryService; TreasuryOperation; the additive migration above; new VendorPaymentPolicy; AppServiceProvider; AccessManagement User panel permission list; new PaymentMutation; VendorPaymentResource and its three pages; lang/en.json and lang/ar.json. Changed tests: PurchaseOrderManagementTest, VendorPaymentsTest, VendorPaymentConcurrencyTest, VendorPaymentWorker, TreasuryMigrationTest, phpunit.vendor-payments.xml; new VendorTreasurySettlementTest and phpunit.purchasing-regression.xml. Required dirty-file Pint also normalized formatting in the pre-existing config/debugbar.php.

13. Deliberate limitations: recovery is full-amount, into the original active EGP account only. Evidence is an authorized operator attestation/reference, not an automated bank/supplier verification integration. Partial recovery, account changes, historical reconciliation, physical-custody validation, Supplier Dashboard, Sales/POS integration and Accounting are outside this phase. Managed draft fields remain immutable, matching the existing service; corrections require a new draft. The registry lock favors correctness over write throughput. Privileged direct SQL remains the existing administrative trust boundary; normal and quiet model writes are protected, and Treasury ledger triggers remain intact.

14. Verification and Phase 5 readiness: all required isolated suites completed successfully. Phase 4 is ready for Phase 5 development within the explicit recovery/reconciliation limits above. Deployment remains unapplied: the additive migration must be reviewed and applied through an authorized release. No development or production migration, seeding, balance modification, commit, push or deployment has been performed.

| Final isolated suite | Passed | Skipped | Assertions |
| --- | ---: | ---: | ---: |
| Vendor payments, integration, UI and concurrency | 49 | 0 | 286 |
| Treasury foundation, migrations, seeders and concurrency | 62 | 0 | 340 |
| Purchasing, Payments Foundation and AccessManagement regressions | 243 | 1 | 2373 |
| Total | 354 | 1 | 2999 |

The original two Purchasing regression cases also passed a focused rerun with 16 assertions, including conflicting-price rejection. Required Pint finished with result=passed. Task-file PHP syntax checks, translation JSON validation, all three registered resource routes and git diff --check passed. The test database engine was native MySQL 8.0.43. The workspace-local test server was stopped after all suites completed; disposable schemas were removed by their bootstraps.

### Regression runner isolation

The first broad 244-test selection produced 235 passes, eight fixture-count/setup failures and one skip. Existing Purchasing workflow helpers leave committed rows; later transaction-based migration/seeder tests assume empty tables. All eight failed cases passed unchanged in a fresh schema (eight tests, 128 assertions). The new phpunit.purchasing-regression.xml runs those transactional cases before schema/committed workflows, with process concurrency last; its final full run passed 243 tests with one existing skip and no failures/errors. No production behavior, test expectation, database trigger or financial constraint was weakened to resolve this runner issue. Dedicated Treasury and vendor-payment runners remain separate; mixing committed Treasury concurrency fixtures with Purchasing helpers that DELETE tables is not supported.

The one pre-existing Purchasing skip is test_real_mariadb_concurrent_numbering_and_locking in PurchaseOrderManagementTest: its own message says it does not exercise concurrent PO numbering. Real vendor posting, withdrawals, allocation caps and recovery races execute with independent PHP processes and native MySQL transactions.

Reproduction commands on a local isolated MySQL server listening at 33316:

```powershell
$env:VENDOR_PAYMENT_TEST_PORT = '33316'
php vendor/bin/phpunit -c phpunit.vendor-payments.xml
php vendor/bin/phpunit -c phpunit.treasury.xml
php vendor/bin/phpunit -c phpunit.purchasing-regression.xml
```

Both bootstraps create uniquely named test schemas and drop only their own schema at shutdown. The normal application database is never selected by these runners. Apply the new additive migration only through a separately authorized release before using the new payment workflow; it was intentionally not applied to development or production here.
