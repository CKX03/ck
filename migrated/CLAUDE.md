# MedCare CRM — Claude Project Instructions

## Project Context
- Legacy source: `legacy-project/training/` (MedCare CRM `v5.7.2-legacy`, PHP 5.6, MySQL 5.7 / MariaDB 12).
- Migration target: `migrated/` running **PHP 8.3** with `declare(strict_types=1);` and **PDO**.
- Database: Each trainee uses `traineeXX` with `medcare_legacy_XX` (legacy) and `medcare_php8_XX` (target). Never use `root`.
- Architecture, resilience model and deployment: see `docs/architecture.md`. Coding rules: `docs/coding-standards.md`.
- Dependencies are optional: Redis (`config/redis.php`), RabbitMQ (`config/rabbitmq.php`), guarded by `config/CircuitBreaker.php`. Code must keep working when they are down.
- Commands: `composer install`, `composer dump-autoload` (after adding classes), `composer test` (PHPUnit), `composer test:preflight` (pre-launch gate), `composer start` (gate, then serve), `composer worker -- patient|payment`.

## Non-Negotiable Security & Compliance Rules
1. **Multi-Tenant Isolation**: Every SQL query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to `tenant_id` with proper parentheses around `OR` conditions.
2. **PCI DSS & PII Protection**: Never include raw card numbers, `national_id`, or unredacted PII in prompts, logs, or test outputs. Fix any logger calls that dump raw payloads.
3. **Database Access**: Use PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) and transactions (`beginTransaction` / `commit` / `rollBack`) for multi-table writes.

4. **Password Hashing**: Never use `md5()`/`sha1()`. Verify with `password_verify()` only; create hashes with `hash_password()` in `includes/auth.php` (Argon2id, falling back to `PASSWORD_DEFAULT`). Existing `users.password_hash` values (bcrypt in `medcare_php8_XX`) must stay intact — auth code never rewrites them.
5. **Cache, Queue & Breaker Hygiene**: Redis keys MUST embed `tenant_id` and hash user input; cache only short-lived (<= 60 s) result sets and never `national_id` or card data. RabbitMQ messages carry identifiers only. Publish and invalidate only after `commit`. Circuit-breaker state/logs hold no SQL, parameters, credentials or PII. Wrap only infrastructure calls in the breaker, never business errors.
6. **Launch Gate**: `tests/tests.php` (environment, DB connection, `CircuitBreakerTest`, `BaselineInvoiceHelperTest`, `PatientSearchRegressionTest`) must pass before launch and runs against the migrated schema only. New suites are added to it.

## Engineering & Review Discipline
- Cite exact `file:line` references for all findings.
- Separate **Confirmed Findings** from **Hypotheses** and **Missing Requirements**.
- Keep PHP 8.3 compatibility fixes separate from structural refactoring commits.
- Never claim tests or static analysis passed unless you ran them and observed the output.