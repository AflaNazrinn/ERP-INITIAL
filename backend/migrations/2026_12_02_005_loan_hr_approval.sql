-- Loan Approval: an HR step between the manager and Accounts. The flow is now
--   pending_manager → (manager approves) pending_hr → (HR approves) pending_accounts → (Accounts pays) paid.
-- The manager or HR may change the terms instead: the request goes back to the employee (revised); revised_stage says
-- who changed them, so on accepting it goes on to the step after theirs (manager → HR, HR → Accounts).
-- hr_user_id / hr_remarks / hr_at: who at HR decided, their remarks and when (as manager_* for the manager).
-- Requests the manager had already sent on before this file wait at Accounts as before.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE loan_requests
  ADD COLUMN revised_stage VARCHAR(20) NULL AFTER status,
  ADD COLUMN hr_user_id    INT UNSIGNED NULL AFTER employee_response_at,
  ADD COLUMN hr_remarks    TEXT NULL AFTER hr_user_id,
  ADD COLUMN hr_at         TIMESTAMP NULL AFTER hr_remarks;

UPDATE loan_requests SET revised_stage = 'manager' WHERE status = 'revised';
