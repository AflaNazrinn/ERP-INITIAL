-- Document lines: an item typed on the line (not picked from the Item master) may have a long description, as quotations
-- often do ("WINCHLINE (14MM X 100MTR); WIRE ROPE 9/16" … WLL 2.5TON; MBL 13.95TON", 224 characters). Up to 500
-- characters on every document's lines, so the text is kept as the document moves on (quotation → sales order →
-- delivery note → invoice). The Item master's own name stays at 200. Applied by backend/bin/migrate.php.

ALTER TABLE purchase_request_items     MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE quotation_request_items    MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE purchase_order_items       MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE grn_items                  MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE quotation_items            MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE sales_order_items          MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE delivery_note_items        MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE proforma_invoice_items     MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE tax_invoice_items          MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE pos_invoice_items          MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE souq_invoice_items         MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE purchase_entry_items       MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE sales_entry_items          MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE sales_return_items         MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE sales_replacement_items    MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE purchase_return_items      MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE purchase_replacement_items MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE stock_adjustment_items     MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE stock_transfer_items       MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE stock_reservation_items    MODIFY item_name VARCHAR(500) NOT NULL;
