-- Item › More functionality details (December 2026), each from its popup on the Item Creation page:
--   VAT Additional Description for Stock Items: the VAT rate (items.vat_percent, already there) and vat_description;
--   All Number of Packages: package_count packages of package_type, units_per_package of the item's unit each;
--   Provide Container Number: container_number (also a field of General Product Identification), seal_number, container_size.
-- Rack / Bin and Media & Specification Assets edit the fields the item already has. Empty when not given.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE items
  ADD COLUMN vat_description   TEXT          NULL AFTER vat_percent,
  ADD COLUMN package_count     INT UNSIGNED  NULL AFTER vat_description,
  ADD COLUMN package_type      VARCHAR(30)   NOT NULL DEFAULT '' AFTER package_count,
  ADD COLUMN units_per_package DECIMAL(12,3) NULL AFTER package_type,
  ADD COLUMN container_number  VARCHAR(20)   NOT NULL DEFAULT '' AFTER barcode,
  ADD COLUMN seal_number       VARCHAR(30)   NOT NULL DEFAULT '' AFTER container_number,
  ADD COLUMN container_size    VARCHAR(10)   NOT NULL DEFAULT '' AFTER seal_number,
  ADD KEY idx_items_container (container_number);
