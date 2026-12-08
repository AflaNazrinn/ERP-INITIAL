<?php
declare(strict_types=1);

/*
 * Employee Management › Document (the Document Storage Center): src/document_center.php.
 *   GET ?employees=1             → every employee with their number of documents
 *   GET ?employeeId=N            → { employee, documents } of one employee
 *   GET ?employeeDoc=N           → download one employee document (&inline=1: a PDF or image opens in the browser)
 *   GET [?category=other]        → the Company Docs (or Other Docs)
 *   GET ?id=N                    → download one company / other document (&inline=1 as above)
 *   GET ?expiring=1              → { soon: documents expiring within 10 days, expired: how many have expired, days }
 *   GET ?expiry=1                → Employee Docs' Expired / Expiring in 10 days / Expiring in a month: every employee's
 *                                  documents (and passport / visa) by expiry (src/document_expiry.php); &all=1: every
 *                                  document and passport / visa date (Employee Docs' Filter: Date and Expiry)
 *   GET ?report=1                → Report: every stored document (company, other, employees'), soonest expiry first
 *   PUT ?id=N | ?employeeDoc=N { docName, expiryDate, remarks } → change a document's details (Report › Edit; not its file)
 *   POST files[] (one file), category, docName, expiryDate, remarks (multipart) → upload a Company Doc (category
 *                                  company, the default) or Other Doc (other); 201 with that tab's documents
 *   POST employeeId, files[] (one file), docName, expiryDate, remarks (multipart) → add a document to that employee's
 *                                  record (Employee › Edit shows it too); 201 with { employee, documents }
 *   DELETE ?id=N                 → remove one company / other document
 *   DELETE ?employeeDoc=N        → remove one employee document (from the employee's record: Employee › Edit too)
 * Reading needs Document's view permission, uploading its create, changing its edit, removing its delete (permissions.php).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/document_center.php';

$method = allow_methods('GET', 'POST', 'PUT', 'DELETE');
if ($method === 'POST') {
    $employeeId = $_POST['employeeId'] ?? null;
    if ($employeeId !== null) {
        if (!is_string($employeeId) || !ctype_digit($employeeId)) {
            json_error('employeeId is not valid.', 400);
        }
        json_out(document_center_employee_upload((int) $employeeId, uploaded_files('files'), [
            'docName' => $_POST['docName'] ?? '', 'expiryDate' => $_POST['expiryDate'] ?? '', 'remarks' => $_POST['remarks'] ?? '',
        ]), 201);
    }
    json_out(company_documents_upload(uploaded_files('files'), document_category($_POST['category'] ?? 'company'), [
        'docName' => $_POST['docName'] ?? '', 'expiryDate' => $_POST['expiryDate'] ?? '', 'remarks' => $_POST['remarks'] ?? '',
    ]), 201);
}
$id = query_id('id');
if ($method === 'PUT') {
    $employeeDoc = query_id('employeeDoc');
    $documentId = $employeeDoc ?? $id ?? json_error('id is required.', 400);
    document_update($employeeDoc !== null, $documentId, json_input());
    json_out(['id' => $documentId]);
}
if ($method === 'DELETE') {
    $employeeDoc = query_id('employeeDoc');
    if ($employeeDoc !== null) {
        employee_document_delete($employeeDoc);
        json_out(['employeeDoc' => $employeeDoc]);
    }
    company_document_delete($id ?? json_error('id is required.', 400));
    json_out(['id' => $id]);
}
$inline = ($_GET['inline'] ?? '') === '1';
if (isset($_GET['expiring'])) {
    json_out(documents_expiry_notices());
}
if (isset($_GET['expiry'])) {
    json_out(employee_documents_expiry(null, ($_GET['all'] ?? '') === '1'));
}
if (isset($_GET['report'])) {
    json_out(documents_report());
}
if (isset($_GET['employees'])) {
    json_out(document_center_employees());
}
$employeeId = query_id('employeeId');
if ($employeeId !== null) {
    json_out(document_center_employee($employeeId));
}
$employeeDoc = query_id('employeeDoc');
if ($employeeDoc !== null) {
    document_center_employee_file($employeeDoc, $inline);
}
if ($id !== null) {
    company_document_download($id, $inline);
}
json_out(company_documents_list(document_category($_GET['category'] ?? 'company')));
