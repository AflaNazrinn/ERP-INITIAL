-- Item alternative unit (December 2026): Item Creation › More › Alternative Units Are Present = Yes opens the Alternative
-- Units popup. The item's own unit stays items.uom_id; this keeps the alternative unit, the conversion rule
-- (alt_uom_qty of the alternative unit = alt_base_qty of the item's unit, e.g. 100 NOS = 1 ASSY), the price of one
-- alternative unit (OMR) and its taxability (Taxable / Exempt / Zero Rated). All empty when the item has none.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE items
  ADD COLUMN alt_uom_id     INT UNSIGNED  NULL AFTER uom_id,
  ADD COLUMN alt_uom_qty    DECIMAL(12,3) NULL AFTER alt_uom_id,
  ADD COLUMN alt_base_qty   DECIMAL(12,3) NULL AFTER alt_uom_qty,
  ADD COLUMN alt_unit_price DECIMAL(14,3) NULL AFTER alt_base_qty,
  ADD COLUMN alt_taxability VARCHAR(20)   NOT NULL DEFAULT '' AFTER alt_unit_price,
  ADD CONSTRAINT fk_items_alt_uom FOREIGN KEY (alt_uom_id) REFERENCES uoms (id) ON DELETE RESTRICT;
