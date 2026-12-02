-- Leave Request (web page and app): a one-day request is a Full Day, the First Half or the Second Half of the day
-- (half_day stays: 1 for either half). Requests saved before are Full Day, or First Half when they were a half day.
-- The leave categories are now Annual, Casual, Sick, Maternity, Paternity, Official Duty and Unpaid (leave_type is
-- text, so older requests keep theirs).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE leave_requests ADD COLUMN day_portion ENUM('Full Day','First Half','Second Half') NOT NULL DEFAULT 'Full Day' AFTER half_day;
UPDATE leave_requests SET day_portion = 'First Half' WHERE half_day = 1;
