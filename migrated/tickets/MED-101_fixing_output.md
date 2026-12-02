# MED-101 Fix Output

**File changed:** `classes/PatientManager.php` (`searchPatients()` only). No new logic added; code was NOT executed.

## Root causes

1. **Tenant leak** – SQL operator precedence. `AND` binds tighter than `OR`, so
   `WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'`
   was evaluated as `(tenant_id = 1 AND first_name LIKE ...) OR last_name LIKE ... OR mrn = ...`,
   so `MRN-2001 Liam Chua` (tenant 2) matched on `last_name` (see `logs/app.log`, 2026-10-14 WARN).
2. **Status filter ignored** – loose comparison `$status != 0`. In PHP 5.6, `'pending' == 0` is TRUE,
   so `$status != 0` was FALSE and the filter was skipped. (PHP 8 would behave differently.)

## Changes

### Fix 1 – wrap the OR group in parentheses
```diff
-$sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+$sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
```
Resulting SQL: `WHERE tenant_id = 1 AND (first_name ... OR last_name ... OR mrn = ...)`.

### Fix 2 – strict string comparison for status
```diff
-if ($status != '' && $status != 0) {
+$status = (string)$status;
+if ($status !== '' && $status !== '0') {
```
- `'pending'` -> filter applied (same on PHP 5.6 and 8.3).
- `''`, `'0'`, and an undefined/`null` value (cast to `''`) -> no status filter (legacy bookmarks keep working).

## Expected results (to verify by you)
- `?q=Chua` as tenant 1 -> only `MRN-1001` Daniel Chua.
- `?status=pending` as tenant 1 -> only `MRN-1003` Raymond Koh.
- `?status=` / `?status=0` -> all statuses for tenant 1.

## Not done / follow-ups
- Regression tests (acceptance criterion) not written, per instruction not to add code/execute.
- Other legacy issues in the file (PHP4 constructor, `each()`, dynamic property, `mysql_*`) are out of scope for this ticket.
