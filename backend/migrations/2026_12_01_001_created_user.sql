-- Dashboard › Audit Trail: who made each document and master record (the signed-in user when it was created), so the
-- audit names them (the user's employee, else the user's own name) instead of "Not recorded".
-- Returns, replacements and Supply Management have this column already (2026_11_27_001, 2026_11_27_002).
-- Older records stay NULL. Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE purchase_requests  ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE quotation_requests ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE purchase_orders    ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE grns               ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE quotations         ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE sales_orders       ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE delivery_notes     ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE proforma_invoices  ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE tax_invoices       ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE pos_invoices       ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE souq_invoices      ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE purchase_entries   ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE sales_entries      ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE items              ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE suppliers          ADD COLUMN created_user_id INT UNSIGNED NULL;
ALTER TABLE customers          ADD COLUMN created_user_id INT UNSIGNED NULL;
