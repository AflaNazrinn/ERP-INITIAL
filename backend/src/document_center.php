<?php
declare(strict_types=1);

require_once __DIR__ . '/employees.php';
require_once __DIR__ . '/document_expiry.php';

/*
 * Employee Management › Document (the Document Storage Center).
 *   Employee Docs: every employee with the number of documents on their record (Employee › Documents), one employee's
 *                  documents, Add documents and Delete: both on the employee's record, so Employee › Edit and the
 *                  profile show the same documents.
 *   Company Docs:  the company's own files (company_documents), uploaded and removed here.
 *   Report:        every stored document by expiry, with Edit (name, expiry date, remarks) and Delete.
 */

const COMPANY_DOCUMENT_FOLDER = 'company-documents';
// The Company Docs and Other Docs tabs (company_documents.category).
const DOCUMENT_CATEGORIES = ['company', 'other'];
// The dashboard's bell: documents expiring within this many days (today included).
const DOCUMENT_EXPIRY_NOTICE_DAYS = 10;

/* A category as asked for (?category= / the upload's category field): 'company' unless 'other'. */
function document_category(mixed $value): string
{
    return in_array($value, DOCUMENT_CATEGORIES, true) ? $value : 'company';
}

/* Every employee as a card: { id, code, name, department, designation, status, hasPhoto, photoVersion, documentCount }. */
function document_center_employees(): array
{
    $rows = query(
        "SELECT e.id, e.emp_code, e.first_name, e.last_name, e.department, e.designation, e.status, e.photo_path,
                (SELECT COUNT(*) FROM employee_documents d WHERE d.employee_id = e.id) AS document_count
           FROM employees e ORDER BY e.status = 'Resigned', e.first_name, e.last_name, e.id"
    )->fetchAll();
    return array_map(static fn (array $row): array => [
        'id'            => (int) $row['id'],
        'code'          => $row['emp_code'],
        'name'          => trim($row['first_name'] . ' ' . $row['last_name']),
        'department'    => $row['department'],
        'designation'   => $row['designation'],
        'status'        => $row['status'],
        'hasPhoto'      => $row['photo_path'] !== null,
        'photoVersion'  => $row['photo_path'] === null ? '' : substr(md5($row['photo_path']), 0, 8),
        'documentCount' => (int) $row['document_count'],
    ], $rows);
}

/* One employee's documents: { employee: { …as a card }, documents: [{ id, docType, originalName, size, uploadedAt }] }. */
function document_center_employee(int $id): array
{
    $employee = null;
    foreach (document_center_employees() as $row) {
        if ($row['id'] === $id) {
            $employee = $row;
            break;
        }
    }
    if ($employee === null) {
        throw new NotFound('Employee not found.');
    }
    return ['employee' => $employee, 'documents' => employee_documents_list($id)];
}

/* Adds documents to an employee's record (employee_documents: Employee › Edit and the profile show them too), each
   with its type; all or nothing. Returns { employee, documents }. */
function document_center_employee_upload(int $employeeId, array $files, array $details): array
{
    employee_row($employeeId);
    $meta = document_store_details($details, $files, 60);   // employee_documents.doc_type
    validate_uploads($files);
    $stored = null;
    try {
        [$stored, $original] = store_upload($files[0], EMPLOYEE_DOCUMENT_FOLDER);
        query('INSERT INTO employee_documents (employee_id, doc_type, file_path, original_name, expiry_date, remarks) VALUES (?, ?, ?, ?, ?, ?)',
            [$employeeId, $meta['doc_name'], $stored, $original, $meta['expiry_date'], $meta['remarks'] === '' ? null : $meta['remarks']]);
    } catch (Throwable $e) {
        if ($stored !== null) {
            delete_stored($stored);   // no orphan file when the insert fails
        }
        throw $e;
    }
    return document_center_employee($employeeId);
}

/*
 * Store Doc's details, checked: { docName (required; $nameMax characters), expiryDate (required, 2000–2099), remarks }
 * and exactly one file. Returns { doc_name, expiry_date, remarks }; throws ValidationError.
 */
function document_store_details(array $details, array $files, int $nameMax = 150, bool $expiryRequired = true): array
{
    $in = new Input($details);
    $meta = [
        'doc_name'    => $in->text('docName', 'Document name', $nameMax, true),
        'expiry_date' => $in->date('expiryDate', 'Expiry date'),
        'remarks'     => $in->text('remarks', 'Remarks', 2000),
    ];
    if ($meta['expiry_date'] === null) {
        if ($expiryRequired) {
            $in->fail('expiryDate', 'Expiry date is required.');
        }
    } elseif ($meta['expiry_date'] < '2000-01-01' || $meta['expiry_date'] > '2099-12-31') {
        $in->fail('expiryDate', 'Enter a valid expiry date.');
    }
    if (count($files) > 1) {
        $in->fail('files', 'Choose one file for this document.');
    }
    $in->done();
    return $meta;
}

/* An employee's document, as a download (or inline for a PDF / image). */
function document_center_employee_file(int $documentId, bool $inline): never
{
    employee_document_download($documentId, $inline);
}

/* ---------- Company Docs and Other Docs ---------- */

/* One tab's documents, newest first: [{ id, name, originalName, expiryDate, remarks, size, uploadedAt, uploadedBy }]. */
function company_documents_list(string $category = 'company'): array
{
    $rows = query(
        "SELECT c.*, (SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))), ''), NULLIF(TRIM(u.full_name), ''), u.username)
                        FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = c.uploaded_user_id) AS uploaded_by
           FROM company_documents c WHERE c.category = ? ORDER BY c.uploaded_at DESC, c.id DESC",
        [document_category($category)]
    )->fetchAll();
    return array_map(static function (array $row): array {
        $path = storage_dir() . '/' . $row['file_path'];
        return ['id' => (int) $row['id'], 'name' => (string) ($row['doc_name'] ?? ''), 'originalName' => $row['original_name'],
            'expiryDate' => $row['expiry_date'] ?? null, 'remarks' => (string) ($row['remarks'] ?? ''),
            'size' => is_file($path) ? filesize($path) : null, 'uploadedAt' => $row['uploaded_at'], 'uploadedBy' => (string) ($row['uploaded_by'] ?? '')];
    }, $rows);
}

/*
 * Upload (Company Docs, Other Docs): one file with its details, $details = { docName (required), expiryDate (required),
 * remarks }. Returns that tab's list.
 */
function company_documents_upload(array $files, string $category = 'company', array $details = []): array
{
    $category = document_category($category);
    $meta = document_store_details($details, $files);
    validate_uploads($files);
    $userId = (int) ($_SESSION['user']['id'] ?? 0);
    $stored = [];
    try {
        transaction(static function () use ($files, $userId, $category, $meta, &$stored): void {
            foreach ($files as $file) {
                [$path, $original] = store_upload($file, COMPANY_DOCUMENT_FOLDER);
                $stored[] = $path;
                query('INSERT INTO company_documents (category, doc_name, file_path, original_name, expiry_date, remarks, uploaded_user_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$category, $meta['doc_name'], $path, $original, $meta['expiry_date'], $meta['remarks'] === '' ? null : $meta['remarks'], $userId > 0 ? $userId : null]);
            }
        });
    } catch (Throwable $e) {
        foreach ($stored as $path) {
            delete_stored($path);   // no orphan files when an insert fails
        }
        throw $e;
    }
    return company_documents_list($category);
}

/*
 * The dashboard's bell and Expired Documents tile: { soon: [{ id, category, name, expiryDate, days }] (expiring within
 * DOCUMENT_EXPIRY_NOTICE_DAYS days, soonest first), expired: how many are past their expiry date, days }.
 */
function documents_expiry_notices(): array
{
    $today = date('Y-m-d');
    $until = date('Y-m-d', strtotime('+' . DOCUMENT_EXPIRY_NOTICE_DAYS . ' days'));
    // Company / Other Docs, and employees' documents (category 'employee', named "Passport · Abin Joseph").
    $soon = query(
        "SELECT id, category, IF(doc_name <> '', doc_name, original_name) AS name, expiry_date, NULL AS employee_id
           FROM company_documents WHERE expiry_date BETWEEN ? AND ?
         UNION ALL
         SELECT d.id, 'employee', CONCAT(IF(d.doc_type <> '', d.doc_type, d.original_name), ' · ', TRIM(CONCAT(e.first_name, ' ', e.last_name))),
                d.expiry_date, d.employee_id
           FROM employee_documents d JOIN employees e ON e.id = d.employee_id WHERE d.expiry_date BETWEEN ? AND ?
         ORDER BY expiry_date, id",
        [$today, $until, $today, $until]
    )->fetchAll();
    return [
        'soon' => array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'category'   => $row['category'],
            'name'       => $row['name'],
            'employeeId' => $row['employee_id'] === null ? null : (int) $row['employee_id'],
            'expiryDate' => $row['expiry_date'],
            'days'       => (int) round((strtotime($row['expiry_date']) - strtotime($today)) / 86400),
        ], $soon),
        'expired' => documents_expired_count(),
        'days'    => DOCUMENT_EXPIRY_NOTICE_DAYS,
    ];
}

/* How many documents are past their expiry date (the dashboard's Expired Documents tile). */
function documents_expired_count(): int
{
    $today = date('Y-m-d');
    return (int) query('SELECT (SELECT COUNT(*) FROM company_documents WHERE expiry_date < ?) + (SELECT COUNT(*) FROM employee_documents WHERE expiry_date < ?)',
        [$today, $today])->fetchColumn();
}

/*
 * The dashboard's Document Expiry tile (Company / Other Docs and employees' documents): { expired (past their expiry
 * date), tenDays (expiring today … in 10 days), thirtyDays (in 11 … 30 days) }. The two windows do not overlap.
 */
function documents_expiry_counts(): array
{
    $today = date('Y-m-d');
    $in10 = date('Y-m-d', strtotime('+10 days'));
    $in30 = date('Y-m-d', strtotime('+30 days'));
    $row = query(
        "SELECT SUM(expiry_date < ?) AS expired, SUM(expiry_date BETWEEN ? AND ?) AS ten, SUM(expiry_date > ? AND expiry_date <= ?) AS thirty
           FROM (SELECT expiry_date FROM company_documents WHERE expiry_date IS NOT NULL
                 UNION ALL SELECT expiry_date FROM employee_documents WHERE expiry_date IS NOT NULL) d",
        [$today, $today, $in10, $in10, $in30]
    )->fetch();
    return ['expired' => (int) $row['expired'], 'tenDays' => (int) $row['ten'], 'thirtyDays' => (int) $row['thirty']];
}

/*
 * Document › Report: every stored document (Company, Other and the employees'), soonest expiry first, those without one
 * last: [{ id, category: company | other | employee, name, originalName, expiryDate, remarks, employee: { id, code, name } | null }].
 */
function documents_report(): array
{
    $rows = query(
        "SELECT * FROM (
         SELECT c.id, c.category, c.doc_name AS name, c.original_name, c.expiry_date, c.remarks,
                NULL AS employee_id, NULL AS emp_code, NULL AS first_name, NULL AS last_name
           FROM company_documents c
         UNION ALL
         SELECT d.id, 'employee', d.doc_type, d.original_name, d.expiry_date, d.remarks, e.id, e.emp_code, e.first_name, e.last_name
           FROM employee_documents d JOIN employees e ON e.id = d.employee_id
         ) x ORDER BY x.expiry_date IS NULL, x.expiry_date, x.name, x.category, x.id"
    )->fetchAll();
    return array_map(static fn (array $row): array => [
        'id'           => (int) $row['id'],
        'category'     => $row['category'],
        'name'         => (string) ($row['name'] ?? ''),
        'originalName' => $row['original_name'],
        'expiryDate'   => $row['expiry_date'],
        'remarks'      => (string) ($row['remarks'] ?? ''),
        'employee'     => $row['employee_id'] === null ? null : ['id' => (int) $row['employee_id'], 'code' => $row['emp_code'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name'])],
    ], $rows);
}

/* Report › Edit: a stored document's name, expiry date and remarks (its file stays). One stored without an expiry date
   (Employee › Documents) may stay without. */
function document_update(bool $ofEmployee, int $id, array $details): void
{
    $row = $ofEmployee ? employee_document_row($id) : company_document_row($id);
    $meta = document_store_details($details, [], $ofEmployee ? 60 : 150, $row['expiry_date'] !== null);
    query($ofEmployee ? 'UPDATE employee_documents SET doc_type = ?, expiry_date = ?, remarks = ? WHERE id = ?'
        : 'UPDATE company_documents SET doc_name = ?, expiry_date = ?, remarks = ? WHERE id = ?',
        [$meta['doc_name'], $meta['expiry_date'], $meta['remarks'] === '' ? null : $meta['remarks'], $id]);
}

function company_document_row(int $id): array
{
    $row = query('SELECT * FROM company_documents WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Document not found.');
    }
    return $row;
}

function company_document_download(int $id, bool $inline): never
{
    $row = company_document_row($id);
    send_stored_file($row['file_path'], $row['original_name'], $inline);
}

function company_document_delete(int $id): void
{
    $row = company_document_row($id);
    query('DELETE FROM company_documents WHERE id = ?', [$id]);
    delete_stored($row['file_path']);
}
