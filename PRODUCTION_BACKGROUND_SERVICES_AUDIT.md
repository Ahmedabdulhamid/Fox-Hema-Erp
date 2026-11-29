# Production Background Services Audit

**Scope:** Fox & Hema ERP Laravel project and the production VPS at `/var/www/fox-hema/current`.
**Audit snapshot:** 2026-11-24, approximately 04:49 Africa/Cairo.
**Code revision:** local source and production both verified at `caf8e99b9a7d23a6bf0c07c60a5dcf20fabb255d`.
**Mode:** Read-only production inspection. No application services, environment settings, databases, jobs, or VPS configuration were changed. No business commands, migrations, or failed-job retries were run.
**Production target verified:** Laravel reports `production`, and the default MySQL database is `fox_hema_pos`. No `e_commerce` database was queried or changed.

Source links below are repository-relative and include the relevant source line. Production configuration values are reported only where they are non-secret.

## 1. Executive summary

### Findings

| Severity | Finding |
|---|---|
| **High** | No queue workers are running and no Supervisor or application queue systemd unit is installed. There is no deploy-user scheduler crontab, application `/etc/cron.d` entry, or matching scheduler service. As a result, asynchronous work and all registered periodic tasks wait until an operator runs them or the services are installed. |
| **High** | There are six distinct queue names on four queue connections in actual source/configuration. A generic `queue:work` is not sufficient: product imports, exports, backups/restores, reporting, and sales projections use different connections and/or queues. |
| **Medium** | `products:cleanup-images` is registered but not scheduled. Image cleanup tasks become eligible after 24 hours and require this command to remove unreferenced files. Without a periodic invocation, eligible cleanup records/files can accumulate. |
| **Medium** | Laravel writes through `stack` → `single` at `debug`; no Laravel-specific logrotate rule was found. The current `laravel.log` is about 160 KB, but this log can grow without a configured rotation policy. |
| **Medium** | Redis is the actual default queue/cache service. It is active and currently small, but has no max-memory cap, AOF is disabled, and the configured RDB snapshots permit a recovery-point gap. Redis-backed reporting/default jobs therefore have less durable queue storage than the dedicated MySQL queue connections. |
| **Medium** | The VPS has 2 vCPUs and no swap. Available memory and disk were healthy at audit time, but export/backup/restore jobs can be resource intensive. Worker memory/time/process caps are recommended. |
| **Low** | No `onOneServer()` scheduling guard exists. This is acceptable on the currently observed single VPS, but should be revisited before scheduling from multiple hosts. |
| **Informational** | Production had zero pending jobs in the MySQL `jobs` table and zero Redis jobs in queues `default` and `reporting`; `failed_jobs` had zero rows. The inventory includes additional DB queues checked through the shared `jobs` table. |

### Verified runtime snapshot

- Ubuntu 24.04; **2 CPUs**, **7.8 GiB RAM**, **6.6 GiB available**, **0 swap**, **96 GiB disk / 87 GiB available**; load average approximately `0.00`.
- PHP CLI **8.5.11**, Laravel **13.35.0**, PHP-FPM `php8.5-fpm` active.
- Active PHP-FPM pool: `www-data`, dynamic, `pm.max_children=5`, start 2, min spare 1, max spare 3. FPM `memory_limit=128M`, `max_execution_time=30`.
- CLI PHP has `memory_limit=-1` and `max_execution_time=0`; constrain long-running queue workers through Laravel worker flags.
- Redis is active and responds to `PING`; Redis queue depths checked were zero.
- Runtime drivers: MySQL `fox_hema_pos`; queue default `redis`; cache `redis`; sessions `database`; app timezone `Africa/Cairo`.
- Production backup automation and restore gates are disabled: controller `false`, scheduling approval `false`, restore `false`. Retention deletion and backup notification delivery approvals are also `false`. These are intentional safeguards, not a reason to enable automation in this audit.
- Existing ownership/modes are compatible with a deploy-user worker: `storage`, `bootstrap/cache`, and logs are `deploy:www-data` with setgid group-write directories; `laravel.log` is `0660 deploy:www-data`.

## 2. Complete Artisan command inventory

Custom commands were found by scanning PHP source throughout the project and comparing with production `php artisan list --raw`. Module providers register commands from AccessManagement, BackupRestore, Products, Reporting, Taxes/Discounts; `routes/console.php` also defines `inspire`. There are **20 project-specific commands** plus Laravel/framework commands.

All examples are intended to be run as the `deploy` user from `/var/www/fox-hema/current`, unless stated otherwise. Do not copy examples with placeholder IDs/dates without reviewing the target scope. “Production-safe” means suitable only for the described, reviewed use; it does not mean side-effect-free.

### Access management

| Command and source | Purpose, options, exact example | Cadence / effects / safety |
|---|---|---|
| `access:provision-super-admin {email} {--assign-existing} {--name=}` — [`ProvisionSuperAdmin.php:12`](app/Modules/AccessManagement/Console/Commands/ProvisionSuperAdmin.php#L12); registered at [`AccessManagementServiceProvider.php:80`](app/Modules/AccessManagement/Providers/AccessManagementServiceProvider.php#L80). | Provision global `super_admin`. Example for an existing account: `cd /var/www/fox-hema/current && php artisan access:provision-super-admin admin@example.com --assign-existing`. A new account prompts interactively for name and hidden password; `--name` is optional, but never put a password in shell history. | **Manual, emergency/admin only. High risk.** Writes user-role/audit data and permission cache state; requires the existing Access Management role/permission data and an active existing user for `--assign-existing`. Never use casually or to create duplicates. |

### Backup and restore

| Command and source | Purpose, options, exact example | Cadence / effects / safety |
|---|---|---|
| `backups:automation` — [`RunBackupAutomation.php:18`](app/Modules/BackupRestore/Console/RunBackupAutomation.php#L18); registered at [`BackupRestoreServiceProvider.php:28`](app/Modules/BackupRestore/Providers/BackupRestoreServiceProvider.php#L28). | Evaluate backup schedule/monitoring/alerts/retention. `cd /var/www/fox-hema/current && php artisan backups:automation`. No arguments/options. | **Scheduled every minute** but currently returns `automation_disabled` immediately because `controller_enabled=false`. If deliberately enabled, may request and dispatch backups, inspect status, prune eligible backup objects only if gates allow, and deliver alerts. Requires DB, `mysqldump`, configured encryption key/workspace, approved R2 destination and gates. Do not enable without a separate approval/readiness review. |
| `backups:readiness` — [`CheckBackupReadiness.php:11`](app/Modules/BackupRestore/Console/CheckBackupReadiness.php#L11); registered at [`BackupRestoreServiceProvider.php:28`](app/Modules/BackupRestore/Providers/BackupRestoreServiceProvider.php#L28). | Read-only prerequisite report. `cd /var/www/fox-hema/current && php artisan backups:readiness`. No arguments/options. | **Manual before an authorized backup/recovery operation.** Reads DB/config/filesystem/binary readiness and emits a report; does not run backup/restore or change gates. It was not invoked during this audit. |
| `backups:recover {actor} {--limit=10}` — [`RecoverBackupAttempts.php:14`](app/Modules/BackupRestore/Console/RecoverBackupAttempts.php#L14); registered at [`BackupRestoreServiceProvider.php:28`](app/Modules/BackupRestore/Providers/BackupRestoreServiceProvider.php#L28). | Recover interrupted attempts under an existing authorized user UUID. Example: `cd /var/www/fox-hema/current && php artisan backups:recover <authorized-user-uuid> --limit=10`. | **Manual, incident-only. High risk.** Writes recovery/audit status and may reconcile interrupted multipart uploads; it intentionally does not blindly retry queue jobs or delete completed R2 objects. Requires authorized actor, DB, configured dumper and backup state. Review its output and target attempts before use. |

### Products

| Command and source | Purpose, options, exact example | Cadence / effects / safety |
|---|---|---|
| `products:cleanup-images {--limit=100}` — [`CleanupProductImages.php:12`](app/Modules/Products/Console/Commands/CleanupProductImages.php#L12); registered at [`ProductManagementServiceProvider.php:44`](app/Modules/Products/Providers/ProductManagementServiceProvider.php#L44). | Process at most 1–10,000 ready cleanup tasks; default 100. `cd /var/www/fox-hema/current && php artisan products:cleanup-images --limit=100`. | **Should run periodically** (proposed every 5 minutes, with overlap prevention). Deletes only unreferenced eligible public product/brand files and removes task rows; protects active/retained backup references and referenced images, records failures for review. Requires MySQL, storage access, `product_image_cleanup_tasks`, and backup-state checks. **Destructive filesystem operation**, though guarded; do not run broad or manually alter task rows. |
| `products:recover-imports` — [`RecoverProductImports.php:11`](app/Modules/Products/Console/Commands/RecoverProductImports.php#L11); registered and scheduled at [`ProductManagementServiceProvider.php:44`](app/Modules/Products/Providers/ProductManagementServiceProvider.php#L44), [`ProductManagementServiceProvider.php:46`](app/Modules/Products/Providers/ProductManagementServiceProvider.php#L46). | Recover interrupted imports and reconcile expired private assets. `cd /var/www/fox-hema/current && php artisan products:recover-imports`. No arguments/options. | **Scheduled every minute.** Mutates import/asset state and may dispatch import jobs. Depends on MySQL, private import storage and the `products_database` worker. Review pending imports before manual use; this is not a read-only diagnostic. |

### Taxes, discounts, and module registry

| Command and source | Purpose, options, exact example | Cadence / effects / safety |
|---|---|---|
| `commercial:prune-expired-assignments` — [`PruneExpiredProductAssignments.php:17`](app/Modules/Taxes/Console/Commands/PruneExpiredProductAssignments.php#L17); registered/scheduled at [`TaxesDiscountsServiceProvider.php:31`](app/Modules/Taxes/Providers/TaxesDiscountsServiceProvider.php#L31), [`TaxesDiscountsServiceProvider.php:33`](app/Modules/Taxes/Providers/TaxesDiscountsServiceProvider.php#L33). | Remove expired product-tax/discount pivot links only when definitions have no historical references. `cd /var/www/fox-hema/current && php artisan commercial:prune-expired-assignments`. No arguments/options. | **Daily at 01:00 app timezone**, overlap lock 1,440 minutes. Database delete inside transactions and cache invalidation; definition records are retained. Production-safe as designed for normal schedule, but data-mutating; manual runs should be reviewed. Requires MySQL and tax/discount reference checkers. |
| `modules:sync-permissions` — [`SyncDefinitionPermissions.php:10`](app/Modules/Taxes/Console/Commands/SyncDefinitionPermissions.php#L10); registered at [`TaxesDiscountsServiceProvider.php:31`](app/Modules/Taxes/Providers/TaxesDiscountsServiceProvider.php#L31). | Register implemented module permissions. `cd /var/www/fox-hema/current && php artisan modules:sync-permissions`. No arguments/options. | **Deployment/admin maintenance only**, after code adds/changes permissions. Writes module/permission registry and cache, preserving existing grants and activation settings. Requires Access Management registry and DB. Review diffs and authorize before running. |

### Reporting

All six `reporting:*‑recover` commands are scheduled every minute with a default batch limit of 100; limits are validated to 1–500 and their service scans durable projection partitions and dispatches jobs. They write checkpoints/partition dispatch state and enqueue work; do **not** retry Laravel failed jobs. Sources and registrations: [`ReportingServiceProvider.php:89`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L89) through [`ReportingServiceProvider.php:100`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L100).

| Command and source | Purpose, options, exact example | Cadence / effects / safety |
|---|---|---|
| `reporting:sales-backfill {--location=} {--from=} {--until=}` — [`BackfillSalesReports.php:14`](app/Modules/Reporting/Console/BackfillSalesReports.php#L14). | Rebuild up to 31 inclusive sales branch-days. Example: `cd /var/www/fox-hema/current && php artisan reporting:sales-backfill --location=3 --from=2026-11-01 --until=2026-11-30`. Requires existing branch, ISO dates, max 31 days. | **Manual, scoped repair only.** Rebuilds report partitions/read models and invalidates caches; reads sales source tables. Not scheduled; requires DB/reporting migrations. |
| `reporting:inventory-backfill {--location=} {--from=} {--until=}` — [`BackfillInventoryReports.php:10`](app/Modules/Reporting/Console/BackfillInventoryReports.php#L10). | Rebuild up to 31 inventory location-days. Example: `cd /var/www/fox-hema/current && php artisan reporting:inventory-backfill --location=3 --from=2026-11-01 --until=2026-11-30`. | **Manual, scoped repair only.** Writes inventory reporting projection/cache state; any existing location is accepted. `--until` must not be future. |
| `reporting:profitability-backfill {--location=} {--from=} {--until=}` — [`BackfillProfitabilityReports.php:9`](app/Modules/Reporting/Console/BackfillProfitabilityReports.php#L9). | Rebuild up to 31 delivery-basis profitability branch-days. Example: `cd /var/www/fox-hema/current && php artisan reporting:profitability-backfill --location=3 --from=2026-11-01 --until=2026-11-30`. | **Manual, scoped repair only.** Reads sales/delivery costing evidence, writes projection/cache data; branch and date scope required. |
| `reporting:purchasing-backfill {--location=} {--from=} {--until=} {--check}` — [`BackfillPurchasingReports.php:14`](app/Modules/Reporting/Console/BackfillPurchasingReports.php#L14). | Rebuild at most 31 location-days and supplier balances, or reconcile without writing projections. Read-only example: `cd /var/www/fox-hema/current && php artisan reporting:purchasing-backfill --location=3 --from=2026-11-01 --until=2026-11-30 --check`. | **Manual.** `--check` does not request/rebuild projections; without it, writes purchasing projection state/cache. Requires purchasing reporting migration and DB. |
| `reporting:stock_transfer-backfill {--location=} {--from=} {--until=} {--check}` — [`BackfillStockTransferReports.php:14`](app/Modules/Reporting/Console/BackfillStockTransferReports.php#L14). | Rebuild/reconcile at most 31 source-location days and current in-transit quantities. Read-only example: `cd /var/www/fox-hema/current && php artisan reporting:stock_transfer-backfill --location=3 --from=2026-11-01 --until=2026-11-30 --check`. | **Manual.** `--check` is read-only reconciliation; otherwise updates stock-transfer projections/cache. Requires migration, DB, existing location. |
| `reporting:cash-backfill {domain} {--account=} {--location=} {--from=} {--until=} {--check}` — [`BackfillCashReports.php:14`](app/Modules/Reporting/Console/BackfillCashReports.php#L14). | Treasury example: `cd /var/www/fox-hema/current && php artisan reporting:cash-backfill treasury --account=1 --from=2026-11-01 --until=2026-11-30 --check`; POS uses `pos --location=<branch-id>`. Domain is `treasury` or `pos`, maximum 31 days. | **Manual.** `--check` only reconciles; without it, rebuilds projection/cache state. Reads Treasury/POS/financial evidence. Requires domain migration and valid account/branch scope. |
| `reporting:sales-recover {--limit=100}` — [`RecoverSalesReports.php:10`](app/Modules/Reporting/Console/RecoverSalesReports.php#L10). | Reconcile bounded sales sources and dispatch `ProjectSalesDay`; `cd /var/www/fox-hema/current && php artisan reporting:sales-recover --limit=100`. | **Every minute.** Writes scan checkpoints/partitions, dispatches to Redis `default`; DB and Redis required. |
| `reporting:inventory-recover {--limit=100}` — [`RecoverInventoryReports.php:11`](app/Modules/Reporting/Console/RecoverInventoryReports.php#L11). | Reconcile inventory partitions; `cd /var/www/fox-hema/current && php artisan reporting:inventory-recover --limit=100`. | **Every minute.** Writes checkpoints/dispatch state, enqueues `reporting` work on Redis. |
| `reporting:profitability-recover {--limit=100}` — [`RecoverProfitabilityReports.php:9`](app/Modules/Reporting/Console/RecoverProfitabilityReports.php#L9). | Resume bounded profitability reconciliation; `cd /var/www/fox-hema/current && php artisan reporting:profitability-recover --limit=100`. | **Every minute.** Writes checkpoint/partition state, enqueues `reporting` work on Redis. |
| `reporting:purchasing-recover {--limit=100}` — [`RecoverPurchasingReports.php:11`](app/Modules/Reporting/Console/RecoverPurchasingReports.php#L11). | Bounded purchasing recovery; `cd /var/www/fox-hema/current && php artisan reporting:purchasing-recover --limit=100`. | **Every minute.** Writes checkpoint/dispatch state and enqueues `reporting` work; leaves failed Laravel jobs untouched. |
| `reporting:stock_transfer-recover {--limit=100}` — [`RecoverStockTransferReports.php:11`](app/Modules/Reporting/Console/RecoverStockTransferReports.php#L11). | Bounded stock-transfer recovery; `cd /var/www/fox-hema/current && php artisan reporting:stock_transfer-recover --limit=100`. | **Every minute.** Writes checkpoint/dispatch state and enqueues `reporting` work; leaves failed Laravel jobs untouched. |
| `reporting:cash-recover {domain} {--limit=100}` — [`RecoverCashReports.php:11`](app/Modules/Reporting/Console/RecoverCashReports.php#L11). | Recover Treasury or POS projections; `cd /var/www/fox-hema/current && php artisan reporting:cash-recover treasury --limit=100` (also `pos`). | **Every minute per domain.** Writes checkpoints/partitions and enqueues `reporting` work; requires domain tables and Redis. |

### Built-in project route command

| Command and source | Purpose, options, exact example | Cadence / effects / safety |
|---|---|---|
| `inspire` — [`routes/console.php:6`](routes/console.php#L6). | Laravel inspirational text; `cd /var/www/fox-hema/current && php artisan inspire`. No options. | **Manual/demo only.** No application business side effects. |

### Framework queue/scheduler command cautions

Production also exposes framework commands including `queue:work`, `queue:restart`, `queue:failed`, `queue:retry`, `queue:clear`, `queue:flush`, `schedule:list`, `schedule:run`, and `schedule:work`.

- `queue:failed`, `schedule:list`, and service-status commands are diagnostic. Failed-job output can include serialized exception/context; restrict access and do not paste it into public logs.
- `queue:retry`, `queue:retry-batch`, `queue:clear`, `queue:forget`, `queue:flush`, `schedule:run`, and `schedule:test` have side effects. They were **not** run in this audit.

## 3. Complete queued job inventory

The project scan found **10 production classes implementing `ShouldQueue`**. No queued listener or `ShouldQueue` notification was found. `BackupStatusNotification` is a regular synchronous `Notification`, not a queue job. Filament browser `dispatch()` events are Livewire events, not Laravel queue dispatches.

| Job / module / source | Connection and queue; dispatch/trigger | Retry / timeout / idempotency | Services, failure behavior, worker need |
|---|---|---|---|
| `BackupRestore\Jobs\CreateFullBackup` — [`CreateFullBackup.php:11`](app/Modules/BackupRestore/Jobs/CreateFullBackup.php#L11) | `backup_database`, `backups`; dispatched after commit by [`BackupCoordinator.php:99`](app/Modules/BackupRestore/Services/BackupCoordinator.php#L99) for authorized/manual or approved scheduled backup requests. | `tries=1`; timeout config `600s`; `failOnTimeout=true`; no backoff/retryUntil. Request idempotency key, global operation lease, state/ownership fencing, and backup run status protect duplicate work. | MySQL dumper, workspace/filesystem, encryption key, archive pipeline, approved S3-compatible R2 destination. Exceptions are converted to sanitized `BackupFailure`; coordinator records terminal state. **Dedicated worker required**. Heavy I/O; isolate from restore jobs. |
| `BackupRestore\Jobs\VerifyIsolatedRestore` — [`VerifyIsolatedRestore.php:10`](app/Modules/BackupRestore/Jobs/VerifyIsolatedRestore.php#L10) | `backup_database`, queue `backup-restores`; dispatched after commit by [`IsolatedRestoreCoordinator.php:90`](app/Modules/BackupRestore/Services/IsolatedRestoreCoordinator.php#L90) after authorized restore-verification request. | `tries=1`; timeout `restore.timeout + 60 = 660s`; `failOnTimeout=true`; no backoff/retryUntil. Request-key uniqueness, global lease/fencing, status and heartbeat checks guard concurrency; verify-only path. | Isolated recovery DB/client, backup artifact/R2, encryption keys, MySQL client, temporary workspace. Sanitized failures and run-state updates. Restore is currently disabled by production config. **Separate dedicated worker recommended**, but do not enable restore without approval. |
| `Products\Jobs\RunProductImport` — [`RunProductImport.php:12`](app/Modules/Products/Jobs/RunProductImport.php#L12) | `products_database`, queue `products`; explicit dispatch from [`ProductImportManager.php:104`](app/Modules/Products/Services/ProductImportManager.php#L104), on upload/accept/retry/recovery. | `tries=3`; timeout `120s`; config backoff `[15,60,180]`; no retryUntil. DB slot lock, import lease/token, row status/attempt counters and payload hashes protect duplicate/concurrent processing. | MySQL, private import/image storage, XLSX/zip/XML and image libraries (PHP zip/gd/xml are present), cache-backed rate limiting. Validation/authorization failures pause/fail import; infrastructure exceptions rethrow for queue retry; `failed()` marks exhausted work paused. **Dedicated worker required**. |
| `Products\Jobs\RunProductExport` — [`RunProductExport.php:12`](app/Modules/Products/Jobs/RunProductExport.php#L12) | `product_exports_database`, queue `product-exports`; dispatch after commit in [`ProductExport.php:55`](app/Modules/Products/Services/ProductExport.php#L55) when a permitted user requests export. | `tries=3`; timeout `840s`; backoff `60s`; no retryUntil. Export lease token/expiry, status claim, access fingerprint, immutable selected IDs and atomic archive publication protect concurrency and scope. | MySQL, local private disk, `ZipArchive` (present), authorization model and storage. `failed()` sets terminal status and clears lease. **Dedicated worker required**, memory/I/O heavy. |
| `Reporting\Jobs\ProjectSalesDay` — [`ProjectSalesDay.php:9`](app/Modules/Reporting/Jobs/ProjectSalesDay.php#L9) | default connection `redis`, queue `default` (no explicit queue override); dispatched after commit by `SalesProjectionRecovery` (`dispatchProjection`, [`SalesProjectionRecovery.php:81`](app/Modules/Reporting/Services/SalesProjectionRecovery.php#L81)). Periodic recovery and source reconciliation trigger it. | `tries=3`; no job timeout; backoff `[5,30,120]`; no retryUntil/failed hook. Projection revision checks and DB row locks make repeats safe. | MySQL reporting source/projection tables, Redis queue/cache. Failures rely on Laravel retry/failed-job handling. **Redis `default` worker required**. |
| `Reporting\Jobs\ProjectInventoryDay` — [`ProjectInventoryDay.php:9`](app/Modules/Reporting/Jobs/ProjectInventoryDay.php#L9) | default connection `redis`, queue `reporting`; explicit queue in constructor. Periodic `reporting:inventory-recover`. | `tries=3`; no job timeout; backoff `[5,30,120]`; no retryUntil/failed hook. Revision/idempotency and partition row lock. | MySQL inventory/reporting tables, Redis queue/cache. **Redis `reporting` worker required**. |
| `Reporting\Jobs\ProjectProfitabilityDay` — [`ProjectProfitabilityDay.php:9`](app/Modules/Reporting/Jobs/ProjectProfitabilityDay.php#L9) | default connection `redis`, queue `reporting`; periodic `reporting:profitability-recover`. | `tries=3`; no job timeout; backoff `[5,30,120]`; revision/row-lock protection. | MySQL sales/delivery costing evidence and reporting tables, Redis. **Redis `reporting` worker required**. |
| `Reporting\Jobs\ProjectPurchasingDay` — [`ProjectPurchasingDay.php:9`](app/Modules/Reporting/Jobs/ProjectPurchasingDay.php#L9) | default connection `redis`, queue `reporting`; periodic recovery plus after-commit purchasing observer invalidations (e.g. [`PurchasingReportingObserver.php:97`](app/Modules/Reporting/Observers/PurchasingReportingObserver.php#L97)). | `tries=3`; no job timeout; backoff `[5,30,120]`; revision/row-lock protection. | MySQL purchasing sources/reporting tables, Redis. **Redis `reporting` worker required**. |
| `Reporting\Jobs\ProjectStockTransferDay` — [`ProjectStockTransferDay.php:9`](app/Modules/Reporting/Jobs/ProjectStockTransferDay.php#L9) | default connection `redis`, queue `reporting`; recovery plus after-commit stock-transfer observer requests (e.g. [`StockTransferReportingObserver.php:86`](app/Modules/Reporting/Observers/StockTransferReportingObserver.php#L86)). | `tries=3`; no job timeout; backoff `[5,30,120]`; revision/row-lock protection. | MySQL stock-transfer/reporting tables, Redis. **Redis `reporting` worker required**. |
| `Reporting\Jobs\ProjectCashDay` — [`ProjectCashDay.php:9`](app/Modules/Reporting/Jobs/ProjectCashDay.php#L9) | default connection `redis`, queue `reporting`; dispatch by [`CashProjectionRecovery.php:59`](app/Modules/Reporting/Services/CashProjectionRecovery.php#L59), scheduled Treasury and POS recovery. | `tries=3`; no job timeout; backoff `[5,30,120]`; validates domain and uses partition revision/row lock. | MySQL Treasury/POS/reporting tables, Redis. **Redis `reporting` worker required**. |

**Queue dispatch and connection details:** the actual queue default is Redis, but the import, export, backup and restore jobs override it to named database queue connections. The three named database connections use the shared MySQL `jobs` table on the default database connection, `fox_hema_pos`; their queue names are distinct. Reporting Sales is the sole discovered queued job using Redis `default`; the other five reporting jobs use Redis `reporting`.

**Queued mail/listeners:** no `ShouldQueue` mail, listener, or notification class was found. Backup alert mail is delivered synchronously from the automation command and is currently disabled by its production approval gate.

## 4. Queue names and connections

| Connection | Actual driver / queue | `retry_after` | Job(s) and required worker |
|---|---|---:|---|
| `redis` | Redis / `default` | 90s | `ProjectSalesDay`; worker `queue:work redis --queue=default`. |
| `redis` | Redis / `reporting` | 90s | Five other `Project*Day` jobs; worker `queue:work redis --queue=reporting`. |
| `products_database` | Database / `products` | 180s | `RunProductImport`; worker `queue:work products_database --queue=products`. |
| `product_exports_database` | Database / `product-exports` | 960s | `RunProductExport`; worker `queue:work product_exports_database --queue=product-exports`. |
| `backup_database` | Database / `backups` | 900s | `CreateFullBackup`; worker `queue:work backup_database --queue=backups`. |
| `backup_database` | Database / `backup-restores` | 900s | `VerifyIsolatedRestore`; worker `queue:work backup_database --queue=backup-restores`. |

Evidence: [`config/queue.php:16`](config/queue.php#L16), [`config/queue.php:47`](config/queue.php#L47)–[`config/queue.php:71`](config/queue.php#L71), [`config/backup-restore.php:37`](config/backup-restore.php#L37)–[`config/backup-restore.php:39`](config/backup-restore.php#L39). The database connections set `after_commit=true`; the generic database connection has `after_commit=false`.

The inventory also found Laravel’s generic database queue connection (`default`, retry-after 90s), but no application job explicitly dispatched to it. Do not infer that it is the `products`, `product-exports`, or `backups` connection.

## 5. Scheduler inventory

Production `php artisan schedule:list` returned **nine tasks**. All use `Africa/Cairo` app timezone. Every source registration is guarded by `runningInConsole()` where module providers add tasks. None uses `onOneServer()`, `runInMaintenanceMode()`, or an explicit failure callback.

| Task | Frequency / overlap | Purpose and effects | Maintenance/failure/default gates |
|---|---|---|---|
| `backups:automation` — [`bootstrap/app.php:22`](bootstrap/app.php#L22) | Every minute; `withoutOverlapping(10)`. | Backup scheduling tick, status monitor, optional retention, alerts. | Skipped in maintenance by Laravel default. Command catches exceptions and emits a failure/records a sanitized alert. Registered by default, but **currently no-op** because production `controller_enabled=false`; `scheduling_approved=false`, retention delete false, notifications false. |
| `products:recover-imports` — [`ProductManagementServiceProvider.php:46`](app/Modules/Products/Providers/ProductManagementServiceProvider.php#L46) | Every minute; `withoutOverlapping(5)`. | Recover interrupted import work and private asset expiry; may enqueue jobs. | Skipped in maintenance; no `onFailure` callback. Enabled by default when app runs console. Requires the products worker to finish dispatched work. |
| `reporting:stock_transfer-recover --limit=100` — [`ReportingServiceProvider.php:94`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L94) | Every minute; `withoutOverlapping(5)`. | Bounded reconciliation/checkpoint update and dispatch. | Skipped in maintenance; command-level error status/logging, no schedule failure callback. Enabled by default. |
| `reporting:purchasing-recover --limit=100` — [`ReportingServiceProvider.php:95`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L95) | Every minute; `withoutOverlapping(5)`. | Purchasing reconciliation/dispatch. | Same scheduler behavior; enabled by default. |
| `reporting:sales-recover --limit=100` — [`ReportingServiceProvider.php:96`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L96) | Every minute; `withoutOverlapping(5)`. | Bounded sales checkpoint scan and dispatch. | Same scheduler behavior; enabled by default. |
| `reporting:profitability-recover --limit=100` — [`ReportingServiceProvider.php:97`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L97) | Every minute; `withoutOverlapping(5)`. | Profitability reconciliation/dispatch. | Same scheduler behavior; enabled by default. |
| `reporting:inventory-recover --limit=100` — [`ReportingServiceProvider.php:98`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L98) | Every minute; `withoutOverlapping(5)`. | Inventory partition reconciliation/dispatch. | Same scheduler behavior; enabled by default. |
| `reporting:cash-recover treasury --limit=100` — [`ReportingServiceProvider.php:99`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L99) | Every minute; `withoutOverlapping(5)`. | Treasury projection recovery/dispatch. | Same scheduler behavior; enabled by default. |
| `reporting:cash-recover pos --limit=100` — [`ReportingServiceProvider.php:100`](app/Modules/Reporting/Providers/ReportingServiceProvider.php#L100) | Every minute; `withoutOverlapping(5)`. | POS projection recovery/dispatch. | Same scheduler behavior; enabled by default. |
| `commercial:prune-expired-assignments` — [`TaxesDiscountsServiceProvider.php:33`](app/Modules/Taxes/Providers/TaxesDiscountsServiceProvider.php#L33) | Daily 01:00 Cairo; `withoutOverlapping(1440)`. | Prune expired, unreferenced tax/discount assignments. | Skipped in maintenance. Writes guarded pivot deletes and invalidates cache. Enabled by default. |

`withoutOverlapping()` uses the shared cache mutex; the actual cache driver is Redis. No application schedule entry uses `onOneServer()`. The default Laravel scheduler does not execute these entries during maintenance mode because no task opts into maintenance execution.

### Missing schedule candidates

1. **High — scheduler runner missing:** Install one scheduler runner (cron or a supervised `schedule:work`, not both) before expecting any task above to run.
2. **Medium — `products:cleanup-images` has no schedule:** The product image manager enqueues cleanup at a 24-hour delay ([`ProductImageManager.php:25`](app/Modules/Products/Services/ProductImageManager.php#L25), [`ProductImageManager.php:167`](app/Modules/Products/Services/ProductImageManager.php#L167)); the command is not among the nine scheduled tasks. After owner approval, consider every five minutes with `withoutOverlapping(10)` and a bounded limit.
3. **Low — backup recovery is intentionally operator-driven:** `backups:recover` requires an authorized actor UUID and is not scheduled. Preserve this guard; run only as incident response after reviewing the affected runs.
4. Product-export expiry cleanup is opportunistic during new export requests rather than a scheduled command; assess separately if exports become frequent or expired artifacts accumulate.

## 6. Current VPS infrastructure status

Read-only inspection used OS/systemd/cron/service status, `php artisan schedule:list`, sanitized Laravel config values, and aggregate queue counts. No environment file, credentials, queue payload, exception text, or business data was printed.

| Area | Observed state |
|---|---|
| OS/resources | Ubuntu 24.04; 2 vCPU; 7.8 GiB RAM, 6.6 GiB available; no swap; 96 GiB filesystem, 87 GiB free; low load at snapshot. |
| PHP | CLI `/usr/bin/php8.5`, PHP 8.5.11, Laravel 13.35.0; CLI memory unlimited and execution time unlimited. Required `curl`, `fileinfo`, `gd`, `mbstring`, `pdo_mysql`, `redis`, `xml`, `zip` extensions are loaded. |
| PHP-FPM | `php8.5-fpm.service` active; pool user/group `www-data`; socket `/run/php/php8.5-fpm.sock`; dynamic pool: 5 max children, 2 start, 1–3 spare; FPM `memory_limit=128M`, `max_execution_time=30`, upload 2M, post 8M. |
| Redis | `redis-server` active, `PING` succeeds; ~1.22 MiB used, maxmemory unlimited (`0`), `noeviction`; AOF off; RDB save policy `3600 1 300 100 60 10000`. `default` and `reporting` queue lengths both 0. |
| Application drivers | Production; database connection `mysql` → `fox_hema_pos`; queue default `redis`; cache `redis`; session driver `database`. |
| Queue state | MySQL `jobs` table present with zero rows in every queue; `failed_jobs` present with zero rows. No payloads were selected. |
| Worker manager/processes | Supervisor package/binaries/config not found. No matching application queue/scheduler systemd unit and no `queue:work` or `schedule:work` process. |
| Scheduler | Cron daemon active, but no deploy/root crontab entry and no application entry in `/etc/cron.d`; no separate scheduler process/unit. `schedule:list` proves Laravel registers tasks but does not execute them. |
| Logs | `logging.default=stack`, child `single`, level `debug`, no retention days. `storage/logs/laravel.log` about 160 KB, `0660 deploy:www-data`. System logrotate timer active, but no Fox/Hema/Laravel logrotate rule found. |
| Permissions | App owned by deploy; `storage`, `bootstrap/cache`, `storage/logs` are `drwxrws--- deploy:www-data`; log is group-writable. `deploy` is in sudo group; FPM runs as `www-data`. |
| External worker services | No Beanstalkd/SQS app queue usage or corresponding required service was identified. Backup/R2 and isolated-restore prerequisites are configuration-dependent and were not operationally probed. |

Redis persistence details make queue durability an operational choice: snapshotting is enabled, but AOF is off and the next RDB snapshot may be up to an hour away. Do not change Redis persistence or memory policy without checking disk/RAM and reviewing Redis’s role as both queue and cache.

## 7. Missing or incorrectly configured services

| Severity | Finding | Impact / recommendation |
|---|---|---|
| **High** | No long-running queue workers. | All six queues are unconsumed. Install a process manager and start one bounded worker per queue as proposed below. |
| **High** | No scheduler cron/process. | The seven recovery commands and daily prune do not run; backup automation no-ops today regardless because it is disabled. Install exactly one scheduler runner. |
| **Medium** | `products:cleanup-images` is not scheduled. | Eligible image cleanup tasks/files can accumulate. Add a bounded periodic schedule after explicit approval. |
| **Medium** | Laravel `single` log has no matched rotation rule and is at debug level. | Potential unbounded disk growth and unnecessary debug-volume retention. Add bounded rotation and confirm desired production log level. |
| **Medium** | Redis is unbounded, AOF disabled; no swap. | Increased risk of memory exhaustion or recent Redis queue work loss after a host failure. Review persistence/memory and add resource headroom. |
| **Low** | No scheduler one-server guard. | No current multi-host race because one VPS is observed; add distributed leader protection before horizontal scheduler deployment. |
| **Informational** | Backup automation and restore are disabled by flags. | Do not interpret absence of backup work as queue malfunction. Keep the existing safety approvals; validate backup readiness and authorize separately before enabling. |

## 8. Recommended worker architecture

**Initial recommendation: six single-process Supervisor programs, one for each actual queue name.** Keep the two backup connection queues separate so a long isolated restore cannot hold up backup work. Do not start a worker on the generic `database` connection unless a future source audit finds jobs dispatched there.

All commands below use the verified CLI path `/usr/bin/php8.5`, run as `deploy` with group `www-data`, app directory `/var/www/fox-hema/current`, and `UMask=0002`. Each process is isolated and capped at `numprocs=1`; scale only after observing queue latency and CPU/memory. The VPS has 2 vCPU, so six processes do not imply six-way parallel CPU capacity.

| Worker | Connection/queue | Processes | `--timeout` vs `retry_after` | `--tries` | Sleep | Memory | Max runtime/recycle | Priority |
|---|---|---:|---|---:|---:|---:|---|---|
| Redis general sales projections | `redis` / `default` | 1 | 60s / 90s | 3 | 3s | 256 MB | `--max-time=3600`, `--max-jobs=300` | nice 10 |
| Redis reports | `redis` / `reporting` | 1 | 60s / 90s | 3 | 3s | 384 MB | `--max-time=3600`, `--max-jobs=300` | nice 10 |
| Product import | `products_database` / `products` | 1 | 150s / 180s; job timeout 120s | 3 | 3s | 384 MB | `--max-time=3600`, `--max-jobs=100` | nice 10 |
| Product export | `product_exports_database` / `product-exports` | 1 | 870s / 960s; job timeout 840s | 3 | 3s | 768 MB | `--max-time=3600`, `--max-jobs=50` | nice 10 |
| Backup | `backup_database` / `backups` | 1 | 720s / 900s; job timeout 600s | 1 | 3s | 512 MB | `--max-time=3600`, `--max-jobs=20` | nice 10 |
| Isolated restore verification | `backup_database` / `backup-restores` | 1 | 720s / 900s; job timeout 660s | 1 | 3s | 768 MB | `--max-time=3600`, `--max-jobs=10` | nice 10 |

Worker timeouts remain below each connection’s `retry_after` to prevent another worker reserving an item before the first is terminated. Job-level timeouts further cap backup, restore, import, and export work. Supervisor `stopwaitsecs` is set longer than each worker timeout so graceful stop/restart does not kill a live long job. Memory values are starting ceilings, not measured job peaks; adjust using telemetry.

Each connection uses the verified MySQL database `fox_hema_pos` or Redis. Preserve the existing connection definitions and `.env`; do not change a queue connection merely to simplify worker setup.

## 9. Complete recommended Supervisor configuration

Supervisor is **not installed** at audit time. After infrastructure-change approval, install it and create `/etc/supervisor/conf.d/fox-hema-workers.conf` with the following content. This file defines only app workers; the package’s `/etc/supervisor/supervisord.conf` remains the base configuration.

```ini
[program:fox-hema-redis-default]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/fox-hema/current
command=/usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work redis --queue=default --sleep=3 --tries=3 --timeout=60 --memory=256 --max-time=3600 --max-jobs=300
user=deploy
numprocs=1
autostart=true
autorestart=true
startsecs=5
startretries=3
stopsignal=TERM
stopwaitsecs=180
stopasgroup=true
killasgroup=true
umask=0002
redirect_stderr=true
stdout_logfile=/var/www/fox-hema/current/storage/logs/worker-redis-default.log
stdout_logfile_maxbytes=25MB
stdout_logfile_backups=4

[program:fox-hema-redis-reporting]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/fox-hema/current
command=/usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work redis --queue=reporting --sleep=3 --tries=3 --timeout=60 --memory=384 --max-time=3600 --max-jobs=300
user=deploy
numprocs=1
autostart=true
autorestart=true
startsecs=5
startretries=3
stopsignal=TERM
stopwaitsecs=180
stopasgroup=true
killasgroup=true
umask=0002
redirect_stderr=true
stdout_logfile=/var/www/fox-hema/current/storage/logs/worker-redis-reporting.log
stdout_logfile_maxbytes=25MB
stdout_logfile_backups=4

[program:fox-hema-products]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/fox-hema/current
command=/usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work products_database --queue=products --sleep=3 --tries=3 --timeout=150 --memory=384 --max-time=3600 --max-jobs=100
user=deploy
numprocs=1
autostart=true
autorestart=true
startsecs=5
startretries=3
stopsignal=TERM
stopwaitsecs=210
stopasgroup=true
killasgroup=true
umask=0002
redirect_stderr=true
stdout_logfile=/var/www/fox-hema/current/storage/logs/worker-products.log
stdout_logfile_maxbytes=25MB
stdout_logfile_backups=4

[program:fox-hema-product-exports]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/fox-hema/current
command=/usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work product_exports_database --queue=product-exports --sleep=3 --tries=3 --timeout=870 --memory=768 --max-time=3600 --max-jobs=50
user=deploy
numprocs=1
autostart=true
autorestart=true
startsecs=5
startretries=3
stopsignal=TERM
stopwaitsecs=900
stopasgroup=true
killasgroup=true
umask=0002
redirect_stderr=true
stdout_logfile=/var/www/fox-hema/current/storage/logs/worker-product-exports.log
stdout_logfile_maxbytes=25MB
stdout_logfile_backups=4

[program:fox-hema-backups]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/fox-hema/current
command=/usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work backup_database --queue=backups --sleep=3 --tries=1 --timeout=720 --memory=512 --max-time=3600 --max-jobs=20
user=deploy
numprocs=1
autostart=true
autorestart=true
startsecs=5
startretries=3
stopsignal=TERM
stopwaitsecs=780
stopasgroup=true
killasgroup=true
umask=0002
redirect_stderr=true
stdout_logfile=/var/www/fox-hema/current/storage/logs/worker-backups.log
stdout_logfile_maxbytes=25MB
stdout_logfile_backups=4

[program:fox-hema-backup-restores]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/fox-hema/current
command=/usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work backup_database --queue=backup-restores --sleep=3 --tries=1 --timeout=720 --memory=768 --max-time=3600 --max-jobs=10
user=deploy
numprocs=1
autostart=true
autorestart=true
startsecs=5
startretries=3
stopsignal=TERM
stopwaitsecs=780
stopasgroup=true
killasgroup=true
umask=0002
redirect_stderr=true
stdout_logfile=/var/www/fox-hema/current/storage/logs/worker-backup-restores.log
stdout_logfile_maxbytes=25MB
stdout_logfile_backups=4
```

`autorestart=true` makes Supervisor relaunch workers after clean `--max-time`/`--max-jobs` recycling as well as unexpected exits; an explicit Supervisor stop still stops the program. The shared `queue:restart` cache signal is the graceful deployment restart mechanism. Validate whether the site’s shared `storage` path remains stable across release symlink changes before adopting Supervisor log paths.

## 10. Cron configuration

Use **one** scheduler runner. Recommended simple cron on this single VPS: `/etc/cron.d/fox-hema-scheduler`, owned by root and mode `0644`:

```cron
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * deploy cd /var/www/fox-hema/current && /usr/bin/php8.5 artisan schedule:run >> /var/www/fox-hema/current/storage/logs/scheduler.log 2>&1
```

The entries execute using Laravel’s configured `Africa/Cairo` timezone. Install only after reviewing the proposed missing image-cleanup schedule; do not add `schedule:work` as well. If the cron log is retained, rotate it under the same retention policy described below. An alternative is Supervisor-managed `php artisan schedule:work`, but choose one mechanism, not both.

## 11. Installation commands in execution order

**Not executed. These commands require explicit infrastructure-change approval.** Commands marked `sudo` require root/sudo; application and Artisan commands should run as `deploy`.

1. **Preflight as deploy:** confirm `cd /var/www/fox-hema/current`, `php artisan env`, `php artisan schedule:list`, `php artisan queue:failed` (do not dump exception detail into shared logs), and verify `config('database...')` resolves to `fox_hema_pos`. Confirm CLI binaries and backup keys/R2 prerequisites through the approved readiness process. Do not run any business command or retry jobs as part of service installation.
2. **Install Supervisor (sudo):**
   ```bash
   sudo apt-get update
   sudo apt-get install -y supervisor
   ```
3. **Install worker configuration (sudo):** save Section 9 as `/etc/supervisor/conf.d/fox-hema-workers.conf`; validate with `sudo supervisorctl reread` then `sudo supervisorctl update`.
4. **Install scheduler cron (sudo):** save Section 10 as `/etc/cron.d/fox-hema-scheduler`; set `sudo chown root:root /etc/cron.d/fox-hema-scheduler && sudo chmod 0644 /etc/cron.d/fox-hema-scheduler`; `sudo systemctl reload cron`.
5. **Start workers only after reviewing backup/restore gates:**
   ```bash
   sudo systemctl enable --now supervisor
   sudo supervisorctl status
   ```
   Confirm workers connect to the expected Redis/MySQL services and never run against an unintended database. Do not enable the restore feature as part of worker setup.
6. **Optional application schedule change:** add `products:cleanup-images --limit=100` to the Laravel scheduler with a five-minute cadence and `withoutOverlapping(10)`, then deploy that code only under normal review/approval. This audit did not edit application code.
7. **Logging:** install the approved logrotate rule in Section 12, then run `sudo logrotate --debug /etc/logrotate.d/fox-hema` (debug/dry-run only) before any actual rotation.

## 12. Verification and monitoring commands

Run read-only checks as `deploy` unless `sudo` is shown:

```bash
# Supervisor and worker processes
sudo supervisorctl status
ps -eo pid,user,etime,args | grep -E '[q]ueue:work|[s]chedule:work'

# Scheduler registration and due times (does not execute tasks)
cd /var/www/fox-hema/current && php artisan schedule:list

# Runtime identity and queue configuration (never print .env)
cd /var/www/fox-hema/current && php artisan env
cd /var/www/fox-hema/current && php artisan about --only=environment

# Queue lengths by actual queue, without selecting payloads
cd /var/www/fox-hema/current && php artisan queue:monitor redis:default,redis:reporting --max=100

# Counts only: inspect `jobs` grouped by queue and `failed_jobs` count
# Use the approved read-only DB reporting method; do not select payload/exception.

# Logs and machine health
tail -n 100 /var/www/fox-hema/current/storage/logs/laravel.log
df -h / /var/www/fox-hema/current
free -h
redis-cli ping
systemctl is-active php8.5-fpm redis-server cron supervisor
```

`queue:monitor` is safe as a queue-size monitor but may raise Laravel’s configured threshold alert. Do not run `queue:retry`, `queue:retry-batch`, `queue:clear`, `queue:flush`, or `schedule:run` for verification.

### Failed job operations (operator approval required)

Inspect only after access-controlled console use:

```bash
cd /var/www/fox-hema/current && php artisan queue:failed
cd /var/www/fox-hema/current && php artisan queue:failed --help
```

`queue:failed` can reveal exception messages; protect terminal/session logs. Before any retry, identify the job, verify its idempotency and current business status, and obtain an explicit operational decision. Only then consider:

```bash
cd /var/www/fox-hema/current && php artisan queue:retry <failed-job-id>
```

This audit did not retry or inspect failed payload contents.

### Worker lifecycle

```bash
# Gracefully ask Laravel workers to restart after the current job
cd /var/www/fox-hema/current && php artisan queue:restart

# Supervisor-managed lifecycle
sudo supervisorctl status
sudo supervisorctl restart 'fox-hema-*:*'
sudo supervisorctl stop 'fox-hema-*:*'
sudo supervisorctl start 'fox-hema-*:*'
```

For host shutdown, stop Supervisor-managed workers gracefully and allow the largest job timeout before power-off. Do not use unmanaged shell backgrounding for workers.

### Proposed Laravel logrotate rule

After confirming the actual shared storage path and owner, a candidate `/etc/logrotate.d/fox-hema` rule is:

```text
/var/www/fox-hema/current/storage/logs/laravel.log
/var/www/fox-hema/current/storage/logs/scheduler.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    su deploy www-data
}
```

Supervisor stdout logs already have per-file 25 MB rotation with four backups in the proposed program configuration. Verify that logrotate’s `current` symlink handling is correct for this deployment before installing the rule. Consider changing Laravel log level from `debug` to an approved production level after reviewing observability requirements.

## 13. Future deployment checklist

1. Run `git status --short`, `git pull --ff-only`, and verify the deployed revision. Preserve `.env`, secrets, backup files, user data, and the target DB; never use `migrate:fresh` in deployment.
2. Review migration diff and confirm the configured DB target is exactly `fox_hema_pos` before any authorized production migration.
3. Install production PHP dependencies from the lock file: `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`.
4. Build frontend only if tracked frontend dependencies/assets changed: `npm ci && npm run build`.
5. Run only explicitly approved, reversible/forward migrations: `php artisan migrate --force`. Never automatically restore old business data.
6. Rebuild Laravel caches using the deployment’s normal process and verify `/up` and `/admin/login`.
7. Gracefully restart queue workers: `php artisan queue:restart`; Supervisor should relaunch workers. Verify each named queue’s program is `RUNNING`.
8. Re-check `php artisan schedule:list`, cron activity and queue lengths. Do not dispatch test business jobs into production.
9. Keep maintenance mode on only for approved maintenance; scheduler tasks do not opt into maintenance execution. Re-enable web traffic only after health checks.
10. Review app, scheduler and worker logs for errors; ensure log rotation and disk-space thresholds remain healthy. Confirm target DB remains `fox_hema_pos`.

## 14. Risks and recommendations

1. **High — authorize service setup:** the current VPS has no queue/scheduler service. This means features that rely on asynchronous execution or recovery sweeps are not operational until a reviewed service change is made. This audit does not start them.
2. **High — preserve distinct queue routing:** use the exact six worker queue targets in Section 8. A single `queue:work` on `default` would miss all explicitly routed database/reporting queues.
3. **High — keep database boundary explicit:** queue DB connections currently point to the default MySQL database, verified as `fox_hema_pos`. Recheck before enabling workers; do not touch `e_commerce`.
4. **High — backup and restore are gated:** leave backup automation/restore disabled until dump executable, keys, R2 destination, isolated target and approvals have been separately verified. A worker alone does not make these operations safe or authorized.
5. **Medium — Redis durability/capacity:** Redis backs queue and cache, has no memory ceiling and AOF is off. Review persistence, memory alerts, `noeviction`, and backup/recovery before changing Redis configuration. Avoid a `volatile`/`allkeys` eviction policy that can evict queue/cache keys unexpectedly.
6. **Medium — CPU and memory:** begin with one process per queue and conservative worker limits. Watch `free`, `vmstat`, process RSS, queue age, Laravel timeout/failure rates and FPM saturation before increasing concurrency. Consider swap only through normal VPS change control.
7. **Medium — image cleanup:** add a bounded schedule for `products:cleanup-images`; its code performs guarded but real filesystem deletion after the 24-hour retention delay.
8. **Medium — logs:** rotate Laravel and scheduler logs, ensure Supervisor stdout rotation is active, and review whether `debug` is appropriate for production. Avoid logging queue payloads, secrets, or full exception data to shared channels.
9. **Low — scheduler topology:** `onOneServer()` is absent. One host is safe today; if a second scheduler is introduced, add a single-server strategy and verify shared cache locks before enabling it.
10. **Low — failure handling:** no queued listeners/notifications were found; queue failed-job retries are operator actions, not automatic recovery. Review status and idempotency before a retry; never bulk-flush or retry all jobs by default.

