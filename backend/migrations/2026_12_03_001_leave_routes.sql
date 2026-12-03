-- Leave approval by who applies (src/leave_approval.php leave_route_for): each request keeps its own approval route,
-- the stages it goes through in order:
--   staff, accounts:  Manager → HR      (HR's approval is final)
--   a manager:        HR → Admin        (the Admin's approval is final)
--   HR (or an admin): Admin             (only an admin approves it; managers are told of it, Leave Approval's bell)
-- An admin may still approve or reject any Pending request directly, at any stage. Requests made before this file
-- keep Manager → HR. The stage can be 'Admin' again (a request waiting for an admin).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE leave_requests MODIFY COLUMN stage ENUM('Manager','HR','Admin') NULL;
ALTER TABLE leave_requests ADD COLUMN approval_route VARCHAR(40) NOT NULL DEFAULT 'Manager,HR' AFTER stage;
