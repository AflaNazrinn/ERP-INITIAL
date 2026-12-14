-- Sales order buying cost to 6 decimals (December 2026): an imported order's line cost is its share of the order's
-- Total Buying Cost (a supplier's AED price converted to OMR with landing), which 3 decimals cannot hold without the
-- order's total drifting off the file's (50.472 for 50.482). The order's totals stay at 3 decimals.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.
ALTER TABLE sales_order_items MODIFY buying_cost DECIMAL(17,6) NOT NULL DEFAULT 0;
