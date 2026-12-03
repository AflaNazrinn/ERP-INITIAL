<?php
declare(strict_types=1);

require_once __DIR__ . '/employees.php';
require_once __DIR__ . '/sales_book.php';   // PB_CURRENCIES, sb_rate(): a loan may be asked in another currency

/*
 * Employee Management › Loan Request and Loan Approval: loan and salary advance requests (loan_requests,
 * loan_request_events).
 *
 * The employee asks (Loan Request › Create a Request): loan type, amount, number of installments, deduction start,
 * reason. At most LOAN_SALARY_SHARE of their basic salary when one is on their record. The steps it then takes depend
 * on who asks: the Role on User Setting of the login linked to the employee (route, kept on the request):
 *   staff     Manager → HR → Accounts pays
 *   manager   Accounts verifies → HR → Accounts pays
 *   accounts  HR → Accounts pays
 *   hr        Accounts verifies → Admin → Accounts pays
 * At each approval step (manager, verify, hr, admin) the approver approves as asked (→ the next step), changes the
 * terms with a remark (→ revised: back to the employee, who accepts them, on to the step after, or declines them →
 * declined) or rejects with a remark (→ rejected). At the paying step (Accounts) the terms
 * may change once more and the loan is paid (→ paid), or rejected. The employee may cancel a request until its first
 * step has opened it (→ cancelled).
 *
 * Who: the manager's step needs Loan Approval's edit permission, HR's Loan HR Approval's, the admin step an admin;
 * the view permissions show the lists. Accounts (verify and pay) is the Accounts team's: Role Accounts on User Setting,
 * no permission needed. Admins see the Accounts list but do not pay.
 * Nobody approves (or verifies) their own request; paying, which comes after the others have approved it, is the
 * Accounts team's even on an Accounts employee's own loan (there may be only one person in Accounts). Every step is kept in loan_request_events (the request's history).
 */

const LOAN_TYPES = ['Salary Advance', 'Personal Loan', 'Emergency Loan', 'Other'];
const LOAN_STATUSES = ['pending_manager', 'pending_verify', 'pending_hr', 'pending_admin', 'revised', 'pending_accounts', 'paid', 'rejected', 'declined', 'cancelled'];
const LOAN_SALARY_SHARE = 0.6;                 // a request may be at most 60% of the basic salary
const LOAN_MAX_INSTALLMENTS = 60;
const LOAN_MAX_AMOUNT = '9999999.999';
const LOAN_MANAGER_KEY = 'employee/loan-approval';
const LOAN_HR_KEY = 'employee/loan-hr';
const LOAN_ACCOUNTS_KEY = 'employee/loan-payment';
// The steps: the status a request waits in there, the columns of whoever takes it (prefix_user_id, _remarks, _at,
// _seen_at), what it is called, and whether it pays (pay: the Accounts team only) or approves (the others).
const LOAN_STEPS = [
    'manager'   => ['status' => 'pending_manager',  'col' => 'manager',  'label' => 'Manager Approval',      'who' => 'the manager', 'pays' => false],
    'verify'    => ['status' => 'pending_verify',   'col' => 'verify',   'label' => 'Accounts Verification', 'who' => 'Accounts',    'pays' => false],
    'hr'        => ['status' => 'pending_hr',       'col' => 'hr',       'label' => 'HR Approval',           'who' => 'HR',          'pays' => false],
    'admin'     => ['status' => 'pending_admin',    'col' => 'admin',    'label' => 'Admin Approval',        'who' => 'the admin',   'pays' => false],
    'pay'       => ['status' => 'pending_accounts', 'col' => 'accounts', 'label' => 'Payment',               'who' => 'Accounts',    'pays' => true],
];
// Who asks (their login's Role) → the steps their request takes, in order.
const LOAN_ROUTES = [
    'staff'    => ['manager', 'hr', 'pay'],
    'manager'  => ['verify', 'hr', 'pay'],
    'accounts' => ['hr', 'pay'],
    'hr'       => ['verify', 'admin', 'pay'],
];

/* The request's route (an unknown one: staff's). */
function loan_route(array $row): array
{
    return LOAN_ROUTES[$row['route'] ?? 'staff'] ?? LOAN_ROUTES['staff'];
}

/* The step the request waits at now (null: it waits for none: revised, paid, closed). */
function loan_current_step(array $row): ?string
{
    foreach (loan_route($row) as $step) {
        if (LOAN_STEPS[$step]['status'] === $row['status']) {
            return $step;
        }
    }
    return null;
}

/* The status after $step on the request's route (paid after the last). */
function loan_status_after(array $row, string $step): string
{
    $route = loan_route($row);
    $at = array_search($step, $route, true);
    $next = $at === false ? null : ($route[$at + 1] ?? null);
    return $next === null ? 'paid' : LOAN_STEPS[$next]['status'];
}

/* The route a new request for this employee takes: the Role of the login linked to them (none, or Staff / Admin: staff). */
function loan_route_for(int $employeeId): string
{
    $role = query('SELECT role FROM users WHERE employee_id = ? LIMIT 1', [$employeeId])->fetchColumn();
    return in_array($role, ['manager', 'hr', 'accounts'], true) ? (string) $role : 'staff';
}

/*
 * May this user take this step? By their Role on User Setting, not by ticked permissions: Manager Approval is the
 * managers', HR Approval HR's, verifying and paying the Accounts team's. An admin takes every approval (manager, verify,
 * HR, admin); paying stays the Accounts team's alone.
 */
function loan_may_take(string $step): bool
{
    return match ($step) {
        'manager'          => loan_has_role('manager') || loan_is_admin(),
        'verify'           => loan_is_accounts_team('edit') || loan_is_admin(),
        'pay'              => loan_is_accounts_team('edit'),
        'hr'               => loan_has_role('hr') || loan_is_admin(),
        'admin'            => loan_is_admin(),
        default            => false,
    };
}

/* Is the signed-in user an active, non-admin login with this Role on User Setting (manager, hr, accounts)? */
function loan_has_role(string $role): bool
{
    $access = current_access();
    return $access !== null && $access['active'] && !$access['admin'] && $access['role'] === $role;
}

function loan_is_admin(): bool
{
    return (bool) (current_access()['admin'] ?? false);
}

/*
 * Is this user in the Accounts team? Their Role on User Setting is Accounts: that alone lets them see the Accounts list,
 * verify and pay, with no permission needed. Nobody else pays, whatever is ticked for them (Loan Payment's permission
 * does not make HR or a manager a payer), and admins do not pay. ($action: view or edit, the same for the team.)
 */
function loan_is_accounts_team(string $action = 'edit'): bool
{
    return loan_has_role('accounts');
}

/* Is this request the signed-in user's own (their employee's)? They take no step on it. */
function loan_is_own_employee(array $row, ?int $ownEmployeeId): bool
{
    return $ownEmployeeId !== null && (int) $row['employee_id'] === $ownEmployeeId;
}

/* The step this user may take on the request now, or null. Not an approval on their own request (paying is allowed). */
function loan_my_step(array $row, ?int $ownEmployeeId): ?string
{
    $step = loan_current_step($row);
    if ($step === null || !loan_may_take($step)) {
        return null;
    }
    return LOAN_STEPS[$step]['pays'] || !loan_is_own_employee($row, $ownEmployeeId) ? $step : null;
}

/* May the employee still cancel it? While it waits at its first step and that step has not opened it. */
function loan_can_cancel(array $row): bool
{
    $first = loan_route($row)[0];
    return $row['status'] === LOAN_STEPS[$first]['status'] && ($row[LOAN_STEPS[$first]['col'] . '_seen_at'] ?? null) === null;
}

/* The signed-in user's id and their employee (null when the login has none). */
function loan_user_id(): int
{
    return (int) ($_SESSION['user']['id'] ?? 0);
}

function loan_own_employee_id(): ?int
{
    static $cache = [];                          // read once a request (every listed row asks)
    $user = loan_user_id();
    if (!array_key_exists($user, $cache)) {
        $id = query('SELECT employee_id FROM users WHERE id = ?', [$user])->fetchColumn();
        $cache[$user] = $id === false || $id === null ? null : (int) $id;
    }
    return $cache[$user];
}

/* May this user raise a request for another employee? Admins, and managers with Loan Approval's create permission. */
function loan_can_raise_for_others(): bool
{
    return can(LOAN_MANAGER_KEY, 'create');
}

/* What this user may do on the page: { self, forOthers, manager / hr / accounts: { view, edit } }. */
function loan_access(): array
{
    return [
        'self'      => loan_own_employee_id() !== null,
        'forOthers' => loan_can_raise_for_others(),
        // Each step's list: its Role (Manager, HR) and admins; ticked permissions no longer make anyone an approver.
        'manager'  => ['view' => loan_has_role('manager') || loan_is_admin(), 'edit' => loan_has_role('manager') || loan_is_admin()],
        'hr'       => ['view' => loan_has_role('hr') || loan_is_admin(), 'edit' => loan_has_role('hr') || loan_is_admin()],
        // Accounts' list: the Accounts team, and admins to follow it (they see it but do not pay: edit is the team's).
        'accounts' => ['view' => loan_is_accounts_team('view') || loan_is_admin(), 'edit' => loan_is_accounts_team('edit')],
        'admin'    => ['view' => loan_is_admin(), 'edit' => loan_is_admin()],
    ];
}

function loan_denied(): never
{
    json_error(PERMISSION_DENIED, 403);
}

/* The largest amount this basic salary allows (null: no basic salary on the record, no limit). */
function loan_limit(?string $basicSalary): ?string
{
    if ($basicSalary === null || (float) $basicSalary <= 0) {
        return null;
    }
    return number_format(floor((float) $basicSalary * LOAN_SALARY_SHARE * 1000) / 1000, 3, '.', '');
}

/* amount / installments, to 3 decimals. */
function loan_installment(string $amount, int $installments): string
{
    return number_format(round((float) $amount / max(1, $installments), 3), 3, '.', '');
}

const LOAN_SELECT = "SELECT l.*, e.emp_code, e.first_name, e.last_name, e.designation, e.department, e.status AS employee_status, e.photo_path,
        (SELECT COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) FROM users u WHERE u.id = l.manager_user_id) AS manager_name,
        (SELECT COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) FROM users u WHERE u.id = l.hr_user_id) AS hr_name,
        (SELECT COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) FROM users u WHERE u.id = l.accounts_user_id) AS accounts_name,
        (SELECT COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) FROM users u WHERE u.id = l.verify_user_id) AS verify_name,
        (SELECT COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) FROM users u WHERE u.id = l.admin_user_id) AS admin_name
   FROM loan_requests l JOIN employees e ON e.id = l.employee_id";

function loan_format(array $row): array
{
    $money = static fn (?string $value): ?string => $value === null ? null : number_format((float) $value, 3, '.', '');
    return [
        'id'          => (int) $row['id'],
        'loanNo'      => $row['loan_no'],
        'employee'    => [
            'id'           => (int) $row['employee_id'],
            'code'         => $row['emp_code'],
            'name'         => trim($row['first_name'] . ' ' . $row['last_name']),
            'designation'  => $row['designation'],
            'department'   => $row['department'],
            'status'       => $row['employee_status'],
            'hasPhoto'     => $row['photo_path'] !== null,
            'photoVersion' => $row['photo_path'] === null ? '' : substr(md5($row['photo_path']), 0, 8),
        ],
        'loanType'    => $row['loan_type'],
        'currency'    => $row['currency'],
        'requestDate' => $row['request_date'],
        'requested'   => [
            'amount'            => $money($row['requested_amount']),
            'installments'      => (int) $row['requested_installments'],
            'installmentAmount' => $money($row['requested_installment_amount']),
        ],
        'amount'            => $money($row['amount']),
        'installments'      => (int) $row['installments'],
        'installmentAmount' => $money($row['installment_amount']),
        'startMonth'        => $row['start_month'] === null ? null : (int) $row['start_month'],
        'startYear'         => $row['start_year'] === null ? null : (int) $row['start_year'],
        'autoDeduct'        => (bool) $row['auto_deduct'],
        'reason'            => $row['reason'],
        'basicSalary'       => $money($row['basic_salary']),
        'status'            => $row['status'],
        'revisedStage'      => $row['revised_stage'] ?? null,   // who changed the terms: manager, verify, hr or admin
        // The route (who asked) and its steps in order, where it waits now, and what this user may do on it.
        'route'             => $row['route'] ?? 'staff',
        'steps'             => array_map(static fn (string $step): array => ['key' => $step, 'label' => LOAN_STEPS[$step]['label'],
            'who' => LOAN_STEPS[$step]['who'], 'pays' => LOAN_STEPS[$step]['pays'],
            'seenAt' => $row[LOAN_STEPS[$step]['col'] . '_seen_at'] ?? null], loan_route($row)),
        'waitingAt'         => loan_current_step($row),
        'myStep'            => loan_my_step($row, loan_own_employee_id()),
        'canCancel'         => loan_can_cancel($row),
        'verifyRemarks'     => (string) ($row['verify_remarks'] ?? ''),
        'verifyBy'          => (string) ($row['verify_name'] ?? ''),
        'adminRemarks'      => (string) ($row['admin_remarks'] ?? ''),
        'adminBy'           => (string) ($row['admin_name'] ?? ''),
        // When each approver first opened it (Review): the employee's tracker says "Seen by …".
        'managerSeenAt'     => $row['manager_seen_at'] ?? null,
        'hrSeenAt'          => $row['hr_seen_at'] ?? null,
        'accountsSeenAt'    => $row['accounts_seen_at'] ?? null,
        'hrRemarks'         => (string) ($row['hr_remarks'] ?? ''),
        'hrBy'              => (string) ($row['hr_name'] ?? ''),
        'hrAt'              => $row['hr_at'] ?? null,
        'managerRemarks'    => (string) ($row['manager_remarks'] ?? ''),
        'managerBy'         => (string) ($row['manager_name'] ?? ''),
        'managerAt'         => $row['manager_at'],
        'employeeAnsweredAt' => $row['employee_response_at'],
        'accountsRemarks'   => (string) ($row['accounts_remarks'] ?? ''),
        'accountsBy'        => (string) ($row['accounts_name'] ?? ''),
        'paymentReference'  => $row['payment_reference'],
        'paidAt'            => $row['paid_at'],
        'createdAt'         => $row['created_at'],
        'updatedAt'         => $row['updated_at'],
        'raisedByMe'        => $row['created_user_id'] !== null && (int) $row['created_user_id'] === loan_user_id(),
        'rejection'         => loan_rejection($row),
    ];
}

/* A rejected request: who rejected it, at which step (manager, verify, hr, admin, pay), when and why; else null. */
function loan_rejection(array $row): ?array
{
    if ($row['status'] !== 'rejected') {
        return null;
    }
    $event = query(
        "SELECT v.stage, v.remarks, v.created_at,
                (SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))), ''), NULLIF(TRIM(u.full_name), ''), u.username)
                   FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = v.user_id) AS user_name
           FROM loan_request_events v WHERE v.loan_id = ? AND v.action = 'rejected' ORDER BY v.id DESC LIMIT 1",
        [(int) $row['id']]
    )->fetch();
    if (!$event) {
        return null;
    }
    return ['step' => $event['stage'] === 'accounts' ? 'pay' : $event['stage'], 'by' => (string) ($event['user_name'] ?? ''),
        'at' => $event['created_at'], 'remarks' => (string) ($event['remarks'] ?? '')];
}

/* A request with its steps (events): My Requests draws each card's tracker from them. */
function loan_format_tracked(array $row): array
{
    return loan_format($row) + ['events' => loan_events((int) $row['id'])];
}

/* May this user answer for the request's employee (cancel, accept or decline)? Its employee, or whoever raised it. */
function loan_is_mine(array $row, ?int $ownEmployeeId): bool
{
    return ($ownEmployeeId !== null && (int) $row['employee_id'] === $ownEmployeeId)
        || ($row['created_user_id'] !== null && (int) $row['created_user_id'] === loan_user_id());
}

function loan_row(int $id, bool $lock = false): array
{
    $row = query(LOAN_SELECT . ' WHERE l.id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch();
    if (!$row) {
        throw new NotFound('Loan request not found.');
    }
    return $row;
}

/* The request's steps, oldest first. */
function loan_events(int $id): array
{
    $rows = query(
        "SELECT v.*, (SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))), ''), NULLIF(TRIM(u.full_name), ''), u.username)
                        FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = v.user_id) AS user_name
           FROM loan_request_events v WHERE v.loan_id = ? ORDER BY v.id",
        [$id]
    )->fetchAll();
    return array_map(static fn (array $row): array => [
        'action'            => $row['action'],
        'stage'             => $row['stage'],
        'status'            => $row['status'],
        'by'                => (string) ($row['user_name'] ?? ''),
        'amount'            => $row['amount'] === null ? null : number_format((float) $row['amount'], 3, '.', ''),
        'installments'      => $row['installments'] === null ? null : (int) $row['installments'],
        'installmentAmount' => $row['installment_amount'] === null ? null : number_format((float) $row['installment_amount'], 3, '.', ''),
        'startMonth'        => $row['start_month'] === null ? null : (int) $row['start_month'],
        'startYear'         => $row['start_year'] === null ? null : (int) $row['start_year'],
        'remarks'           => (string) ($row['remarks'] ?? ''),
        'at'                => $row['created_at'],
    ], $rows);
}

function loan_event(int $loanId, string $action, string $stage, string $status, ?array $terms, string $remarks): void
{
    query(
        'INSERT INTO loan_request_events (loan_id, action, stage, status, user_id, amount, installments, installment_amount, start_month, start_year, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$loanId, $action, $stage, $status, loan_user_id() ?: null, $terms['amount'] ?? null, $terms['installments'] ?? null,
            $terms['installment_amount'] ?? null, $terms['start_month'] ?? null, $terms['start_year'] ?? null, $remarks === '' ? null : $remarks]
    );
}

/*
 * One request with its history: its employee, the manager, HR or Accounts (with view) may read it.
 * $as (manager, hr, accounts): opened from that tab's Review. When the request waits for that step and this user may
 * take it, the first opening is noted ({stage}_seen_at): the employee's tracker shows it, and they can no longer cancel.
 */
function loan_find(int $id, ?string $as = null): array
{
    $row = loan_row($id);
    if (!loan_visible($row)) {
        loan_denied();
    }
    // Opened from an approver's list by whoever may take the step it waits at: that step has seen it.
    $step = $as !== null ? loan_my_step($row, loan_own_employee_id()) : null;
    if ($step !== null) {
        $col = LOAN_STEPS[$step]['col'] . '_seen_at';
        if (($row[$col] ?? null) === null) {
            query("UPDATE loan_requests SET $col = NOW() WHERE id = ? AND $col IS NULL", [$id]);
            $row = loan_row($id);
        }
    }
    return loan_format($row) + ['events' => loan_events($id)];
}

/* ---------- My Requests ---------- */

/* The signed-in employee, their limit and requests: { employee, limit, owed, loans } ({ employee: null } without one). */
function loans_mine(): array
{
    $employeeId = loan_own_employee_id();
    $forOthers = loan_can_raise_for_others();
    if ($employeeId === null) {
        // No employee on this sign-in: the requests it raised for employees (admins, managers).
        $loans = $forOthers ? array_map('loan_format_tracked', query(LOAN_SELECT . ' WHERE l.created_user_id = ? ORDER BY l.id DESC', [loan_user_id()])->fetchAll()) : [];
        return ['employee' => null, 'forOthers' => $forOthers, 'loans' => $loans, 'owed' => '0.000', 'limit' => null,
            'share' => LOAN_SALARY_SHARE, 'currency' => company_base_currency()];
    }
    $employee = employee_row($employeeId);
    $loans = array_map('loan_format_tracked', query(LOAN_SELECT . ' WHERE l.employee_id = ? OR l.created_user_id = ? ORDER BY l.id DESC', [$employeeId, loan_user_id()])->fetchAll());
    $owed = 0.0;
    foreach ($loans as $loan) {
        if ($loan['status'] === 'paid' && $loan['employee']['id'] === $employeeId) {
            $owed += (float) $loan['amount'];
        }
    }
    $basic = $employee['basic_salary'] === null ? null : number_format((float) $employee['basic_salary'], 3, '.', '');
    return [
        'employee' => [
            'id'           => $employeeId,
            'code'         => $employee['emp_code'],
            'name'         => trim($employee['first_name'] . ' ' . $employee['last_name']),
            'designation'  => $employee['designation'],
            'department'   => $employee['department'],
            'status'       => $employee['status'],
            'hasPhoto'     => $employee['photo_path'] !== null,
            'photoVersion' => $employee['photo_path'] === null ? '' : substr(md5($employee['photo_path']), 0, 8),
            'basicSalary'  => $basic,
        ],
        'forOthers' => $forOthers,
        'limit'    => loan_limit($basic),
        'share'    => LOAN_SALARY_SHARE,
        'owed'     => number_format($owed, 3, '.', ''),
        'currency' => company_base_currency(),
        'loans'    => $loans,
    ];
}

/*
 * The terms in a payload: amount, installments, startMonth, startYear (installmentAmount is worked out from them).
 * Returns [amount, installments, installment_amount, start_month, start_year] as columns.
 */
function loan_terms(Input $in): array
{
    $amount = $in->decimal('amount', 'Amount', 10, 3, true, LOAN_MAX_AMOUNT);
    if ($amount !== null && (float) $amount <= 0) {
        $in->fail('amount', 'Amount must be more than zero.');
    }
    $installments = $in->whole('installments', 'Number of installments', true, LOAN_MAX_INSTALLMENTS);
    if ($installments !== null && $installments < 1) {
        $in->fail('installments', 'Number of installments must be at least 1.');
    }
    $month = $in->whole('startMonth', 'Deduction start month', false, 12);
    if ($month === 0) {
        $in->fail('startMonth', 'Choose a month.');
    }
    $year = $in->whole('startYear', 'Deduction start year', false, 2099);
    if ($year !== null && $year < 2000) {
        $in->fail('startYear', 'Enter a year such as ' . date('Y') . '.');
    }
    if ($month !== null && $year === null) {
        $in->fail('startYear', 'Enter the year deductions start.');
    } elseif ($year !== null && $month === null) {
        $in->fail('startMonth', 'Choose the month deductions start.');
    }
    return [
        'amount'             => $amount,
        'installments'       => $installments,
        'installment_amount' => $amount !== null && $installments ? loan_installment($amount, $installments) : null,
        'start_month'        => $month,
        'start_year'         => $year,
    ];
}

/* Employees a request can be raised for (Create a Request › Employee): the active ones, with their limit. */
function loans_employees(): array
{
    if (!loan_can_raise_for_others()) {
        loan_denied();
    }
    $rows = query("SELECT id, emp_code, first_name, last_name, designation, department, basic_salary FROM employees
                    WHERE status NOT IN ('Resigned', 'Inactive') ORDER BY first_name, last_name, id")->fetchAll();
    return array_map(static function (array $row): array {
        $basic = $row['basic_salary'] === null ? null : number_format((float) $row['basic_salary'], 3, '.', '');
        return ['id' => (int) $row['id'], 'code' => $row['emp_code'], 'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'designation' => $row['designation'], 'department' => $row['department'], 'basicSalary' => $basic, 'limit' => loan_limit($basic)];
    }, $rows);
}

/*
 * Create a Request: the signed-in employee's own request, or (employeeId, for admins and managers with Loan
 * Approval's create permission) one raised for another employee. Returns it.
 */
function loan_create(array $data): array
{
    $employeeId = loan_own_employee_id();
    $for = $data['employeeId'] ?? null;
    if ($for !== null && $for !== '' && (int) $for !== $employeeId) {
        if (!loan_can_raise_for_others()) {
            loan_denied();
        }
        if (!ctype_digit((string) $for)) {
            throw new ValidationError(['employeeId' => 'Choose an employee.']);
        }
        $employeeId = (int) $for;
    }
    if ($employeeId === null) {
        throw new ValidationError(['employeeId' => 'Choose the employee this request is for.']);
    }
    $employee = employee_row($employeeId);
    if (in_array($employee['status'], ['Resigned', 'Inactive'], true)) {
        throw new Conflict('A loan cannot be requested for a ' . strtolower($employee['status']) . ' employee.');
    }
    $in = new Input($data);
    $type = trim((string) ($data['loanType'] ?? ''));
    if ($type === '') {
        $in->fail('loanType', 'Loan type is required.');
    } else {
        $type = $in->choice('loanType', 'Loan type', LOAN_TYPES, LOAN_TYPES[0]);
    }
    // The currency: the company's own unless another is chosen (the purchase order's list: OMR, AED, INR, ...).
    $base = company_base_currency();
    $currency = strtoupper(trim((string) ($data['currency'] ?? ''))) ?: $base;
    if ($currency !== $base && !in_array($currency, PB_CURRENCIES, true)) {
        $in->fail('currency', 'Choose a currency from the list.');
        $currency = $base;
    }
    $date = $in->date('requestDate', 'Request date');
    if ($date === null) {
        $in->fail('requestDate', 'Request date is required.');
    }
    $terms = loan_terms($in);
    $basic = $employee['basic_salary'] === null ? null : (string) $employee['basic_salary'];
    $limit = loan_limit($basic);
    // The limit is in the company's currency: an amount in another one is converted at the fixed rates first.
    if ($limit !== null && $terms['amount'] !== null && (float) $terms['amount'] * sb_rate($currency, $base) > (float) $limit + 0.0005) {
        $in->fail('amount', "The most you may request is $base $limit (" . (int) (LOAN_SALARY_SHARE * 100) . '% of your basic salary).');
    }
    $reason = $in->text('reason', 'Reason / remarks', 2000, true);
    $autoDeduct = !array_key_exists('autoDeduct', $data) || in_array($data['autoDeduct'], [true, 1, '1', 'true'], true);
    $in->done();

    $route = loan_route_for($employeeId);
    $first = LOAN_STEPS[LOAN_ROUTES[$route][0]]['status'];
    $id = transaction(static function () use ($employeeId, $type, $currency, $date, $terms, $basic, $reason, $autoDeduct, $route, $first): int {
        $no = next_code('loan_requests', 'loan_no', 'LN');
        query(
            'INSERT INTO loan_requests (loan_no, employee_id, loan_type, currency, request_date, requested_amount, requested_installments,
                requested_installment_amount, amount, installments, installment_amount, start_month, start_year, auto_deduct, reason,
                basic_salary, status, route, created_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$no, $employeeId, $type, $currency, $date, $terms['amount'], $terms['installments'], $terms['installment_amount'],
                $terms['amount'], $terms['installments'], $terms['installment_amount'], $terms['start_month'], $terms['start_year'],
                $autoDeduct ? 1 : 0, $reason, $basic, $first, $route, loan_user_id() ?: null]
        );
        $id = (int) db()->lastInsertId();
        loan_event($id, 'requested', 'employee', $first, $terms, $reason);
        return $id;
    });
    return loan_find($id);
}

/* ---------- Employee Requests, Manager, HR and Accounts Approval ---------- */

// The lists. Employee Requests (every request) is the admins'; they take the admin steps from there.
const LOAN_QUEUES = ['all', 'manager', 'hr', 'accounts'];

/*
 * Who sees a request. An admin: every request (Employee Requests). An approver: only what is theirs now: the requests
 * waiting at their step, those they sent back to the employee with changed terms, and, once finished (paid, rejected,
 * declined, cancelled), those their step decided. While a request is with another step, it is not in their list (a
 * manager's request with HR is HR's alone, even when Accounts verified it first).
 */
const LOAN_FINISHED = "('paid', 'rejected', 'declined', 'cancelled')";

function loan_list_where(string $list): string
{
    return match ($list) {
        'manager'  => "(l.status = 'pending_manager' OR (l.status = 'revised' AND l.revised_stage = 'manager')
                        OR (l.manager_user_id IS NOT NULL AND l.status IN " . LOAN_FINISHED . '))',
        'hr'       => "(l.status = 'pending_hr' OR (l.status = 'revised' AND l.revised_stage = 'hr')
                        OR (l.hr_user_id IS NOT NULL AND l.status IN " . LOAN_FINISHED . '))',
        'accounts' => "(l.status IN ('pending_verify', 'pending_accounts') OR (l.status = 'revised' AND l.revised_stage = 'verify')
                        OR ((l.verify_user_id IS NOT NULL OR l.accounts_user_id IS NOT NULL) AND l.status IN " . LOAN_FINISHED . '))',
        default    => '1 = 1',
    };
}

/* The lists this user sees: Employee Requests for an admin; each step's list for whoever has its view permission. */
function loan_my_lists(): array
{
    $access = loan_access();
    $lists = $access['admin']['view'] ? ['all'] : [];
    foreach (['manager', 'hr', 'accounts'] as $list) {
        if ($access[$list]['view']) {
            $lists[] = $list;
        }
    }
    return $lists;
}

/* May this user open the request: its employee (or who raised it), an admin, or one of their lists holds it? */
function loan_visible(array $row): bool
{
    if (loan_is_mine($row, loan_own_employee_id())) {
        return true;
    }
    foreach (loan_my_lists() as $list) {
        if ($list === 'all' || query('SELECT 1 FROM loan_requests l WHERE l.id = ? AND ' . loan_list_where($list), [(int) $row['id']])->fetchColumn()) {
            return true;
        }
    }
    return false;
}

/* Each list, newest first (the page filters them by status). */
function loans_queue(string $list): array
{
    if (!in_array($list, loan_my_lists(), true)) {
        loan_denied();
    }
    return array_map('loan_format', query(LOAN_SELECT . ' WHERE ' . loan_list_where($list) . ' ORDER BY l.id DESC')->fetchAll());
}

/* How many requests wait for this user ({ mine, manager, hr, accounts, admin }), and each list's card number (counts). */
function loans_waiting(): array
{
    $access = loan_access();
    $employeeId = loan_own_employee_id();
    $count = static fn (string $sql, array $params = []): int => (int) query($sql, $params)->fetchColumn();
    // Waiting at a step: not counting the user's own requests (they take no step on them).
    $waiting = static fn (string $statuses): int => $count("SELECT COUNT(*) FROM loan_requests WHERE status IN ($statuses) AND employee_id <> ?", [$employeeId ?? 0]);
    $all = static fn (string $statuses): int => $count("SELECT COUNT(*) FROM loan_requests WHERE status IN ($statuses)");
    $steps = ['manager' => "'pending_manager'", 'hr' => "'pending_hr'", 'accounts' => "'pending_verify', 'pending_accounts'", 'admin' => "'pending_admin'"];
    $result = ['mine' => $count("SELECT COUNT(*) FROM loan_requests WHERE (employee_id = ? OR created_user_id = ?) AND status = 'revised'", [$employeeId ?? 0, loan_user_id()])];
    foreach ($steps as $step => $statuses) {
        $result[$step] = $access[$step]['edit'] ? $waiting($statuses) : 0;
    }
    // Loan Approval's cards: every request (Employee Requests: admins) and those waiting at each step, for whoever sees that list.
    $result['counts'] = ['all' => $access['admin']['view'] ? $count('SELECT COUNT(*) FROM loan_requests') : 0];
    foreach ($steps as $step => $statuses) {
        $result['counts'][$step] = $access[$step]['view'] ? $all($statuses) : 0;
    }
    $result['access'] = $access;
    return $result;
}

/*
 * One step on a request: POST ?id=N { action, …terms, remarks, agree, paymentReference }.
 *   the employee: cancel (until the first step has opened it), accept (revised, agree: true), decline (revised)
 *   an approval step (manager, verify, hr, admin): approve (as asked → the next step, or with changed terms → back to
 *     the employee), reject
 *   the paying step (pay, the Accounts team): pay (with the terms as left there), reject
 * Each by whoever may take the step it waits at (loan_may_take), never on their own request.
 */
function loan_act(int $id, array $data): array
{
    $action = (string) ($data['action'] ?? '');
    $ownId = loan_own_employee_id();
    transaction(static function () use ($id, $action, $data, $ownId): void {
        $row = loan_row($id, true);
        $status = $row['status'];
        $own = loan_is_mine($row, $ownId);
        $in = new Input($data);
        $wrongStep = static function () use ($status): never {
            throw new Conflict('This request has moved on meanwhile (it is now ' . str_replace('_', ' ', $status) . '). Reload to see it.');
        };
        // The approver's step: the one it waits at, which this user may take and which is not on their own request.
        $takeStep = static function (bool $pays) use ($row, $ownId, $wrongStep): string {
            $step = loan_current_step($row);
            if ($step === null || LOAN_STEPS[$step]['pays'] !== $pays) $wrongStep();
            if (!loan_may_take($step)) loan_denied();
            // Nobody approves their own request; paying it (once others approved it) is the Accounts team's job.
            if (!LOAN_STEPS[$step]['pays'] && loan_is_own_employee($row, $ownId)) {
                throw new Conflict('This is your own loan request: someone else takes this step.');
            }
            return $step;
        };
        $current = [
            'amount' => $row['amount'], 'installments' => (int) $row['installments'], 'installment_amount' => $row['installment_amount'],
            'start_month' => $row['start_month'] === null ? null : (int) $row['start_month'],
            'start_year' => $row['start_year'] === null ? null : (int) $row['start_year'],
        ];
        switch ($action) {
            case 'cancel':
                if (!$own) loan_denied();
                if (loan_current_step($row) !== loan_route($row)[0]) $wrongStep();
                if (!loan_can_cancel($row)) {
                    throw new Conflict(ucfirst(LOAN_STEPS[loan_route($row)[0]]['who']) . ' has already opened this request, so it can no longer be cancelled.');
                }
                $remarks = $in->text('remarks', 'Remarks', 2000);
                $in->done();
                query("UPDATE loan_requests SET status = 'cancelled', employee_response_at = NOW() WHERE id = ?", [$id]);
                loan_event($id, 'cancelled', 'employee', 'cancelled', null, $remarks);
                return;

            case 'accept':
            case 'decline':
                if (!$own) loan_denied();
                if ($status !== 'revised') $wrongStep();
                $remarks = $in->text('remarks', 'Remarks', 2000);
                if ($action === 'accept' && !in_array($data['agree'] ?? false, [true, 1, '1', 'true'], true)) {
                    $in->fail('agree', 'Tick that you agree to the terms and the loan policy.');
                }
                $in->done();
                // Accepted: on to the step after whoever changed the terms.
                $next = $action === 'accept' ? loan_status_after($row, isset(LOAN_STEPS[$row['revised_stage'] ?? '']) ? $row['revised_stage'] : 'manager') : 'declined';
                query('UPDATE loan_requests SET status = ?, employee_response_at = NOW() WHERE id = ?', [$next, $id]);
                loan_event($id, $action === 'accept' ? 'accepted' : 'declined', 'employee', $next, $action === 'accept' ? $current : null, $remarks);
                return;

            case 'approve':
                // An approval step (manager, verify, hr, admin): the same choices, each on its own columns.
                $stage = $takeStep(false);
                $col = LOAN_STEPS[$stage]['col'];
                $terms = loan_terms($in);
                $changed = $terms['amount'] !== null && $terms['installments'] !== null && (
                    (float) $terms['amount'] !== (float) $current['amount'] || $terms['installments'] !== $current['installments']
                    || $terms['start_month'] !== $current['start_month'] || $terms['start_year'] !== $current['start_year']);
                $remarks = $in->text('remarks', 'Remarks', 2000);
                if ($changed && $remarks === '') {
                    $in->fail('remarks', 'Say why the terms changed: the employee reads it before accepting.');
                }
                $in->done();
                $next = $changed ? 'revised' : loan_status_after($row, $stage);
                query(
                    "UPDATE loan_requests SET status = ?, revised_stage = ?, amount = ?, installments = ?, installment_amount = ?, start_month = ?, start_year = ?,
                            {$col}_user_id = ?, {$col}_remarks = ?, {$col}_at = NOW() WHERE id = ?",
                    [$next, $changed ? $stage : null, $terms['amount'], $terms['installments'], $terms['installment_amount'], $terms['start_month'], $terms['start_year'],
                        loan_user_id() ?: null, $remarks === '' ? null : $remarks, $id]
                );
                loan_event($id, $changed ? 'revised' : 'approved', $stage, $next, $terms, $remarks);
                return;

            case 'pay':
                // The paying step: the Accounts team alone (not an admin, not the employee themselves).
                $stage = $takeStep(true);
                $col = LOAN_STEPS[$stage]['col'];
                $terms = loan_terms($in);
                $reference = $in->text('paymentReference', 'Payment reference', 60);
                $remarks = $in->text('remarks', 'Remarks', 2000);
                $in->done();
                query(
                    "UPDATE loan_requests SET status = 'paid', amount = ?, installments = ?, installment_amount = ?, start_month = ?, start_year = ?,
                            {$col}_user_id = ?, {$col}_remarks = ?, payment_reference = ?, paid_at = NOW() WHERE id = ?",
                    [$terms['amount'], $terms['installments'], $terms['installment_amount'], $terms['start_month'], $terms['start_year'],
                        loan_user_id() ?: null, $remarks === '' ? null : $remarks, $reference, $id]
                );
                loan_event($id, 'paid', $stage, 'paid', $terms, trim($remarks . ($reference !== '' ? ($remarks !== '' ? ' · ' : '') . "Ref: $reference" : '')));
                return;

            case 'reject':
                $step = loan_current_step($row);
                if ($step === null) $wrongStep();
                $stage = $takeStep(LOAN_STEPS[$step]['pays']);
                $col = LOAN_STEPS[$stage]['col'];
                $remarks = $in->text('remarks', 'Reason for rejecting', 2000, true);
                $in->done();
                query(
                    "UPDATE loan_requests SET status = 'rejected', {$col}_user_id = ?, {$col}_remarks = ?" . ($col !== 'accounts' ? ", {$col}_at = NOW()" : '') . ' WHERE id = ?',
                    [loan_user_id() ?: null, $remarks, $id]
                );
                loan_event($id, 'rejected', $stage, 'rejected', null, $remarks);
                return;

            default:
                json_error('Unknown action.', 400);
        }
    });
    return loan_find($id);
}
