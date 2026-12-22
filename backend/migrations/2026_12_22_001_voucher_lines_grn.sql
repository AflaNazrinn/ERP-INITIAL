-- Payment Voucher against a GRN (December 2026): a supplier's goods received note that no purchase entry has recorded
-- yet is one of their open invoices too, and can be paid in full or in part. A line paying one names it here
-- (as purchase_entry_id names a purchase entry). Once a purchase entry records the GRN, the entry is listed instead and
-- what was paid against the GRN counts towards it (backend/src/vouchers.php).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE voucher_lines ADD COLUMN grn_id INT UNSIGNED NULL AFTER purchase_entry_id;
ALTER TABLE voucher_lines ADD KEY idx_voucher_lines_grn (grn_id);
ALTER TABLE voucher_lines ADD CONSTRAINT fk_voucher_lines_grn FOREIGN KEY (grn_id) REFERENCES grns (id) ON DELETE RESTRICT;
