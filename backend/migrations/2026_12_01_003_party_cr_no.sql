-- Party › Creditors / Debtors: the C.R No (Commercial Registration number) in a field of its own, printed under the
-- VATIN on documents. Until now an import kept it as a "C.R No: 1234567" note in the comments (suppliers' remarks,
-- customers' comments) or, before that, in Bank / Other Details (account_details): moved here, and the note removed.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

ALTER TABLE suppliers ADD COLUMN cr_no VARCHAR(50) NOT NULL DEFAULT '' AFTER tax_reg_no;
ALTER TABLE customers ADD COLUMN cr_no VARCHAR(50) NOT NULL DEFAULT '' AFTER tax_reg_no;

-- The number after "C.R No: ", up to the end of its line or the next ", ".
UPDATE suppliers SET cr_no = LEFT(TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING(remarks, LOCATE('C.R No: ', remarks) + 8), CHAR(10), 1), ', ', 1)), 50)
  WHERE cr_no = '' AND LOCATE('C.R No: ', remarks) > 0;
UPDATE suppliers SET cr_no = LEFT(TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING(account_details, LOCATE('C.R No: ', account_details) + 8), CHAR(10), 1), ', ', 1)), 50)
  WHERE cr_no = '' AND LOCATE('C.R No: ', account_details) > 0;
UPDATE customers SET cr_no = LEFT(TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING(comments, LOCATE('C.R No: ', comments) + 8), CHAR(10), 1), ', ', 1)), 50)
  WHERE cr_no = '' AND LOCATE('C.R No: ', comments) > 0;
UPDATE customers SET cr_no = LEFT(TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING(account_details, LOCATE('C.R No: ', account_details) + 8), CHAR(10), 1), ', ', 1)), 50)
  WHERE cr_no = '' AND LOCATE('C.R No: ', account_details) > 0;

-- The note itself taken out ("C.R No: 1234567, Contact person: Ali" keeps "Contact person: Ali"); blank lines trimmed.
UPDATE suppliers SET remarks = TRIM(BOTH CHAR(10) FROM REPLACE(REPLACE(remarks, CONCAT('C.R No: ', cr_no, ', '), ''), CONCAT('C.R No: ', cr_no), ''))
  WHERE cr_no <> '' AND LOCATE(CONCAT('C.R No: ', cr_no), remarks) > 0;
UPDATE suppliers SET account_details = TRIM(BOTH CHAR(10) FROM REPLACE(REPLACE(account_details, CONCAT('C.R No: ', cr_no, ', '), ''), CONCAT('C.R No: ', cr_no), ''))
  WHERE cr_no <> '' AND LOCATE(CONCAT('C.R No: ', cr_no), account_details) > 0;
UPDATE customers SET comments = TRIM(BOTH CHAR(10) FROM REPLACE(REPLACE(comments, CONCAT('C.R No: ', cr_no, ', '), ''), CONCAT('C.R No: ', cr_no), ''))
  WHERE cr_no <> '' AND LOCATE(CONCAT('C.R No: ', cr_no), comments) > 0;
UPDATE customers SET account_details = TRIM(BOTH CHAR(10) FROM REPLACE(REPLACE(account_details, CONCAT('C.R No: ', cr_no, ', '), ''), CONCAT('C.R No: ', cr_no), ''))
  WHERE cr_no <> '' AND LOCATE(CONCAT('C.R No: ', cr_no), account_details) > 0;
