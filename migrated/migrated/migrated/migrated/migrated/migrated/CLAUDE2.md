# MedCare CRM — Claude Project Instructions

## Project Context
- Legacy source: `legacy-project/training/` (MedCare CRM `v5.7.2-legacy`, PHP 5.6, MySQL 5.7 / MariaDB 12).
- Migration target: `migrated/` running **PHP 8.3** with `declare(strict_types=1);` and **PDO**.
- Database: Each trainee uses `trainee17` with `medcare_legacy_17` (legacy) and `medcare_php8_17` (target). Never use `root`.

## Non-Negotiable Security & Compliance Rules
1. **Multi-Tenant Isolation**: Every SQL query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to `tenant_id` with proper parentheses around `OR` conditions.
2. **PCI DSS & PII Protection**: Never include raw card numbers, `national_id`, or unredacted PII in prompts, logs, or test outputs. Fix any logger calls that dump raw payloads.
3. **Database Access**: Use PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) and transactions (`beginTransaction` / `commit` / `rollBack`) for multi-table writes.
//do not show the card number and in the logs
//do not include the national_id in the logs
//do not include the addresses in the logs


## Engineering & Review Discipline
- Cite exact `file:line` references for all findings.
- Separate **Confirmed Findings** from **Hypotheses** and **Missing Requirements**.
- Keep PHP 8.3 compatibility fixes separate from structural refactoring commits.
- Never claim tests or static analysis passed unless you ran them and observed the output.