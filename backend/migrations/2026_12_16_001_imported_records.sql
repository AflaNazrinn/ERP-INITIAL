-- Imported records (December 2026): imported = 1 on a record a list's Import created (POST ?bulk=1, serve_bulk_save()
-- in api_bootstrap.php), so the dashboard's Audit Trail says "Imported a Quotation" instead of "Created a Quotation".
-- Records imported before this column: those created three or more in the same second in one table are marked too
-- (only an import saves records that fast; the form saves one at a time). updated_at is kept as it was.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE purchase_requests ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE quotation_requests ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE purchase_orders ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE grns ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE quotations ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE sales_orders ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE delivery_notes ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE proforma_invoices ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE tax_invoices ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE pos_invoices ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE souq_invoices ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE purchase_entries ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE sales_entries ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE sales_returns ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE purchase_returns ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE items ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE suppliers ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE customers ADD COLUMN imported TINYINT(1) NOT NULL DEFAULT 0;

UPDATE purchase_requests t JOIN (SELECT created_at FROM purchase_requests GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE quotation_requests t JOIN (SELECT created_at FROM quotation_requests GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE purchase_orders t JOIN (SELECT created_at FROM purchase_orders GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE grns t JOIN (SELECT created_at FROM grns GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE quotations t JOIN (SELECT created_at FROM quotations GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE sales_orders t JOIN (SELECT created_at FROM sales_orders GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE delivery_notes t JOIN (SELECT created_at FROM delivery_notes GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE proforma_invoices t JOIN (SELECT created_at FROM proforma_invoices GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE tax_invoices t JOIN (SELECT created_at FROM tax_invoices GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE pos_invoices t JOIN (SELECT created_at FROM pos_invoices GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE souq_invoices t JOIN (SELECT created_at FROM souq_invoices GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE purchase_entries t JOIN (SELECT created_at FROM purchase_entries GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE sales_entries t JOIN (SELECT created_at FROM sales_entries GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE sales_returns t JOIN (SELECT created_at FROM sales_returns GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE purchase_returns t JOIN (SELECT created_at FROM purchase_returns GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE items t JOIN (SELECT created_at FROM items GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE suppliers t JOIN (SELECT created_at FROM suppliers GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
UPDATE customers t JOIN (SELECT created_at FROM customers GROUP BY created_at HAVING COUNT(*) >= 3) b ON b.created_at = t.created_at SET t.imported = 1, t.updated_at = t.updated_at;
