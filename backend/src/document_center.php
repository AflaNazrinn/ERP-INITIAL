<?php
declare(strict_types=1);

require_once __DIR__ . '/employees.php';

/*
 * Employee Management › Document (the Document Storage Center).
 *   Employee Docs: every employee with the number of documents on their record (Employee › Documents), one employee's
 *                  documents, Add documents and Delete: both on the employee's record, so Employee › Edit and the
 *                  profile show the same documents.
 *   Company Docs:  the company's own files (company_documents), uploaded and removed here.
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
function document_center_employee_upload(int $employeeId, array $files, array $types): array
{
    employee_documents_upload($employeeId, $files, $types);
    return document_center_employee($employeeId);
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
    $in = new Input($details);
    $meta = [
        'doc_name'    => $in->text('docName', 'Document name', 150, true),
        'expiry_date' => $in->date('expiryDate', 'Expiry date'),
        'remarks'     => $in->text('remarks', 'Remarks', 2000),
    ];
    if ($meta['expiry_date'] === null) {
        $in->fail('expiryDate', 'Expiry date is required.');
    } elseif ($meta['expiry_date'] < '2000-01-01' || $meta['expiry_date'] > '2099-12-31') {
        $in->fail('expiryDate', 'Enter a valid expiry date.');
    }
    if (count($files) > 1) {
        $in->fail('files', 'Choose one file for this document.');
    }
    $in->done();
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
    $soon = query(
        'SELECT id, category, doc_name, original_name, expiry_date FROM company_documents
          WHERE expiry_date BETWEEN ? AND ? ORDER BY expiry_date, id',
        [$today, $until]
    )->fetchAll();
    return [
        'soon' => array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'category'   => $row['category'],
            'name'       => $row['doc_name'] !== '' ? $row['doc_name'] : $row['original_name'],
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
    return (int) query('SELECT COUNT(*) FROM company_documents WHERE expiry_date < ?', [date('Y-m-d')])->fetchColumn();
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
