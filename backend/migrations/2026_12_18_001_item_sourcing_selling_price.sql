-- Selling price per sourcing line (December 2026): Item Creation › More › Provide Buyer Details fills the sourcing lines
-- (supplier, cost, selling price, opening stock) from its Buyer Details popup, one line per supplier, each with its own
-- selling price. Until now only the item's selling price was kept (items.selling_price, the first line's); it still is.
-- NULL on lines saved before this (the item's selling price then shows on the first line, as before).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE item_brands ADD COLUMN selling_price DECIMAL(12,3) NULL AFTER price_per_unit;
