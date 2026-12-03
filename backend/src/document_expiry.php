<?php
declare(strict_types=1);

/*
 * Employees' documents by expiry, for Document › Employee Docs (every employee: Expired, Expiring in 10 days,
 * Expiring in a month) and Leave Approval's Documents Expiry (one employee). It covers the documents on their records
 * (employee_documents: Employee › Documents, Document Center) and the passport and visa expiry dates of the records.
 */

/*
 * The documents that have expired or expire within a month (today + 1 calendar month, that day too), of one employee
 * or of every one ($all: every document and passport / visa date, also bucket "later" or "none" (no expiry date),
 * daysLeft null then): { expired, tenDays (today … +10 days), month (after that, up to a month),
 * items: [{ id (a document's, else null), name, kind: "document" | "passport" | "visa", fileName, expiryDate,
 *   daysLeft (negative once expired), bucket: "expired" | "tenDays" | "month", uploadedAt (documents only),
 *   employee: { id, code, name, status } }] }, soonest first (the expired ones first).
 */
function employee_documents_expiry(?int $employeeId = null, bool $all = false): array
{
    $today = new DateTimeImmutable('today');
    $in10 = $today->modify('+10 days')->format('Y-m-d');
    $month = $today->modify('+1 month')->format('Y-m-d');
    $only = $employeeId === null ? '' : ' AND e.id = ?';
    $params = $employeeId === null ? [] : [$employeeId];
    // $all: every document (any expiry, or none) and every passport / visa date, for Employee Docs' Filter.
    $docCap = $all ? '' : ' AND d.expiry_date IS NOT NULL AND d.expiry_date <= ?';
    $ppCap = $all ? '' : ' AND e.passport_expiry <= ?';
    $visaCap = $all ? '' : ' AND e.visa_expiry <= ?';
    $cap = $all ? [] : [$month];
    $rows = query(
        "SELECT * FROM (
         SELECT d.id, 'document' AS kind, d.doc_type AS name, d.original_name AS file_name, d.expiry_date, d.uploaded_at,
                e.id AS employee_id, e.emp_code, e.first_name, e.last_name, e.status
           FROM employee_documents d JOIN employees e ON e.id = d.employee_id
          WHERE 1 = 1$docCap$only
         UNION ALL
         SELECT NULL, 'passport', 'Passport', '', e.passport_expiry, NULL, e.id, e.emp_code, e.first_name, e.last_name, e.status
           FROM employees e WHERE e.passport_expiry IS NOT NULL$ppCap$only
         UNION ALL
         SELECT NULL, 'visa', 'Visa', '', e.visa_expiry, NULL, e.id, e.emp_code, e.first_name, e.last_name, e.status
           FROM employees e WHERE e.visa_expiry IS NOT NULL$visaCap$only
         ) x ORDER BY x.expiry_date IS NULL, x.expiry_date, x.name",
        [...$cap, ...$params, ...$cap, ...$params, ...$cap, ...$params]
    )->fetchAll();
    $counts = ['expired' => 0, 'tenDays' => 0, 'month' => 0];
    $items = [];
    foreach ($rows as $row) {
        $expiry = $row['expiry_date'];
        $days = $expiry === null ? null : (int) $today->diff(new DateTimeImmutable($expiry))->format('%r%a');
        // later (after a month) and none (no expiry date) only come with $all.
        $bucket = $expiry === null ? 'none' : ($days < 0 ? 'expired' : ($expiry <= $in10 ? 'tenDays' : ($expiry <= $month ? 'month' : 'later')));
        if (isset($counts[$bucket])) {
            $counts[$bucket]++;
        }
        $items[] = [
            'id'         => $row['id'] === null ? null : (int) $row['id'],
            'name'       => (string) $row['name'],
            'kind'       => $row['kind'],
            'fileName'   => (string) $row['file_name'],
            'expiryDate' => $expiry,
            'daysLeft'   => $days,
            'bucket'     => $bucket,
            'uploadedAt' => $row['uploaded_at'],
            'employee'   => ['id' => (int) $row['employee_id'], 'code' => $row['emp_code'],
                'name' => trim($row['first_name'] . ' ' . $row['last_name']), 'status' => $row['status']],
        ];
    }
    return $counts + ['items' => $items];
}
