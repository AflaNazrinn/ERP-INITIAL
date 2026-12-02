-- Loan Approval: when the manager, HR and Accounts first opened a request waiting for them (Review). The employee's
-- tracker shows "Seen by manager", and once the manager has opened it the employee can no longer cancel it.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE loan_requests
  ADD COLUMN manager_seen_at  TIMESTAMP NULL AFTER manager_at,
  ADD COLUMN hr_seen_at       TIMESTAMP NULL AFTER hr_at,
  ADD COLUMN accounts_seen_at TIMESTAMP NULL AFTER accounts_remarks;
