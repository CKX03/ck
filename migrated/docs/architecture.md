# MedCare CRM - Architecture Notes (PHP 8.3 migrated version)

## Overview
MedCare CRM is a multi-tenant clinic management application. The legacy product (`v5.7.2-legacy`, **PHP 5.6** / MySQL 5.7)
has been migrated to **PHP 8.3** (`APP_VERSION = 8.0.0-migrated`) with **PDO** against MariaDB.
Each clinic is isolated by a `tenant_id` stored in `$_SESSION['tenant_id']` at login.

Optional infrastructure (all fail-open; the app works with none of it running):
**Redis** (read cache), **RabbitMQ** (event queue) and a file-based **circuit breaker** protecting all three dependencies.

## Entry Points (`public/`)
- `public/index.php` - Session login/logout and main menu.
- `public/patients.php` - Patient directory, search, and inline patient creation (`PatientManager`, cache + events enabled).
- `public/appointments.php` - Appointment listing and scheduling.
- `public/billing.php` - Invoice list, total preview, and payment recording (`BillingManager`, cache + events enabled).
- `public/reports.php` - Clinic revenue and doctor utilization report with CSV export.

## Core Layers
| Path | Responsibility |
| --- | --- |
| `config/config.php` | Constants (`TAX_RATE`, `APP_VERSION`), `.env` loader (`env_string()`), `DB_*` settings. `DB_NAME` resolves to `DB_NAME_MIGRATED`. |
| `config/db.php` | PDO wrapper (`db_connect()`, `db_query()`, `db_begin()/db_commit()/db_rollback()`); real prepared statements; connection wrapped in the `database` circuit breaker (1 retry, HTTP 503 when open). |
| `config/CircuitBreaker.php` | Closed / open / half-open breaker; state in per-service JSON files under `CIRCUIT_BREAKER_DIR` guarded by `flock()`. |
| `config/redis.php` | Predis client, tenant-scoped cache keys, per-tenant version counters for invalidation, `cache_remember()`. |
| `config/rabbitmq.php` | php-amqplib publisher/consumer helpers, durable queues `medcare.patient.created` and `medcare.payment.recorded`. |
| `database/ConnectionFactory.php` | Builds/tests PDO connections from `.env` (3 connect attempts, refuses `root`, never exposes credentials). |
| `includes/auth.php` | Session guard, `password_verify()` authentication, `hash_password()` (Argon2id / `PASSWORD_DEFAULT`), `current_tenant_id()`. No MD5. |
| `includes/helpers.php` | Input sanitization, `preg_match()` validation, invoice math, OpenSSL AES-256-GCM note encryption, PII-safe logging (`log_crm_event()`). |
| `classes/PatientManager.php` | `__construct(PDO $pdo, int $tenantId, bool $useServices = false)`; search (cached), lookup, creation (emits event). |
| `classes/BillingManager.php` | `__construct(int $tenantId, bool $useServices = false)`; invoice list (cached), atomic payment recording (emits event). |
| `workers/queue_worker.php` | CLI consumer for the RabbitMQ queues (`composer worker -- patient|payment`). |

## Resilience Model
| Dependency | Breaker name | Threshold / cool-down | Behaviour when unavailable |
| --- | --- | --- | --- |
| MariaDB | `database` | 3 failures / 15 s | Fail fast: HTTP 503 + `Retry-After`. Database is the system of record, so there is no fallback. |
| Redis | `redis` | 3 failures / 30 s | Cache bypassed; reads go straight to the database. |
| RabbitMQ | `rabbitmq` | 3 failures / 30 s | Publish returns `false`; the business operation still succeeds (events are best-effort). |

- Events are published and caches invalidated only **after** the database transaction commits.
- `$useServices` defaults to `false`, so tests and CLI scripts never touch Redis/RabbitMQ.
- Tunables: `CIRCUIT_BREAKER_ENABLED`, `CIRCUIT_BREAKER_DIR`, `CIRCUIT_FAILURE_THRESHOLD`, `CIRCUIT_OPEN_SECONDS`, `CIRCUIT_FAILURE_WINDOW`; `REDIS_*`; `RABBITMQ_*`.

## Pre-Launch Test Gate (`tests/`)
`composer test:preflight` (`tests/tests.php`) must pass before launch; `composer start` runs it, then serves `public/` on `localhost:8000`.
1. Environment - PHP >= 8.3, extensions from `composer.json`, PHPUnit installed.
2. Database connection - `ConnectionFactory::test()` against the migrated schema (never legacy, never `root`).
3. Suites, in order - `CircuitBreakerTest` (no DB), `BaselineInvoiceHelperTest` (no DB), `PatientSearchRegressionTest` (DB, rolled-back synthetic fixtures).

`tests/bootstrap.php` reuses one DB connection per run and retries transient connect timeouts.

## Runtime & Deployment
- **Without Docker:** `composer install`, then `composer start` (gate + PHP built-in server). Redis/RabbitMQ optional.
- **With Docker** (`docker-compose.yml`): `php56-legacy` (legacy DB, port 8056) and `php83-target` (migrated DB, port 8083), plus `redis` and `rabbitmq`
  (not published to the host; RabbitMQ UI on `127.0.0.1:15672`). All services have restart policies, health checks, memory caps and log rotation.
  `php83-target` mounts a tmpfs for breaker state and starts even if Redis/RabbitMQ are unhealthy (`required: false`).
  `docker/Dockerfile.php83` adds `sockets` (php-amqplib), Composer, the breaker state directory and a `HEALTHCHECK`.
- `training/` is the legacy PHP 5.6 project: container-level resilience only; the PHP breaker/cache/queue code lives in `migrated/`.

## Critical Compliance & Security Boundaries
1. **Multi-Tenant Isolation**: Every query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to the authenticated `tenant_id`.
   Cache keys are tenant-scoped (`medcare:t{tenant}:...`) and invalidated per tenant.
2. **PCI DSS & PII**: Patient `national_id`, DOB, clinical notes, and payment card details MUST NEVER be logged in plain text or pasted into external AI prompts, embeddings, or chat logs.
   Queue messages carry identifiers only; cache keys hash user input; breaker state/logs hold no SQL, parameters or credentials.
   Cached search/invoice results contain names, MRN, phone and email for <= 60 s; `getPatientById()` (returns `national_id`) is never cached. Set `REDIS_ENABLED=false` if policy forbids any PII in Redis.
3. **Database Integrity**: Payment recording (`payments` insert + `invoices` update) must be atomic (single transaction, invoice row locked `FOR UPDATE`).
4. **Credentials**: Connect as `traineeXX`, never `root`; secrets come from `.env`/environment, never from code, logs or test output.

## Legacy Reference (what was replaced)
`mysql_*` global-connection wrapper, `md5()` login, `ereg()/eregi()`, `mcrypt`, PHP 4 constructors, `each()`, `create_function()`,
and the MED-101 (cross-tenant patient search leak) / MED-103 (non-atomic payment, no negative-total guard) defects. MED-101 is fixed;
MED-103's calculation rules are intentionally unchanged and pinned by `BaselineInvoiceHelperTest` ("KNOWN BUG" test).
