-- Banks (December 2026): Masters › Bank, the company's own bank accounts.
-- One row per account: a bank may appear more than once (two accounts at Bank Muscat), an account number only once.
-- The bank name is kept in capitals, like every master's name (Input::name); IFSC, IBAN and SWIFT in capitals too.
-- The opening balance is in the account's own currency.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE IF NOT EXISTS banks (
  id              INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  bank_code       VARCHAR(20)    NOT NULL,
  bank_name       VARCHAR(150)   NOT NULL,
  branch          VARCHAR(120)   NOT NULL DEFAULT '',
  account_number  VARCHAR(40)    NOT NULL,
  account_holder  VARCHAR(150)   NOT NULL,
  currency        CHAR(3)        NOT NULL DEFAULT 'OMR',
  opening_balance DECIMAL(15,3)  NOT NULL DEFAULT 0,
  ifsc_code       VARCHAR(20)    NOT NULL DEFAULT '',
  iban            VARCHAR(40)    NOT NULL DEFAULT '',
  swift_code      VARCHAR(20)    NOT NULL DEFAULT '',
  created_user_id INT UNSIGNED   NULL,
  created_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_banks_code (bank_code),
  UNIQUE KEY uk_banks_account (account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
