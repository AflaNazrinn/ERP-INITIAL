<?php
declare(strict_types=1);

require_once __DIR__ . '/employees.php';

/*
 * Employee Management › Loan Approval: loan and salary advance requests (loan_requests, loan_request_events).
 *
 * The flow:
 *   1. The employee asks (My Requests › Create a Request): loan type, amount, number of installments, deduction
 *      start, reason. At most LOAN_SALARY_SHARE of their basic salary when one is on their record.  → pending_manager
 *   2. The manager (Loan Approval › edit) approves as asked                                         → pending_hr
 *      or changes the terms (amount, installments, deduction start) with a remark                   → revised
 *      or rejects it with a remark                                                                   → rejected
 *   3. HR (Loan HR Approval › edit) does the same: approves                                          → pending_accounts
 *      or changes the terms                                                                          → revised
 *      or rejects it                                                                                 → rejected
 *   On revised terms, the employee accepts them (agreeing to the terms and the loan policy): on to the step after
 *   whoever changed them (revised_stage: manager → pending_hr, hr → pending_accounts), or declines   → declined
 *   4. Accounts (Loan Payment › edit) may change the terms once more and pays                       → paid
 *      or rejects it with a remark                                                                   → rejected
 *   The employee may cancel a request the manager has not decided yet                                → cancelled
 *
 * Who: anyone signed in with an employee on their login asks for and answers their own requests. The manager's step
 * needs Loan Approval's edit permission (view to see the requests); HR's Loan HR Approval's edit; Accounts' Loan
 * Payment's edit (view to see them). Admins may do every step. Every step is kept in loan_request_events (the
 * request's history).
 */

const LOAN_TYPES = ['Salary Advance', 'Personal Loan', 'Emergency Loan', 'Other'];
const LOAN_STATUSES = ['pending_manager', 'pending_hr', 'revised', 'pending_accounts', 'paid', 'rejected', 'declined', 'cancelled'];
const LOAN_SALARY_SHARE = 0.6;                 // a request may be at most 60% of the basic salary
const LOAN_MAX_INSTALLMENTS = 60;
const LOAN_MAX_AMOUNT = '9999999.999';
const LOAN_MANAGER_KEY = 'employee/loan-approval';
const LOAN_HR_KEY = 'employee/loan-hr';
const LOAN_ACCOUNTS_KEY = 'employee/loan-payment';
// The approval steps that may change the terms: the status they act on, and where an approval sends the request.
const LOAN_REVIEW_STEPS = [
    'manager' => ['status' => 'pending_manager', 'next' => 'pending_hr'],
    'hr'      => ['status' => 'pending_hr', 'next' => 'pending_accounts'],
];

/* The signed-in user's id and their employee (null when the login has none). */
function loan_user_id(): int
{
    return (int) ($_SESSION['user']['id'] ?? 0);
}

function loan_own_employee_id(): ?int
{
    $id = query('SELECT employee_id FROM users WHERE id = ?', [loan_user_id()])->fetchColumn();
    return $id === false || $id === null ? null : (int) $id;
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
        'manager'  => ['view' => can(LOAN_MANAGER_KEY, 'view'), 'edit' => can(LOAN_MANAGER_KEY, 'edit')],
        'hr'       => ['view' => can(LOAN_HR_KEY, 'view'), 'edit' => can(LOAN_HR_KEY, 'edit')],
        'accounts' => ['view' => can(LOAN_ACCOUNTS_KEY, 'view'), 'edit' => can(LOAN_ACCOUNTS_KEY, 'edit')],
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
        (SELECT COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) FROM users u WHERE u.id = l.accounts_user_id) AS accounts_name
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
        'revisedStage'      => $row['revised_stage'] ?? null,   // who changed the terms: manager or hr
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
    ];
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
    $access = loan_access();
    $own = loan_is_mine($row, loan_own_employee_id());
    if (!$own && !$access['manager']['view'] && !$access['hr']['view'] && !$access['accounts']['view']) {
        loan_denied();
    }
    $pending = ['manager' => 'pending_manager', 'hr' => 'pending_hr', 'accounts' => 'pending_accounts'];
    if ($as !== null && isset($pending[$as]) && $row['status'] === $pending[$as] && $access[$as]['edit']
        && array_key_exists("{$as}_seen_at", $row) && $row["{$as}_seen_at"] === null) {
        query("UPDATE loan_requests SET {$as}_seen_at = NOW() WHERE id = ? AND {$as}_seen_at IS NULL", [$id]);
        $row = loan_row($id);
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
    $currency = strtoupper(trim((string) ($data['currency'] ?? '')));
    $base = company_base_currency();
    if ($currency !== '' && $currency !== $base) {
        $in->fail('currency', "Loans are paid in $base.");
    }
    $date = $in->date('requestDate', 'Request date');
    if ($date === null) {
        $in->fail('requestDate', 'Request date is required.');
    }
    $terms = loan_terms($in);
    $basic = $employee['basic_salary'] === null ? null : (string) $employee['basic_salary'];
    $limit = loan_limit($basic);
    if ($limit !== null && $terms['amount'] !== null && (float) $terms['amount'] > (float) $limit) {
        $in->fail('amount', "The most you may request is $base $limit (" . (int) (LOAN_SALARY_SHARE * 100) . '% of your basic salary).');
    }
    $reason = $in->text('reason', 'Reason / remarks', 2000, true);
    $autoDeduct = !array_key_exists('autoDeduct', $data) || in_array($data['autoDeduct'], [true, 1, '1', 'true'], true);
    $in->done();

    $id = transaction(static function () use ($employeeId, $type, $base, $date, $terms, $basic, $reason, $autoDeduct): int {
        $no = next_code('loan_requests', 'loan_no', 'LN');
        query(
            'INSERT INTO loan_requests (loan_no, employee_id, loan_type, currency, request_date, requested_amount, requested_installments,
                requested_installment_amount, amount, installments, installment_amount, start_month, start_year, auto_deduct, reason,
                basic_salary, status, created_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$no, $employeeId, $type, $base, $date, $terms['amount'], $terms['installments'], $terms['installment_amount'],
                $terms['amount'], $terms['installments'], $terms['installment_amount'], $terms['start_month'], $terms['start_year'],
                $autoDeduct ? 1 : 0, $reason, $basic, 'pending_manager', loan_user_id() ?: null]
        );
        $id = (int) db()->lastInsertId();
        loan_event($id, 'requested', 'employee', 'pending_manager', $terms, $reason);
        return $id;
    });
    return loan_find($id);
}

/* ---------- Manager Approval and Accounts ---------- */

/* Every request for the manager's, HR's or Accounts' tab, newest first (the page filters them by status). */
function loans_queue(string $stage): array
{
    $access = loan_access();
    if (!$access[$stage]['view']) {
        loan_denied();
    }
    $where = match ($stage) {
        // HR: everything the manager has passed on (and what HR itself sent back to the employee or rejected).
        'hr'       => "WHERE l.status IN ('pending_hr', 'pending_accounts', 'paid') OR l.hr_user_id IS NOT NULL
                          OR (l.status = 'revised' AND l.revised_stage = 'hr')",
        'accounts' => "WHERE l.status IN ('pending_accounts', 'paid') OR (l.status = 'rejected' AND l.accounts_user_id IS NOT NULL)",
        default    => '',
    };
    return array_map('loan_format', query(LOAN_SELECT . " $where ORDER BY l.id DESC")->fetchAll());
}

/* How many requests wait for this user: { mine (revised terms to answer), manager, accounts }. */
function loans_waiting(): array
{
    $access = loan_access();
    $employeeId = loan_own_employee_id();
    $count = static fn (string $sql, array $params = []): int => (int) query($sql, $params)->fetchColumn();
    return [
        'mine'     => $count("SELECT COUNT(*) FROM loan_requests WHERE (employee_id = ? OR created_user_id = ?) AND status = 'revised'", [$employeeId ?? 0, loan_user_id()]),
        'manager'  => $access['manager']['edit'] ? $count("SELECT COUNT(*) FROM loan_requests WHERE status = 'pending_manager'") : 0,
        'hr'       => $access['hr']['edit'] ? $count("SELECT COUNT(*) FROM loan_requests WHERE status = 'pending_hr'") : 0,
        'accounts' => $access['accounts']['edit'] ? $count("SELECT COUNT(*) FROM loan_requests WHERE status = 'pending_accounts'") : 0,
        'access'   => $access,
    ];
}

/*
 * One step on a request: POST ?id=N { action, …terms, remarks, agree, paymentReference }.
 *   employee: cancel (pending_manager), accept (revised, agree: true), decline (revised)
 *   manager:  approve (pending_manager: as asked → HR, or with changed terms → back to the employee), reject
 *   HR:       approve (pending_hr: as asked → Accounts, or with changed terms → back to the employee), reject
 *   accounts: pay (pending_accounts, with the terms as Accounts leaves them), reject
 */
function loan_act(int $id, array $data): array
{
    $action = (string) ($data['action'] ?? '');
    $access = loan_access();
    $ownId = loan_own_employee_id();
    transaction(static function () use ($id, $action, $data, $access, $ownId): void {
        $row = loan_row($id, true);
        $status = $row['status'];
        $own = loan_is_mine($row, $ownId);
        $in = new Input($data);
        $wrongStep = static function () use ($status): never {
            throw new Conflict('This request has moved on meanwhile (it is now ' . str_replace('_', ' ', $status) . '). Reload to see it.');
        };
        $current = [
            'amount' => $row['amount'], 'installments' => (int) $row['installments'], 'installment_amount' => $row['installment_amount'],
            'start_month' => $row['start_month'] === null ? null : (int) $row['start_month'],
            'start_year' => $row['start_year'] === null ? null : (int) $row['start_year'],
        ];
        switch ($action) {
            case 'cancel':
                if (!$own) loan_denied();
                if ($status !== 'pending_manager') $wrongStep();
                if (($row['manager_seen_at'] ?? null) !== null) {
                    throw new Conflict('Your manager has already opened this request, so it can no longer be cancelled.');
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
                // Accepted: on to the step after whoever changed the terms (the manager's → HR, HR's → Accounts).
                $next = $action === 'accept' ? LOAN_REVIEW_STEPS[($row['revised_stage'] ?? '') === 'hr' ? 'hr' : 'manager']['next'] : 'declined';
                query('UPDATE loan_requests SET status = ?, employee_response_at = NOW() WHERE id = ?', [$next, $id]);
                loan_event($id, $action === 'accept' ? 'accepted' : 'declined', 'employee', $next, $action === 'accept' ? $current : null, $remarks);
                return;

            case 'approve':
                // The manager's step (pending_manager) or HR's (pending_hr): the same choices, each on its own columns.
                $stage = $status === 'pending_manager' ? 'manager' : ($status === 'pending_hr' ? 'hr' : null);
                if ($stage === null) $wrongStep();
                if (!$access[$stage]['edit']) loan_denied();
                $terms = loan_terms($in);
                $changed = $terms['amount'] !== null && $terms['installments'] !== null && (
                    (float) $terms['amount'] !== (float) $current['amount'] || $terms['installments'] !== $current['installments']
                    || $terms['start_month'] !== $current['start_month'] || $terms['start_year'] !== $current['start_year']);
                $remarks = $in->text('remarks', $stage === 'hr' ? 'HR remarks' : 'Manager remarks', 2000);
                if ($changed && $remarks === '') {
                    $in->fail('remarks', 'Say why the terms changed: the employee reads it before accepting.');
                }
                $in->done();
                $next = $changed ? 'revised' : LOAN_REVIEW_STEPS[$stage]['next'];
                query(
                    "UPDATE loan_requests SET status = ?, revised_stage = ?, amount = ?, installments = ?, installment_amount = ?, start_month = ?, start_year = ?,
                            {$stage}_user_id = ?, {$stage}_remarks = ?, {$stage}_at = NOW() WHERE id = ?",
                    [$next, $changed ? $stage : null, $terms['amount'], $terms['installments'], $terms['installment_amount'], $terms['start_month'], $terms['start_year'],
                        loan_user_id() ?: null, $remarks === '' ? null : $remarks, $id]
                );
                loan_event($id, $changed ? 'revised' : 'approved', $stage, $next, $terms, $remarks);
                return;

            case 'pay':
                if (!$access['accounts']['edit']) loan_denied();
                if ($status !== 'pending_accounts') $wrongStep();
                $terms = loan_terms($in);
                $reference = $in->text('paymentReference', 'Payment reference', 60);
                $remarks = $in->text('remarks', 'Accounts remarks', 2000);
                $in->done();
                query(
                    "UPDATE loan_requests SET status = 'paid', amount = ?, installments = ?, installment_amount = ?, start_month = ?, start_year = ?,
                            accounts_user_id = ?, accounts_remarks = ?, payment_reference = ?, paid_at = NOW() WHERE id = ?",
                    [$terms['amount'], $terms['installments'], $terms['installment_amount'], $terms['start_month'], $terms['start_year'],
                        loan_user_id() ?: null, $remarks === '' ? null : $remarks, $reference, $id]
                );
                loan_event($id, 'paid', 'accounts', 'paid', $terms, trim($remarks . ($reference !== '' ? ($remarks !== '' ? ' · ' : '') . "Ref: $reference" : '')));
                return;

            case 'reject':
                $stage = ['pending_manager' => 'manager', 'pending_hr' => 'hr', 'pending_accounts' => 'accounts'][$status] ?? null;
                if ($stage === null) $wrongStep();
                if (!$access[$stage]['edit']) loan_denied();
                $remarks = $in->text('remarks', 'Reason for rejecting', 2000, true);
                $in->done();
                query(
                    "UPDATE loan_requests SET status = 'rejected', {$stage}_user_id = ?, {$stage}_remarks = ?" . ($stage !== 'accounts' ? ", {$stage}_at = NOW()" : '') . ' WHERE id = ?',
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
