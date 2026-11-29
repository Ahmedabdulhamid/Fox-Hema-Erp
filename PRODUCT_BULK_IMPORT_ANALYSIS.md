# Fox & Hema ERP — Bulk Product Excel Import

Phase 1 architecture audit and proposed implementation plan. 20 November 2026.

**Status: analysis only; implementation requires explicit approval.**

## 1. Recommendation and audit boundaries

Build a create-only XLSX importer inside the existing Products module. Use the existing product creation service, generated variant identifiers, private staging, a durable per-product processing ledger, and one dedicated `products` queue worker. Each product and all its variants and assignments must commit together. Different products may succeed independently after the user explicitly accepts this behavior.

Recommended first release: Products, Variants, optional ProductTaxes and ProductDiscounts worksheets, plus Instructions and References. Defer bulk image transport; continue using the existing product/variant image upload interface. Section 8 gives a concrete optional image extension if images must be included in the first release. This scope decision requires approval; it is not an assertion that images are unimportant or unsupported by the domain.

Require an import product key mapped to the existing `products.default_sku` unique column. This is stricter than manual product creation, which permits an empty default SKU. It gives corrected/reformatted file uploads a durable business identity without changing variant SKU generation or adding a new product identity column.

Inspected the current working tree, including existing uncommitted service changes. There are substantial pre-existing modified/untracked files. References below describe these current files, not just HEAD. `.ai/rules` is absent; root AGENTS.md applies. No application code, dependencies, configuration, operational records, inventory, financial data, IndexedDB, or e_commerce data were changed. No commits, deployments, migrations, test execution, or benchmarks were performed for this audit.

Evidence: source inspection; `composer show --direct`; `composer show openspout/openspout`; `package.json`; PHP CLI version; Laravel Boost queue documentation search; read-only Boost product schema inspection. The inspected schema reports MySQL engine and foreign schema `fox_hema_pos`. Product tables, keys and indexes described below were confirmed there. Other modules' structures were inspected in source; their live schema and all queue-table deployments were not independently verified. Production worker topology, live backlog, effective cached configuration, memory peaks, throughput, query counts and checkout latency remain unmeasured.

Installed versions: PHP CLI 8.5.5; Laravel 13.35.0; Filament 5.10.1; Spatie Permission 8.3.0; Sluggable 4.0.3; PHPUnit 12.5.38; Predis 3.7.0. OpenSpout **4.32.0 is already installed transitively** through Filament Actions; no Laravel Excel/PhpSpreadsheet integration was found in composer dependencies. Reuse the installed XLSX reader/writer; do not install a second spreadsheet package. Making OpenSpout a direct dependency would be a separate dependency change requiring approval.

## 2. Current domain architecture and source references

Paths in this report are relative to the repository root. Line references identify the inspected working tree and may move after subsequent edits.

| Area | Exact source and relevant entry point | Observed behavior |
| --- | --- | --- |
| Aggregate creation | `app/Modules/Products/Services/ProductCreationManager.php:15` | Authorization, registry lock, child validation, catalog creation, variants, assignments and product images in one transaction |
| Catalog validation | `app/Modules/Products/Services/ProductCatalogManager.php:34` | Product/lookup CRUD, active lookups, sanitization, shared pricing, reference protection |
| Variants | `app/Modules/Products/Services/ProductVariantManager.php:20`, `:84` | Parent locks, price/cost permissions, combinations, reference checks and eligibility refresh |
| Identifier allocation | `app/Modules/Products/Services/ProductVariantIdentifierGenerator.php:11` | Transaction requirement, MySQL advisory lock, SKU collision suffixes, generated EAN-13 barcode |
| Eligibility | `app/Modules/Products/Services/ProductCommercialEligibility.php:10` | Derives product `is_active` from status and qualifying active variants |
| Shared price resolution | `app/Modules/Products/Services/SellingPriceResolver.php:11` | Uses product shared price when fixed, otherwise variant price |
| Product model | `app/Modules/Products/Models/Product.php:35`, `:57` | Brand, category, variants, images, taxes and discounts |
| Variant model | `app/Modules/Products/Models/ProductVariant.php:30`, `:83`, `:103` | Transactional creation; inventory, costing and document relationships |
| Images | `app/Modules/Products/Models/ProductImage.php:23`; `Services/ProductImageManager.php:27`, `:76`, `:131`, `:171` in the same module | Uploaded files, immutable public paths, ownership, primary scopes and durable cleanup |
| Assignments | `app/Modules/Products/Services/ProductAssignmentManager.php:24`, `:73`, `:101` | Module/permission checks, current definitions, historical assignment protection, locked sync |
| Commercial definitions | `app/Modules/Taxes/Services/CommercialDefinitions.php:21`, `:78`, `:100`; `CommercialLineCalculator.php:15` in that directory | Usage/date eligibility; document calculation; multiple default discounts require explicit selection |
| Access | `app/Modules/Products/Services/ProductsAccess.php:13`; `Services/ProductPermissions.php:7`; `Policies/CatalogPolicy.php:14`; `Policies/ProductPolicy.php:14` | Shared catalog with location-scoped authorization and operation-specific permissions |
| Definition access | `app/Modules/Taxes/Services/DefinitionAccess.php:14` | Separate taxes/discounts module and team permission checks |
| Reference constraints | `app/Modules/Products/Services/ProductReferenceChecker.php:14` | Inventory, costing, purchasing, sales, transfer and size-allocation references |
| Unallocated stock identity | `app/Modules/Products/Services/UnallocatedVariantService.php:14`; `Observers/ProductVariantObserver.php:11` | Special internal variant identity, not a customer import field |
| Creation UI | `app/Modules/Products/Filament/Resources/Products/Pages/CreateProduct.php:18` | Calls aggregate service; Filament database transactions enabled |
| Update UI | `app/Modules/Products/Filament/Resources/Products/Pages/EditProduct.php:41` | Calls catalog service; variants and images maintained separately |
| Form | `app/Modules/Products/Filament/Resources/Products/Schemas/ProductForm.php:29`; `ProductVariantFields.php:19`; `ProductImageFields.php:13` | Status, shared pricing, optional child repeaters, permission-filtered fields |
| Resource integration | `app/Modules/Products/Filament/Resources/Products/ProductResource.php`; `Pages/ListProducts.php:14`; `RelationManagers/VariantsRelationManager.php:69`; `RelationManagers/ImagesRelationManager.php:43` | Products navigation; current header only creates products; child actions use domain services |
| Observers/policies | `app/Modules/Products/Providers/ProductManagementServiceProvider.php:20` | Registers product, variant, brand and image observers and policies |
| Cache invalidation | `app/Providers/AppServiceProvider.php:119`; `app/Filament/ReadModelCacheObserver.php:9`; `app/Filament/ReadModelCache.php:111`; `config/read_cache.php` | Eloquent writes invalidate configured groups using durable database cache epochs |
| Global mutation lock | `app/Modules/AccessManagement/Services/ModuleRegistryLock.php:10` | Locks access_management module row; catalog work can contend with other domain work |
| Authorization scope | `app/Modules/AccessManagement/Services/RequestAuthorizationFacts.php:98`; `LocationContext.php:62` in same directory | Locked transaction facts and permission team context; LocationContext also writes session state |
| Costing | `app/Modules/InventoryCosting/Services/CategoryCostingManager.php:37`; `ReceiptValuationService.php:29`; `app/Modules/Products/Services/VariantInventoryValuation.php:36` | Category costing setup, actual receipt valuation, scoped valuation reads |
| Inventory posting | `app/Modules/Inventory/Services/InventoryPostingService.php:38`, `:52` | Authorized, idempotent stock posting and location-specific balances; not catalog import |
| Queue/storage | `config/queue.php`; `config/filesystems.php`; `app/Modules/AccessManagement/Database/Migrations/0001_01_01_000002_create_jobs_table.php` | Existing database queue/jobs/batches/failures structure and private/public disks |

### Schema and relationships

`app/Modules/Products/Database/Migrations/` contains:

- `2026_10_09_000002_create_brands_table.php`: unique brand name/slug, legacy logo; `2026_10_12_075049_add_icon_to_brands_table.php` adds icon.
- `2026_10_09_000003_create_categories_table.php`: nullable parent, nonunique name, unique generated code. Model generates `CAT-` plus ULID; manager restricts new parent selection to active roots.
- `2026_10_09_000004_create_sizes_table.php` and `2026_10_09_000005_create_colors_table.php`: unique names, active flags, unsigned sort orders; color optionally has hex code.
- `2026_10_09_000006_create_products_table.php`: nullable brand/category FKs, required name, nullable description and unique nullable default SKU, status/activity and lookup/activity indexes.
- `2026_10_09_000007_create_product_variants_table.php`: required product, optional size/color, unique SKU, unique nullable barcode, decimal(18,4) sale/reference cost, active flag, unique `(product_id,size_id,color_id)`.
- `2026_10_09_000008_create_product_images_table.php`: product and optional variant, disk/path, metadata, separate product/variant primary-order indexes. Product/variant deletion cascades images; variant-to-product FK restricts product deletion.
- `2026_10_11_160705_create_product_image_cleanup_tasks_table.php`: unique disk/path and indexed cleanup readiness.
- `2026_10_12_075121_add_public_identifiers_to_products_tables.php`: UUIDs and selected slugs through `app/Models/PublicIdentifierMigration.php:15`.
- `2026_10_15_214911_add_unallocated_product_id_to_product_variants.php`: unique nullable unallocated-product FK.
- `2026_10_19_160043_add_shared_selling_price_to_products.php`: fixed-price flag and nullable decimal(18,4) product price.

Taxes migration placement is unusual but must be preserved: `app/Modules/Discounts/Database/Migrations/2026_10_10_000001_create_taxes_table.php` and `...000002_create_product_taxes_table.php` create tax tables. Discount tables are created by `app/Modules/Taxes/Database/Migrations/2026_10_10_000003_create_discounts_table.php` and `...000004_create_discount_products_table.php`. Each pivot has a unique product/definition pair. `2026_10_20_155945_add_usage_to_discount_definitions.php` in Taxes adds discount usage. Public identifier migrations exist in both directories.

Only size and color are actual variant attributes here; no generic attribute/value framework was found in this module. There is no product-location pivot, branch-specific product price table, currency field on products/variants, or separate variant tax/discount pivot in the inspected domain. Do not invent these sheets. Products and prices are shared; stock and cost states are location-specific. POS shift services explicitly use EGP (`app/Modules/POS/Services/PosShiftService.php:82`); that does not establish a product-level multi-currency API. Import prices use existing catalog monetary semantics with no conversion/currency column.

Additional variant relationships include stock balances/movements, aggregate and location-specific cost states, standard costs, FIFO layers, cost entries through stock movements, purchase order/vendor bill items, sales order/invoice/return items and stock transfer items. Reference checking also covers inventory size allocation items and source variants. These are dependencies to preserve, not relationships to populate through a product workbook.

## 3. Fields and business invariants to preserve

| Field/group | Actual domain rule | Proposed import treatment |
| --- | --- | --- |
| Product name | Required string <=255; trimmed; not unique | Required; never use name alone to match/update |
| Description | Nullable string, sanitized HTML | Optional; recommend plain text; limit input to 10,000 characters and database byte capacity |
| Brand/category | Nullable IDs, existing; new assignments must be active | Optional UUID references; missing/inactive is an error, never auto-create |
| Default SKU | Nullable unique text <=255; trimmed, blank becomes null | Required `product_key`, mapped directly to this column; stable across corrected uploads |
| Product status | draft/active/archived; manager/model default draft although DB default is active | Optional, blank -> draft; display activation consequences in preview |
| Product is_active | Derived from active status plus active variant with nonblank SKU and nonnegative price | No input column; never set directly |
| Shared pricing | Boolean; nonnegative decimal with <=14 integer and <=4 fractional digits; price required if fixed | Explicit fixed flag and conditionally required shared price |
| Variant product | Required owner, cannot be forged | Resolve by product_key in same workbook only |
| Variant dimensions | Optional size/color, active if newly assigned | UUID references; both empty means simple variant |
| Variant SKU/barcode | Service can validate explicit identifiers, but **aggregate creation prohibits their submission** | No writable SKU/barcode columns; auto-generated only |
| Variant sale price | Nonnegative decimal(18,4); model defaults zero; fixed product overrides new variant price | Require explicit price for nonfixed imports to avoid accidental free products; omit variant price under fixed pricing |
| Variant reference cost | Nullable nonnegative decimal(18,4); requires view and update reference-cost permissions | Optional; label as reference only; omit blank rather than submit a null field without permission |
| Variant active | Boolean; default true; last-active constraints on active products | Optional 0/1, blank -> 1; retain service validation |
| Product/variant UUID and slug | Generated model traits; slug stable on updates | Output/reference only, never input for newly created entities |
| IDs, timestamps, disk/path | System managed or guarded | Reject as unknown input columns |
| Unallocated identity | Internal stock allocation identity, immutable owner/dimensions | Prohibited |
| Tax/discount data | Definitions managed by separate services and permissions | References only, no definition creation or rate/value overrides |

`ProductCreationManager.php:24-71` must remain the aggregate entry point. It disallows `simple_variant`, child owner fields, supplied variant identifiers and image path/disk/variant keys. It validates duplicate dimension pairs, including nulls, and disallows mixing a simple variant with dimensional variants. Zero variants is valid in manual creation; allow zero for draft/archived imports, but require a qualifying active variant for an imported active product as an explicit importer safeguard.

`ProductVariantManager.php:64-78` locks the parent and enforces combinations and activity. The SQL composite unique index **does not prevent all null-containing duplicate dimension combinations**. Never replace these services with bulk inserts, raw upserts, `saveQuietly`, or disabled observers.

Identifier generation (`ProductVariantIdentifierGenerator.php:11-47`) requires a transaction. On MySQL it holds a database-scoped advisory lock for allocation and registers commit/rollback release callbacks. SKU derives from product/brand/color/size with collision suffixes. Barcode is generated from SKU with checksum and collision handling. Unique database indexes are the final guard. On worker connection death, advisory locks are connection-owned; test abrupt termination and reconnect behavior. Do not supply preview-generated identifiers or promise exact values before commit. Existing arbitrary barcodes are not universally EAN-13: `Services/VariantBarcode.php:9` can render other printable identifiers as Code128.

Pricing permissions apply even during creation: `products.update_prices`; reference cost additionally needs `products.view_reference_cost` and `products.update_reference_cost`. Passing default price/cost fields unnecessarily can trigger permission requirements. Fixed pricing uses `SellingPriceResolver`; individual prices remain stored, and enabling fixed prices does not imply rewriting all existing variant prices.

Assignments require products view and `products.assign_taxes`/`products.assign_discounts`, plus corresponding definition `taxes.assign`/`discounts.assign` and active modules. Newly attached definitions must be active/effective at execution; discounts must have product scope. Tax dates are compared as dates; discounts as datetimes using existing application time handling. Assignment does not filter usage; commercial calculation later filters sales/purchases/both. Preserve that distinction. Multiple attached discounts are supported, but `CommercialDefinitions.php:100` can reject ambiguous document defaults when more than one eligible discount exists. Warn in preview rather than silently choosing one. Historical assignments cannot be removed merely by syncing another list.

Product category changes become restricted once business references exist. Referenced variant SKU, barcode and dimensions cannot be changed; last active variant/deletion rules remain enforced. Create-only import avoids these update hazards.

Reference cost is **not stock valuation**. FIFO/AVCO/standard costing and category settings live in InventoryCosting. Receipts require supported category costing settings; standard costing needs an effective revision. Blank categories are allowed for catalog creation but may prevent future receiving. Preview should warn about missing costing readiness without creating settings, costs, stock balances, receipts or movements. Stock must enter through existing authorized inventory/purchasing workflows.

Preserve model UUID/slug hooks, variant identifier observer, product/image/brand cleanup observers, commercial eligibility refresh, assignment custom pivot behavior and configured Eloquent cache invalidation. No dedicated product-import events currently exist. Invalidation can write shared cache epoch rows inside the domain transaction; those locks are another reason to keep transactions small.

## 4. Recommended Excel template

### Workbook structure

Use `.xlsx` only, template version `products-v1`. Instructions identifies version, create-only behavior, global catalog scope, pricing rules, blank semantics, limits and image policy. Products and Variants always exist (Variants may have headers only). ProductTaxes and ProductDiscounts are optional and may be absent/empty. References is a generated convenience list of authorized active lookups; it is not trusted input and is re-resolved server-side. No product/variant image sheets in the recommended first release.

Separate Products/Variants avoids repeated conflicting parent fields. Separate assignment rows avoid comma-delimited identifiers. A sheet for each image scope is unnecessary because one optional future Images sheet can represent both. Generic attributes, currencies, inventory, cost layers and branches are excluded because they do not map to supported catalog creation input.

Header row is row 1, machine names below are exact, and data starts at row 2. Reject duplicate/missing/unknown headers, duplicate sheets, merged input cells, unexpected nonempty input sheets, formula/error/date cells in data fields, and orphan child rows. Ignore blank rows but keep physical worksheet row numbers for errors. References/Instructions are ignored as data; limit their size too. Output text cells must be explicitly text, not interpreted as formulas. Do not evaluate workbook formulas or trust cached formula results.

Use text cells for all keys/UUIDs and monetary values. Decimal grammar: ASCII digits with optional dot and 1-4 fractional digits; no negative signs, scientific notation, separators or currency symbols; maximum 99999999999999.9999. Avoid binary-float normalization of prices. Accept integral numeric cells only in boolean fields if exactly 0/1. Reject numeric key cells rather than destroy leading zeroes. Blank optional text/reference -> null; blank price -> omitted, except conditional required fields. Trim keys/references, use conservative ASCII `[A-Za-z0-9][A-Za-z0-9._-]{0,254}` product keys, and compare uniqueness consistent with database collation; reject case-only duplicates. This key grammar is a proposed import restriction, not an existing domain restriction. Names/descriptions support Arabic and other Unicode.

### Products: exact columns

| Column | Required | Type and mapping |
| --- | --- | --- |
| `product_key` | Yes | Text, <=255, stable unique default_sku; also workbook join key |
| `name` | Yes | Nonblank trimmed text <=255 |
| `description` | No | Text/HTML, <=10,000 characters and <=65,535 UTF-8 bytes; existing sanitizer still applies |
| `brand_uuid` | No | Existing active Brand UUID, exact record resolution |
| `category_uuid` | No | Existing active Category UUID; names are not sufficient because category names repeat |
| `status` | No | draft/active/archived; blank draft |
| `has_fixed_selling_price` | No | 0/1; blank 0; omitted from service payload when blank |
| `shared_sale_price` | Conditional | Decimal text; required if fixed=1; otherwise must be blank in v1 to avoid hidden fallback pricing |

`product_key` is not a supplied variant SKU and is not an update instruction. It maps to the existing product default SKU even though that field is currently absent from the main product form. Explain this clearly in Instructions and preview.

### Variants: exact columns

| Column | Required | Type and mapping |
| --- | --- | --- |
| `product_key` | Yes | Existing Products row key in this workbook |
| `variant_key` | Yes | Import-local text `[A-Za-z0-9][A-Za-z0-9._-]{0,63}`, unique per product; for errors/optional future images, not SKU |
| `size_uuid` | No | Existing active Size UUID |
| `color_uuid` | No | Existing active Color UUID |
| `sale_price` | Conditional | Required nonnegative decimal text for nonfixed products; must be blank under fixed pricing |
| `reference_cost` | No | Decimal text mapped to cost_price; blank omitted |
| `is_active` | No | 0/1; blank 1 |

One blank size/color pair means one simple variant. Duplicate resolved pairs, duplicate variant keys, or mixing simple and dimensional variants invalidates the entire product group. Do not automatically create a variant for a header-only Variants sheet. Import has no existing-variant lookup: attaching new variants to an existing product is outside create-only scope.

### Assignment sheets: exact columns

| Sheet | Columns | Rules |
| --- | --- | --- |
| ProductTaxes | `product_key`, `tax_uuid` | Both required per row; unique pair; existing currently applicable definition; permissions and module checked |
| ProductDiscounts | `product_key`, `discount_uuid` | Both required; unique pair; active/effective product-scope definition |

UUIDs are preferable to numeric IDs exported from another installation. Display readable name, code, UUID, active/effective dates, usage and discount scope in References. Discount code is nullable, so code-only matching is insufficient. References uses exact columns `kind`, `uuid`, `name`, `code`, `parent_name`, `usage`, `scope`, `effective_from`, `effective_to`; inapplicable cells are blank. Only include kinds the actor may access; tax/discount inclusion requires relevant module/access checks. Never export hidden reference costs or unnecessary business data. Template version belongs in Instructions; expected version is also stored in import metadata and validated against the template marker.

### Example rows

Illustrative UUIDs below must be replaced by real values from downloaded References; they do not claim these records exist.

Products:

| product_key | name | description | brand_uuid | category_uuid | status | has_fixed_selling_price | shared_sale_price |
| --- | --- | --- | --- | --- | --- | --- | --- |
| FH-TEE-001 | Cotton T-shirt | Summer cotton | 11111111-1111-4111-8111-111111111111 | 22222222-2222-4222-8222-222222222222 | draft | 1 | 249.9000 |
| FH-MUG-001 | Ceramic mug | White mug | | | draft | 0 | |

Variants:

| product_key | variant_key | size_uuid | color_uuid | sale_price | reference_cost | is_active |
| --- | --- | --- | --- | --- | --- | --- |
| FH-TEE-001 | blue-m | 33333333-3333-4333-8333-333333333333 | 44444444-4444-4444-8444-444444444444 | | 120.0000 | 1 |
| FH-TEE-001 | blue-l | 55555555-5555-4555-8555-555555555555 | 44444444-4444-4444-8444-444444444444 | | 120.0000 | 1 |
| FH-MUG-001 | standard | | | 89.5000 | | 1 |

Optional assignment examples:

| Sheet | product_key | Definition column/value |
| --- | --- | --- |
| ProductTaxes | FH-TEE-001 | tax_uuid = 66666666-6666-4666-8666-666666666666 |
| ProductDiscounts | FH-TEE-001 | discount_uuid = 77777777-7777-4777-8777-777777777777 |

Download actions should provide an empty versioned template with current References and a separate filled example, so users do not accidentally import demonstration products. Generate both with installed OpenSpout. The actual downloadable workbook is a Phase 2 deliverable, not created during this analysis.

### Proposed initial limits, subject to measurement

- XLSX upload <=10 MiB compressed; <=128 MiB cumulative expanded ZIP entries; <=2,000 ZIP entries; reject encrypted/macro/executable/external-resource packages and path traversal entries. Validate XLSX content types, not extension/MIME alone. No archive extraction to client-controlled paths. XML processing must disallow external entities/network access.
- <=2,000 Products rows; <=10,000 Variants rows; <=100 variants per product; <=20 assignments of each kind per product; <=30,000 total nonblank input rows including all child sheets. Combined limit overrides individual limits.
- <=8 worksheets in the first-release template; <=255 columns/row inspected before exact header validation; bounded cell size as above; no unbounded reads driven by Excel dimensions or styled empty rows. Enforce limits on physically parsed rows/cells, including unexpected empty-content padding, not only accepted data.
- One active processing import globally, one outstanding preview/upload per actor, and at most three admitted nonterminal imports globally. Reject admission before storage exhaustion; reserve space for XLSX expansion and staging, with a proposed 1 GiB free-space floor. These are conservative operating defaults, not measured capacities.

## 5. Create/update, duplicates and failure policy

| Situation | Recommended behavior |
| --- | --- |
| New product_key, valid group | Create through aggregate service; generated identifiers returned in result |
| Existing product.default_sku | Fail that group as existing_product; no matching by name, no overwrite, no implicit variant addition |
| Same key twice in workbook | Reject workbook preview for structural ambiguity, even if rows look identical |
| Duplicate variant/assignment rows | Explicit errors; never silently deduplicate potentially unintended data |
| Supplied variant SKU/barcode columns | Reject headers/input; current creation workflow forbids them |
| Generated identifier collision | Generator allocates alternative identifiers; DB uniqueness remains authoritative; unexpected unique failure is bounded retry or explicit failure, never overwrite |
| Similar name/brand with different key | Warn for review; database allows it. No invented unique-name rule |
| Missing/inactive reference | Fail entire product group; do not create lookup records or drop relationships |
| Invalid tax/discount or permission | Fail group; actor/module loss affecting whole import pauses remaining processing |
| Images | Recommended v1 has no image inputs; do not silently accept unsupported image columns |
| Validation errors before Start | Show all bounded errors; permit importing only valid groups after explicit acknowledgment of excluded groups; structural errors block Start |
| Business state changes after preview | Revalidate during execution; affected group rolls back and is reported |
| Product failure halfway through variants | Roll back product, all its children/pivots and success ledger; other committed products remain |
| Transient database/storage failure | Retry bounded attempts; preserve already completed groups |
| Correcting validation errors | Download errors, fix workbook, upload new file; existing successes become explicit existing_product results |
| Same file uploaded again | Return existing import when authorized; do not automatically replay failed groups or create another run |
| Retry failed groups | Explicit action on original immutable staged payload; only retryable failed/pending groups, never succeeded groups; revalidate authorization/references |
| Concurrent edit/import | No updates to existing products; database default_sku uniqueness decides create races; report conflict |

Whole-file atomicity is deliberately not promised. Partial success is at **product-group** boundaries, never partial variants/taxes/discounts inside a product. Error report identifies every related source worksheet/physical row, with group-level rollback noted.

Repeated identical file bytes deduplicate by SHA-256 plus template version and import mode. Use a database unique fingerprint globally for this application catalog, including across branches. A duplicate submitted by another actor must return a generic duplicate/admission message unless that actor is authorized to view the existing import; never disclose another user's report. Different file bytes bypass byte-fingerprint matching, but unchanged product_key values still hit the database unique default SKU. Changing both file and keys is a new business submission; no system can infer sameness from names safely. Preview warnings help users avoid this.

## 6. Proposed queue architecture

### Connection and operational settings

Add a dedicated connection alias `products_database`, using the application's default database connection and existing jobs table, with queue `products`, `retry_after=180`, and `after_commit=true`. Match the existing `backup_database` pattern without changing other queues. Do not inherit an arbitrary DB_QUEUE_CONNECTION pointing to another database. All import state and catalog transactions must use the same connection; this is not an e_commerce job.

Existing default database/Redis retry_after is 90 seconds and after_commit is false; those defaults are not adequate for the proposed worker timeout. Changing only `--queue=products` does not change connection retry timing. Default composer dev command listens to default queue with tries=1, so it will not service this dedicated queue correctly.

| Setting | Proposed value |
| --- | --- |
| Queue name | products |
| Connection | products_database (database driver; existing application jobs table) |
| Job timeout | 120 seconds; explicit on preparation/processing jobs |
| Visibility/retry_after | 180 seconds; must stay above actual enforced job timeout |
| Execution budget | Yield processing at 45 seconds between products; never begin a known oversized group near the deadline |
| Tries | 3 configurable attempts; manual retry separately authorized and audited |
| Backoff | 15, 60, 180 seconds, configurable; do not use retryUntil in addition without considering its precedence |
| Worker processes | 1 globally initially, not one per branch |
| Worker memory recycle | 256 MiB |
| PHP memory limit | 384 MiB, plus process/container hard limit and disk quotas |
| Lifetime | Recycle hourly / after 250 jobs |
| Supervisor stop grace | 150 seconds, below visibility timeout; terminate process group on forced stop |
| Failed jobs | Existing database-uuids driver; import status is authoritative for user recovery |

Proposed Linux/WSL/container worker command, **not executed during audit**:

```sh
php -d memory_limit=384M artisan queue:work products_database --queue=products --sleep=2 --tries=3 --backoff=15 --timeout=120 --memory=256 --max-time=3600 --max-jobs=250 --no-interaction
```

Job-specific backoff supplies the array; CLI backoff is fallback. Run under Supervisor/systemd or equivalent with one process, autorestart, configured working directory/user, restricted filesystem permissions and log rotation. Supervisor uses `stopwaitsecs=150`, process-group stop/kill and the command above. Scheduler runs independently every minute for recovery/retention. Confirm jobs/failed_jobs tables exist in the deployed schema before enabling uploads; migration files alone do not prove deployment.

The inspected development environment is Windows PHP ZTS. Laravel Worker's alarm-based timeout implementation uses PCNTL (`vendor/laravel/framework/src/Illuminate/Queue/Worker.php:324`). Do not assume `--timeout` will kill a hung job on native Windows. Recommend Linux/WSL/container production worker with PCNTL. If native Windows is mandatory, approve and test an equivalent service/watchdog that enforces a hard per-job process deadline below retry_after and kills the entire worker connection; application soft budgets alone are insufficient. Deployment topology must be resolved before release.

### Lifecycle

1. Authorized upload request performs cheap file admission, stores file under opaque private import UUID, computes hash, inserts persistent import record and requests preparation after commit. No Excel parsing/product creation in the web request. Dispatch failure leaves a recoverable admitted record.
2. Preparation streams XLSX into bounded staging records, preserving worksheet and physical row. It resolves cross-sheet links and duplicates across the **entire file**, not just the next chunk. Use import-local unique indexes for duplicate detection rather than a growing PHP collection. A preparation retry can rebuild staging while status is preparing; it cannot alter already accepted processing payloads. Partial staging is never Start-ready.
3. Validation creates normalized per-product payloads, source-row mapping and preview outcomes. Store the raw-file digest, normalized payload digest, template version and counts. Preview is paginated, not a full Livewire form containing every row.
4. Explicit Start fixes accepted group selection and immutable payloads. Status transitions are conditional database updates so double-clicks do not start two runs. Changes after preview require a new preparation run; no in-place silent edits of accepted payloads.
5. One orchestrator/processing job reads pending entries in bounded chunks and invokes the domain service once per product. Every product has its own transaction including its success ledger update. Queue payload contains import ID/chunk cursor, never the workbook or serialized models/permission snapshot.
6. After a short budget, requeue continuation after commit. Finalize by querying authoritative entry states, not volatile job counters. Reports can stream from staging/entry outcomes.
7. A scheduled reconciler finds admitted/preparing/queued/running records with missing work or stale heartbeats and dispatches safe continuation. This closes commit-before-dispatch and final-callback-loss gaps; `afterCommit` alone is not a durable outbox. Use conditional claims/leases to avoid recovery dispatch storms and an attempt budget to avoid infinite crash loops.

Prefer this orchestrator over Bus batches for a three-branch business. Batches add parallel fan-out/callback lifecycle but do not provide product atomicity, deduplication or the import ledger; unique-job constraints do not apply inside batches. Retain existing job_batches table for other uses, but no import batch is required. If measurements later justify parallel import workers, keep the same group ledger and add bounded dispatch rather than redesigning domain writes.

## 7. Chunking, exact idempotency and recovery

### Chunk unit and tuning

Do not chunk arbitrary worksheet rows: a product can span many Variants/assignment rows. Start with **at most 25 complete products and a target of 100 variants per job**, whichever is reached first. A single product is never split; the per-product cap is 100 variants. These are provisional conservative values, chosen because aggregate creation repeats validation, acquires shared locks and generates identifiers per variant. They are not measured optimal settings. A 100-500 worksheet-row chunk must not imply one transaction or fracture product groups.

Preparation uses bounded staging inserts, initially 200 source rows per staging transaction, and bounded lookup windows. Avoid reopening/scanning the XLSX once per processing chunk; stage once and consume indexed entry IDs. Preparation of the maximum permitted workbook must finish under 120 seconds in release benchmarks; otherwise lower limits or implement preparation checkpoints before shipping. Retryable preparation may restart staging, but never publish partial validated data. Long shared-string processing also requires the hard worker timeout and private temporary directory.

### Database-backed protocol

Proposed ledger identity is `(import_id, normalized_product_key)`; normalized comparison must match default_sku's database collation. Database unique constraints enforce both this key and the file fingerprint. `products.default_sku`, variant SKU/barcode and assignment pair uniqueness already enforce domain identities. Null-containing variant combinations continue to use the parent-locked manager; no unrelated nullable-index migration is needed for the importer.

For each product:

1. Begin transaction on application database. Acquire ModuleRegistryLock first (existing service order); then lock the import record and its entry in consistent order. Recheck current import state/processing lease and actor/team authorization under the registry lock. Never hold these locks during file parsing, network access or preview/report generation.
2. If entry succeeded, return stored product/result references without invoking creation. If rejected, do not attempt it; if retryable failure, require the appropriate retry transition. Pending processing state is protected by the entry lock, not a cache key.
3. Revalidate references and current permissions and call `ProductCreationManager::create()` with an explicit allowlist mapping. No raw product inserts and no find-or-create/upsert. The service's nested transactions stay inside this one product transaction.
4. Save created product ID, generated variant IDs/keys/SKUs/barcodes and success state in the **same transaction**. Increment optional cached counts in that transaction or derive counts from entry states. A committed product without its ledger success is not an allowed state.
5. Commit, then continue to another product. Infrastructure errors roll back; after rollback, record a bounded classified error in a separate small transaction only if entry still lacks success. Validation failures are terminal until the user fixes data; transient errors use retry budget. Do not mark an entry failed over another worker's committed success.

| Failure/concurrency case | Why duplicates do not occur |
| --- | --- |
| Two upload requests | Unique fingerprint insert; losing request removes its own unreferenced temporary file |
| Two Start requests | Locked/conditional transition from ready; one selected payload set |
| Duplicate queue delivery | Same entry row locked; success checked before creation |
| Crash before commit | Transaction rolls back product, variants, pivots and ledger together |
| Crash after commit/before queue acknowledgment | Retry sees succeeded entry and returns it; does not regenerate identifiers |
| Crash between products | Completed groups stay succeeded; remaining pending groups resume |
| Same product in different chunks | Whole-file key uniqueness plus unique ledger key blocks staging ambiguity |
| Concurrent files/manual creation using same default SKU | Existing unique index rejects one; transaction rolls back losing group; report business conflict |
| Different keys but generated SKU collision | Generator allocation/advisory lock plus unique SKU/barcode indexes |
| Worker lease expires while old worker lives | Fencing/conditional lease ownership is checked under import lock for every product; entry lock/success state still protects duplicate writes |
| Lost continuation/finalization dispatch | Reconciler redispatches from durable states and reconciles totals |

A processing lease is scheduling/backpressure support, not an exactly-once guarantee. Set stale threshold beyond visibility, initially 240 seconds; heartbeat between products, and fence stale owners before new product work. Keep database lock waits bounded and retryable, including the generator's 30-second advisory lock wait. A worker forcibly killed while holding the ledger lock causes transaction rollback when its connection closes. Do not forcibly mark such entries successful or retry while assuming partial commits.

Counters: distinguish source rows, accepted/rejected product groups, created products, created variants and failed/skipped source rows. A product with three variant rows is one product success and three variant successes. Progress during preparation may be indeterminate; processing percentage uses terminal accepted group count / accepted group total, and only reaches completion after persisted reconciliation.

Retries of the same immutable group return the same committed result. Existing products edited manually after import are never restored to spreadsheet values on retry. Recheck user active/deleted state, permissions, team membership and definition eligibility before retrying. Correcting a payload requires a new workbook, not mutation of an already-successful ledger.

## 8. Images and external resource strategy

### Existing support

Product and variant images share `product_images`. A null `product_variant_id` denotes a general product image; otherwise owner must belong to product. `ProductImageManager.php:138` accepts an UploadedFile with image validation, JPEG/PNG/WebP MIME/extensions, <=5,120 KiB, optional alt text <=255, unsigned sort order and primary boolean. `ProductImageFields.php:13` uses `storeFiles(false)` and tamper prevention. The creation aggregate only supports product-level images; variant images are added through the relation manager after variants exist.

`ProductImageManager.php:76` writes immutable UUID-named files with exclusive creation on the **local public** disk under `products/{id}`. It checks resolved directory containment and write length/flush. It does not support switching arbitrary imports to S3 just because a generic S3 disk exists. One primary is maintained per product-level or particular-variant scope under parent lock; there is no unique primary-image database constraint. `CommercialMedia.php:20` selects variant image, then general product image fallback, with primary/sort ordering and placeholder behavior.

No importer transport currently exists for remote image URLs, arbitrary local paths, embedded Excel drawings, ZIP asset packages or reusable existing media IDs. Path/disk inputs are explicitly rejected by services. Do not treat existing public files as an approved media catalog. No content-hash deduplication or image re-encoding/pixel-count cap is evident in the image manager.

### Recommended v1

No bulk image inputs. Users add images in existing product/variant UI after importing. Preview states that imported products have no new images and existing media is unaffected. Reject unexpected image columns/sheets rather than ignore them. This removes image transport, huge workbook memory and filesystem transaction complications from the initial import.

### Optional first-release extension, only if approved

Use separate browser-uploaded image files staged privately alongside the XLSX, with a user-visible filename-to-token map. Do not use URLs, ZIPs, embedded drawings or client disk paths. One optional Images worksheet replaces two scope-specific sheets:

| Column | Requirement |
| --- | --- |
| `product_key` | Required Products key |
| `variant_key` | Optional; blank product-level, otherwise a Variants key for that product |
| `image_key` | Required unique import-local key <=64 safe ASCII characters |
| `upload_name` | Required unique staged filename/token from uploader, <=255; basename only, no path interpretation |
| `alt_text` | Optional <=255 |
| `sort_order` | Integer 0..4294967295, blank 0 |
| `is_primary` | 0/1, blank 0; reject multiple primary rows for same scope |

Example: `FH-TEE-001 | blue-m | tee-blue-front | tee-blue-front.jpg | Blue shirt front | 0 | 1`. Missing file/foreign upload token fails the product group before Start and is rechecked before execution. Proposed extension limits: 500 images/import, 20/product, 5 MiB/image, 100 MiB aggregate, maximum 25 million decoded pixels and bounded dimensions; validate/decode safely with an available trusted decoder, rejecting unsupported/animated formats, decompression bombs and corrupt content. Decoder availability must be confirmed before approval; do not add a dependency implicitly.

Use fresh server-created UploadedFile instances wrapping validated private staged copies (not a serialized Livewire upload) and the existing image manager. Aggregate creation can create product images; for variant images, map returned variants using an explicit reliable dimension/key map and call `ProductImageManager::save()` after variant creation but inside the same outer product+ledger transaction. Do not pass forbidden variant_key/path fields into ProductCreationManager. Store image_key-to-image-ID outcomes with aggregate result; successful replay skips all image work.

Existing random filenames prevent overwrite, not duplicate content. Same content under multiple image_keys should be rejected/warned within one product; hashes are scoped to authorized staging and are not a global cross-user media lookup. Private staging content hashes protect retries from changed assets. Transient image/storage failure rolls back the whole group. Never commit a product and later silently omit a failed required image.

Filesystem writes are not database transactions. Existing manager uses cleanup tasks, rollback hooks and observers, but hard process death can bypass PHP hooks and roll back a cleanup task inserted on the same transaction connection. Before enabling this extension, implement a durable per-import image allocation manifest written **before** product transaction file creation, or equivalent crash-safe reconciliation integrated with immutable storage. Reconcile manifest against image references and backup-protected media using the existing cleanup manager. This is a real gap for arbitrary crash recovery, not fixed merely by transaction retries. Do not sweep or delete public product files without ownership/backup-reference checks.

`ProductImageManager.php:171-249` protects currently referenced product/brand media and retained backup captures. Keep those protections. Existing `products:cleanup-images --limit=100` command handles known cleanup tasks; it does not discover every hard-crash orphan. Schedule known-task cleanup separately from private import retention after image work is approved.

No remote fetching is recommended or authorized. If subsequently requested, a separate approval/design must cover SSRF allowlists, DNS rebinding, redirect and private/link-local address blocking, bounded downloads/timeouts, content validation, response limits and retry deduplication. XLSX external links must never trigger outbound requests even in the image-free release.

## 9. Filament experience

Add Import products and Download template header actions on existing `Pages/ListProducts.php`; use a Products child page for import details/history rather than a new top-level administrative subsystem. Keep English/Arabic translations and existing ProductMutation-style validation presentation.

Flow: download template -> upload -> asynchronous validation -> paginated preview/errors -> explicit Start valid products -> live progress -> results/errors. Preview shows global catalog impact, counts, activation/free-price warnings, missing costing readiness, multiple-default-discount warning and the explicit product-group partial-success policy. Show a confirmable accepted-group selection/count; never start automatically on upload.

Progress polls every 5-10 seconds with a small aggregate query; stop polling at terminal state. Show preparing/ready/queued/running/paused/completed/completed_with_errors/failed/expired plus successful/failed products, created variants and source-row failures. Technical queue traces remain in server logs. Error report columns: `import_uuid`, `sheet`, `row`, `product_key`, `variant_key`, `field`, `error_code`, `message`, `retryable`. Escape spreadsheet formula-leading text in downloadable CSV reports or write explicit string cells in XLSX.

History defaults to actor-owned imports in the captured location; global administrators may inspect all through an explicitly authorized policy. Show successful product links using existing named resource routes/slugs and persisted IDs. Retry transient failures resumes the same run; validation errors direct users to a corrected upload. Avoid a UI that appears to edit/upsert existing products. Only authorized users can download source files, reports, staged payloads or template references, and reference cost data must be redacted after permission loss.

## 10. Authorization and security

Reuse existing products.view/create and granular variants/pricing/cost/assignment permissions; there is no current products.import permission. A new separate permission is optional governance scope, not required to bypass or replace granular checks. Import models/pages/download controllers need explicit policies; Filament navigation visibility is not sufficient.

Persist initiating actor ID and permission-team/location ID (nullable only for authorized global super-admin scope). The catalog is global, so do not create one copy per branch. History visibility and import execution authorization are branch-scoped even though product records are shared.

Queue jobs have no trusted browser session. Reload actor, set permission registrar team from captured context, refresh permission relations, and clear/restore team/auth/request facts in finally. `LocationContext::setFor()` writes session data, so do not blindly reuse it in a queue worker. Use explicit server-side context setup with the same membership/activity checks. Recheck permissions/module activity in each product transaction; pause after actor deletion/deactivation, branch membership loss or module revocation. Never switch to super-admin/system identity to make a blocked import succeed. Long-lived workers must not carry one actor's relations/team or cached authorization to the next job.

Private storage: use controlled `storage/app/private/product-imports/{opaque-id}/...` on local disk, private temporary parser folder, random stored filenames and ownership-linked metadata. `config/filesystems.php` local disk has serve=true; privacy therefore also requires avoiding public/signed temporary URLs and routing access through authorized application downloads. Public product media permissions do not imply permission to download private import files.

Validate file content, archive structure, expanded size, XML limits, formulas and all cell types before data mapping. Reject unsupported columns instead of mass assigning. Normalize Unicode text deliberately, preserve identifiers, limit logs/error lengths and never include secrets/trace SQL in user reports. Protect upload/start/retry/download with authentication, CSRF, rate limits and ownership checks. Use a source digest again before preparation/Start to detect staging tampering. File paths, SQL identifiers, queue connections and user/team IDs come from server configuration/records, not workbook input.

## 11. Performance, backpressure and measurement

OpenSpout streams worksheets, but sharedStrings may use memory or temporary disk (`vendor/openspout/openspout/src/Reader/XLSX/Reader.php:36` and `Manager/SharedStringsManager.php`). Reader streaming alone is not a memory guarantee. Set parser private temp directory and limits; never load the workbook or full relationship maps into Livewire/queued payloads. Stream report generation.

Batch UUID resolution per bounded staging window; use indexed UUID/default_sku lookups and DB-backed duplicate detection. Reuse lookup displays within bounded preparation work. Execution must retain service revalidation; eliminating repeated permission/reference queries by raw inserts is unacceptable. Do not preload all records from every lookup table or use UI's limited options list as the authoritative import resolver.

Query cost grows with product count, variants and assignment rows. Each variant can incur validation existence checks, parent lock, combination checks, eligibility checks, identifier brand/size/color reads, SKU/barcode collision queries and configured cache epoch writes. ProductCreationManager validates variants before ProductVariantManager validates them again. Do not claim a fixed query count or batch savings without profiling. Measure 1/10/100 variants per product, empty/full assignments and caching enabled/disabled. Image extension adds file IO, validation and longer locks.

Most material contention risk: access_management registry row plus identifier advisory lock and catalog cache epoch rows. The lock order is already shared across business services. Increasing workers may increase POS/financial waiting without improving import throughput. Keep one worker, commit per product, no sleep while holding a DB transaction and no entire chunk transaction. Apply a short delay between continuation jobs (initially 1 second) and operational pause switch. Enforce one active import through a database scheduling claim; do not rely on worker count alone.

Use existing product indexes; proposed staging indexes appear in section 12. Do not add broad indexes speculatively. Observe p95/p99 checkout latency, DB lock wait/deadlocks, transaction duration, parser RSS/temp disk, queries/group, jobs/minute, oldest pending import and failed-job count. Benchmark on disposable representative data at proposed maximum size, with parallel synthetic checkout. Proposed release guardrails: median product transaction <1 second, p95 <3 seconds, processing jobs yielding near 45 seconds, preparation <120 seconds, RSS <256 MiB and no sustained >10% increase in checkout p95 versus baseline. These are acceptance targets requiring measurement, not results. Lower group/row limits or pause imports during peak hours if unmet; do not weaken invariant checks or raise concurrency first.

Timeouts/locks can exceed soft budgets. Test the largest allowed single product; reduce the 100-variant cap if it cannot complete reliably below hard timeout with margin. Rate-limit admitted work and reject excessive backlog, rather than permit unlimited queued uploads. Queue isolation protects worker scheduling, but database-driver isolation does not isolate database CPU/locks from checkout.

## 12. Necessary database changes and retention

No product-domain migration is necessary for the recommended key policy: existing unique default_sku suffices. Do not modify operational schema during Phase 1. In Phase 2, use existing module migration/registration conventions and inspect deployed schema before adding:

| Proposed table | Minimum state and constraints |
| --- | --- |
| product_imports | id/uuid, actor and captured location, version/mode, source path/size/hash, fingerprint unique, state, acceptance selection/digest, progress summary, preparation/processing attempts, heartbeat/lease owner+expiry, timestamps and expiration; index state+heartbeat, actor+location+created_at |
| product_import_rows | import FK, sheet, physical row, bounded staged payload/errors, normalized key/variant key; unique import+sheet+row; indexed import+product key; enforce per-sheet logical duplicate constraints or explicit duplicate detection during staging |
| product_import_entries | import FK, normalized product key, immutable normalized aggregate payload/digest/source-row mapping, state/attempts/retry classification, product ID and variant result mapping; unique import+normalized key, index import+state+id |

Per-row staging allows physical row reporting and detecting cross-sheet duplicates without in-memory growth. Per-product entries provide transactional idempotency; they are not redundant row success flags. Stage raw rows once, derive bounded aggregate payloads, freeze them at Start. Optional image manifest table/storage metadata is only needed if the image extension is approved. No new jobs/batches tables, global generic import framework or Redis/Horizon dependency is needed.

Use safe FKs: retained import ownership/result references must not cascade-delete products or the import audit trail on user deletion. Nullable user/location/product references with snapshots or restrictive deletion can preserve history; authorize based on current live users, never snapshots. Keep fingerprint/entry key uniqueness in the database with collation matching the chosen product-key policy. Status transitions and scheduling claims are transactional, with a consistent lock order.

Proposed retention: unstarted upload/preview expires after 24 hours; source workbook and normalized payload/errors retained 30 days after terminal state, then purged by authorized scheduled cleanup. Retain compact import fingerprint, key/result/idempotency summary and counts for 1 year initially, with review for longer retention. Do not purge pending/running/retrying work or assets needed for recoverable failures. Expired/purged runs cannot be retried; unchanged default SKU still prevents recreating existing products after fingerprint expiration. Deleting a product or deliberately changing its key can remove that guard, so do not claim indefinite exactly-once business identity beyond ledger retention.

Cleanup operates only on canonical paths under the private import root and uses a marked-for-deletion state before filesystem deletion, with retry on failure. Never recursively delete a client-provided path. Delete duplicate-upload files only if not referenced by another import. Keep image cleanup separate and preserve its backup protections. Schedule recovery every minute and retention daily; exact new Artisan command names are Phase 2 choices and are not commands available today.

## 13. Focused testing plan

No tests were written or run in Phase 1. Before writing Phase 2 tests, locate and read the repository's required testing-best-practices skill; it is not listed in the current supplied skill catalog. If unavailable, resolve that prerequisite before writing tests. No test runner should use the operational database or e_commerce.

Existing coverage to preserve/read:

- `tests/Feature/ProductCreationTest.php:84`, `:123`, `:142`, `:214`, `:236`, `:250`, `:266`, `:286`, `:344`: identifiers, images, full aggregate creation, prohibited identifiers, combinations, rollback and permissions.
- `tests/Feature/ProductsManagementTest.php:298`, `:345`, `:369`, `:411`, `:429`, `:479`, `:570`, `:622`, `:733`, `:874`: activation, null dimensions, identifier handling, pricing/cost permissions, location scope, references, media, assignments, valuation and revoked access.
- `tests/Feature/ModuleActionQueryTest.php`: existing bounded UI query patterns; use as convention, not as a claim that import load is covered.

Database safety: `phpunit.xml` bootstraps `tests/Support/TreasuryDatabaseBootstrap.php`, which creates a random `codex_public_ids_test_treasury_*` database on a local isolated server (default port 33316), forces database environment and refuses fallback. `tests/Concerns/UsesIsolatedDatabase.php` and `RefreshDatabase.php` enforce isolated names/in-memory use. Use these conventions and assert connection/database identity in every child worker before any migration or mutation. Do not simply point RefreshDatabase at the app's normal `.env`. Queue fakes prove dispatch only; real multi-process tests must use the same disposable schema and controlled queue/storage paths.

| Test area | Required assertions |
| --- | --- |
| Template/parser | Version/headers, Arabic, leading-zero keys, unsupported types/formulas, empty sheets/rows, malformed XLSX, archive expansion/row limits, no external fetch |
| Valid aggregates | Draft without variants, simple product, multiple size/color variants, fixed/nonfixed prices, nullable reference cost, generated unique identifiers |
| Validation | Missing name/key, invalid decimals, inactive/missing brand/category/size/color, duplicate keys/rows/dimensions including nulls, mixed simple/variable, supplied SKU/barcode rejection |
| Assignments | Valid taxes/discounts, duplicates, nonexistent/inactive/future/expired definitions, wrong discount scope, modules disabled, separate assign permissions, multiple-discount warning |
| Ownership/access | Unauthorized upload/Start/retry/report, other user's import, cross-branch permissions, inactive branch/actor, revocation after preview, worker context cleanup between two actors |
| Idempotency | Double Start, duplicate upload across actors/branches, same content re-upload, changed workbook same keys, duplicate delivery, generated identifier collision, replay returns stored IDs |
| Transactions | Failure after parent, after nth variant, after pivot sync and before ledger update leaves no partial aggregate; neighboring groups remain committed |
| Worker interruption | Separate process killed before commit and after commit/before acknowledgment; reconciler resumes without duplicates; no stale success counter |
| Concurrency | Two real connections race same key, different null-dimension cases, recovery/processing overlap, manual edit after committed import remains unchanged on retry |
| Recovery | Dispatch failure after import commit, lost continuation, expired processing lease, repeated timeout budget, failed job and import state reconciliation, expired source files |
| Financial isolation | No stock balance/movement/cost/FIFO/standard revision/financial writes; shared price resolution remains correct; reference cost does not become valuation |
| Performance | Max workbook, skewed 100-variant product, DB query/lock budget, parser RSS/temp limits, checkout baseline comparison and bounded progress polling |
| Optional images | Product/variant owner mapping, primary scopes, missing/foreign uploads, invalid/oversized/pixel-bomb files, rollback/storage failure, retries, hard-crash orphan reconciliation and backup-safe cleanup |

Use factories and existing states for catalog/definition/user fixtures. Add import-specific feature tests after approval with Artisan PHPUnit generation. Use actual database workers for commit and advisory-lock tests; SQLite/in-memory tests alone cannot establish MySQL uniqueness/locking semantics. Do not create implementation-mirroring unit tests or a production tinker verification script. Run narrow affected tests after each behavior change, existing product regression tests, then dedicated disposable concurrency/load checks. Avoid entire-suite execution until its connection assumptions are reviewed.

## 14. Implementation order after approval

1. Resolve section 15 scope decisions; pin acceptance criteria and test skill prerequisite. Confirm production worker platform, application connection, jobs schema and storage capacity without touching operational data.
2. Add module-local import migrations/models/factories/policies and explicit state transitions, constraints and private storage adapter. No catalog schema changes under the recommended key policy.
3. Implement versioned template/example download and bounded XLSX parser/staging/validation using installed OpenSpout. Preserve physical row mapping and validate whole-file keys/references.
4. Add preview, explicit accepted-group Start and import access rules. Persist captured actor/team and immutable payload selection.
5. Implement dedicated connection/jobs, atomic product+ledger protocol through ProductCreationManager, bounded chunks, error classification, progress reconciliation and safe retry. Add recovery of missing dispatch and stale work.
6. Add Products UI/history/report/download integration, translations, scoped reference lists and sensitive-cost redaction. Recheck permissions at every action/download.
7. If explicitly approved, implement staged images and crash-safe allocation manifest before advertising bulk image support; otherwise keep existing image UI workflow.
8. Add focused parser/domain/authorization/idempotency tests and separate disposable real-worker interruption/concurrency tests. Format changed PHP with required Pint command; no formatter was needed for this analysis-only Markdown addition.
9. Benchmark max workbook against synthetic checkout; tune provisional limits/chunks using evidence, and validate hard job termination/visibility margin on actual platform.
10. Supply reviewed worker/scheduler/service configuration and retention instructions, verify readiness, then enable admissions as a separately authorized rollout. No commits, pushes or deployments are part of this request.

## 15. Decisions requiring approval

1. **Scope:** approve create-only, with no existing-product updates or variant additions; reject existing keys explicitly.
2. **Identity:** approve mandatory `product_key` -> existing default_sku, safe ASCII key grammar and stable keys across corrected files. Alternative separate external import identity would require more schema and matching policy; not recommended initially.
3. **Images:** approve recommended first release without bulk image inputs, using existing UI afterward; or explicitly include staged browser-upload images and the additional manifest/reconciliation work. Remote image fetching remains excluded unless separately approved.
4. **Partial success:** approve complete-product atomicity and explicit Start valid groups, rather than whole-file atomic rollback or implicit partial acceptance.
5. **Template safeguards:** approve default draft, stricter explicit nonfixed price and active-product variant requirements, UUID lookup references and reference-only tax/discount sheets.
6. **Operations:** approve database-backed products connection, one global worker/admitted processing slot, Linux/WSL/container timeout enforcement (or specify native Windows for a tested watchdog design), initial size/row/backpressure limits and checkout performance gates.
7. **Retention/access:** approve 24-hour preview expiration, 30-day payload retention, 1-year compact ledger retention and owner/location-scoped history with global administrator visibility. Decide if a separate import permission is wanted in addition to existing granular permissions.

These defaults keep the feature appropriate for a small three-branch retailer while preserving the existing product and inventory boundaries. **Stop here: Phase 2 has not begun.**

### Framework references used during analysis

Laravel Boost's installed-version search returned Laravel 13 queue guidance on [transaction-aware dispatch](https://laravel.com/docs/13.x/queues#jobs-and-database-transactions), [unique jobs](https://laravel.com/docs/13.x/queues#unique-jobs), and [job timeout/retry settings](https://laravel.com/docs/13.x/queues#job-expirations-and-timeouts). Design implications: dispatch after commit but reconcile dispatch gaps; unique queue locks are not the domain ledger; worker timeout must be shorter than retry_after. OpenSpout API assumptions were checked against installed 4.32.0 vendor source, including XLSX Reader/Options, shared-string caching and FormulaCell support; no dependency installation was performed.
