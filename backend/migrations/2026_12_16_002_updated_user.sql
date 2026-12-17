-- Who last updated a record (December 2026): updated_user_id, the signed-in user whose save changed it (serve_master()
-- and serve_bulk_save() in api_bootstrap.php, record_updater()), so the dashboard's Audit Trail names who updated it
-- (with their role) instead of who created it. Records updated before this column stay NULL: the audit names their maker.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE purchase_requests ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE quotation_requests ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE purchase_orders ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE grns ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE quotations ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE sales_orders ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE delivery_notes ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE proforma_invoices ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE tax_invoices ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE pos_invoices ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE souq_invoices ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE purchase_entries ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE sales_entries ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE sales_returns ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE purchase_returns ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE items ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE suppliers ADD COLUMN updated_user_id INT UNSIGNED NULL;
ALTER TABLE customers ADD COLUMN updated_user_id INT UNSIGNED NULL;
