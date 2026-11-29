# Phase 3 - HTML, DOM, and Livewire Rendering Optimization

## A. Identified bottlenecks

The baseline DOM and HTML measurements were collected from the authenticated current application:

| Route | Raw HTML bytes | DOM elements | DOM depth | Livewire components | Livewire snapshot attribute bytes | SVGs | Largest LCP evidence |
|---|---:|---:|---:|---:|---:|---:|---|
| Products | 263,116 | 944 | 38 | 5 | 5,685 | 70 | Filament/Livewire shell and product table |
| Sales Orders | 385,095 | 1,162 | 33 | 5 | 5,056 | 76 | Filament/Livewire shell and sales table |
| Inventory Overview | 189,555 | 817 | 20 | 5 | 3,525 | 70 | Inventory panel |
| POS Terminal | Previous Phase 2 and current DOM probe: 288,600 serialized DOM, 1,700 elements | 1,700 | 24 | 5 | 10,781 | 73 | POS catalog/workspace |

The largest DOM subtrees are the Filament layout/sidebar and the route content page. The large Sales Orders document is primarily consistent with Filament table shell, page shell, navigation, and row presentation markup.

Livewire snapshot attribute bytes were small relative to rendered HTML. The snapshot content is not the largest measured HTML contributor.

## A2. LCP element and timing breakdown

Direct browser observations with a page-init `PerformanceObserver` identified the actual LCP elements:

| Route | LCP element | Text | LCP start | FCP | TTFB | DOM interactive | DOMContentLoaded | Load |
|---|---|---|---:|---:|---:|---:|---:|---:|
| Products | H1 `.fi-header-heading` | Products | 1668 ms | 1252 ms | 992.5 ms | 1301.7 ms | 1529.4 ms | 1578.1 ms |
| Sales Orders | H1 `.fi-header-heading` | Sales Orders | 1484 ms | 1068 ms | 805.3 ms | 1127.4 ms | 1406.8 ms | 1466.6 ms |
| Inventory Overview | P `.fi-header-subheading` | Monitor stock health by product and location... | 1168 ms | 1000 ms | 689.9 ms | 1007.9 ms | 1103.7 ms | 1152.8 ms |
| POS Terminal | SPAN offline status | Offline sales are saved locally and synchronized when connected | 1520 ms | 1220 ms | 926.6 ms | 1217.6 ms | 1373.8 ms | 1455.4 ms |

The direct pass shows the LCP elements are existing text headings/status, not deferred product images or large product cards.

Lighthouse breakdown from existing reports:

| Route | Server response | Parse HTML/CSS | Style & Layout | Script Evaluation | Paint/render |
|---|---:|---:|---:|---:|---:|
| Products | 519-701 ms | 119 ms | 665 ms | 684 ms | 44 ms |
| Sales Orders | 758 ms | 87 ms | 606 ms | 565 ms | Not available |
| Inventory Overview | 1621-1944 ms | 84-110 ms | 471-549 ms | 502-509 ms | 51-71 ms |
| POS cold run | 567 ms | 100 ms | 1155 ms | 964 ms | 58 ms |

Server response is not the dominant component of the 9-10 second Lighthouse LCP by itself. Style/layout and script evaluation are measurable contributors, while HTML parse cost is comparatively small.

## A3. Livewire update payloads

Representative search interactions measured the following live update payloads:

| Route | Interaction | Request bytes | Response bytes |
|---|---|---:|---:|
| Products | Table search | 4,152 | 100,080 |
| Sales Orders | Table search | 3,429 | 79,206 |
| Inventory Overview | Search products/SKU/barcode | 1,711 | 37,888 |
| Stock Explorer | Search `shoe` | 7,346 | 34,630 |

Products and Sales Orders search updates returned large page-level Filament HTML, consistent with table/Livewire rerender costs. Inventory's update was smaller.

Pagination could not be measured because the current result sets did not expose an enabled Next-page control. Filament table pagination defaults were not changed.

A browser DOM-mutation sample recorded 58 mutations during one Products search commit, but Livewire commit timing events were not emitted under the available listener method. Resource-timing did not expose the fetch update, so a precise browser morph duration is not reported.

## B. Implementation and rejected trial

No application optimization was retained.

A supported Filament `ActionGroup` trial was applied to record actions on Products, Sales Orders, and Purchase Orders to test whether grouping repeated row action markup reduced initial DOM.

The trial was reverted because it did not produce a meaningful HTML reduction and introduced a measurable Sales Orders regression:

| Route | Trial DOM | Trial HTML | Baseline DOM | Baseline HTML |
|---|---:|---:|---:|---:|
| Products | 951 | 291,179 serialized DOM | 944 | 289,854 serialized DOM |
| Sales Orders | 1,232 | 357,170 serialized DOM | 1,162 | 342,150 serialized DOM |
| Purchasing | 918 | 250,071 serialized DOM | 918 baseline not historically remeasured | 250,071 serialized DOM |

The Sales Orders Lighthouse medians changed as follows:

| Metric | Before trial | With trial | Change |
|---|---:|---:|---:|
| Lighthouse score | 59 | 47 | -12 points |
| TBT | 350 ms | 796 ms | +446 ms |
| LCP | 10.064 s | 10.061 s | effectively unchanged |
| Speed Index | 3.996 s | 4.306 s | +310 ms |
| Main-thread work | 1736.456 ms | 2669.008 ms | +932.552 ms |
| Bootup/JavaScript execution | 578.804 ms / unavailable | 809.364 ms / unavailable | +230.560 ms |
| Long tasks | 5 | 6 | +1 |

The Products trial had no meaningful Lighthouse improvement:

| Metric | Before trial | With trial |
|---|---:|---:|
| Lighthouse score | 64 | 64 |
| TBT | 340 ms | 327.5 ms |
| LCP | 10.213 s | 10.208 s |
| Main-thread work | 1878.696 ms | 1859.556 ms |
| Network requests | 19 | 19 |

Because the trial increased DOM and caused a clear Sales Orders regression, it was reverted completely. Original table action behavior and authorization callbacks were preserved.

## C. HTML and DOM comparison

Restored final baseline:

| Route | Raw HTML bytes | Serialized DOM bytes | DOM elements | Maximum depth |
|---|---:|---:|---:|---:|
| Products | 263,116 | 289,854 | 944 | 38 |
| Sales Orders | 385,095 | 342,150 | 1,162 | 33 |
| Inventory Overview | 189,555 | 178,519 | 817 | 20 |

No retained implementation changed HTML or DOM size.

## D. Livewire comparison

The measured Livewire component count was five on each representative route. Livewire snapshot attribute bytes were:

| Route | Snapshot attribute bytes |
|---|---:|
| Products | 5,685 |
| Sales Orders | 5,056 |
| Inventory Overview | 3,525 |
| POS Terminal | 10,781 |

No Livewire public properties or update behavior were changed.

No Livewire update response size was safely isolated, so it is not reported as measured.

## E. Lighthouse comparison

Three sequential pre-trial and three sequential trial Lighthouse runs were collected for Products and Sales Orders using Lighthouse 13.6.0, Chrome 158, the existing authenticated local profile, mobile simulation, and simulated throttling.

The Sales Orders trial regression is concrete. It is not a retained implementation result.

The historical/current route limitations remain:

- The measurements are not a controlled pre-change benchmark for existing Phase 1 or Phase 2 code.
- LCP remained around 10 seconds on Products and Sales Orders.
- POS cold/warm and Stock Explorer measurements remain historical or earlier-phase measurements.
- Login, Treasury, Purchase Orders, and unselected routes were not benchmarked in this phase.

## F. Functional verification

Verified after reverting the trial:

- Products route remained at `/admin/products`.
- Sales Orders route remained at `/admin/sales-orders`.
- No horizontal document overflow was observed.
- No remaining icon placeholders were detected.
- No browser console or page errors were captured during the final route navigation.
- Original table action markup and handler configuration were restored.
- The isolated filter smoke script did not conclusively locate localized filter controls, so that interaction is marked as only partially exercised.

POS and Stock Explorer business behavior were not modified.

## G. Remaining limitations

No safe, verified, meaningful HTML/DOM optimization was identified in the representative surfaces.

Likely framework-mandated contributors remain:

- Filament sidebar and panel shell markup.
- Filament table wrappers and action infrastructure.
- Livewire component shells and snapshots.
- Mandatory page layout and navigation.

Additional concerns should belong to later phases:

- Database server-response and query work belongs to Phase 4.
- Redis and cache behavior belongs to Phase 5.
- POS initialization and offline behavior belongs to Phase 6.

The exact LCP subparts and Livewire update response sizes were not available from the existing browser infrastructure without additional instrumentation.

## G2. Optional markup and component findings

### POS

- POS rendered 12 hidden elements totaling approximately 18.7 KB of serialized hidden markup.
- Five dialogs are present.
- The Stock Explorer section inside `terminal.blade.php` is inside `@if (false)` and is not emitted.
- Checkout markup is wrapped in a hidden outer container, but its inner markup is conditionally rendered only when `showCheckout` is true.
- Stock request, checkout, stock-explorer details, receipts, and mobile-specific panels are already mostly conditional or protected by their existing DOM contracts.
- No safe removal is identified; the remaining markup includes required POS JavaScript targets and receipt-print structures.

### Stock Explorer

- Stock Explorer details are already guarded by `showDetails && details`.
- Images use `loading="lazy"`.
- The mobile filter sheet duplicates a subset of desktop filter controls, but the duplicated markup is small and no measured DOM or Lighthouse improvement justifies changing it.
- Independent navigation, search, filters, and matrix behavior are preserved.

### Inventory

- Inventory keeps applied public filter properties and draft public properties for pending filter behavior.
- These properties are duplicated by purpose, but snapshot size is only 3,525 bytes and the behavior is user-visible.
- Removing or merging the duplication would require changing pending-filter semantics and was not supported by a measured HTML or snapshot benefit.

### Mandatory versus application-owned markup

The measured largest DOM subtrees are mostly Filament layout/sidebar/table shell markup. A meaningful portion of route HTML belongs to the required Filament table, navigation, and Livewire shells. The application also contributes route-specific filter, inventory KPI, POS, and Stock Explorer markup, but no measured safe on-demand candidate produced a reduction without risking functionality or DOM contracts.

## H. Final file scope

- Existing substantial worktree changes were preserved.
- No POS, database, Redis, CSS, financial, permission, or transaction logic was modified.
- No application assets changed, so no production build was required.
- `git diff --check` passed.
- No commit or push was performed.

## Completion status

**READY WITH LIMITATIONS**

Phase 3 is complete as a focused verification and negative optimization trial. No application rendering change is retained because the only candidate introduced an actual Sales Orders regression and did not improve the measured HTML/DOM bottleneck. The remaining HTML cost is not conclusively reducible without Phase 4 server-response evidence or unsafe framework/POS contract changes.
