-- Souq Invoice: the stock point is optional. Without one, each item leaves its own stock point (see stock_ledger).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE souq_invoices MODIFY warehouse_id INT UNSIGNED NULL;
