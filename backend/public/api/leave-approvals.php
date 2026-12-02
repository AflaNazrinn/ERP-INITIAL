<?php
declare(strict_types=1);

/*
 * Employee Management › Leave Approval, for the web page and the mobile app: src/leave_approval.php.
 *   GET ?employees=1        → every employee as a card, with pendingCount
 *   GET ?employeeId=N       → that employee's page: { employee, leaves, summary, activities, documents, attendance }
 *   GET ?pending=1[&stage=Manager|HR|Admin] → the Pending requests waiting at that stage (Admin: every Pending one, for
 *                             admins), oldest first: an approver's inbox (Manager / HR / Admin Approval)
 *   GET ?decided=Approved|Rejected&stage=Manager|HR|Admin → the requests that step approved / rejected, newest first
 *                             (an approval tab's Approved / Rejected; at most 200)
 *   GET ?counts=1           → { Manager: n, HR: n, Admin: n }: how many wait for this user's decision (stages they see)
 *   GET ?id=N               → one request
 *   POST { employeeId, leaveType, fromDate, toDate, dayPortion, reason } → apply on an employee's behalf; 201 with it
 *   PUT ?id=N { action: "approve" | "reject", note, stage? } → decide a Pending request at the stage it waits at:
 *                             approve moves it on (Manager → HR → Approved; an admin's approval is final at either
 *                             stage), reject ends it. 409 when it is no longer Pending or has moved past stage; 403 for
 *                             a stage this user may not act at, or their own request
 * A request is { id, code, employee, leaveType, fromDate, toDate, halfDay, dayPortion, days, reason, status, source, appliedBy,
 * appliedAt, decidedBy, decidedAt, decisionNote, cancelledAt, canCancel, canDecide }.
 * Reading needs the view permission of Leave Approval or Leave HR Approval (or an admin); applying needs Leave Approval's
 * create; approving / rejecting needs the stage's edit: Manager Leave Approval, HR Leave HR Approval (an admin: any).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/leave_approval.php';

$method = allow_methods('GET', 'POST', 'PUT');
if ($method === 'POST') {
    $data = json_input();
    $employeeId = $data['employeeId'] ?? null;
    if (!is_int($employeeId) && !(is_string($employeeId) && ctype_digit($employeeId))) {
        json_error('employeeId is required.', 422, ['employeeId' => 'Choose the employee.']);
    }
    json_out(leave_apply((int) $employeeId, $data, 'web'), 201);
}
$id = query_id('id');
if ($method === 'PUT') {
    json_out(leave_decide($id ?? json_error('id is required.', 400), json_input()));
}
if (isset($_GET['employees'])) {
    json_out(leave_employees());
}
if (isset($_GET['pending'])) {
    $stage = $_GET['stage'] ?? null;
    json_out(leave_pending_requests(is_string($stage) && $stage !== '' ? $stage : null));
}
if (isset($_GET['decided'])) {
    json_out(leave_decided_requests((string) ($_GET['stage'] ?? ''), (string) $_GET['decided']));
}
if (isset($_GET['counts'])) {
    json_out(leave_pending_counts());
}
$employeeId = query_id('employeeId');
if ($employeeId !== null) {
    json_out(leave_employee_overview($employeeId));
}
if ($id !== null) {
    json_out(leave_request($id));
}
json_error('Ask for ?employees=1, ?employeeId=N, ?pending=1 or ?id=N.', 400);
