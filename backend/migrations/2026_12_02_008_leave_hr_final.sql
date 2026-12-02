-- Leave approval: Manager → HR, and HR's approval is final (an admin may approve or reject any pending request directly;
-- their decision is kept in admin_*). Requests that HR had approved and that waited at the old Admin stage are Approved
-- (decided by HR); the stage can no longer be 'Admin'.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

UPDATE leave_requests
   SET status = 'Approved', stage = NULL, decided_user_id = hr_user_id, decided_at = hr_at, decision_note = hr_note
 WHERE status = 'Pending' AND stage = 'Admin';
ALTER TABLE leave_requests MODIFY COLUMN stage ENUM('Manager','HR') NULL;
