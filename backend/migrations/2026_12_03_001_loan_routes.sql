-- Loan Approval: the steps a request takes depend on who asks (their login's Role on User Setting), kept in route:
--   staff     Manager → HR → Accounts pays                                   (every request until now)
--   manager   Accounts verifies → HR → Accounts pays
--   accounts  HR → Admin approves and pays
--   hr        Accounts verifies → Admin → Accounts pays
-- New statuses: pending_verify (waiting for Accounts to verify), pending_admin (waiting for an admin).
-- verify_* / admin_*: who verified at Accounts / decided as admin, their remarks, when, and when they first opened it
-- (as manager_* and hr_*). Requests made before this file keep the staff route.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE loan_requests
  ADD COLUMN route          VARCHAR(20)  NOT NULL DEFAULT 'staff' AFTER status,
  ADD COLUMN verify_user_id INT UNSIGNED NULL AFTER hr_seen_at,
  ADD COLUMN verify_remarks TEXT         NULL AFTER verify_user_id,
  ADD COLUMN verify_at      TIMESTAMP    NULL AFTER verify_remarks,
  ADD COLUMN verify_seen_at TIMESTAMP    NULL AFTER verify_at,
  ADD COLUMN admin_user_id  INT UNSIGNED NULL AFTER verify_seen_at,
  ADD COLUMN admin_remarks  TEXT         NULL AFTER admin_user_id,
  ADD COLUMN admin_at       TIMESTAMP    NULL AFTER admin_remarks,
  ADD COLUMN admin_seen_at  TIMESTAMP    NULL AFTER admin_at;
