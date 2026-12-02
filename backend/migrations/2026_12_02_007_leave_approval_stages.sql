-- Leave approval in three steps: employee → Manager → HR → Admin. A Pending request waits at one stage:
--   stage 'Manager' (Leave Approval's edit), then 'HR' (Leave HR Approval's edit), then 'Admin' (an admin login).
-- Approving moves it to the next stage; the Admin's approval makes it Approved. A rejection at any stage makes it
-- Rejected. Each stage's decision is kept (who, when, note); decided_* stays the final one (the last approval, or the
-- rejection). Requests waiting before this file wait at the Manager stage.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE leave_requests ADD COLUMN stage ENUM('Manager','HR','Admin') NULL AFTER status;
ALTER TABLE leave_requests ADD COLUMN manager_user_id INT UNSIGNED NULL AFTER source;
ALTER TABLE leave_requests ADD COLUMN manager_at DATETIME NULL AFTER manager_user_id;
ALTER TABLE leave_requests ADD COLUMN manager_note TEXT NULL AFTER manager_at;
ALTER TABLE leave_requests ADD COLUMN hr_user_id INT UNSIGNED NULL AFTER manager_note;
ALTER TABLE leave_requests ADD COLUMN hr_at DATETIME NULL AFTER hr_user_id;
ALTER TABLE leave_requests ADD COLUMN hr_note TEXT NULL AFTER hr_at;
ALTER TABLE leave_requests ADD COLUMN admin_user_id INT UNSIGNED NULL AFTER hr_note;
ALTER TABLE leave_requests ADD COLUMN admin_at DATETIME NULL AFTER admin_user_id;
ALTER TABLE leave_requests ADD COLUMN admin_note TEXT NULL AFTER admin_at;
ALTER TABLE leave_requests ADD KEY idx_leave_requests_stage (status, stage, created_at);
UPDATE leave_requests SET stage = 'Manager' WHERE status = 'Pending';
