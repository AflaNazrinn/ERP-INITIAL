-- Purchase Entry › Invoice Date (December 2026): the date on the supplier's own invoice, beside its number. Supplier
-- Outstanding counts the days since it (against the supplier's credit days) and the Payment Voucher's Select Invoice
-- shows it. An entry saved before this has none: the purchase date stands in for it (src/purchase_entry.php).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE purchase_entries ADD COLUMN supplier_invoice_date DATE NULL AFTER supplier_invoice_no;
