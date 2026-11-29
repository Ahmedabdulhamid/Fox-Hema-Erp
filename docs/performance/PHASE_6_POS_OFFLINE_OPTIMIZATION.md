# Phase 6 - POS Startup and Offline Performance

**Status:** **BLOCKED (broader Phase 6 audit; targeted Phase 6A is complete)**

## A. Scope and safety

- Investigated POS startup, offline catalog loading, client-side search, service-worker setup, and isolated browser regression tests.
- Kept the local Redis cache and session drivers enabled and the queue connection database-backed. `ERP_READ_CACHE_ENABLED` remained locally disabled for a consistent baseline.
- Did not open the POS route in the shared authenticated browser. POS startup can initialize IndexedDB, register the outbox, and synchronize pending records.
- Did not clear browser storage, modify POS records, access production, or change financial, inventory, authorization, branch-isolation, or synchronization behavior.
- Existing changes in `resources/js/pos-offline.js`, `resources/js/pos-shell.js`, and `tests/Support/PosOfflineBrowser.mjs` were left untouched.

## B. Available baseline evidence

The historical Phase 2 POS Lighthouse results are not a controlled Phase 6 baseline:

| Mode | Score median | TBT median | LCP median | TTFB median |
|---|---:|---:|---:|---:|
| Cold | 33 | 7315.78 ms | 10.74 s | 1918 ms |
| Warm | 62 | 236 ms | 10.51 s | 977 ms |

Cold TBT varied from 739.76 ms to 11607 ms. The Phase 2 report notes that cache contexts were not independently reset for every run, so these results indicate historical variability, not a comparable before/after measure.

The P1-01 isolated test-kernel baseline recorded 33 SQL queries and 594.93 ms median request wall time for the POS initial GET, and 14 queries and 195.56 ms for a Livewire refresh. This used one small synthetic dataset and an array cache; it is not browser startup time, realistic catalog performance, or a Redis measurement.

No current cold/warm POS browser timing, catalog-size profile, search latency, or service-worker startup timing was collected. The shared browser was intentionally not used because its IndexedDB and pending outbox state must remain untouched.

## C. Static bottleneck candidates

These are code-path observations, not measured production bottlenecks:

1. `captureCatalog()` fetches catalog pages sequentially and accepts up to 200 pages. The server page size is 50, so the configured upper bound is 10,000 products. `terminal.blade.php` awaits offline-terminal attachment before importing the POS shell, which can defer shell readiness while catalog work runs.
2. `PosTerminalCatalog::offlineCatalogPage()` loaded each variant with `ProductVariant::with('product')->findOrFail()` inside its item loop. The query amplification was confirmed and resolved in §G after restoring the isolated database and adding focused regression coverage.
3. `renderProducts()` rebuilds category/brand/size/color facets and constructs lowercased searchable text while processing products on each render, including search input events. No representative catalog benchmark was available to establish the impact or memory cost of caching these values.
4. Startup and later catalog/stock events can invoke `refreshLocalStock()` multiple times. Their effect on initial responsiveness was not isolated from IndexedDB, image caching, catalog transfer, or synchronization.

No optimization is claimed from these observations alone.

## D. Verification

Passed:

- `node --test tests\\Support\\PosHistoryRegression.mjs tests\\Support\\PosQuantity.mjs`: 6 tests passed.
- Isolated POS lifecycle browser test: passed. Initial mount made 6 local test-server requests; remount made 2; a 3-second idle interval generated 0 requests and 0 outbox requests.
- Isolated stale-scope and shift-change browser tests: 2 passed. Pending records remained protected, and synchronization required owner verification.

Not fully verified:

- The isolated `offline sale is stored across shell reload and synchronized once on reconnect` browser test failed when attaching its synthetic second device. Its fixture writes a second-scope catalog but does not set that panel's `data-pos-context` or change the `fox_pos_context` cookie from the first scope. `attachOfflineTerminal()` rejects this unverified context, so the test never reaches the intended second-device UI or reload assertions. This is a test-fixture mismatch with the current context guard, not evidence that the offline sale flow passed.
- No authenticated live POS browser navigation, production-like database/catalog fixture, or real startup timing was used.

## E. Retained changes

No optimization was retained during the original Phase 6 audit. The targeted Phase 6A change is documented below. Broader POS startup/browser optimization remains incomplete.

No financial calculations, inventory behavior, authorization, branch boundaries, IndexedDB contents, outbox records, synchronization behavior, queue connections, or production settings were changed.

## F. Original unblocking criteria for broader Phase 6 work

These criteria remain relevant to broader startup/browser optimization, not the completed Phase 6A database-path change:

1. Provide an isolated browser profile and a disposable database fixture with representative catalog cardinality. Keep it separate from the shared operational browser and database.
2. Correct the synthetic second-device fixture so its context cookie and `data-pos-context` match the authorized scope, then rerun the focused reload/synchronization test.
3. Record repeatable cold and warm startup timings, search latency at representative catalog sizes, catalog page and IndexedDB write counts, and service-worker readiness. Preserve IndexedDB/outbox contents between runs unless the disposable profile is being recreated.
4. Optimize only the path shown by those measurements and rerun the focused scope, checkout, offline persistence, and synchronization tests.

## G. Phase 6A - Targeted offline catalog N+1 optimization

**Status:** **IMPLEMENTED AND VERIFIED**

### Root cause and implementation

`queryProductPage()` already eager-loads each product's variants and their presentation/stock relationships, and sets the parent product relation on each `ProductVariant` before serializing it. `offlineCatalogPage()` discarded those model instances and then called `ProductVariant::with('product')->findOrFail()` per serialized variant. This caused one repeated variant SELECT and one repeated product eager-load SELECT per variant.

The offline path now asks `queryProductPage()` to return an internal variant-ID-to-model map. It reuses those already-loaded models and their `product` relations for pricing, then removes the internal map before returning the public payload. A single scoped `select('id')->findOrFail()` checks the unique serialized IDs in a batch, preserving the missing-model exception behavior; a missing in-memory map entry also raises `ModelNotFoundException`. The check uses the model's normal query scopes. Other `queryProductPage()` callers keep the default response shape and do not collect the map.

Product selection, ordering, pagination, SKU/barcode, unknown-size and unallocated filtering, price/tax/discount calculations, stock, images, and authorization were not changed.

### Downstream query review

- `SellingPriceResolver` reads the product relation already set on each loaded variant; no additional product query is needed.
- `SalesLinePricing` delegates to `CommercialLineCalculator`. Discount resolution receives no explicit `discount_id` in this catalog path, so `CommercialDefinitions::discount()` resolves product defaults per line. Replacing that with an explicit null could change default-discount selection and validation failures; it was not changed.
- Taxes are selected using the page's precomputed product tax IDs. No tax calculation or request-cache behavior was changed.
- Product and variant eligibility, variant ordering, size/color/image loading, and location-scoped stock availability are established in `queryProductPage()` before the serialized IDs are collected. No stock, authorization, pricing, tax, or discount query was broadened or modified.
- The target PHP file and the POS checkout test file already had unrelated uncommitted changes. The `offlineCatalogPage()` method itself was unchanged in that existing diff; those user changes were preserved.

### Same-fixture query measurements

Measurements ran against the same isolated fixture and configuration in a disposable MariaDB 10.4.32 instance on `127.0.0.1:33316`. Its data directory was `storage/framework/testing/offline-pilot-d25ce4d288d64cfc9f0dfaf23d62ebc1`; the development server uses `C:\xampp\mysql\data` on port `3307`. The test bootstrap created and dropped a uniquely prefixed `codex_public_ids_test_*` schema. The protected `fox_hema_pos` and `e_commerce` schemas were absent from the isolated server. The full migration bootstrap, including document-numbering setup, succeeded; no bootstrap or migration repair was needed.

The table gives one three-run measurement pass. Query totals and per-pattern counts were stable; local timing was noisy across repeat passes, so no wall-time or SQL-time improvement is claimed.

| Fixture | Path | SQL queries | Variant lookups | Product eager-loads | Repeated variant/product fingerprints | SQL time median | Wall time median | Peak allocated memory |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| 1 product / 1 variant | Before | 22 | 1 | 1 | 0 / 0 | 13.56 ms | 37.63 ms | 16 MiB |
| 1 product / 1 variant | After | 21 | 1 batched ID check | 0 | 0 / 0 | 17.02 ms | 42.12 ms | 16 MiB |
| 3 products / 5 variants | Before | 38 | 5 | 5 | 4 / 4 | 30.17 ms | 78.18 ms | 16 MiB |
| 3 products / 5 variants | After | 29 | 1 batched ID check | 0 | 0 / 0 | 19.02 ms | 55.13 ms | 16 MiB |

The five-variant query count fell by 9 (38 to 29); repeated variant and product lookups fell from 4 each to 0. A second post-format pass still measured 38 to 29 queries, but its one-variant SQL-time median was 232.61 ms before versus 336.53 ms after (wall time 505.89 ms versus 614.19 ms), and its five-variant SQL-time median was 26.22 ms before versus 46.32 ms after (wall time 72.69 ms versus 103.58 ms). Timing was therefore not repeatable enough to claim a speedup. `memory_get_peak_usage(true)` reported 16 MiB for both paths; its allocator granularity yielded a 0-byte delta and cannot establish a smaller actual working set.

Sanitized SQL fingerprints (lowercase, dequoted, whitespace-normalized; integer `IN` lists normalized to a placeholder):

- Before variant lookup: `62031bc9fc5d6673e3b9be426dac62dd6ccb8cddb5d13fbd677b7697669e9e71`
- Before product eager-load: `8c2e916a5c37807e1dc8dc20e44c76bc4ed02869bb6c3c31acb769003ccc1598`
- After batch ID check: `addfdee94de74940ef8b6e2b6569f5af410a6a331f0ff36300eab8de2cdb70b3`
- After product eager-load: none

### Payload and regression verification

The measurement test reconstructs the former per-variant `with('product')->findOrFail()` pricing path on the same fixture and asserts exact array equality with the optimized response. Both response hashes matched before/after within each fixture: `4e54dfba85af179495eace8f5cf20ae0bd29104f465e7c9dfa56e291f9b68567` for one variant and `3111edab5e24a4ec2e5c1db18e3e41065df375265130c7da886bf4c592bded57` for five variants.

Passed:

- `php -l app\Modules\POS\Services\PosTerminalCatalog.php`
- `php -l tests\Feature\PosCheckoutTest.php`
- `php artisan about --only=environment` (Laravel booted successfully)
- `vendor\bin\pint --format agent app\Modules\POS\Services\PosTerminalCatalog.php tests\Feature\PosCheckoutTest.php` (only the specified PHP files)
- Focused isolated PHPUnit run: 3 tests passed, 47 assertions. Coverage includes multiple products/variants, exact legacy payload equivalence, pricing/taxes/discounts/stock, ordering/pagination, unknown-size and unallocated variants, missing-model failure, query-count growth, and restricted-branch authorization.
- `git diff --check`

The broader POS Livewire test previously failed before catalog generation because its request had no session store; the separate offline discount/sync test also has existing validation-fixture failures. They were not used as evidence for or against this service-level change. No financial or inventory calculation, checkout, synchronization, Redis, queue, production, or frontend code was changed.

### Remaining query candidates

- Default discount resolution still runs per pricing line when `discount_id` is omitted. It was left unchanged to avoid changing financial selection/validation semantics.
- Tax selection can still depend on request authorization-boundary caching; no tax calculation or caching changes were made.
- Product/variant, size/color/image, and location-scoped stock data are already eager-loaded by `queryProductPage()`; the per-variant product/variant refetch is eliminated.

## Final status

**IMPLEMENTED AND VERIFIED — Phase 6A.** The broader Phase 6 startup/browser audit remains blocked on its separate browser-profile and timing criteria.
