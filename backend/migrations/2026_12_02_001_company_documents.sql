-- Employee Management › Document › Company Docs: the company's own files (licences, CR certificate, agreements …),
-- uploaded on the Document Storage Center. The file sits in storage/<company>/company-documents/; uploaded_user_id is
-- the user who uploaded it (shown as "Uploaded by"). Employee documents stay in employee_documents.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE company_documents (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  file_path        VARCHAR(255) NOT NULL,
  original_name    VARCHAR(255) NOT NULL,
  uploaded_user_id INT UNSIGNED NULL,
  uploaded_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_company_documents_uploaded (uploaded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
