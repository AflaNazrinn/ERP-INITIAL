-- Document Storage Center: the Company Docs and Other Docs tabs keep their files in company_documents, told apart by
-- category ('company' or 'other'). The documents already there are Company Docs.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE company_documents ADD COLUMN category VARCHAR(20) NOT NULL DEFAULT 'company' AFTER id;
ALTER TABLE company_documents ADD KEY idx_company_documents_category (category, uploaded_at);
