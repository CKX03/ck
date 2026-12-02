# MED-102 Fix Output

**File changed:** `public/appointments.php` (schedule POST handler only). Code was NOT executed.

## Scope decision
MED-102 is a *change request*. Per instruction ("do not add new logic, just fix the bug"), only the
defect it reports was fixed: `POST appointments.php?action=schedule` did not verify that the submitted
`patient_id` / `doctor_id` belong to the logged-in `tenant_id` (violates the multi-tenant isolation rule in `docs/architecture.md`).

## Change
Before the `INSERT`, two tenant-scoped lookups are made; if either returns no row, nothing is inserted
and the existing failure notice is shown.

```php
$patient_rows = db_fetch_all(db_query("SELECT id FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id LIMIT 1"));
$doctor_rows  = db_fetch_all(db_query("SELECT id FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id LIMIT 1"));

if (count($patient_rows) == 0 || count($doctor_rows) == 0) {
    $notice = 'Could not schedule appointment.';
} else {
    // original INSERT unchanged
}
```
Both IDs are already cast with `(int)`, so the interpolation is injection-safe. Uses existing `db.php` helpers only (no PDO).

## NOT implemented (feature work, out of scope for "fix the bug only")
- Summary bar (total scheduled, projected fees)
- `visit_type = 'follow_up'` quick filter

## Open questions still unanswered (from ticket)
- Exclude cancelled / `no_show` from projected fees?
- Doctors see only own appointments or all clinic appointments?
- PDO vs staying on `db.php` until migration? (Kept `db.php` here.)

## To verify (by you)
- As tenant 1, scheduling with a tenant-2 patient_id or doctor_id -> "Could not schedule appointment.", no row inserted.
- As tenant 1, scheduling with tenant-1 patient and doctor -> "Appointment scheduled."
- Note: the doctor check only requires the user to be in the tenant; it does not check `role = 'doctor'` (that would be new logic).
