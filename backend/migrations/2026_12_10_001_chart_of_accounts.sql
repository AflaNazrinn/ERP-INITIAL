-- Chart of accounts (December 2026): Masters › Account Group and Masters › Account Name.
-- account_groups: the groups accounts roll up into. Each group has one account type (Asset, Liability, Equity,
-- Income, Expense); an account takes its type from its group, so the type is never stored on the account.
-- Names are kept in capitals, like every master's (Input::name). Twenty-one standard groups every company starts
-- with are marked is_system: they cannot be deleted, renamed, moved to another type or made inactive
-- (src/account_groups.php).
-- accounts: the ledger accounts (Account Name), each under one group.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE IF NOT EXISTS account_groups (
  id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  group_code      VARCHAR(20)   NOT NULL,
  group_name      VARCHAR(120)  NOT NULL,
  account_type    ENUM('asset','liability','equity','income','expense') NOT NULL,
  description     VARCHAR(255)  NOT NULL DEFAULT '',
  status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
  is_system       TINYINT(1)    NOT NULL DEFAULT 0,
  created_user_id INT UNSIGNED  NULL,
  created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_account_groups_code (group_code),
  UNIQUE KEY uk_account_groups_name (group_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO account_groups (group_code, group_name, account_type, is_system)
SELECT CONCAT('GRP-', LPAD(p.sort_order, 4, '0')), p.group_name, p.account_type, 1
FROM (
  SELECT 1 AS sort_order, 'CURRENT ASSETS' AS group_name, 'asset' AS account_type
  UNION ALL SELECT 2, 'FIXED ASSETS', 'asset'
  UNION ALL SELECT 3, 'BANK ACCOUNTS', 'asset'
  UNION ALL SELECT 4, 'CASH IN HAND', 'asset'
  UNION ALL SELECT 5, 'SUNDRY DEBTORS', 'asset'
  UNION ALL SELECT 6, 'STOCK IN HAND', 'asset'
  UNION ALL SELECT 7, 'LOANS & ADVANCES (ASSET)', 'asset'
  UNION ALL SELECT 8, 'INVESTMENTS', 'asset'
  UNION ALL SELECT 9, 'CURRENT LIABILITIES', 'liability'
  UNION ALL SELECT 10, 'SUNDRY CREDITORS', 'liability'
  UNION ALL SELECT 11, 'DUTIES & TAXES', 'liability'
  UNION ALL SELECT 12, 'LOANS (LIABILITY)', 'liability'
  UNION ALL SELECT 13, 'PROVISIONS', 'liability'
  UNION ALL SELECT 14, 'CAPITAL ACCOUNT', 'equity'
  UNION ALL SELECT 15, 'RESERVES & SURPLUS', 'equity'
  UNION ALL SELECT 16, 'SALES ACCOUNTS', 'income'
  UNION ALL SELECT 17, 'DIRECT INCOMES', 'income'
  UNION ALL SELECT 18, 'INDIRECT INCOMES', 'income'
  UNION ALL SELECT 19, 'PURCHASE ACCOUNTS', 'expense'
  UNION ALL SELECT 20, 'DIRECT EXPENSES', 'expense'
  UNION ALL SELECT 21, 'INDIRECT EXPENSES', 'expense'
) p
WHERE NOT EXISTS (SELECT 1 FROM account_groups g WHERE g.group_name = p.group_name);

CREATE TABLE IF NOT EXISTS accounts (
  id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  account_code     VARCHAR(20)   NOT NULL,
  account_name     VARCHAR(150)  NOT NULL,
  account_group_id INT UNSIGNED  NOT NULL,
  created_user_id  INT UNSIGNED  NULL,
  created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_accounts_code (account_code),
  UNIQUE KEY uk_accounts_name (account_name),
  KEY idx_accounts_group (account_group_id),
  CONSTRAINT fk_accounts_group FOREIGN KEY (account_group_id) REFERENCES account_groups (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
