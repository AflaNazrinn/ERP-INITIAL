-- Leave requests: an employee applies for leave (from the app, api/my-leaves.php, or HR on their behalf from the web,
-- api/leave-approvals.php); Employee Management › Leave Approval approves or rejects it (web or app).
--   status:          Pending → Approved | Rejected (by an approver), or Cancelled (by the employee, while Pending)
--   days:            calendar days from date_from to date_to, both included; 0.5 for a half day (date_from = date_to)
--   source:          where it was applied from: 'app' (the employee's own login) or 'web' (HR on their behalf)
--   applied_user_id: the login that applied; decided_user_id / decided_at / decision_note: who approved or rejected it
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE leave_requests (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id     INT UNSIGNED NOT NULL,
  leave_type      VARCHAR(30)  NOT NULL,
  date_from       DATE         NOT NULL,
  date_to         DATE         NOT NULL,
  half_day        TINYINT(1)   NOT NULL DEFAULT 0,
  days            DECIMAL(5,1) NOT NULL,
  reason          TEXT         NULL,
  status          ENUM('Pending','Approved','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
  source          ENUM('app','web') NOT NULL DEFAULT 'app',
  applied_user_id INT UNSIGNED NULL,
  decided_user_id INT UNSIGNED NULL,
  decided_at      DATETIME     NULL,
  decision_note   TEXT         NULL,
  cancelled_at    DATETIME     NULL,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_leave_requests_employee (employee_id, date_from),
  KEY idx_leave_requests_status (status, created_at),
  CONSTRAINT fk_leave_requests_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
