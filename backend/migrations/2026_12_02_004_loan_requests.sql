-- Employee Management › Loan Approval: an employee's loan or salary advance request and its approval.
-- The flow (status):
--   pending_manager   the employee has asked (amount, number of installments, deduction start, reason)
--   revised           the manager changed the terms (e.g. 80 instead of 100, 2 months instead of 3): back to the employee
--   pending_accounts  the manager approved as asked, or the employee accepted the manager's terms
--   paid              Accounts paid it out (Accounts may change the terms once more before paying)
--   rejected          the manager or Accounts refused it
--   declined          the employee did not accept the manager's terms
--   cancelled         the employee withdrew it before the manager decided
-- requested_* keep what the employee first asked for; amount / installments / installment_amount are the terms now.
-- basic_salary is the employee's basic salary when they asked (the request limit is 60% of it).
-- loan_request_events: every step (who, which terms, remarks), shown as the request's history.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE loan_requests (
  id                           INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  loan_no                      VARCHAR(20)       NOT NULL,
  employee_id                  INT UNSIGNED      NOT NULL,
  loan_type                    VARCHAR(40)       NOT NULL,
  currency                     CHAR(3)           NOT NULL,
  request_date                 DATE              NOT NULL,
  requested_amount             DECIMAL(14,3)     NOT NULL,
  requested_installments       SMALLINT UNSIGNED NOT NULL,
  requested_installment_amount DECIMAL(14,3)     NOT NULL,
  amount                       DECIMAL(14,3)     NOT NULL,
  installments                 SMALLINT UNSIGNED NOT NULL,
  installment_amount           DECIMAL(14,3)     NOT NULL,
  start_month                  TINYINT UNSIGNED  NULL,
  start_year                   SMALLINT UNSIGNED NULL,
  auto_deduct                  TINYINT(1)        NOT NULL DEFAULT 1,
  reason                       TEXT              NOT NULL,
  basic_salary                 DECIMAL(14,3)     NULL,
  status                       VARCHAR(20)       NOT NULL DEFAULT 'pending_manager',
  created_user_id              INT UNSIGNED      NULL,
  manager_user_id              INT UNSIGNED      NULL,
  manager_remarks              TEXT              NULL,
  manager_at                   TIMESTAMP         NULL,
  employee_response_at         TIMESTAMP         NULL,
  accounts_user_id             INT UNSIGNED      NULL,
  accounts_remarks             TEXT              NULL,
  payment_reference            VARCHAR(60)       NOT NULL DEFAULT '',
  paid_at                      TIMESTAMP         NULL,
  created_at                   TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at                   TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_loan_requests_no (loan_no),
  KEY idx_loan_requests_employee (employee_id, status),
  KEY idx_loan_requests_status (status, created_at),
  CONSTRAINT fk_loan_requests_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE loan_request_events (
  id                 INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  loan_id            INT UNSIGNED      NOT NULL,
  action             VARCHAR(20)       NOT NULL,
  stage              VARCHAR(20)       NOT NULL,
  status             VARCHAR(20)       NOT NULL,
  user_id            INT UNSIGNED      NULL,
  amount             DECIMAL(14,3)     NULL,
  installments       SMALLINT UNSIGNED NULL,
  installment_amount DECIMAL(14,3)     NULL,
  start_month        TINYINT UNSIGNED  NULL,
  start_year         SMALLINT UNSIGNED NULL,
  remarks            TEXT              NULL,
  created_at         TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_loan_request_events_loan (loan_id, id),
  CONSTRAINT fk_loan_request_events_loan FOREIGN KEY (loan_id) REFERENCES loan_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
