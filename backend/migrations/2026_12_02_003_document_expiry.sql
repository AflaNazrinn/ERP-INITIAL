-- Document Storage Center › Upload (Company Docs, Other Docs): each document has a name, an expiry date and remarks.
-- The dashboard's bell lists the documents expiring within the next 10 days; its Expired Documents tile counts those
-- past their expiry date. Documents uploaded before keep an empty name (their file name shows) and no expiry.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE company_documents ADD COLUMN doc_name VARCHAR(150) NOT NULL DEFAULT '' AFTER category;
ALTER TABLE company_documents ADD COLUMN expiry_date DATE NULL AFTER original_name;
ALTER TABLE company_documents ADD COLUMN remarks TEXT NULL AFTER expiry_date;
ALTER TABLE company_documents ADD KEY idx_company_documents_expiry (expiry_date);
