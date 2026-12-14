-- Item barcode (December 2026): the Barcode field of the Item Creation page (General Product Identification), also
-- read from an item import's Barcode / EAN / UPC column. Free text up to 64 characters ('' when the item has none);
-- not unique, since two items may come from a sheet with the same barcode. Indexed for a scan or a search by barcode.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE items ADD COLUMN barcode VARCHAR(64) NOT NULL DEFAULT '' AFTER item_name;
ALTER TABLE items ADD KEY idx_items_barcode (barcode);
