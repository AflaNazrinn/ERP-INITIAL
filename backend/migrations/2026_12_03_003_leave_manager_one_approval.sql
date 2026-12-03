-- Leave: a manager's leave needs one approval, HR's or an admin's (whichever comes first), no longer HR's then the
-- admin's. Its route is HR alone (an admin may approve or reject any Pending request directly, as before). Requests of
-- managers that HR had approved and that waited for the admin are Approved (decided by HR); those still waiting for HR
-- keep waiting there, now on the new route.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

UPDATE leave_requests
   SET status = 'Approved', stage = NULL, decided_user_id = hr_user_id, decided_at = hr_at, decision_note = hr_note
 WHERE status = 'Pending' AND stage = 'Admin' AND approval_route = 'HR,Admin' AND hr_at IS NOT NULL;
UPDATE leave_requests SET approval_route = 'HR' WHERE approval_route = 'HR,Admin';
