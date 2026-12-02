# Employee Shifts

Admin → Shifts sits beside Powers. Administrators and accounts granted **Manage Employee Shifts** can assign:

- **Office (9h)**: Monday–Friday. Weekends are excluded without looking at the Rota.
- **Shift Work (12h)**: days with a working Day or Night Rota entry, including weekends. The dated position assignment must belong to the employee's account.

This assigns the employee's shift type; it does not generate a repeating Rota pattern. Unassigned accounts keep the existing calendar-day rules until an administrator assigns a type. No existing staff type is guessed from names or past leave.

The same calculation handles the preview, submission and pending-request review. Bank Holidays are offered only on eligible working days and retain the existing opt-in. The review shows every selected date, marking dates that will not be deducted. A changed shift or Rota invalidates the preview before submission.

New requests save a shift snapshot and exact chargeable dates. Approval and cancellation use those saved dates. Approved historical requests are retained. **Review Leave** shows pending requests under the current assignment, with an explicit **Apply Correction** action; zero-day requests must be reviewed or withdrawn. Assignment changes and corrections are transactional and audited. Approval rejects a pending request whose dates require correction.

The 9h/12h duration is stored for future Hours Tracker use. This release does not alter tracked-hour balances or convert existing leave allowances to hours.

Schema: `20261030-employee-shifts.sql` creates `hub_employee_shifts`, `hub_employee_shift_audit` and `hub_leave_shift_snapshots`. Date calculations use the existing `rota_staff_assignments`, `rota_entries` and `rota_shift_types`; no parallel schedule is maintained.

Validation: `tests/test_employee_shifts.php`, `tests/employee-shifts-browser.mjs` and `deploy/server/test-employee-shifts-mysql.php` cover permissions, Office/Shift Work dates, Bank Holidays, changed previews, pending corrections, approval/cancellation, dated assignments, audit rollback and responsive controls. Server integration tests write only connection-private temporary tables.
