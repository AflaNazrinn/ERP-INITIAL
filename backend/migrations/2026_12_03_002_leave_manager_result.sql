-- Leave: a manager's rejection is not final. The request goes on to HR, who sees that the manager rejected it and may
-- still approve it (or reject it: final). manager_result keeps what the manager decided; manager_user_id / _at / _note
-- keep who, when and why, as before. Requests the manager decided before this file were approvals.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE leave_requests ADD COLUMN manager_result ENUM('Approved','Rejected') NULL AFTER manager_note;
UPDATE leave_requests SET manager_result = 'Approved' WHERE manager_at IS NOT NULL AND manager_result IS NULL;
