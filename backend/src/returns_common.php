<?php
declare(strict_types=1);

/*
 * Shared by the Return & Replacement documents (sales return, sales replacement, purchase return, purchase replacement)
 * for their lists' Filter:
 *   rr_list_extras()     the employee who made it (the user's employee; else, on purchase documents, the employee
 *                        named in Created By)
 */

/*
 * { employeeId, employeeCode, employeeName } for a document row. $createdBy: a purchase document's Created By text
 * ('' for sales documents).
 */
function rr_list_extras(array $row, string $createdBy = ''): array
{
    // A list asks once for each person (pb_format_all() in purchase_book.php), not once for each row.
    $key = 'person|' . (int) ($row['created_user_id'] ?? 0) . '|' . $createdBy;
    if (isset($GLOBALS['pb_batch'][$key])) {
        return $GLOBALS['pb_batch'][$key];
    }
    $employee = false;
    try {
        if (!empty($row['created_user_id'])) {
            $employee = query('SELECT e.id, e.emp_code, e.first_name, e.last_name FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ?',
                [(int) $row['created_user_id']])->fetch();
        }
        if (!$employee && trim($createdBy) !== '') {
            $name = preg_replace('/\s+/u', ' ', trim($createdBy));
            $employee = query("SELECT id, emp_code, first_name, last_name FROM employees
                               WHERE emp_code = ? OR TRIM(CONCAT(first_name, ' ', last_name)) = ? OR first_name = ? LIMIT 1", [$name, $name, $name])->fetch();
        }
    } catch (PDOException) {
        $employee = false;                       // no employees table yet
    }
    $person = [
        'employeeId' => $employee ? (int) $employee['id'] : null,
        'employeeCode' => $employee ? (string) $employee['emp_code'] : '',
        'employeeName' => $employee ? trim($employee['first_name'] . ' ' . $employee['last_name']) : '',
    ];
    if (isset($GLOBALS['pb_batch'])) {
        $GLOBALS['pb_batch'][$key] = $person;
    }
    return $person;
}
