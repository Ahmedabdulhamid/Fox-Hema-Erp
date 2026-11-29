# Product Excel import — Phase 2 delivery

Implemented for the shared product catalog. Each product group commits independently and atomically. Imports create products, generated variants, assignments and uploaded images through the existing product services. They do not update existing products or post inventory, receiving, valuation, treasury or sales entries.

No deployment, operational migration, operational import, commit or push was performed. Existing uncommitted work was preserved. The unavailable testing skill's reading prerequisite was waived by the user; isolation and testing requirements remain in force.

## Files and integration

New files:

- `config/product-import.php`
- `app/Modules/Products/Database/Migrations/2026_11_20_010912_create_product_import_tables.php`
- `app/Modules/Products/Database/Factories/ProductImportFactory.php`
- `app/Modules/Products/Database/Seeders/ProductImportSeeder.php`
- `app/Modules/Products/Models/{ProductImport,ProductImportEntry,ProductImportRow,ProductImportAsset}.php`
- `app/Modules/Products/Policies/ProductImportPolicy.php`
- `app/Modules/Products/Services/{ProductImportAccess,ProductImportStorage,ProductImportWorkbook,ProductImportValidator,ProductImportManager,ProductImportProcessor,ProductImportRecovery,ProductImportImageAllocation}.php`
- `app/Modules/Products/Jobs/RunProductImport.php`
- `app/Modules/Products/Console/Commands/RecoverProductImports.php`
- `app/Modules/Products/Filament/Resources/Products/Pages/ImportProducts.php`
- `app/Http/Controllers/ProductImportDownloadController.php`
- `resources/views/products/import-products.blade.php`
- `lang/{en,ar}/product_import.php`
- `tests/Feature/{ProductImportTest,ProductImportWorkerTest}.php`
- `tests/Support/ProductImportWorker.php`
- This delivery document.

Existing integration files changed:

- `ProductPermissions.php`: dedicated `products.import` permission, registered through the existing module registry.
- `ProductImageManager.php`: record import allocation intent before opening a new public image file; existing image ownership and backup-aware cleanup remain authoritative.
- `ProductManagementServiceProvider.php`: scoped allocation context, immutable import policy, recovery command and scheduler registration.
- Products `ListProducts.php` and `ProductResource.php`: one permission-gated **Import Excel** action and its resource page.
- `config/queue.php`: `products_database` connection, dedicated `products` queue, retry-after 180 seconds, after-commit dispatch.
- `routes/web.php`: authenticated, throttled, authorized template/example/source/error downloads.
- `lang/en.json`, `lang/ar.json`: permission label.

Paths above for product classes are relative to `app/Modules/Products` unless otherwise specified. Some integration files already contained unrelated uncommitted changes; this inventory describes this task's additions only.

## Database and permissions

The single new migration creates five infrastructure tables: `product_imports` (owner/team, fingerprint, state and leases), `product_import_rows` (physical workbook rows), `product_import_entries` (per-product payload hash, attempts, compact counts and committed result), `product_import_assets` (private immutable uploads), and `product_import_slots` (single global processing lease). It does not alter product or financial schemas.

`products.import` supplements existing product view/create and applicable variant, price, reference-cost, image, tax and discount permissions. Import permission does not override those permissions. Tax/discount definitions retain their own granular access and eligibility checks. The actor, module, account and captured branch/team authorization are checked during preview, Start, retry, downloads and each product's execution. The queue restores its previous authentication and permission context afterward.

Owners can see imports in their authorized team context. Global super administrators can administer history across contexts under existing project conventions. Source downloads additionally require reference-cost visibility because a source workbook may contain costs. No public path serves the private import root.

## Employee workbook contract (current)

The import page downloads `products-v2-ar` or `products-v2-en`, marked in Instructions A1. Arabic is the primary localized experience; explicit Arabic and English download links are available. Worksheet names remain stable, while visible headings and dropdown values are localized server-side. Employees never enter SKUs, product/variant/image keys, UUIDs, or database IDs.

| Sheet | Employee columns, in order (English labels) |
| --- | --- |
| Products | Product Name, Description, Brand, Category, Product Status, Pricing Mode, Shared Selling Price |
| Variants | Product Name, Color, Size, Sale Price, Reference Cost, Variant Status |
| ProductTaxes | Product Name, Tax |
| ProductDiscounts | Product Name, Discount |
| Images | Product Name, Color, Size, Image Filename, Primary Image, Image Order, Image Description, Image Target |

Instructions and References accompany these sheets. Preserve their generated contents and localized column order. References is hidden, contains only authorized eligible choices, and includes internal UUID bindings for the six reference catalogs. Those bindings prevent an old template from silently selecting a different record with the same label. They are metadata, not employee input. Editing a hidden binding cannot bypass current permissions, UUID eligibility, or domain validation. Download a fresh template after catalog changes; create missing references only through existing administrative pages.

Fill Products first, with one unique name per workbook after Unicode NFKC normalization, whitespace collapsing, trimming, and case folding. Child sheets select those names from the same workbook. Names may include Arabic, spaces and punctuation. Missing, renamed, duplicated, and pasted invalid relationships are rejected with physical sheet/row messages. Preview creates no catalog records. Catalog product names need not be globally unique and are never used to update existing products.

Categories use full ancestor paths (for example `Men / Sneakers`) to distinguish duplicate leaf names. Taxes and discounts use `Name ? Code` and existing assignment eligibility. Any remaining normalized label ambiguity is excluded and rejected, never resolved by choosing the first record. Lists are bounded to 5,000 eligible records per catalog; larger catalogs require an explicit alternative design rather than silent truncation. Brand/category/color/size view permissions and tax/discount assignment permissions still apply.

Statuses, pricing modes, variant activity and primary-image values use localized dropdown labels. The parser accepts the Arabic or English business labels, never technical `0`/`1` values in v2. Blank defaults are draft product, active variant, per-variant pricing and non-primary image. Active products and variants still pass existing commercial eligibility checks. Fixed selling price requires the shared price and blank variant prices; per-variant pricing requires each variant price. Reference cost retains its existing granular permissions and does not create inventory valuation transactions.

Numeric cells are accepted for ordinary sizes/prices; Arabic digits and the Arabic decimal separator are normalized for prices and sort order. Excel stores only about 15 significant numeric digits. Use Text for long exact decimals; the server cannot recover precision already rounded by an editor. Prices still pass existing nonnegative decimal precision rules; grouping separators and unsupported numeric formats are rejected.

### Dynamic dropdown compatibility

All child Product Name dropdowns use the workbook-scoped `ImportProducts` named range and a bounded `OFFSET`/`COUNTA` formula over Products A2:A2001 (configured product maximum). New names become available without editing validation. Keep Products rows contiguous: blank gaps can cause COUNTA-based ranges to omit later names. Reference and localized-value lists use bounded named ranges on References. Stop validation improves editing, but pasted values are always revalidated server-side. No macros, external links, FILTER/UNIQUE, or INDIRECT are required.

This uses conventional Excel/WPS named-range validation rather than newer dynamic-array features. Microsoft documents [OFFSET/COUNTA dynamic ranges](https://learn.microsoft.com/en-us/troubleshoot/microsoft-365-apps/excel/create-dynamic-defined-range); WPS documents [dropdowns and named ranges](https://www.wps.com/office-quick-solution/excel-data-problems/how-to-create-a-client-overview-sheet-with-dropdowns-and-vlookup/). Generated OOXML, formulas, RTL/LTR views, bounded ranges, parsing and import round trips are tested. Interactive Microsoft Excel and WPS desktop behavior has not been verified here; test the actual supported editor builds before rollout. Renaming worksheet tabs, removing metadata or converting to another format is unsupported.

### Automatic identity and legacy compatibility

`ProductImportProductIdentifiers` generates a UUIDv5 using the immutable random import-operation UUID as its namespace and the normalized workbook name as transient lookup input. The final opaque product SKU is `PRD-` plus 32 hexadecimal characters. It does not contain the product name or row number. Rows can be reordered without changing identities within an operation. Accepted resolved keys and UUIDs are persisted and canonically hashed before Start, and revalidated against current permissions and references at execution. The SKU database unique constraint and existing catalog locks protect concurrent writes. Separate operations may create separate products with the same business name; there is no name-based catalog merge. Existing variant SKU/EAN13 generation remains unchanged.

Variants resolve to the imported product plus existing color/size UUIDs, including nullable dimensions, then receive stable internal keys. Existing simple/dimensional and duplicate-combination rules remain authoritative. Image keys derive from the operation-scoped product identity, target and filename, not row position. Duplicate or conflicting images are rejected by existing validation.

Explicit `products-v1` workbooks remain supported with their exact technical headers and semantics. Their product_key remains the caller-supplied default_sku, UUID fields remain UUIDs, and numeric identifier/price cells remain rejected. `legacyTemplate()` is retained for explicit integration use; employee-facing downloads produce v2 only. The manager fingerprint namespace/version constant remains unchanged, preserving deduplication of previously submitted v1 files; v2 format and locale are covered by the source workbook hash. No schema migration is needed for this enhancement.

## Images and storage

Upload the workbook and multiple separate JPEG, PNG or static WebP files. `Images.upload_name` must exactly match the original uploaded filename, including case. Filenames are labels only; storage uses server-generated UUIDs. Case-ambiguous duplicate uploaded names and duplicate image content within a product are rejected. Unreferenced uploads generate warnings. A file can be referenced by different products; each attachment gets its own normal product image.

In v2 select Product Name and leave Color/Size blank for a general product image, or select the imported variant's dimensions. Image Target defaults to Product image when both dimensions are blank, otherwise Variant image. To target a simple variant with no dimensions, explicitly choose Variant image; this removes ambiguity without employee keys. Product image with dimensions is rejected. Alt text and sort order retain their semantics; Yes requests one primary image within the product or variant scope. The example references `sample-cover.png` and `sample-variant.png`; upload the supplied distinct images or remove those example rows. Legacy v1 retains explicit variant_key/image_key fields and 0/1 primary values. Image ownership and primary-image behavior still use the existing image manager.

The default private root is `storage/app/private/product-imports`. Workbook and image hashes are verified before use. No URL fetching, ZIP image bundle, embedded workbook image, SVG, animated image, macro, formula cell or external link is accepted. Only the fixed bounded dropdown named-range formulas generated by the application are allowed; arbitrary named formulas and validation expressions are rejected. The bounded OOXML inspection also rejects entities, embedded objects, malformed relationships and excessive archive/worksheet expansion. GD must decode image contents; extension alone is insufficient.

Defaults: 10 MiB XLSX, 128 MiB archive expansion, 2,000 archive entries, 30,000 physical data rows, 2,000 products, 10,000 variants, 100 variants/product, 500 uploaded images, 20 images/product, 5 MiB/image, 100 MiB total uploaded images, 25 million decoded pixels/image and maximum dimension 10,000. Admission allows three active imports globally and one per actor, requires 1 GiB free private disk plus workload reserve, and rate limits upload/retry requests.

## Idempotency, transactions and recovery

The durable unique fingerprint covers workbook SHA-256, template version and sorted image filename/hash pairs. Repeated identical submissions return the authorized existing record. Start transitions once; duplicate job deliveries do not recreate successful groups. Canonically hashed accepted payloads are immutable. Per-product attempt reservation is durable; the product aggregate, variants, assignments, image rows and successful result ledger commit in one outer database transaction. Existing catalog locks and uniqueness constraints also arbitrate concurrent manual product creation.

Chunks process at most 25 products and approximately 100 variants, yielding after a 45-second budget between products. A large product is never split across transactions. Preparation streams staging batches of 200 infrastructure rows and validates 25 product groups per checkpoint. Completed validation groups and staging phase persist across continuation jobs. No raw bulk insert bypasses domain product creation services.

Before the image manager opens a public file, a private allocation intent is flushed and atomically renamed to a manifest independently of the product transaction. After rollback or OS termination, reconciliation checks the ledger and current image reference under a fenced lease. Referenced committed files remain; orphan files use existing backup-aware cleanup. Partial unpublished intent files cannot correspond to a started public write. Protected backup references retain their manifests until cleanup is safe. Recovery never sweeps arbitrary public files.

Job retries and product/validation attempts are bounded at three, with 15/60/180-second backoff. A failed queue job or three consecutive abandoned leases without progress pauses the import for explicit authorized retry. Successful groups are never reset by retry. The scheduler recovers expired leases and lost continuation dispatches. Lease tokens and import/entry locks prevent stale workers from overwriting committed results.

Unaccepted previews expire after 24 hours; accepted source files and detailed payloads expire 30 days after Start. Cleanup removes private workbook/assets/parser files and detailed row/payload/error data. **Compact history, counts, generated results, fingerprints and idempotency records remain indefinitely**, as explicitly selected by the user. There is no automatic compact-history purge. Public images referenced by created products remain independent of source retention.

## Deployment setup — instructions only, not executed operationally

Use the normal reviewed deployment process. This implementation has not been deployed. Confirm required existing product/image/queue migrations already exist, then apply only the new import migration when appropriate:

```sh
php artisan migrate --path=app/Modules/Products/Database/Migrations/2026_11_20_010912_create_product_import_tables.php --force --no-interaction
php artisan db:seed --class='App\Modules\Products\Database\Seeders\ProductImportSeeder' --no-interaction
```

The seeder uses the existing module registry. It registers permissions, including the project's existing super-admin synchronization, and does not grant importing to retail roles. Assign `products.import` and necessary granular permissions through the existing role workflow. `PRODUCT_IMPORT_ENABLED=false` disables access for a staged rollout; default is enabled after deployment.

Web, worker and scheduler must use the same application database and persistent private/public local filesystem. `products_database` intentionally uses the application's configured database; it must never point at `e_commerce`. Ensure the private root cannot be served by the web server. PHP needs GD, fileinfo, XMLReader, ZIP and intl (Unicode name normalization). No Composer or JS dependency was added.

Start **one** dedicated worker on Linux, WSL or a container with PCNTL for enforced Laravel timeouts. Do not add `products` to a default worker that handles POS work:

```sh
php -d memory_limit=384M artisan queue:work products_database --queue=products --sleep=2 --tries=3 --backoff=15 --timeout=120 --memory=256 --max-time=3600 --max-jobs=250 --no-interaction
```

For Supervisor, set `numprocs=1`, the application's working directory and service user, `autostart=true`, `autorestart=true`, `stopasgroup=true`, `killasgroup=true`, and `stopwaitsecs=150`; configure log rotation and the correct PHP executable. The queue's retry-after is 180 seconds and import lease is 240 seconds. Preserve timeout < retry-after < lease when tuning. PHP's hard memory limit protects a single job; Laravel's worker memory limit recycles between jobs.

Run the application's existing scheduler every minute:

```cron
* * * * * cd /path/to/app && php artisan schedule:run >> /path/to/scheduler.log 2>&1
```

The Products provider registers `products:recover-imports` every minute with overlap protection. Keep the existing backup-aware image cleanup process operating as well. There is no operational worker or scheduler started by this task.

Configure PHP, Livewire and reverse-proxy request limits for the intended batch size: workbook up to 10 MiB, each image up to 5 MiB, aggregate image bytes up to 100 MiB, plus multipart overhead. PHP `max_file_uploads` defaults can be much lower than 500; it and temporary-upload request behavior must support the chosen limit (at least 501 simultaneous files when using one request for the full batch). Confirm upload count, request body size, timeouts, temporary disk quota and temporary-file cleanup in the actual host. A deployment may deliberately expose a lower operational upload limit. Monitor private disk usage, queue age, failed jobs, paused imports, cleanup logs and POS latency.

## Original Phase 2 verification and measurements (historical)

Tests use the repository's existing `UsesIsolatedDatabase` patterns and `TreasuryDatabaseBootstrap.php`, not SQLite or an operational database. The bootstrap generates random `codex_public_ids_test_treasury_*` schemas on a fresh dedicated loopback MariaDB instance at port 33316, forces test configuration, refuses fallback and drops its own schema at shutdown. Child workers additionally verify the actual database name, local host/port and test-only storage roots.

Coverage includes authorization and forged requests, Arabic, exact template/parser behavior, price/cost permissions, tax/discount validation, image ownership and primary scopes, independent group rollback, durable retries, concurrent duplicate/manual creation, revocation, actual OS process termination before/after commit, private expiry and permanent compact-history retention. The POS measurement runs in its own disposable process/schema to preserve append-only treasury triggers; no triggers are disabled or changed.

Executed regression commands:

```sh
php artisan test --compact tests/Feature/ProductImportTest.php
php artisan test --compact tests/Feature/ProductImportWorkerTest.php
php artisan test --compact tests/Feature/ProductCreationTest.php tests/Feature/ProductsManagementTest.php
```

The new import suite passed **31 tests / 133 assertions** (243.609 seconds in the shared test run). The final worker suite passed **11 tests / 124 assertions** (138.399 seconds running alone), including backup-protected orphan handling and permanent compact history. Together these are **42 passing import tests / 257 assertions**. The prior worker run also passed its then-current 9 tests / 100 assertions; the permanent-history regression additionally passed separately (1 test / 13 assertions). Targeted reruns during implementation covered template/Livewire/discard, Arabic and granular permissions, CSV row/variant reporting, bounded retries, hard termination before/after commit, maximum row shape and the largest product. An initial existing single-product aggregate baseline passed (1 test / 17 assertions).

The existing product suites produced **74 passes and 6 failures out of 80 tests / 719 assertions**. They were not edited to conceal failures:

| Existing failing test | Observed mismatch |
| --- | --- |
| `ProductCreationTest::test_late_image_failure_rolls_back_all_records_and_cleans_previously_stored_files` | Expected zero cleanup tasks; existing delayed cleanup leaves one. |
| `ProductCreationTest::test_parent_transaction_rollback_removes_product_and_uploaded_files` | Same zero-versus-one cleanup task expectation. |
| `ProductCreationTest::test_failed_storage_cleanup_remains_queued_and_can_be_retried` | Immediate cleanup command leaves the delayed task. |
| `ProductsManagementTest::test_new_products_are_draft_and_activation_requires_a_variant` | Existing current activation behavior accepts a mutation the test expects to reject. |
| `ProductsManagementTest::test_assignments_require_available_modules_permissions_and_valid_definitions` | Tax module availability is already true in the fully migrated disposable schema. |
| `ProductsManagementTest::test_business_validation_errors_appear_on_filament_fields` | Existing current activation behavior emits no expected `is_active` field error. |

Current uncommitted `ProductImageManager` already defers normal cleanup for 24 hours; current uncommitted catalog code delegates commercial eligibility and no longer contains the old activation rejection. Those domain changes predate this importer and remain preserved. The import's own orphan reconciliation explicitly requests immediate cleanup through the same backup-aware manager, without weakening normal cleanup policy. A diagnostic rerun with only the new allocation-hook line removed reproduced **all six failures** (6 tests / 32 assertions, 26.016 seconds); the hook was then restored exactly and verified. The catalog and assignment service files were not edited by this task. The existing suite therefore remains partly red and requires a separate reconciliation of its expectations with the pre-existing domain changes.

Development runs also exposed and corrected MariaDB required timestamp handling, OOXML relationship/inert VML compatibility, canonical JSON hashing across MySQL key order, actual fake-disk paths in child workers, lease-aware timing of post-commit reconciliation assertions, and POS benchmark cleanup against append-only triggers. An unavailable initial disposable server was refused by the bootstrap; no operational fallback occurred. Intermediate failures were followed by focused reruns. No unrelated existing test or trigger was changed.

Static integration checks: all 33 task PHP files passed `php -l`; Pint was run with `--dirty --format agent` and a strict task-file allowlist; scoped `git diff --check` passed. `route:list`, recovery-command `--help`, and `schedule:list` confirmed wiring without executing operational recovery. No frontend bundle changed.

After the final retained-count display adjustment, `php artisan test --compact tests/Feature/ProductImportTest.php --filter=test_livewire_upload_preview_start_progress_and_error_download_work_together` passed again (1 test / 8 assertions, 38.813 seconds). The final Pint rerun passed with no further changes. After all tests completed, the temporary MariaDB server was stopped only after verifying its process ID, exact generated temporary datadir and dedicated port. Its data directory was not recursively deleted. No operational server was stopped.

### Measured local performance

Environment: Windows PHP 8.5.5, Laravel 13.35.0, Filament 5.10.1, installed OpenSpout 4.32.0, dedicated local MariaDB with a 64 MiB InnoDB buffer pool and one import worker. No operational data was used. Images in these measurements are tiny PNGs. The final worker suite ran alone; a preceding run shared the host/server with other isolated suites.

| Measurement | Final worker run | Earlier run with competing suites |
| --- | --- | --- |
| Representative 30 products / 30 variants / 30 images: preparation | 1.113 s | 4.247 s |
| Representative processing | 6.310 s | 11.121 s |
| Processing throughput | 285.28 products and variants/minute | 161.86/minute |
| Database queries | 6,126 total; 204.2/product | Same |
| PHP peak allocation for representative test | 48,234,496 bytes (46 MiB) | Same |
| Product transaction median / p95 (30 samples) | 135.86 / 261.79 ms | 207.08 / 664.99 ms |
| Import row-lock-wait delta | 0 | 0 |
| Retried groups / failed groups / failed jobs | 0 / 0 / 0 | 0 / 0 / 0 |
| 2,000 products / 10,000 variants: parse and first 25 validations | 9.912 s; 50,331,648-byte PHP peak | 17.753 s; same peak |
| Largest group: 100 variants / 1 image, whole processing invocation | 8.298 s; 48,234,496-byte PHP peak | 17.359 s; 46,137,344-byte PHP peak |

Maximum-shape testing verified a second 25-group validation checkpoint resumes without restaging (12,000 source rows, one parse attempt); it did not commit all 2,000 products. The largest-group duration includes processing overhead, not just the database transaction. It remains below the 120-second timeout in this environment but exceeds the typical 3-second transaction target and needs workload-specific deployment review. Deadlocks are reported as unavailable (`null`), since this MariaDB status query did not return that counter; they are not asserted to be zero. PHP allocations are not operating-system RSS.

POS checkout used real existing receiving, inventory, payment, shift and checkout services in its own disposable schema, with five successful checkouts per scenario. In the final run baseline median/p95 were **1,688.92 / 1,851.46 ms**, versus **613.84 / 828.33 ms** during an import (p95 change -55.26%). In the earlier shared-host run baseline median/p95 were **1,686.14 / 2,376.73 ms**, versus **2,466.05 / 3,248.74 ms** during import (+36.69%). Warmup, cache state and competing suites confound these small samples; no checkout speedup or sustained production <=10% latency gate is claimed. Verify that gate on deployment hardware with longer representative load before peak-hour rollout. Generated measurement artifacts remain under `storage/framework/testing/product-import-pos-measurements-*.json`.

### Remaining deployment verification

- Native Windows does not provide PCNTL. Real child-process termination recovery is tested here; Linux Supervisor timeout/signal behavior still requires host verification.
- Maximum row-shape staging and the largest variant group are measured, but a full 2,000-product/10,000-variant commit and maximum aggregate image bytes/pixels have not been benchmarked. Small PNG test images do not establish worst-case decode/write performance. Verify the intended image workload on deployment hardware before enabling the maximum limits; lower limits if needed.
- A 100-variant atomic product can hold catalog locks longer than the typical 3-second transaction target. Keep one worker, observe POS latency and tune the per-product limit based on the real workload rather than increasing concurrency.
- POS samples are small and local. They are measurements, not production throughput or latency guarantees. PHP peak allocation is not process RSS. MariaDB does not expose every requested deadlock counter in this environment.
- Filament rendering and actions are exercised through Livewire tests. A visual browser smoke check on the deployment host and its upload/proxy configuration remains necessary.

## Employee enhancement delivery

Added `ProductImportEmployeeFormat`, `ProductImportEmployeeTemplate`, `ProductImportReferenceResolver`, `ProductImportProductIdentifiers` and `ProductImportEmployeeTest`. Workbook parsing, per-product validation and processor payload/result metadata were extended in place. The download controller accepts ar/en locale choices. Import-page guidance, history labels and preview fields are employee-readable. Sidebar, navbar, shared layout, global styles, domain creation services, queue/recovery/image allocation, permissions, migrations and retention were unchanged by this enhancement.

Sample files are in `docs/product-import-examples/`: Arabic and English workbooks each contain three products and six variants, plus two matching PNG uploads. They were generated against disposable fixtures (Nike, Shoes, Black/White, 42/43, VAT and Offer), not operational data. These illustrative files carry fixture reference bindings and therefore intentionally will not import against another catalog. For a working operational import, download the current in-app example, whose hidden bindings and labels reflect the user's actual authorized catalog; select current references and upload matching images. No fixture reference was added to an operational database.

### Employee enhancement verification

All database-backed commands used the existing `TreasuryDatabaseBootstrap.php` guard and random disposable MySQL/MariaDB schemas on loopback port 33316. Operational ERP and e_commerce databases were not used for tests. No references or sample products were written to operational data.

Commands executed for this enhancement:

```sh
php artisan test --compact tests/Feature/ProductImportEmployeeTest.php
php artisan test --compact tests/Feature/ProductImportTest.php tests/Feature/ProductImportWorkerTest.php
php artisan test --compact tests/Feature/ProductImportTest.php
php artisan test --compact tests/Feature/ProductImportWorkerTest.php
php artisan test --compact tests/Feature/ProductImportEmployeeTest.php tests/Feature/ProductImportWorkerTest.php
php artisan test --compact tests/Feature/ProductImportEmployeeTest.php --filter='legacy_informational|generated_examples_round_trip'
php artisan test --compact tests/Feature/ProductImportWorkerTest.php --filter=test_compact_history_and_idempotency_survive_source_expiry_indefinitely
php artisan test --compact tests/Feature/ProductCreationTest.php tests/Feature/ProductsManagementTest.php
node --test tests/Support/ProductImportVisual.mjs
```

The localized-template case was also run alone during development. An initial generator error (`max` unpacking associative keys), temporary fixture lifetime/actor issues and ledger-key casing assertions were corrected. A 28-case employee run initially had one 45-second child-process timeout during concurrent suite load; its independent rerun passed all 28 cases / 197 assertions, including both actual interruption modes. The combined existing import/worker run passed 42 of 43 cases and exposed an open Instructions worksheet stream in the new metadata pre-pass. Finishing that stream fixed source cleanup on Windows without changing recovery or retention; the isolated history case subsequently passed 1 test / 13 assertions. Earlier failing history-only output was retained as evidence, not hidden.

The final existing import-page suite passed 32 tests / 164 assertions. The Chromium content smoke check passed 1 test covering Arabic/English desktop, Arabic mobile, genuine uploaded thumbnails, file-drop events and expandable guidance. It uses rendered Livewire fixtures and a separate local static test server; authenticated workflow actions and upload/remove/start/download behavior are covered by Livewire tests. It does not claim full-browser end-to-end coverage against an operational server. Screenshots are under `storage/framework/testing/product-import-ui/`.

The existing product creation/management suites again produced 74 passes and the same six failures out of 80 tests / 719 assertions. The exact failures and their pre-existing causes are listed in the historical table above; domain services and those tests were not changed by this enhancement. No new stock, treasury, costing, permission, schema or recovery behavior was introduced to satisfy those expectations.

Pint ran with `--dirty --format agent` and a temporary task-file allowlist to preserve unrelated uncommitted PHP. All changed/new PHP syntax checks passed. Starting-file SHA-256 comparison confirmed that only the four existing importer/controller PHP files, two import language files, import Blade view and page-scoped styles changed; the four new services and employee test were added. Sidebar, navbar, shared layouts/styles, permissions, migrations, queue, image allocation, recovery and domain creation files retain their starting hashes. Documentation and requested binary examples are additional deliverables.

An additional final parser check passed 2 tests / 19 assertions: generated examples imported in both languages and a legacy workbook with 5,003 informational reference rows imported and purged its expired source safely. The metadata pre-pass drains both Instructions and References streams, while retaining only bounded reference metadata. A later concurrent run again passed all non-interruption cases but hit the 45-second process harness timeout in one employee interruption case and two existing worker interruption cases. Final employee/worker totals from a sequential run are recorded below. Desktop Excel/WPS interaction, full maximum-image workload and deployment-host timeout/proxy behavior remain unverified as described above.


Final sequential result: **40 tests / 328 assertions passed** (29 employee-format cases plus 11 existing worker cases, 341.263 seconds). Combined with the final existing import-page run (**32 tests / 164 assertions**), all **72 import tests / 492 assertions passed** against the final implementation. The additional focused parser run and history-only rerun also passed, as did the Chromium smoke test. The sequential run includes actual worker termination before and after commit, legacy source cleanup, durable identity/retry/concurrency checks and the existing workload/POS regressions. Concurrent-suite timeout failures above remain recorded as test-harness timing sensitivity; no production retry, timeout or lease values were changed.

Final output artifacts:

- `storage/framework/testing/employee-worker-sequential-final-output.txt`
- `storage/framework/testing/employee-import-ui-final-output.txt`
- `storage/framework/testing/employee-parser-final-output.txt`
- `storage/framework/testing/employee-import-retention-final-output.txt`
- `storage/framework/testing/employee-product-domain-output.txt`

The dedicated temporary MariaDB process was shut down after the final suites; its temporary data directory was not recursively deleted. No operational web server, worker, database or application data was changed. No commit, push or deployment was performed.
