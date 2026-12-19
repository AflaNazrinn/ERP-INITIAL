-- Longer item names (December 2026): an Item master name may be up to 500 characters (it was 200), the same as a
-- document line's item name (2026_12_01_002). Before this, a longer name from an import was cut at 200 and its full
-- text copied into Comments. The columns that copy an item's name (a replacement line's replacement item, a party's
-- purchase-order and quotation lines) are widened with it, so a long name fits wherever it is copied.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE items                      MODIFY item_name VARCHAR(500) NOT NULL;
ALTER TABLE sales_replacement_items    MODIFY replacement_item_name VARCHAR(500) NOT NULL DEFAULT '';
ALTER TABLE purchase_replacement_items MODIFY replacement_item_name VARCHAR(500) NOT NULL DEFAULT '';
ALTER TABLE customer_po_items          MODIFY item_name VARCHAR(500) NOT NULL DEFAULT '';
ALTER TABLE customer_quotation_items   MODIFY item_name VARCHAR(500) NOT NULL DEFAULT '';
ALTER TABLE supplier_quotation_items   MODIFY item_name VARCHAR(500) NOT NULL DEFAULT '';
