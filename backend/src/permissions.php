<?php
declare(strict_types=1);

/*
 * Who may open and do what (Employee Management › User Setting).
 * The modules and their submodules are the Quick Menu's: a permission key is "module/submodule", the page's route
 * (#/purchase-book/purchase-order). Each submodule has view (open its list and records), create, edit and delete.
 * An admin (users.is_admin: the company's own sign-in) may do everything; other users only what User Setting allows.
 *
 * The API checks every write against the endpoint's submodule (permission_enforce, run by api_bootstrap.php):
 * POST is a create (an upload, a bulk import, or a POST on ?id= is a create or an edit), PUT an edit, DELETE a delete
 * (removing an uploaded file is an edit). Reads are open to every signed-in user, because forms read other modules'
 * lists for their popups (a purchase order lists the suppliers and items), except the dashboard figures, which need
 * their own view permission. Employee Management › Employee (the employees and their files) is for managers, as far as
 * User Setting allows, to read as well as to change; staff never reach it. User Setting (the user accounts) is the
 * admins' alone: it is hidden from managers too. The audit log is the admins' alone; a manager's dashboard
 * leaves out the audit trail, profit & loss, creditors, debtors and employees (api/dashboard.php). The page hides what is not allowed and says so.
 */

const PERMISSION_ACTIONS = ['view', 'create', 'edit', 'delete'];
// User Setting › Role. Staff never see the dashboard and never get Dashboard or Employee Management (only their own
// Leave Request and Loan Request); Manager, HR and
// Accounts open on the dashboard and may (USER_ROLES_MANAGERIAL); Admin has full access to everything, like the
// company's own sign-in (is_admin). HR's role ticks Leave HR Approval on the form; Accounts is for the accounts steps.
const USER_ROLES = ['staff', 'manager', 'hr', 'accounts', 'admin'];
const USER_ROLES_MANAGERIAL = ['manager', 'hr', 'accounts', 'admin'];
const USER_ROLE_NAMES = ['staff' => 'Staff', 'manager' => 'Manager', 'hr' => 'HR', 'accounts' => 'Accounts', 'admin' => 'Admin'];

/* Modules for managers only (the Dashboard, Employee Management): staff are never granted them (a save drops their
 * ticks, can() refuses them). Staff keep their own Leave Request and Loan Request, which are not permissions
 * (api/my-leaves.php, src/loans.php: open to every login linked to an employee). */
const PERMISSION_MANAGER_MODULES = ['dashboard', 'employee'];

/* Employee Management's pages staff may still be given on User Setting: the employee records and the Document Storage
 * Center. Its approval steps (leave, loan) stay with the Manager, HR and Accounts roles. dashboard.js STAFF_OPEN_PAGES. */
const PERMISSION_STAFF_OPEN = ['employee/employee', 'employee/document'];

/* Is this permission (or page) out of a staff login's reach, whatever is ticked? */
function permission_managers_only(string $key): bool
{
    return in_array(strtok($key, '/'), PERMISSION_MANAGER_MODULES, true) && !in_array($key, PERMISSION_STAFF_OPEN, true);
}

/* Always allowed for a role, whatever User Setting ticks (view, create, edit and delete): Manager and HR have Employee
 * Management in full, each with their own approval steps only (the manager's Leave / Loan Approval, HR's Leave HR /
 * Loan HR Approval); Loan Payment stays with Accounts and User Setting with the admins. dashboard.js ROLE_GRANTS. */
const PERMISSION_ROLE_GRANTS = [
    'manager' => ['employee/employee', 'employee/document', 'employee/leave-approval', 'employee/loan-approval'],
    'hr'      => ['employee/employee', 'employee/document', 'employee/leave-hr-approval', 'employee/loan-hr'],
];

const PERMISSION_MODULES = [
    ['key' => 'dashboard', 'name' => 'Dashboard', 'subs' => [
        ['key' => 'overview', 'name' => 'Dashboard Figures'],   // managers; the full dashboard and audit log are the admins'
    ]],
    ['key' => 'masters', 'name' => 'Masters', 'subs' => [
        ['key' => 'supplier', 'name' => 'Supplier'],
        ['key' => 'customer', 'name' => 'Customer'],
        ['key' => 'item', 'name' => 'Item'],
        ['key' => 'uom', 'name' => 'UOM'],
        ['key' => 'brand', 'name' => 'Brand'],
        ['key' => 'category', 'name' => 'Category'],
        ['key' => 'stock-point', 'name' => 'Stock Point'],
        ['key' => 'account-name', 'name' => 'Account Name'],
        ['key' => 'account-group', 'name' => 'Account Group'],
        ['key' => 'bank', 'name' => 'Bank'],
    ]],
    ['key' => 'purchase-book', 'name' => 'Purchase Book', 'subs' => [
        ['key' => 'purchase-request', 'name' => 'Purchase Request'],
        ['key' => 'quotation-request', 'name' => 'Quotation Request'],
        ['key' => 'purchase-order', 'name' => 'Purchase Order'],
        ['key' => 'grn', 'name' => 'Goods Receipt Note'],
        ['key' => 'supplier-outstanding', 'name' => 'Supplier Outstanding'],   // view only: what is owed to each supplier
        ['key' => 'supplier-ledger', 'name' => 'Supplier Ledger'],             // view only: one supplier's account between two dates
        ['key' => 'supplier-aging', 'name' => 'Supplier Aging'],               // view only: what is owed, by days past due
    ]],
    ['key' => 'trade', 'name' => 'Trade Management', 'subs' => [
        ['key' => 'quotation', 'name' => 'Quotation'],
        ['key' => 'sales-order', 'name' => 'Sales Order'],
        ['key' => 'delivery-note', 'name' => 'Delivery Note'],
        ['key' => 'customer-outstanding', 'name' => 'Customer Outstanding'],   // view only: what each customer still owes
        ['key' => 'customer-ledger', 'name' => 'Customer Ledger'],             // view only: one customer's account between two dates
        ['key' => 'customer-aging', 'name' => 'Customer Aging'],               // view only: unpaid invoices by days past due
    ]],
    ['key' => 'entry', 'name' => 'Transaction Entry', 'subs' => [
        ['key' => 'proforma-invoice', 'name' => 'Proforma Invoice'],
        ['key' => 'tax-invoice', 'name' => 'Tax Invoice'],
        ['key' => 'pos', 'name' => 'POS Invoice'],
        ['key' => 'souq', 'name' => 'Souq Invoice'],
        ['key' => 'purchase-entry', 'name' => 'Purchase Entry'],
        ['key' => 'sales-entry', 'name' => 'Sales Entry'],
        ['key' => 'margin-report', 'name' => 'Margin Report'],   // view only: the profit of each sale
        ['key' => 'payment-voucher', 'name' => 'Payment Voucher'],
        ['key' => 'receipt-voucher', 'name' => 'Receipt Voucher'],
        ['key' => 'credit-note', 'name' => 'Credit Note'],
        ['key' => 'debit-note', 'name' => 'Debit Note'],
    ]],
    ['key' => 'returns', 'name' => 'Return & Replacement', 'subs' => [
        ['key' => 'sales-return', 'name' => 'Sales Return'],
        ['key' => 'sales-replacement', 'name' => 'Sales Replacement'],
        ['key' => 'purchase-return', 'name' => 'Purchase Return'],
        ['key' => 'purchase-replacement', 'name' => 'Purchase Replacement'],
    ]],
    ['key' => 'supply', 'name' => 'Supply Management', 'subs' => [
        ['key' => 'stock-transfer', 'name' => 'Stock Transfer'],
        ['key' => 'stock-adjustment', 'name' => 'Stock Adjustment'],
        ['key' => 'stock-reservation', 'name' => 'Stock Reservation'],
        ['key' => 'stock-report', 'name' => 'Stock Ledger'],
        ['key' => 'item-report', 'name' => 'Item Report'],
    ]],
    // Employee Management (Employee, Document, Leave / Loan Approval …): Manager, HR, Accounts as ticked (Manager and HR
    // have their own pages always, PERMISSION_ROLE_GRANTS), never staff; User Setting is the admins' alone, so it is not offered here.
    ['key' => 'employee', 'name' => 'Employee Management', 'subs' => [
        ['key' => 'employee', 'name' => 'Employee'],
        ['key' => 'document', 'name' => 'Document'],
        ['key' => 'leave-approval', 'name' => 'Leave Approval'],          // Manager Approval (the first stage)
        ['key' => 'leave-hr-approval', 'name' => 'Leave HR Approval'],    // HR Approval (the second; Admin Approval: admins)
        ['key' => 'loan-approval', 'name' => 'Loan Approval'],        // the manager's step (edit: approve, change, reject)
        ['key' => 'loan-hr', 'name' => 'Loan HR Approval'],           // HR's step, after the manager (edit: approve, change, reject)
        ['key' => 'loan-payment', 'name' => 'Loan Payment (Accounts)'],   // Accounts' step (edit: change the terms, pay, reject)
    ]],
];

/* API endpoint (file name) → the submodule its writes belong to. */
const PERMISSION_ENDPOINTS = [
    'dashboard'             => 'dashboard/overview',
    'suppliers'             => 'masters/supplier',
    'supplier-documents'    => 'masters/supplier',
    'customers'             => 'masters/customer',
    'customer-documents'    => 'masters/customer',
    'items'                 => 'masters/item',
    'item-documents'        => 'masters/item',
    'uoms'                  => 'masters/uom',
    'brands'                => 'masters/brand',
    'categories'            => 'masters/category',
    'sub-categories'        => 'masters/category',
    'warehouses'            => 'masters/stock-point',
    'rack-bins'             => 'masters/stock-point',
    'accounts'              => 'masters/account-name',
    'account-groups'        => 'masters/account-group',
    'banks'                 => 'masters/bank',
    'purchase-requests'     => 'purchase-book/purchase-request',
    'quotation-requests'    => 'purchase-book/quotation-request',
    'purchase-orders'       => 'purchase-book/purchase-order',
    'grns'                  => 'purchase-book/grn',
    'supplier-outstanding'  => 'purchase-book/supplier-outstanding',
    'supplier-ledger'       => 'purchase-book/supplier-ledger',
    'supplier-aging'        => 'purchase-book/supplier-aging',
    'quotations'            => 'trade/quotation',
    'sales-orders'          => 'trade/sales-order',
    'delivery-notes'        => 'trade/delivery-note',
    'customer-outstanding'  => 'trade/customer-outstanding',
    'customer-ledger'       => 'trade/customer-ledger',
    'customer-aging'        => 'trade/customer-aging',
    'proforma-invoices'     => 'entry/proforma-invoice',
    'tax-invoices'          => 'entry/tax-invoice',
    'pos-invoices'          => 'entry/pos',
    'souq-invoices'         => 'entry/souq',
    'purchase-entries'      => 'entry/purchase-entry',
    'sales-entries'         => 'entry/sales-entry',
    'margin-report'         => 'entry/margin-report',
    'payment-vouchers'      => 'entry/payment-voucher',
    'receipt-vouchers'      => 'entry/receipt-voucher',
    'credit-notes'          => 'entry/credit-note',
    'debit-notes'           => 'entry/debit-note',
    'sales-returns'         => 'returns/sales-return',
    'sales-replacements'    => 'returns/sales-replacement',
    'purchase-returns'      => 'returns/purchase-return',
    'purchase-replacements' => 'returns/purchase-replacement',
    'stock-transfers'       => 'supply/stock-transfer',
    'stock-adjustments'     => 'supply/stock-adjustment',
    'stock-reservations'    => 'supply/stock-reservation',
    'stock-report'          => 'supply/stock-report',
    'damage-restock'        => 'supply/stock-report',      // Stock Ledger › Damaged Stock › Move to Stock (a create)
    'employees'             => 'employee/employee',
    'employee-files'        => 'employee/employee',
    'documents'             => 'employee/document',   // Document Storage Center: company docs, employees' docs (read)
    'leave-approvals'       => 'employee/leave-approval',
    // 'loans' (Loan Approval, My Loans) is not here: every employee asks for their own loans, so src/loans.php checks
    // each step itself (Loan Approval's edit for the manager, Loan HR Approval's for HR, Loan Payment's for Accounts).
];

/* Endpoints that hold uploaded files: adding or removing one changes the record (create or edit). */
const PERMISSION_FILE_ENDPOINTS = ['supplier-documents', 'customer-documents', 'item-documents', 'employee-files'];

/* Company settings (logo, seal, Edit Company): admins only. */
const PERMISSION_ADMIN_WRITES = ['company-icon', 'company-seal', 'company-profile'];   // company-profile: Edit Company

/* User Setting (the user accounts): admins only, to read as well as to change. */
const PERMISSION_ADMIN_ONLY = ['users'];

/* Endpoints whose reads need the view permission too (personal records and profits no other form reads). */
const PERMISSION_GUARDED_READS = ['employees', 'employee-files', 'documents', 'leave-approvals', 'margin-report', 'supplier-outstanding', 'supplier-ledger', 'supplier-aging',
    'customer-outstanding', 'customer-ledger', 'customer-aging'];

const PERMISSION_DENIED = "You don't have permission to do this. Please contact your manager or admin.";

/* Every permission key: ["dashboard/overview", …]. */
function permission_keys(): array
{
    $keys = [];
    foreach (PERMISSION_MODULES as $module) {
        foreach ($module['subs'] as $sub) {
            $keys[] = $module['key'] . '/' . $sub['key'];
        }
    }
    return $keys;
}

/* Cleans a permissions payload: only known keys, only the four actions, booleans; create, edit or delete give view. */
function permission_clean(mixed $raw): array
{
    $clean = [];
    if (!is_array($raw)) {
        return $clean;
    }
    foreach (permission_keys() as $key) {
        $entry = $raw[$key] ?? null;
        if (!is_array($entry)) {
            continue;
        }
        $flags = [];
        foreach (PERMISSION_ACTIONS as $action) {
            $value = $entry[$action] ?? false;
            $flags[$action] = $value === true || $value === 1 || $value === '1' || $value === 'true';
        }
        if ($flags['create'] || $flags['edit'] || $flags['delete']) {
            $flags['view'] = true;
        }
        if (in_array(true, $flags, true)) {
            $clean[$key] = $flags;
        }
    }
    return $clean;
}

/*
 * The signed-in user's access, read from the database on every request (a change on User Setting applies at once):
 * { admin: bool, active: bool, permissions: [...] }. null when the user no longer exists.
 * A database without the user-access columns yet (migration not run) treats every user as an admin, as before.
 */
function current_access(): ?array
{
    static $access = false;
    if ($access !== false) {
        return $access;
    }
    $userId = (int) ($_SESSION['user']['id'] ?? 0);
    if ($userId < 1) {
        return $access = null;
    }
    try {
        $row = query('SELECT * FROM users WHERE id = ?', [$userId])->fetch();
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1054) {
            return $access = ['admin' => true, 'role' => 'manager', 'active' => true, 'permissions' => [], 'employeeId' => null];
        }
        throw $e;
    }
    if ($row === false) {
        return $access = null;
    }
    $role = in_array($row['role'] ?? '', USER_ROLES, true) ? $row['role'] : 'staff';
    return $access = [
        // The company's sign-in (is_admin), or a user given the Admin role on User Setting: full access.
        'admin'       => (bool) ($row['is_admin'] ?? true) || $role === 'admin',
        'role'        => $role,
        'active'      => (bool) ($row['active'] ?? true),
        'permissions' => permission_with_role_grants(permission_clean(json_decode((string) ($row['permissions'] ?? ''), true)), $role),
        // The employee this login belongs to (User Setting): their own Leave Request (api/my-leaves.php), staff too.
        'employeeId'  => isset($row['employee_id']) ? (int) $row['employee_id'] : null,
    ];
}

/* The ticked permissions with what the role always has (PERMISSION_ROLE_GRANTS) added in full, and for staff without
 * the managers' modules (ticks saved before they were taken from staff). */
function permission_with_role_grants(array $permissions, string $role): array
{
    if ($role !== 'admin' && !in_array($role, USER_ROLES_MANAGERIAL, true)) {
        $permissions = array_filter($permissions, static fn ($key) => !permission_managers_only((string) $key), ARRAY_FILTER_USE_KEY);
    }
    foreach (PERMISSION_ROLE_GRANTS[$role] ?? [] as $key) {
        $permissions[$key] = array_fill_keys(PERMISSION_ACTIONS, true);
    }
    return $permissions;
}

function can(string $key, string $action): bool
{
    $access = current_access();
    if ($access === null || !$access['active']) {
        return false;
    }
    if ($access['admin']) {
        return true;
    }
    if (permission_managers_only($key) && !in_array($access['role'], USER_ROLES_MANAGERIAL, true)) {
        return false;                            // staff: no dashboard, no approvals (Employee and Document if ticked)
    }
    return !empty($access['permissions'][$key][$action]);
}

/* 403 unless the signed-in user may do this request on this endpoint. */
function permission_enforce(string $endpoint, string $method): void
{
    $access = current_access();
    if ($access === null || !$access['active']) {
        logout();
        json_error('Please sign in.', 401);
    }
    if ($access['admin']) {
        return;
    }
    $read = in_array($method, ['GET', 'HEAD'], true);
    if (in_array($endpoint, PERMISSION_ADMIN_ONLY, true)) {
        json_error(PERMISSION_DENIED, 403);
    }
    if (in_array($endpoint, PERMISSION_ADMIN_WRITES, true)) {
        if (!$read) {
            json_error(PERMISSION_DENIED, 403);
        }
        return;
    }
    $key = PERMISSION_ENDPOINTS[$endpoint] ?? null;
    if ($key === null) {
        return;
    }
    if ($read) {
        $allowed = match ($endpoint) {
            'dashboard'                   => !isset($_GET['audit']) && can('dashboard/overview', 'view'),   // the audit log: admins only
            // Leave approvals: the Manager stage's approvers and HR's (src/leave_approval.php shows each its stages).
            'leave-approvals'             => can('employee/leave-approval', 'view') || can('employee/leave-hr-approval', 'view'),
            default                       => !in_array($endpoint, PERMISSION_GUARDED_READS, true) || can($key, 'view'),
        };
    } elseif ($endpoint === 'leave-approvals' && $method === 'PUT') {
        // Approve / reject: the stage's own permission is checked there (Manager, HR; Admin: admins).
        $allowed = can('employee/leave-approval', 'edit') || can('employee/leave-hr-approval', 'edit');
    } elseif (in_array($endpoint, PERMISSION_FILE_ENDPOINTS, true)) {
        $allowed = can($key, 'create') || can($key, 'edit') || ($method === 'DELETE' && can($key, 'delete'));
    } elseif ($method === 'DELETE') {
        $allowed = can($key, 'delete');
    } elseif ($method === 'POST' && !isset($_GET['bulk']) && !isset($_GET['id'])) {
        $allowed = can($key, 'create');
    } elseif ($method === 'POST') {
        $allowed = can($key, 'create') || can($key, 'edit');
    } else {
        $allowed = can($key, 'edit');
    }
    if (!$allowed) {
        json_error(PERMISSION_DENIED, 403);
    }
}
