-- Accounting › Credit Note (CN-0001): money the company owes back to a customer for goods returned (a sales return)
-- or any other credit (price adjustment, discount, damaged goods, quality issue …), always against one of the
-- customer's invoices (a sales entry, or a tax invoice no sales entry records). The invoice is never deleted:
--   adjusted_amount  the part set against the invoice's unpaid balance when the note was saved (the invoice tallies)
--   credit_amount    the rest: the invoice was already paid, so it stays as the customer's credit for their next purchase
-- grand_total = adjusted_amount + credit_amount. A sales return gets at most one credit note.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE credit_notes (
  id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  cn_code             VARCHAR(20)   NOT NULL,
  cn_date             DATE          NOT NULL,
  customer_id         INT UNSIGNED  NULL,
  sales_entry_id      INT UNSIGNED  NULL,
  tax_invoice_id      INT UNSIGNED  NULL,
  sales_return_id     INT UNSIGNED  NULL,
  customer_po         VARCHAR(60)   NOT NULL DEFAULT '',
  cn_type             VARCHAR(40)   NOT NULL DEFAULT 'Sales Return',
  warehouse_id        INT UNSIGNED  NULL,
  currency            VARCHAR(10)   NOT NULL DEFAULT 'OMR',
  vat_mode            VARCHAR(10)   NOT NULL DEFAULT 'exclude',
  subtotal            DECIMAL(14,3) NOT NULL DEFAULT 0,
  discount_amount     DECIMAL(14,3) NOT NULL DEFAULT 0,
  vat_amount          DECIMAL(14,3) NOT NULL DEFAULT 0,
  deduction_amount    DECIMAL(14,3) NOT NULL DEFAULT 0,
  grand_total         DECIMAL(14,3) NOT NULL DEFAULT 0,
  adjusted_amount     DECIMAL(14,3) NOT NULL DEFAULT 0,
  credit_amount       DECIMAL(14,3) NOT NULL DEFAULT 0,
  remarks             TEXT          NULL,
  include_signatory   TINYINT(1)    NOT NULL DEFAULT 0,
  extra_signatories   TEXT          NULL,
  attach_seal         TINYINT(1)    NOT NULL DEFAULT 0,
  created_user_id     INT UNSIGNED  NULL,
  updated_user_id     INT UNSIGNED  NULL,
  created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_credit_notes_code (cn_code),
  UNIQUE KEY uk_credit_notes_sr (sales_return_id),
  KEY idx_credit_notes_se (sales_entry_id),
  KEY idx_credit_notes_ti (tax_invoice_id),
  CONSTRAINT fk_credit_notes_customer  FOREIGN KEY (customer_id)     REFERENCES customers (id)     ON DELETE RESTRICT,
  CONSTRAINT fk_credit_notes_se        FOREIGN KEY (sales_entry_id)  REFERENCES sales_entries (id) ON DELETE RESTRICT,
  CONSTRAINT fk_credit_notes_ti        FOREIGN KEY (tax_invoice_id)  REFERENCES tax_invoices (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_credit_notes_sr        FOREIGN KEY (sales_return_id) REFERENCES sales_returns (id) ON DELETE RESTRICT,
  CONSTRAINT fk_credit_notes_warehouse FOREIGN KEY (warehouse_id)    REFERENCES warehouses (id)    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE credit_note_items (
  id                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  credit_note_id    INT UNSIGNED  NOT NULL,
  sort_order        INT           NOT NULL DEFAULT 0,
  item_id           INT UNSIGNED  NULL,
  item_code         VARCHAR(30)   NOT NULL DEFAULT '',
  item_name         VARCHAR(500)  NOT NULL,
  item_name_html    TEXT          NULL,
  brand_id          INT UNSIGNED  NULL,
  brand_name        VARCHAR(150)  NOT NULL DEFAULT '',
  quantity          DECIMAL(14,3) NOT NULL,
  uom_id            INT UNSIGNED  NULL,
  unit              VARCHAR(80)   NOT NULL DEFAULT '',
  price             DECIMAL(14,3) NOT NULL DEFAULT 0,
  vat_rate          DECIMAL(5,2)  NOT NULL DEFAULT 0,
  discount_pct      DECIMAL(5,2)  NOT NULL DEFAULT 0,
  discount_amount   DECIMAL(14,3) NOT NULL DEFAULT 0,
  foc               TINYINT(1)    NOT NULL DEFAULT 0,
  line_total        DECIMAL(14,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_credit_note_items_doc (credit_note_id),
  CONSTRAINT fk_credit_note_items_doc   FOREIGN KEY (credit_note_id) REFERENCES credit_notes (id) ON DELETE CASCADE,
  CONSTRAINT fk_credit_note_items_item  FOREIGN KEY (item_id)  REFERENCES items (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_credit_note_items_brand FOREIGN KEY (brand_id) REFERENCES brands (id) ON DELETE RESTRICT,
  CONSTRAINT fk_credit_note_items_uom   FOREIGN KEY (uom_id)   REFERENCES uoms (id)   ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
