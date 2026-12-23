-- Transaction Entry › Debit Note (DBN-0001): what a supplier owes back against one of its invoices.
-- The purchase invoice is a purchase entry (the supplier's own invoice number on it); the note's Total Debit Amount
-- comes off that invoice's balance (Supplier Outstanding, Supplier Aging, the Payment Voucher's Select Invoice) and is
-- a Debit in the Supplier Ledger. Note type: Purchase Return (Return ID: the purchase return it is for; that return
-- already took the goods out of stock, so the note moves no stock), Rate Difference, Short Supply, Damaged Goods,
-- Discount / Rebate, Other. Priced lines as a purchase order's (quantity × rate − discount, VAT % added on top), the
-- deduction taken off the debit amount, remarks, signatory slots and the seal.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE IF NOT EXISTS debit_notes (
  id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  dbn_code            VARCHAR(20)   NOT NULL,
  dbn_date            DATE          NOT NULL,
  supplier_id         INT UNSIGNED  NOT NULL,
  purchase_entry_id   INT UNSIGNED  NOT NULL,
  note_type           VARCHAR(40)   NOT NULL DEFAULT 'Purchase Return',
  purchase_return_id  INT UNSIGNED  NULL,
  warehouse_id        INT UNSIGNED  NULL,
  currency            VARCHAR(10)   NOT NULL DEFAULT 'OMR',
  vat_mode            VARCHAR(10)   NOT NULL DEFAULT 'exclude',
  subtotal            DECIMAL(14,3) NOT NULL DEFAULT 0,
  vat_amount          DECIMAL(14,3) NOT NULL DEFAULT 0,
  discount_amount     DECIMAL(14,3) NOT NULL DEFAULT 0,
  deduction_amount    DECIMAL(14,3) NOT NULL DEFAULT 0,
  grand_total         DECIMAL(14,3) NOT NULL DEFAULT 0,
  remarks             TEXT          NULL,
  include_signatory   TINYINT(1)    NOT NULL DEFAULT 0,
  extra_signatories   TEXT          NULL,
  attach_seal         TINYINT(1)    NOT NULL DEFAULT 0,
  created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_user_id     INT UNSIGNED  NULL,
  updated_user_id     INT UNSIGNED  NULL,
  imported            TINYINT(1)    NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uk_debit_notes_code (dbn_code),
  KEY idx_debit_notes_entry (purchase_entry_id),
  CONSTRAINT fk_debit_notes_supplier  FOREIGN KEY (supplier_id)        REFERENCES suppliers (id)        ON DELETE RESTRICT,
  CONSTRAINT fk_debit_notes_entry     FOREIGN KEY (purchase_entry_id)  REFERENCES purchase_entries (id) ON DELETE RESTRICT,
  CONSTRAINT fk_debit_notes_return    FOREIGN KEY (purchase_return_id) REFERENCES purchase_returns (id) ON DELETE RESTRICT,
  CONSTRAINT fk_debit_notes_warehouse FOREIGN KEY (warehouse_id)       REFERENCES warehouses (id)       ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS debit_note_items (
  id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  debit_note_id       INT UNSIGNED  NOT NULL,
  sort_order          INT           NOT NULL DEFAULT 0,
  item_id             INT UNSIGNED  NULL,
  item_code           VARCHAR(30)   NOT NULL DEFAULT '',
  item_name           VARCHAR(500)  NOT NULL,
  item_name_html      TEXT          NULL,
  brand_id            INT UNSIGNED  NULL,
  brand_name          VARCHAR(150)  NOT NULL DEFAULT '',
  quantity            DECIMAL(14,3) NOT NULL,
  uom_id              INT UNSIGNED  NULL,
  unit                VARCHAR(80)   NOT NULL DEFAULT '',
  price               DECIMAL(14,3) NOT NULL DEFAULT 0,
  vat_rate            DECIMAL(5,2)  NOT NULL DEFAULT 0,
  discount_pct        DECIMAL(5,2)  NOT NULL DEFAULT 0,
  discount_amount     DECIMAL(14,3) NOT NULL DEFAULT 0,
  foc                 TINYINT(1)    NOT NULL DEFAULT 0,
  line_total          DECIMAL(14,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_debit_note_items_doc (debit_note_id),
  CONSTRAINT fk_debit_note_items_doc   FOREIGN KEY (debit_note_id) REFERENCES debit_notes (id) ON DELETE CASCADE,
  CONSTRAINT fk_debit_note_items_item  FOREIGN KEY (item_id)  REFERENCES items (id)  ON DELETE RESTRICT,
  CONSTRAINT fk_debit_note_items_brand FOREIGN KEY (brand_id) REFERENCES brands (id) ON DELETE RESTRICT,
  CONSTRAINT fk_debit_note_items_uom   FOREIGN KEY (uom_id)   REFERENCES uoms (id)   ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
