# Phase 5 - Redis and Application Caching Optimization

**Assessment date:** 2026-11-29
**Status:** **READY WITH LIMITATIONS**

## A. Environment and Redis compatibility

- PHP 8.5.5, Laravel 13.35.0, Filament 5.10.1, Livewire 4.4.8.
- Predis 3.7.0 is installed and configured by the application.
- Redis server: 3.0.504 on `127.0.0.1:6379`.
- Effective configuration before the change: cache `database`, session `database`, queue `database`.
- Effective configuration after the change: cache `redis`, session `redis`, queue `database`.
- Redis connection establishment and authentication configuration were verified.
- Successful direct operations:
  - PING
  - SET, GET, DEL
  - TTL and real cache expiry
  - INCR/DECR-equivalent primitives were not separately altered or required
  - Atomic Laravel cache lock acquisition and lock-owner release
  - Scoped cache-tag write, read, and flush
  - Lua/SET using `EVAL`
  - Laravel Redis cache write, read, forget, and serialization
  - Laravel Redis session handler write, read, and destroy
- An attempted Lua script that called Redis `PING` returned a Redis 3 strict-Lua error. Normal Redis PING and unrelated cache/session operations passed. This is not an application blocker because the required Laravel lock and tag operations used supported Redis operations successfully.
- Redis 3.0.504 is older than modern supported Redis releases. Production use remains deferred to the approved Phase 7 server optimization.

## B. Baseline measurements

Controlled Laravel microbenchmarks used one database-backed key and one Redis-backed key, sequentially:

| Store | Write + read median | Minimum | Maximum |
|---|---:|---:|---:|
| Database | 4.6995 ms | 2.9028 ms | 6.6578 ms |
| Redis | 0.6718 ms | 0.3077 ms | 21.4151 ms |

The first Redis sample can include one-time startup/connection variance. These are controlled cache microbenchmarks, not full-page TTFB or production route measurements. Database and Redis cache SQL counts were not claimed as route measurements.

Session persistence and destruction were verified through Laravel's `CacheBasedSessionHandler`. Authenticated browser navigation and logout could not be verified in this session.

## C. Existing caching audit

- The application already had a Redis-backed `ReadModelCache` payload store behind `ERP_READ_CACHE_ENABLED`, but local `.env` left it disabled.
- Durable cache epochs are stored in the database `cache` table, while Redis stores presentation payloads.
- Cache keys include environment, database, actor/team, locale, and caller context.
- Existing cache payloads are limited to primitive arrays and do not cache authorization decisions or financial/inventory authority.
- Existing invalidation observers cover model create/update/delete/restore paths and map changed tables to cache groups.
- A branch, user, filter, binding, and locale isolation test suite exists in `tests/Unit/ReadModelCacheTest.php`.
- The existing `invalidateAfterCommit()` implementation has now been changed to schedule epoch invalidation on successful database commit when inside a transaction.
- A production-path PHP fatal was discovered during login verification: PHP rejects an arrow closure declared `void` when its expression body returns the result of `invalidate()`. The callback is now a block-bodied `void` closure, preserving the captured connection and commit-only invalidation behavior.
- Redis read failures fall back to the existing authoritative database read path in `ReadModelCache`.
- No duplicate caching framework or global cache flush mechanism was introduced.

Potential stale or unsafe areas were not adopted:

- No live stock, treasury, POS checkout, settlement, refund, numbering, or transactional idempotency data was cached.
- No broad authorization decision cache was introduced.
- No Redis locks replace database locks or transaction controls.
- No queue connection or job definition was changed.

## D. Retained implementations

Changed files:

- `.env` (local only): changed `CACHE_STORE` to `redis`, `SESSION_DRIVER` to `redis`, and enabled the existing ERP Redis read-cache implementation.
- `.env.example`: added `SESSION_CONNECTION` guidance for Redis session connections.
- `app/Filament/ReadModelCache.php`: made invalidation commit-aware. Epoch invalidation is now scheduled with `afterCommit()` inside an active transaction and remains immediate outside a transaction.

The following remain unchanged:

- Queue connection: `database`
- Queue workers and retry/time-out configuration
- Financial and inventory calculations
- Authorization policies and permission checks
- POS checkout and offline behavior
- Production environment and databases

## E. Cache registry

### Laravel default cache

- **Purpose:** framework cache, locks, rate limiting, and application cache consumers.
- **Key format:** `fox-hema:local:cache:<Laravel key>`.
- **Scope:** Redis cache connection database 1.
- **TTL:** caller-defined.
- **Failure behavior:** Redis store propagates failures to callers; optional ERP read caches fall back to database reads.
- **Security:** no credentials, session values, authorization decisions, or financial authority are stored in this registry entry.

### ERP read cache

- **Purpose:** presentation-only read models and eligible selectors/report snapshots.
- **Key format:** existing `erp:display:v1:<group>:<sha256(context)>`.
- **Scope:** environment, database, actor, team, locale, filter, and group.
- **TTL:** reference 120 seconds; reports 20 seconds; configuration supports existing service overrides.
- **Invalidation:** after commit by changed-model table mapping and durable database epochs.
- **Failure behavior:** database read remains authoritative.
- **Security:** branch/user context is included in cache keys; authorization is resolved before cache access.

### Redis sessions

- **Purpose:** Laravel session persistence.
- **Connection:** Redis `cache` connection/database 1.
- **Lifetime:** 120 minutes, preserving the existing setting.
- **Isolation:** existing session cookie name and cookie settings remain unchanged.
- **Invalidation:** logout invalidates/destroys the Laravel session.
- **Failure behavior:** Redis session outage may prevent session access; database session fallback is available as a rollback.

## F. Before and after results

- Redis cache primitives passed a direct warm-cache smoke test.
- Database-cache median write/read: 4.6995 ms.
- Redis-cache median write/read: 0.6718 ms.
- This is a 86% median microbenchmark reduction; it must not be represented as application-page or TTFB improvement.
- Redis session and cache effective configuration were confirmed with `php artisan about`.
- No route TTFB, SQL count, memory peak, or browser A/B result was claimed because browser access and a disposable database were unavailable.

## G. Correctness verification

- Effective cache and session drivers reported Redis.
- Effective queue connection remains database.
- Redis cache write/read/delete, TTL, lock contention/release, tag invalidation, and Lua SET passed.
- Redis session write/read/destroy and 120-minute lifetime configuration passed direct checks.
- Regression fix verification: `php -l app/Filament/ReadModelCache.php` passed, `php artisan about --only=environment,cache,drivers` completed, and the browser rendered `/admin/login` without the reported fatal.
- The user completed browser login successfully. Authenticated dashboard and `/admin/products` navigation rendered. A non-mutating product table search produced a POST to the Livewire update endpoint and returned HTTP 200.
- Existing cache tests cover commit, rollback, branch, user, filter, and invalidation behavior in source.
- The `ReadModelCacheTest` PHPUnit suite could not start because no disposable MariaDB test server was available on the configured bootstrap port. It did not fall back to the development database.
- Pint passed for the changed PHP file.
- `git diff --check` passed.
- No authenticated browser login or logout was available to verify manually.
- Existing database sessions will require re-login after the local session-driver switch.

## H. Redis resource usage

- Redis version: 3.0.504
- Used memory: approximately 742 KB at the final check
- Peak memory: approximately 742 KB
- Evicted keys: 0
- Expired keys: 2 during direct phase checks
- Database key count: 2
- Keyspace hits: 36
- Keyspace misses: 6
- Memory policy: unlimited (`maxmemory 0`)
- Counters include unrelated Redis activity and are not application-only hit ratios.

## I. Rejected experiments and blockers

1. The original `fn (): void => $this->invalidate(...)` callback caused a fatal PHP compile/runtime error because its expression returns a value. Fixed by using a block-bodied `void` closure. `php -l` now passes.
2. Existing disposable PHPUnit MariaDB bootstrap: unavailable and refused connections; no development database fallback was used.
3. Redis 3 Lua PING: not supported in the strict Lua environment tested; normal PING and application-required Lua operations passed.
4. Redis upgrade, Docker, WSL, Memurai, or additional Redis installation: not performed.
5. Cache tags for application-wide invalidation: tags were tested but the existing epoch architecture remains the safer invalidation mechanism.
6. Redis locks replacing database locks: rejected.
7. Cache refresh for financial/inventory authority: rejected.

## J. Rollback and production recommendations

Local rollback:

```dotenv
CACHE_STORE=database
SESSION_DRIVER=database
SESSION_CONNECTION=
ERP_READ_CACHE_ENABLED=false
```

Preserve `QUEUE_CONNECTION=database`. After editing `.env`, run `php artisan config:clear --no-interaction`. Existing Redis sessions will no longer be usable as database sessions and may require re-login.

To remove only the commit-aware code change, revert `app/Filament/ReadModelCache.php` manually or restore the previous `invalidateAfterCommit()` body. Do not flush Redis or delete unrelated keys.

Production should use a modern supported Redis release during Phase 7, a compatible PHP Redis client, loopback/private-network binding, finite timeouts, memory limits, persistence review, ACL/password controls, and a unique cache/session namespace.

## K. Final scope verification

- Existing worktree changes were preserved.
- No production file or database was modified.
- No `e_commerce` database was accessed.
- No migration, truncate, wipe, flush, or Redis global flush was run.
- No financial or inventory calculation changed.
- No authorization or branch boundary was weakened.
- No queue connection or worker definition changed.
- Temporary cache and session keys were removed where created.
- Redis 3 compatibility was verified only for operations needed by this phase.
- PHP syntax validation passed after resolving the login regression.
- Application CLI boot and unauthenticated login page rendering passed after the fix.
- User-confirmed browser login succeeded; authenticated dashboard and product-page navigation loaded, and the Livewire table-search update returned HTTP 200.
- Pint passed for the affected PHP file only.
- Browser verification used only read-only navigation and a harmless search value; no business data was changed.

**Final status: READY WITH LIMITATIONS.** The login regression was fixed and verified through user-confirmed browser login, authenticated navigation, and a successful Livewire request. The focused cache PHPUnit suite remains unrun because its dedicated disposable MariaDB server was unavailable; no development database fallback was used.
