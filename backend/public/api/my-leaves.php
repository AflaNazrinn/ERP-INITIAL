<?php
declare(strict_types=1);

/*
 * The signed-in user's own leave, for the mobile app (src/leave_approval.php). Any active login linked to an
 * employee (User Setting) may use it, whatever its permissions: it only ever reads and changes that employee's leave.
 *   GET [?status=Pending|Approved|Rejected|Cancelled] → { employee, leaveTypes, dayPortions, summary, leaves (newest first) }
 *   GET ?id=N               → one of their requests
 *   POST { leaveType, fromDate, toDate, dayPortion, reason } → apply; 201 with the request (Pending). 422 with fields
 *                             for a bad date, a resigned employee or dates overlapping another Pending / Approved request
 *   DELETE ?id=N            → cancel a Pending request; 200 with it (Cancelled). 409 once it is decided
 * 409 for a login that is not linked to an employee.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/leave_approval.php';

$method = allow_methods('GET', 'POST', 'DELETE');
$own = leave_own_employee_id();
if ($own === null) {
    json_error('This login is not linked to an employee, so it has no leave. Ask your admin to link it (User Setting).', 409);
}
if ($method === 'POST') {
    json_out(leave_apply($own, json_input(), 'app'), 201);
}
$id = query_id('id');
if ($method === 'DELETE') {
    json_out(leave_cancel_own($id ?? json_error('id is required.', 400)));
}
if ($id !== null) {
    $request = leave_request($id);
    if ($request['employee']['id'] !== $own) {
        json_error('Leave request not found.', 404);
    }
    json_out($request);
}
$status = $_GET['status'] ?? null;
json_out(leave_mine(is_string($status) ? $status : null));
