-- Accounting vouchers (December 2026): Transaction Entry › Payment Voucher (PV-2026-0001) and Receipt Voucher (RV-2026-0001).
-- vouchers: one row per voucher, voucher_kind 'payment' (money out of a bank or cash account) or 'receipt' (money in).
--   account_*  the bank account (banks) or cash account (accounts under CASH IN HAND; none: the plain "CASH") paid from /
--              received in.
--   mode, status, instrument_no / instrument_date: Cash, Cheque, Bank Transfer, Card, Online; the cheque or transfer
--              reference and its date. A voucher whose status is Bounced, Cancelled or Failed does not count: its
--              invoices stay outstanding and the bank balance leaves it out (src/vouchers.php VOUCHER_VOID).
--   party_*    the payee (payment) or payer (receipt): a supplier, customer or employee by id, anyone else by name.
--   party_amount  what the lines add up to; bank_charges are added to a payment and taken off a receipt; total_amount is
--              what leaves (payment) or reaches (receipt) the account.
-- voucher_lines: against an invoice ('against': a purchase entry, a sales entry or a tax invoice), the party's opening
--   balance ('opening'), an advance / on account amount ('advance', 'on_account'), or a ledger account ('account': rent,
--   salary, tax …, for payments that are not against invoices).
-- voucher_documents: the attachments (Payment / Receipt Proof, Cheque Copy, Other Documents).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE IF NOT EXISTS vouchers (
  id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  voucher_kind     ENUM('payment','receipt') NOT NULL,
  voucher_code     VARCHAR(20)   NOT NULL,
  voucher_date     DATE          NOT NULL,
  txn_date         DATE          NOT NULL,
  financial_year   VARCHAR(9)    NOT NULL DEFAULT '',
  voucher_type     VARCHAR(40)   NOT NULL,
  currency         VARCHAR(10)   NOT NULL DEFAULT 'OMR',
  project          VARCHAR(120)  NOT NULL DEFAULT '',
  account_kind     ENUM('bank','cash') NOT NULL DEFAULT 'cash',
  bank_id          INT UNSIGNED  NULL,
  cash_account_id  INT UNSIGNED  NULL,
  account_name     VARCHAR(150)  NOT NULL DEFAULT '',
  mode             VARCHAR(20)   NOT NULL,
  status           VARCHAR(20)   NOT NULL,
  instrument_no    VARCHAR(40)   NOT NULL DEFAULT '',
  instrument_date  DATE          NULL,
  party_type       VARCHAR(40)   NOT NULL,
  supplier_id      INT UNSIGNED  NULL,
  customer_id      INT UNSIGNED  NULL,
  employee_id      INT UNSIGNED  NULL,
  party_name       VARCHAR(150)  NOT NULL DEFAULT '',
  party_contact    VARCHAR(40)   NOT NULL DEFAULT '',
  party_address    VARCHAR(255)  NOT NULL DEFAULT '',
  party_amount     DECIMAL(14,3) NOT NULL DEFAULT 0,
  bank_charges     DECIMAL(14,3) NOT NULL DEFAULT 0,
  total_amount     DECIMAL(14,3) NOT NULL DEFAULT 0,
  narration        TEXT          NULL,
  created_user_id  INT UNSIGNED  NULL,
  updated_user_id  INT UNSIGNED  NULL,
  created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_vouchers_code (voucher_code),
  KEY idx_vouchers_kind_date (voucher_kind, voucher_date),
  CONSTRAINT fk_vouchers_bank     FOREIGN KEY (bank_id)         REFERENCES banks (id)     ON DELETE RESTRICT,
  CONSTRAINT fk_vouchers_cash     FOREIGN KEY (cash_account_id) REFERENCES accounts (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_vouchers_supplier FOREIGN KEY (supplier_id)     REFERENCES suppliers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_vouchers_customer FOREIGN KEY (customer_id)     REFERENCES customers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_vouchers_employee FOREIGN KEY (employee_id)     REFERENCES employees (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voucher_lines (
  id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  voucher_id        INT UNSIGNED  NOT NULL,
  sort_order        INT           NOT NULL DEFAULT 0,
  line_kind         ENUM('against','opening','advance','on_account','account') NOT NULL,
  purchase_entry_id INT UNSIGNED  NULL,
  sales_entry_id    INT UNSIGNED  NULL,
  tax_invoice_id    INT UNSIGNED  NULL,
  ref_no            VARCHAR(60)   NOT NULL DEFAULT '',
  ref_date          DATE          NULL,
  ref_amount        DECIMAL(14,3) NOT NULL DEFAULT 0,
  account_id        INT UNSIGNED  NULL,
  description       VARCHAR(255)  NOT NULL DEFAULT '',
  amount            DECIMAL(14,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_voucher_lines_voucher (voucher_id),
  KEY idx_voucher_lines_pe (purchase_entry_id),
  KEY idx_voucher_lines_se (sales_entry_id),
  KEY idx_voucher_lines_ti (tax_invoice_id),
  CONSTRAINT fk_voucher_lines_voucher FOREIGN KEY (voucher_id)        REFERENCES vouchers (id)         ON DELETE CASCADE,
  CONSTRAINT fk_voucher_lines_pe      FOREIGN KEY (purchase_entry_id) REFERENCES purchase_entries (id) ON DELETE RESTRICT,
  CONSTRAINT fk_voucher_lines_se      FOREIGN KEY (sales_entry_id)    REFERENCES sales_entries (id)    ON DELETE RESTRICT,
  CONSTRAINT fk_voucher_lines_ti      FOREIGN KEY (tax_invoice_id)    REFERENCES tax_invoices (id)     ON DELETE RESTRICT,
  CONSTRAINT fk_voucher_lines_account FOREIGN KEY (account_id)        REFERENCES accounts (id)         ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voucher_documents (
  id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  voucher_id    INT UNSIGNED  NOT NULL,
  doc_slot      ENUM('proof','cheque','other') NOT NULL,
  file_path     VARCHAR(255)  NOT NULL,
  original_name VARCHAR(255)  NOT NULL,
  uploaded_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_voucher_documents_voucher (voucher_id),
  CONSTRAINT fk_voucher_documents_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
