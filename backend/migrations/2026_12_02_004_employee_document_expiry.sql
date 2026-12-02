-- Document Storage Center › Employee Docs › Add documents (Store Doc): an employee's document has an expiry date and
-- remarks too (its name is doc_type). Expiring ones join the dashboard's Notifications; expired ones its Expired
-- Documents tile. Documents added before (or on Edit Employee) have no expiry.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE employee_documents ADD COLUMN expiry_date DATE NULL AFTER original_name;
ALTER TABLE employee_documents ADD COLUMN remarks TEXT NULL AFTER expiry_date;
ALTER TABLE employee_documents ADD KEY idx_employee_documents_expiry (expiry_date);
