<?php
declare(strict_types=1);

require_once __DIR__ . '/master_validation.php';

/*
 * Leave: employees apply for leave, Employee Management › Leave Approval approves or rejects it. Built for two clients,
 * the web page and the mobile app, so every answer is plain JSON with ISO dates and the same request shape everywhere
 * (leave_request_out). Two endpoints:
 *   api/my-leaves.php        the signed-in user's own leave (their login's employee): apply, list, cancel. Any login
 *                            linked to an employee (User Setting) may use it; no Leave Approval permission needed.
 *   api/leave-approvals.php  the approvers: every employee, one employee's page, the requests waiting at a stage,
 *                            approve / reject, apply on an employee's behalf.
 * Approval runs through the stages of the request's route (approval_route, set when it is applied for from the role of
 * the employee's login: leave_route_for): staff and accounts Manager (Leave Approval's edit) → HR (Leave HR Approval's
 * edit); a manager HR alone (HR's or an admin's approval, whichever comes first); HR (or an admin) Admin only. A Pending request waits at one stage; approving moves it to
 * the next, and the last stage's approval makes it Approved. An admin may approve (or reject) any Pending request
 * directly, at any stage: final. A manager's rejection is not final: it goes on to HR (manager_result = Rejected), who
 * may still approve it; a rejection at any other stage makes it Rejected. Nobody decides their own leave, and the
 * manager who approved a request cannot approve it again as HR (an admin may do any). Managers are told of HR's leave
 * (leave_hr_notices) but do not approve it. Its employee may cancel it while it is Pending (at any stage).
 * Two requests of one employee that are Pending or Approved may not overlap.
 */

const LEAVE_TYPES = ['Annual', 'Casual', 'Sick', 'Maternity', 'Paternity', 'Official Duty', 'Unpaid'];
// A one-day request: the whole day or half of it (Single Day on the forms).
const LEAVE_DAY_PORTIONS = ['Full Day', 'First Half', 'Second Half'];
const LEAVE_STATUSES = ['Pending', 'Approved', 'Rejected', 'Cancelled'];
// The approval stages in order: [stage => the permission whose edit decides it]. An admin decides at any stage.
const LEAVE_STAGES = [
    'Manager' => 'employee/leave-approval',
    'HR'      => 'employee/leave-hr-approval',
];
// Admin Approval: every Pending request, for the admins (their approval is final), and the last stage of a manager's
// and HR's leave (LEAVE_ROUTES).
const LEAVE_ADMIN_INBOX = 'Admin';
// The approval route by the applicant's role (User Setting): the stages in order.
const LEAVE_ROUTES = [
    'staff'   => ['Manager', 'HR'],
    'manager' => ['HR'],            // one approval: HR's, or an admin's directly
    'hr'      => ['Admin'],
];
const LEAVE_DEFAULT_ROUTE = ['Manager', 'HR'];

/* A request's route (approval_route: "Manager,HR"): its stages in order. */
function leave_route(array $row): array
{
    $route = array_values(array_filter(explode(',', (string) ($row['approval_route'] ?? '')),
        static fn (string $stage): bool => isset(LEAVE_STAGES[$stage]) || $stage === LEAVE_ADMIN_INBOX));
    return $route ?: LEAVE_DEFAULT_ROUTE;
}

/* The route for a new request of this employee, from the role of their login (User Setting): HR's and an admin's leave
   goes to the admin alone, a manager's to HR (or an admin), everyone else's to the manager then HR. */
function leave_route_for(int $employeeId): array
{
    $roles = [];
    foreach (query('SELECT role, is_admin FROM users WHERE employee_id = ?', [$employeeId])->fetchAll() as $user) {
        $roles[] = (int) ($user['is_admin'] ?? 0) === 1 ? 'admin' : (string) $user['role'];
    }
    foreach (['admin' => 'hr', 'hr' => 'hr', 'manager' => 'manager'] as $role => $route) {
        if (in_array($role, $roles, true)) {
            return LEAVE_ROUTES[$route];
        }
    }
    return LEAVE_ROUTES['staff'];
}
const LEAVE_MAX_DAYS = 365;          // one request
const LEAVE_RECENT_LIMIT = 50;       // an employee's page: the newest requests

/* A user's display name: their employee's name, else the login's full name, else the username (SQL, users u). */
const LEAVE_USER_NAME_SQL = "(SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e2.first_name, ''), ' ', COALESCE(e2.last_name, ''))), ''), NULLIF(TRIM(u.full_name), ''), u.username)
                                FROM users u LEFT JOIN employees e2 ON e2.id = u.employee_id WHERE u.id = %s)";

/* ---------- Shapes ---------- */

/* An employee as a card: { id, code, name, department, designation, status, hasPhoto, photoVersion }. */
function leave_employee_out(array $row): array
{
    return [
        'id'           => (int) $row['id'],
        'code'         => $row['emp_code'],
        'name'         => trim($row['first_name'] . ' ' . $row['last_name']),
        'department'   => $row['department'],
        'designation'  => $row['designation'],
        'status'       => $row['status'],
        'hasPhoto'     => $row['photo_path'] !== null,
        'photoVersion' => $row['photo_path'] === null ? '' : substr(md5($row['photo_path']), 0, 8),
    ];
}

/*
 * A leave request, the one shape both clients read:
 * { id, code: "LV-00012", employee: { id, code, name }, leaveType, fromDate, toDate, halfDay, dayPortion, days, reason, status,
 *   stage: "Manager" | "HR" | "Admin" (while Pending; else null), statusText: "Pending Manager" | "Pending HR" | "Approved" …,
 *   route: ["Manager", "HR"] (the stages it goes through: ["HR", "Admin"] for a manager's, ["Admin"] for HR's),
 *   approvals: [{ stage: "Manager" | "HR" | "Admin", status: "Approved" | "Rejected" | "Pending" | "Waiting" | "Skipped",
 *   by, at, note }] (its route's stages; Admin too when an admin decided it),
 *   source: "app" | "web", appliedBy, appliedAt, decidedBy, decidedAt, decisionNote, cancelledAt,
 *   canCancel (its employee may still cancel it), canDecide (the signed-in user may approve / reject it now) }.
 * Dates are YYYY-MM-DD; times YYYY-MM-DD HH:MM:SS (server time).
 */
function leave_request_out(array $row): array
{
    $pending = $row['status'] === 'Pending';
    $stages = leave_route($row);
    $managerRejected = ($row['manager_result'] ?? null) === 'Rejected';
    $stage = $pending ? ($row['stage'] ?? $stages[0]) : null;
    // Each stage: Approved (by whom, when, note), Pending (waiting there now), Waiting (a later stage), Rejected (the
    // stage that rejected it) or Skipped (never reached). An admin's decision (admin_*) is a step of its own: Approved or
    // Rejected, final.
    $approvals = [];
    $byAdmin = ($row['admin_at'] ?? null) !== null;
    $rejectedAt = null;
    if ($row['status'] === 'Rejected' && !$byAdmin) {
        foreach ($stages as $key) {
            if (($row[strtolower($key) . '_at'] ?? null) === null) {
                $rejectedAt = $key;              // the first stage that did not approve it
                break;
            }
        }
    }
    foreach ($stages as $index => $key) {
        $col = strtolower($key);
        $at = $row["{$col}_at"] ?? null;
        $step = ['stage' => $key, 'status' => 'Skipped', 'by' => null, 'at' => null, 'note' => ''];
        if ($at !== null && $key === LEAVE_ADMIN_INBOX && $row['status'] === 'Rejected') {
            $step = ['stage' => $key, 'status' => 'Rejected', 'by' => $row['admin_by'] ?? null, 'at' => $at, 'note' => (string) ($row['admin_note'] ?? '')];
        } elseif ($at !== null) {
            $result = $key === 'Manager' && ($row['manager_result'] ?? null) === 'Rejected' ? 'Rejected' : 'Approved';
            $step = ['stage' => $key, 'status' => $result, 'by' => $row["{$col}_by"] ?? null, 'at' => $at, 'note' => (string) ($row["{$col}_note"] ?? '')];
        } elseif ($stage === $key) {
            $step['status'] = 'Pending';
        } elseif ($stage !== null && $index > array_search($stage, $stages, true)) {
            $step['status'] = 'Waiting';
        } elseif ($rejectedAt === $key) {
            $step = ['stage' => $key, 'status' => 'Rejected', 'by' => $row['decided_by'] ?? null, 'at' => $row['decided_at'], 'note' => (string) ($row['decision_note'] ?? '')];
        }
        $approvals[] = $step;
    }
    if ($byAdmin && !in_array(LEAVE_ADMIN_INBOX, $stages, true)) {
        $approvals[] = ['stage' => 'Admin', 'status' => $row['status'] === 'Rejected' ? 'Rejected' : 'Approved', 'by' => $row['admin_by'] ?? null,
            'at' => $row['admin_at'], 'note' => (string) ($row['admin_note'] ?? '')];
    }
    return [
        'id'           => (int) $row['id'],
        'code'         => sprintf('LV-%05d', (int) $row['id']),
        'employee'     => ['id' => (int) $row['employee_id'], 'code' => $row['emp_code'], 'name' => trim($row['first_name'] . ' ' . $row['last_name'])],
        'leaveType'    => $row['leave_type'],
        'fromDate'     => $row['date_from'],
        'toDate'       => $row['date_to'],
        'halfDay'      => (bool) $row['half_day'],
        'dayPortion'   => $row['day_portion'] ?? ((bool) $row['half_day'] ? 'First Half' : 'Full Day'),
        'days'         => (float) $row['days'],
        'reason'       => (string) ($row['reason'] ?? ''),
        'status'       => $row['status'],
        'stage'        => $stage,
        'statusText'   => $pending ? "Pending $stage" . ($managerRejected ? ' (Manager rejected)' : '') : $row['status'],
        // The manager rejected it and it went on to HR, who may still approve it.
        'managerRejected' => $managerRejected,
        'route'        => $stages,
        'approvals'    => $approvals,
        'source'       => $row['source'],
        'appliedBy'    => (string) ($row['applied_by'] ?? ''),
        'appliedAt'    => $row['created_at'],
        'decidedBy'    => $row['decided_by'] ?? null,
        'decidedAt'    => $row['decided_at'],
        'decisionNote' => (string) ($row['decision_note'] ?? ''),
        'cancelledAt'  => $row['cancelled_at'],
        'canCancel'    => $pending && leave_own_employee_id() === (int) $row['employee_id'],
        'canDecide'    => $pending && leave_may_decide((int) $row['employee_id'], $stage, isset($row['manager_user_id']) ? (int) $row['manager_user_id'] : null),
        // Not the manager's to decide: HR's (or an admin's) leave, which goes to the admin alone (managers are told of it).
        'forAdmin'     => $stages === [LEAVE_ADMIN_INBOX],
        // Why a Pending request has no Approve / Reject for this user (null when they can decide it, or it isn't Pending).
        'waitNote'     => $pending ? leave_wait_note((int) $row['employee_id'], $stage, isset($row['manager_user_id']) ? (int) $row['manager_user_id'] : null, $stages) : null,
    ];
}

/* The reason the signed-in user can't approve / reject a Pending request at $stage, for the page to show; null if they can. */
function leave_wait_note(int $employeeId, ?string $stage, ?int $managerUserId, array $route): ?string
{
    if ($stage === null || leave_may_decide($employeeId, $stage, $managerUserId)) {
        return null;
    }
    if (leave_own_employee_id() === $employeeId) {
        return 'Your own leave: someone else approves it.';
    }
    if ($route === [LEAVE_ADMIN_INBOX]) {
        return 'For your information: only an admin approves this leave.';
    }
    if ($stage === LEAVE_ADMIN_INBOX) {
        return 'Waiting for an admin: only an admin can approve or reject it now.';
    }
    $role = current_access()['role'] ?? null;
    if ($role !== null && (LEAVE_STAGE_BARRED_ROLE[$stage] ?? null) === $role) {
        return "Waiting for $stage approval: a " . ($role === 'hr' ? 'HR' : ucfirst($role)) . " login can't approve at the $stage step (User Setting › Role).";
    }
    if ($stage === 'HR' && $managerUserId !== null && $managerUserId === leave_user_id()) {
        return 'You decided this as the manager, so another HR user (or an admin) decides it at the HR step.';
    }
    return "Waiting for $stage approval.";
}

/* Leave requests with their employee and who applied / decided; $where uses r. (leave_requests) and e. (employees). */
function leave_requests_query(string $where, array $params, string $order = 'r.created_at DESC, r.id DESC', int $limit = 0): array
{
    $rows = query(
        'SELECT r.*, e.emp_code, e.first_name, e.last_name, '
        . sprintf(LEAVE_USER_NAME_SQL, 'r.applied_user_id') . ' AS applied_by, '
        . sprintf(LEAVE_USER_NAME_SQL, 'r.decided_user_id') . ' AS decided_by, '
        . sprintf(LEAVE_USER_NAME_SQL, 'r.manager_user_id') . ' AS manager_by, '
        . sprintf(LEAVE_USER_NAME_SQL, 'r.hr_user_id') . ' AS hr_by, '
        . sprintf(LEAVE_USER_NAME_SQL, 'r.admin_user_id') . " AS admin_by
           FROM leave_requests r JOIN employees e ON e.id = r.employee_id
          WHERE $where ORDER BY $order" . ($limit > 0 ? " LIMIT $limit" : ''),
        $params
    )->fetchAll();
    return array_map('leave_request_out', $rows);
}

function leave_request(int $id): array
{
    return leave_requests_query('r.id = ?', [$id])[0] ?? throw new NotFound('Leave request not found.');
}

/* ---------- Who ---------- */

function leave_user_id(): ?int
{
    $id = (int) ($_SESSION['user']['id'] ?? 0);
    return $id > 0 ? $id : null;
}

/* The employee the signed-in login belongs to (users.employee_id), or null. */
function leave_own_employee_id(): ?int
{
    static $cache = [];
    $userId = leave_user_id();
    if ($userId === null) {
        return null;
    }
    if (!array_key_exists($userId, $cache)) {
        $id = query('SELECT employee_id FROM users WHERE id = ?', [$userId])->fetchColumn();
        $cache[$userId] = $id ? (int) $id : null;
    }
    return $cache[$userId];
}

function leave_is_admin(): bool
{
    return (bool) (current_access()['admin'] ?? false);
}

/* Whether the signed-in user may act at this stage: its permission's edit (an admin: any stage; Admin: admins only).
   The roles keep to their own step whatever is ticked: HR never decides at the Manager step (a staff request reaches HR
   only once the manager has approved it), a manager never at the HR step. */
const LEAVE_STAGE_BARRED_ROLE = ['Manager' => 'hr', 'HR' => 'manager'];
function leave_may_act_at(string $stage): bool
{
    if (leave_is_admin()) {
        return true;
    }
    if (($role = current_access()['role'] ?? null) !== null && (LEAVE_STAGE_BARRED_ROLE[$stage] ?? null) === $role) {
        return false;
    }
    return isset(LEAVE_STAGES[$stage]) && can(LEAVE_STAGES[$stage], 'edit');
}

/* Whether the signed-in user may approve / reject this employee's leave at $stage: allowed at the stage, not their own,
   and at HR not the one who approved it as the manager (two different people approve it); an admin may do any. */
function leave_may_decide(int $employeeId, ?string $stage = 'Manager', ?int $managerUserId = null): bool
{
    if ($stage === null || !leave_may_act_at($stage)) {
        return false;
    }
    if (leave_is_admin()) {
        return true;
    }
    if ($stage === 'HR' && $managerUserId !== null && $managerUserId === leave_user_id()) {
        return false;
    }
    return leave_own_employee_id() !== $employeeId;
}

/* The inboxes the signed-in user may see: Manager / HR (their permission's view), Admin (admins: every Pending one). */
function leave_visible_stages(): array
{
    $role = current_access()['role'] ?? null;   // HR does not see the Manager step, a manager not the HR step
    $stages = array_values(array_filter(array_keys(LEAVE_STAGES), static fn (string $stage): bool => can(LEAVE_STAGES[$stage], 'view')
        && (leave_is_admin() || (LEAVE_STAGE_BARRED_ROLE[$stage] ?? null) !== $role)));
    if (leave_is_admin()) {
        $stages[] = LEAVE_ADMIN_INBOX;
    }
    return $stages;
}

/*
 * The SQL (on r.) for the requests an approver may see on Leave Approval. A request reaches HR only once its manager
 * approved it: an approver who can't act at the Manager step (HR) doesn't see one that hasn't passed it yet (waiting
 * for the manager, rejected or cancelled there), unless an admin approved it. Their own leave is always shown.
 * '1' (all of them) for admins and for those who see the Manager step.
 */
function leave_reached_sql(): string
{
    if (leave_is_admin() || in_array('Manager', leave_visible_stages(), true)) {
        return '1';
    }
    $own = (int) (leave_own_employee_id() ?? 0);
    return "(r.employee_id = $own OR NOT FIND_IN_SET('Manager', r.approval_route) OR r.manager_at IS NOT NULL OR r.status = 'Approved')";
}

/* ---------- Applying, cancelling, deciding ---------- */

/*
 * Applies for leave for $employeeId: { leaveType, fromDate, toDate, dayPortion (Full Day | First Half | Second Half;
 * a half only when fromDate = toDate; halfDay: true is read as First Half), reason }.
 * Refused (422) for a resigned employee, dates the wrong way round, more than LEAVE_MAX_DAYS days, or dates that
 * overlap another Pending or Approved request of theirs. Returns the request (Pending).
 */
function leave_apply(int $employeeId, array $data, string $source): array
{
    $in = new Input($data);
    $type = $in->choice('leaveType', 'Leave type', LEAVE_TYPES, '');
    if ($type === '') {
        $in->fail('leaveType', 'Leave type is required.');
    }
    $from = $in->date('fromDate', 'From date');
    $to = $in->date('toDate', 'To date') ?? $from;
    $reason = $in->text('reason', 'Reason', 2000);
    $portion = $in->choice('dayPortion', 'Day portion', LEAVE_DAY_PORTIONS, 'Full Day');
    if ($portion === 'Full Day' && in_array($data['halfDay'] ?? false, [true, 1, '1', 'true'], true)) {
        $portion = 'First Half';
    }
    $halfDay = $portion !== 'Full Day';
    if ($from === null) {
        $in->fail('fromDate', 'From date is required.');
    } elseif ($from < '2000-01-01' || $from > '2099-12-31') {
        $in->fail('fromDate', 'Enter a valid from date.');
    }
    if ($from !== null && $to !== null) {
        if ($to < $from) {
            $in->fail('toDate', 'To date cannot be before the from date.');
        } elseif ($to > '2099-12-31') {
            $in->fail('toDate', 'Enter a valid to date.');
        }
        if ($halfDay && $to !== $from) {
            $in->fail('dayPortion', 'Half a day is for a single day: the from and to dates must be the same.');
        }
    }
    $in->done();
    $days = $halfDay ? 0.5 : (float) ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1);
    if ($days > LEAVE_MAX_DAYS) {
        throw new ValidationError(['toDate' => 'One request can be at most ' . LEAVE_MAX_DAYS . ' days.']);
    }
    $route = leave_route_for($employeeId);   // by the applicant's role: Manager → HR, HR, or Admin
    $id = transaction(static function () use ($employeeId, $type, $from, $to, $halfDay, $portion, $days, $reason, $source, $route): int {
        // The employee's row, locked: two requests applied at the same moment cannot both pass the overlap check.
        $employee = query('SELECT id, status FROM employees WHERE id = ? FOR UPDATE', [$employeeId])->fetch();
        if (!$employee) {
            throw new NotFound('Employee not found.');
        }
        if ($employee['status'] === 'Resigned') {
            throw new ValidationError(['employeeId' => 'A resigned employee cannot apply for leave.']);
        }
        $clash = query(
            "SELECT id, date_from, date_to FROM leave_requests
              WHERE employee_id = ? AND status IN ('Pending', 'Approved') AND date_from <= ? AND date_to >= ? LIMIT 1",
            [$employeeId, $to, $from]
        )->fetch();
        if ($clash) {
            throw new ValidationError(['fromDate' => sprintf('These dates overlap leave request LV-%05d (%s to %s).',
                (int) $clash['id'], date('d/m/Y', strtotime($clash['date_from'])), date('d/m/Y', strtotime($clash['date_to'])))]);
        }
        query('INSERT INTO leave_requests (employee_id, leave_type, date_from, date_to, half_day, day_portion, days, reason, source, applied_user_id, stage, approval_route)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$employeeId, $type, $from, $to, $halfDay ? 1 : 0, $portion, $days, $reason === '' ? null : $reason, $source, leave_user_id(), $route[0], implode(',', $route)]);
        return (int) db()->lastInsertId();
    });
    return leave_request($id);
}

/* The employee cancels their own Pending request. 409 once it is decided. */
function leave_cancel_own(int $id): array
{
    $own = leave_own_employee_id() ?? throw new Conflict('This login is not linked to an employee.');
    $row = query('SELECT employee_id, status FROM leave_requests WHERE id = ?', [$id])->fetch();
    if (!$row || (int) $row['employee_id'] !== $own) {
        throw new NotFound('Leave request not found.');
    }
    $done = query("UPDATE leave_requests SET status = 'Cancelled', stage = NULL, cancelled_at = NOW() WHERE id = ? AND status = 'Pending'", [$id])->rowCount();
    if ($done !== 1) {
        throw new Conflict("This request is already {$row['status']}, so it cannot be cancelled.");
    }
    return leave_request($id);
}

/*
 * Approves or rejects a Pending request at the stage it waits at: { action: "approve" | "reject", note, stage? }.
 * Approving sends it to the next stage of its route (Manager → HR); the last stage's approval makes it
 * Approved; an admin's approval makes it Approved at once (at any stage). Rejecting makes it Rejected, except a manager's (not an admin's) rejection, which sends it on to HR
 * (manager_result Rejected) to approve or reject. stage (optional) is the stage the client showed: 409 when the request
 * has moved on meanwhile, or is no longer Pending (decided, cancelled); 403 when this user may not act at its stage, or
 * for their own request (an admin may).
 */
function leave_decide(int $id, array $data): array
{
    $in = new Input($data);
    $action = $in->choice('action', 'Action', ['approve', 'reject'], '');
    if ($action === '') {
        $in->fail('action', 'Action is required (approve or reject).');
    }
    $note = $in->text('note', 'Note', 2000);
    $asked = $in->choice('stage', 'Stage', [...array_keys(LEAVE_STAGES), LEAVE_ADMIN_INBOX], '');   // the stage it waited at when shown
    $in->done();
    $row = query('SELECT employee_id, status, stage, approval_route, manager_user_id FROM leave_requests WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Leave request not found.');
    }
    if ($row['status'] !== 'Pending') {
        throw new Conflict("This request is already {$row['status']}.");
    }
    $stages = leave_route($row);
    $stage = $row['stage'] ?? $stages[0];
    if ($asked !== '' && $asked !== $stage) {
        throw new Conflict("This request has moved on: it now waits for $stage approval.");
    }
    if (!leave_may_act_at($stage)) {
        if ($stage === LEAVE_ADMIN_INBOX) {
            json_error('This request waits for an admin: only an admin can approve or reject it.', 403);
        }
        json_error("You cannot approve or reject at the $stage stage. Please contact your admin.", 403);
    }
    $managerUserId = $row['manager_user_id'] !== null ? (int) $row['manager_user_id'] : null;
    if (!leave_may_decide((int) $row['employee_id'], $stage, $managerUserId)) {
        json_error($stage === 'HR' && $managerUserId === leave_user_id()
            ? 'You decided this request as the manager: HR must decide it (another person).'
            : 'You cannot approve or reject your own leave.', 403);
    }
    // An admin decides for good, whatever the stage (their own columns); a Manager / HR approver at their stage.
    $admin = leave_is_admin();
    $col = $admin ? 'admin' : strtolower($stage);
    $next = $admin ? null : ($stages[array_search($stage, $stages, true) + 1] ?? null);
    $noteValue = $note === '' ? null : $note;
    if ($action === 'reject' && $admin) {
        $sql = "UPDATE leave_requests SET status = 'Rejected', stage = NULL, admin_user_id = ?, admin_at = NOW(), admin_note = ?,
                       decided_user_id = ?, decided_at = NOW(), decision_note = ?
                 WHERE id = ? AND status = 'Pending' AND stage = ?";
        $params = [leave_user_id(), $noteValue, leave_user_id(), $noteValue, $id, $stage];
    } elseif ($action === 'reject' && $stage === 'Manager' && $next !== null) {
        // The manager's rejection goes on to HR, who sees it and may still approve the leave.
        $sql = "UPDATE leave_requests SET stage = ?, manager_user_id = ?, manager_at = NOW(), manager_note = ?, manager_result = 'Rejected'
                 WHERE id = ? AND status = 'Pending' AND stage = ?";
        $params = [$next, leave_user_id(), $noteValue, $id, $stage];
    } elseif ($action === 'reject') {
        $sql = "UPDATE leave_requests SET status = 'Rejected', stage = NULL, decided_user_id = ?, decided_at = NOW(), decision_note = ?
                 WHERE id = ? AND status = 'Pending' AND stage = ?";
        $params = [leave_user_id(), $noteValue, $id, $stage];
    } elseif ($next !== null) {
        $result = $col === 'manager' ? ", manager_result = 'Approved'" : '';
        $sql = "UPDATE leave_requests SET stage = ?, {$col}_user_id = ?, {$col}_at = NOW(), {$col}_note = ?$result
                 WHERE id = ? AND status = 'Pending' AND stage = ?";
        $params = [$next, leave_user_id(), $noteValue, $id, $stage];
    } else {
        $sql = "UPDATE leave_requests SET status = 'Approved', stage = NULL, {$col}_user_id = ?, {$col}_at = NOW(), {$col}_note = ?,
                       decided_user_id = ?, decided_at = NOW(), decision_note = ?
                 WHERE id = ? AND status = 'Pending' AND stage = ?";
        $params = [leave_user_id(), $noteValue, leave_user_id(), $noteValue, $id, $stage];
    }
    if (query($sql, $params)->rowCount() !== 1) {
        throw new Conflict('Someone else decided this request first. Reload to see where it is now.');
    }
    return leave_request($id);
}

/* ---------- Reading ---------- */

/*
 * Approved days per leave type in $year for one employee, and how many requests are pending:
 * { year, pending, approvedDays: { Annual: 3.5, … } (every type, 0 when none), totalApprovedDays }.
 */
function leave_summary(int $employeeId, ?int $year = null, string $reached = '1'): array
{
    $year ??= (int) date('Y');
    $rows = query(
        "SELECT leave_type, SUM(days) AS days FROM leave_requests
          WHERE employee_id = ? AND status = 'Approved' AND date_from <= ? AND date_to >= ? GROUP BY leave_type",
        [$employeeId, "$year-12-31", "$year-01-01"]
    )->fetchAll();
    $approved = array_fill_keys(LEAVE_TYPES, 0.0);
    foreach ($rows as $row) {
        $approved[$row['leave_type']] = (float) $row['days'];   // an older category too (Emergency …)
    }
    return [
        'year'              => $year,
        'pending'           => (int) query("SELECT COUNT(*) FROM leave_requests r WHERE r.employee_id = ? AND r.status = 'Pending' AND $reached", [$employeeId])->fetchColumn(),
        'approvedDays'      => $approved,
        'totalApprovedDays' => array_sum($approved),
    ];
}

/*
 * What happened to one employee's leave, newest first: [{ at, kind: applied | approved | rejected | cancelled,
 * requestId, code, leaveType, by, text }].
 */
function leave_activities(int $employeeId, int $limit = 20): array
{
    $events = [];
    foreach (leave_requests_query('r.employee_id = ? AND ' . leave_reached_sql(), [$employeeId], 'r.created_at DESC, r.id DESC', LEAVE_RECENT_LIMIT) as $r) {
        $what = "{$r['leaveType']} leave, " . leave_range_text($r);
        $events[] = ['at' => $r['appliedAt'], 'kind' => 'applied', 'requestId' => $r['id'], 'code' => $r['code'], 'leaveType' => $r['leaveType'],
            'by' => $r['appliedBy'], 'text' => "Applied for $what"];
        foreach ($r['approvals'] as $step) {
            if ($step['at'] === null) {
                continue;
            }
            $final = ($step['status'] === 'Rejected' && !($step['stage'] === 'Manager' && $r['managerRejected']))
                || ($step['stage'] === 'Admin' && $r['status'] === 'Approved');
            $events[] = ['at' => $step['at'], 'kind' => strtolower($step['status']), 'requestId' => $r['id'], 'code' => $r['code'],
                'leaveType' => $r['leaveType'], 'by' => (string) $step['by'],
                'text' => ($final ? "{$step['status']} ({$step['stage']})" : "{$step['stage']} " . strtolower($step['status'])
                    . ($step['status'] === 'Rejected' ? ', sent to HR' : '')) . ": $what"];
        }
        if ($r['status'] === 'Approved' && !array_filter($r['approvals'], static fn (array $s): bool => $s['at'] !== null)) {
            // approved before the stages (one decision)
            $events[] = ['at' => $r['decidedAt'], 'kind' => 'approved', 'requestId' => $r['id'], 'code' => $r['code'],
                'leaveType' => $r['leaveType'], 'by' => (string) $r['decidedBy'], 'text' => "Approved: $what"];
        }
        if ($r['cancelledAt'] !== null) {
            $events[] = ['at' => $r['cancelledAt'], 'kind' => 'cancelled', 'requestId' => $r['id'], 'code' => $r['code'],
                'leaveType' => $r['leaveType'], 'by' => $r['employee']['name'], 'text' => "Cancelled: $what"];
        }
    }
    usort($events, static fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));
    return array_slice($events, 0, $limit);
}

function leave_range_text(array $r): string
{
    $fmt = static fn (string $d): string => date('d M', strtotime($d));
    $days = $r['days'] == 0.5 ? 'half day' : ($r['days'] == 1 ? '1 day' : rtrim(rtrim(number_format($r['days'], 1), '0'), '.') . ' days');
    return ($r['fromDate'] === $r['toDate'] ? $fmt($r['fromDate']) : $fmt($r['fromDate']) . ' – ' . $fmt($r['toDate'])) . " ($days)";
}

/*
 * Every employee as a card, with how many requests they have Pending, Approved and Rejected:
 * [{ …leave_employee_out, pendingCount, approvedCount, rejectedCount }]. Those with a pending request first, the
 * resigned last; then by name.
 */
function leave_employees(): array
{
    $rows = query(
        "SELECT e.id, e.emp_code, e.first_name, e.last_name, e.department, e.designation, e.status, e.photo_path,
                COALESCE(c.pending, 0) AS pending_count, COALESCE(c.approved, 0) AS approved_count, COALESCE(c.rejected, 0) AS rejected_count
           FROM employees e
           LEFT JOIN (SELECT employee_id, SUM(status = 'Pending') AS pending, SUM(status = 'Approved') AS approved, SUM(status = 'Rejected') AS rejected
                        FROM leave_requests r WHERE " . leave_reached_sql() . " GROUP BY employee_id) c ON c.employee_id = e.id
          ORDER BY COALESCE(c.pending, 0) = 0, e.status = 'Resigned', e.first_name, e.last_name, e.id"
    )->fetchAll();
    return array_map(static fn (array $row): array => leave_employee_out($row) + [
        'pendingCount'  => (int) $row['pending_count'],
        'approvedCount' => (int) $row['approved_count'],
        'rejectedCount' => (int) $row['rejected_count'],
    ], $rows);
}

/*
 * The Pending requests waiting at $stage (Manager, HR), or every Pending one (Admin: admins), or at every stage this
 * user may see; oldest first: an approver's inbox (Manager / HR / Admin Approval on the web and in the app). 403 for an
 * inbox they may not see.
 */
function leave_pending_requests(?string $stage = null): array
{
    $visible = leave_visible_stages();
    if ($stage !== null) {
        $inboxes = [...array_keys(LEAVE_STAGES), LEAVE_ADMIN_INBOX];
        if (!in_array($stage, $inboxes, true)) {
            throw new ValidationError(['stage' => 'Stage must be one of: ' . implode(', ', $inboxes) . '.']);
        }
        if (!in_array($stage, $visible, true)) {
            json_error("You don't have permission to see the $stage approvals. Please contact your admin.", 403);
        }
        $visible = [$stage];
    }
    if (!$visible) {
        return [];
    }
    if (in_array(LEAVE_ADMIN_INBOX, $visible, true)) {
        return leave_requests_query("r.status = 'Pending'", [], 'r.created_at, r.id');   // the admin's: all of them
    }
    $marks = implode(', ', array_fill(0, count($visible), '?'));
    return leave_requests_query("r.status = 'Pending' AND r.stage IN ($marks)", $visible, 'r.created_at, r.id');
}

/*
 * The requests a step has decided, newest first (an approval tab's Approved / Rejected): $stage Manager | HR | Admin,
 * $result Approved | Rejected. Manager: approved by the manager (moved on to HR), or rejected at the Manager step;
 * HR: approved by HR, or rejected at the HR step; Admin: decided by an admin (directly, or as its route's last stage). 403 for a tab they may not see.
 */
const LEAVE_DECIDED_LIMIT = 200;
function leave_decided_requests(string $stage, string $result): array
{
    $inboxes = [...array_keys(LEAVE_STAGES), LEAVE_ADMIN_INBOX];
    if (!in_array($stage, $inboxes, true) || !in_array($result, ['Approved', 'Rejected'], true)) {
        throw new ValidationError(['stage' => 'Stage must be one of: ' . implode(', ', $inboxes) . '; result Approved or Rejected.']);
    }
    if (!in_array($stage, leave_visible_stages(), true)) {
        json_error("You don't have permission to see the $stage approvals. Please contact your admin.", 403);
    }
    $where = match ("$stage/$result") {
        'Manager/Approved' => "r.manager_at IS NOT NULL AND COALESCE(r.manager_result, 'Approved') = 'Approved'",
        // rejected by the manager (sent on to HR), or (before that) rejected at the Manager step for good
        'Manager/Rejected' => "(r.manager_result = 'Rejected' OR (r.status = 'Rejected' AND r.manager_at IS NULL AND r.admin_at IS NULL AND FIND_IN_SET('Manager', r.approval_route)))",
        'HR/Approved'      => 'r.hr_at IS NOT NULL',
        'HR/Rejected'      => "r.status = 'Rejected' AND r.hr_at IS NULL AND r.admin_at IS NULL AND FIND_IN_SET('HR', r.approval_route)
                                AND (r.manager_at IS NOT NULL OR NOT FIND_IN_SET('Manager', r.approval_route))",
        'Admin/Approved'   => "r.admin_at IS NOT NULL AND r.status = 'Approved'",
        'Admin/Rejected'   => "r.admin_at IS NOT NULL AND r.status = 'Rejected'",
    };
    $at = ['Manager' => 'COALESCE(r.manager_at, r.decided_at)', 'HR' => 'COALESCE(r.hr_at, r.decided_at)', 'Admin' => 'r.admin_at'][$stage];
    return leave_requests_query($where, [], "$at DESC, r.id DESC", LEAVE_DECIDED_LIMIT);
}

/* How many requests wait for this user's decision, per inbox they see: { Manager: 2, HR: 0, Admin: 3 }. */
function leave_pending_counts(): array
{
    $counts = [];
    foreach (leave_visible_stages() as $stage) {
        $counts[$stage] = count(array_filter(leave_pending_requests($stage), static fn (array $r): bool => $r['canDecide']));
    }
    return $counts;
}

/*
 * For the managers (role Manager; not admins, who approve them): HR's leave, which goes to the admin alone. Once an admin
 * has approved it the manager is told (the bell: "HR leave approved by the admin"), until the leave is over; newest
 * approval first. Pending and rejected ones are not shown: the manager has nothing to do with them.
 */
function leave_hr_notices(): array
{
    if (leave_is_admin() || (current_access()['role'] ?? null) !== 'manager') {
        return [];
    }
    $own = leave_own_employee_id() ?? 0;
    return leave_requests_query("r.approval_route = 'Admin' AND r.employee_id <> ? AND r.status = 'Approved' AND r.admin_at IS NOT NULL AND r.date_to >= CURDATE()",
        [$own], 'r.admin_at DESC, r.id DESC', 50);
}

/*
 * Documents Expiry on an employee's page: their documents (Employee › Documents, Document Center) and the passport and
 * visa expiry of their record, that have expired or expire within a month (today + 1 calendar month, that day too):
 * { expired, tenDays (today … +10 days), month (after that, up to a month), items: [{ id (a document's, else null),
 *   name, kind: "document" | "passport" | "visa", fileName, expiryDate, daysLeft (negative once expired),
 *   bucket: "expired" | "tenDays" | "month" }] } (soonest first: the expired ones first).
 */
function leave_documents_expiry(int $employeeId, array $employee): array
{
    $today = new DateTimeImmutable('today');
    $in10 = $today->modify('+10 days')->format('Y-m-d');
    $month = $today->modify('+1 month')->format('Y-m-d');
    $items = [];
    foreach (query('SELECT id, doc_type, original_name, expiry_date FROM employee_documents
                     WHERE employee_id = ? AND expiry_date IS NOT NULL AND expiry_date <= ?', [$employeeId, $month])->fetchAll() as $doc) {
        $items[] = ['id' => (int) $doc['id'], 'name' => (string) $doc['doc_type'], 'kind' => 'document',
            'fileName' => (string) $doc['original_name'], 'expiryDate' => $doc['expiry_date']];
    }
    foreach (['passport_expiry' => ['passport', 'Passport'], 'visa_expiry' => ['visa', 'Visa']] as $col => [$kind, $name]) {
        $date = $employee[$col] ?? null;
        if ($date !== null && $date !== '' && $date <= $month) {
            $items[] = ['id' => null, 'name' => $name, 'kind' => $kind, 'fileName' => '', 'expiryDate' => $date];
        }
    }
    $counts = ['expired' => 0, 'tenDays' => 0, 'month' => 0];
    foreach ($items as &$item) {
        $item['daysLeft'] = (int) $today->diff(new DateTimeImmutable($item['expiryDate']))->format('%r%a');
        $item['bucket'] = $item['daysLeft'] < 0 ? 'expired' : ($item['expiryDate'] <= $in10 ? 'tenDays' : 'month');
        $counts[$item['bucket']]++;
    }
    unset($item);
    usort($items, static fn (array $a, array $b): int => [$a['expiryDate'], $a['name']] <=> [$b['expiryDate'], $b['name']]);
    return $counts + ['items' => $items];
}

/*
 * One employee's page: { employee: { …card, dateOfBirth }, leaves: [requests, Pending first, then newest],
 * summary (leave_summary), activities (leave_activities), documents (leave_documents_expiry),
 * attendance: { days: { Mon … Sun: percent|null }, monthlyAverage } (attendance is not built yet: null) }.
 */
function leave_employee_overview(int $id): array
{
    $row = query('SELECT id, emp_code, first_name, last_name, department, designation, status, photo_path, date_of_birth, passport_expiry, visa_expiry FROM employees WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Employee not found.');
    }
    return [
        'employee'   => leave_employee_out($row) + ['dateOfBirth' => $row['date_of_birth']],
        'leaves'     => leave_requests_query('r.employee_id = ? AND ' . leave_reached_sql(), [$id], "r.status = 'Pending' DESC, r.created_at DESC, r.id DESC", LEAVE_RECENT_LIMIT),
        'summary'    => leave_summary($id, null, leave_reached_sql()),
        'activities' => leave_activities($id),
        'documents'  => leave_documents_expiry($id, $row),
        'attendance' => ['days' => array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], null), 'monthlyAverage' => null],
    ];
}

/*
 * The signed-in user's own leave (the app's home): { employee, leaveTypes, dayPortions, summary, leaves: [newest first] }.
 * ?status= narrows the list. 409 when the login is not linked to an employee.
 */
function leave_mine(?string $status = null): array
{
    $id = leave_own_employee_id() ?? throw new Conflict('This login is not linked to an employee, so it has no leave. Ask your admin to link it (User Setting).');
    $row = query('SELECT id, emp_code, first_name, last_name, department, designation, status, photo_path FROM employees WHERE id = ?', [$id])->fetch();
    $where = 'r.employee_id = ?';
    $params = [$id];
    if ($status !== null && in_array($status, LEAVE_STATUSES, true)) {
        $where .= ' AND r.status = ?';
        $params[] = $status;
    }
    return [
        'employee'   => leave_employee_out($row),
        'leaveTypes' => LEAVE_TYPES,
        'dayPortions' => LEAVE_DAY_PORTIONS,
        'summary'    => leave_summary($id),
        'leaves'     => leave_requests_query($where, $params),
    ];
}
