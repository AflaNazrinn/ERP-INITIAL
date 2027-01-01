<?php
declare(strict_types=1);

/*
 * The audit log (migration 2027_01_01_001): one row per change anyone makes, written as it happens.
 *
 *   audit_request()   from json_out() (api_bootstrap.php) after every successful POST / PUT / DELETE of a signed-in
 *                     user: Created / Updated / Deleted / Uploaded / Imported / Approved … a record of this endpoint.
 *   audit_snapshot()  before a DELETE runs (api_bootstrap.php): the record's code and name, read while it still exists.
 *   audit_sign()      Signed In / Signed Out (api/login.php).
 *   audit_activities() the rows as the Audit Trail lists them (api/dashboard.php).
 *
 * Who: the user, with their employee's name (else the user's own) and role at that moment. What: the kind of record
 * (AUDIT_ENDPOINTS), its code and name. When, and from which IP address. Writing never fails the request: a database
 * without the table (the migration not run yet) simply records nothing.
 */

/* Party names of a document row t. */
const AUDIT_SUPPLIER = '(SELECT supplier_name FROM suppliers WHERE id = t.supplier_id)';
const AUDIT_CUSTOMER = '(SELECT customer_name FROM customers WHERE id = t.customer_id)';
const AUDIT_EMPLOYEE = "(SELECT TRIM(CONCAT(first_name, ' ', last_name)) FROM employees WHERE id = t.employee_id)";
const AUDIT_EMP_CODE = '(SELECT emp_code FROM employees WHERE id = t.employee_id)';

/*
 * endpoint => [noun, module, table, code expression, name expression] (t: the record's row). A table of null: the
 * record is not looked up (the company's own profile, icon, seal).
 */
const AUDIT_ENDPOINTS = [
    'account-groups'        => ['Account Group', 'Masters', 'account_groups', 't.group_code', 't.group_name'],
    'accounts'              => ['Account', 'Masters', 'accounts', 't.account_code', 't.account_name'],
    'banks'                 => ['Bank', 'Masters', 'banks', 't.bank_code', 't.bank_name'],
    'brands'                => ['Brand', 'Masters', 'brands', 't.brand_code', 't.brand_name'],
    'categories'            => ['Category', 'Masters', 'categories', 't.category_code', 't.category_name'],
    'sub-categories'        => ['Sub Category', 'Masters', 'sub_categories', "''", 't.sub_category_name'],
    'uoms'                  => ['Unit', 'Masters', 'uoms', 't.uom_code', 't.uom_name'],
    'warehouses'            => ['Stock Point', 'Masters', 'warehouses', 't.warehouse_code', 't.warehouse_name'],
    'rack-bins'             => ['Rack / Bin', 'Masters', 'rack_bins', 't.location_code', 't.location_name'],
    'items'                 => ['Item', 'Item Master', 'items', 't.item_code', 't.item_name'],
    'item-documents'        => ['Item Document', 'Item Master', 'item_documents', '(SELECT item_code FROM items WHERE id = t.item_id)', 't.original_name'],
    'item-purchase-price'   => ['Item Purchase Price', 'Item Master', 'items', 't.item_code', 't.item_name'],
    'suppliers'             => ['Supplier', 'Supplier Master', 'suppliers', 't.supplier_code', 't.supplier_name'],
    'supplier-documents'    => ['Supplier Document', 'Supplier Master', 'supplier_documents', '(SELECT supplier_code FROM suppliers WHERE id = t.supplier_id)', 't.original_name'],
    'supplier-rates'        => ['Supplier Rate', 'Supplier Master', 'suppliers', 't.supplier_code', 't.supplier_name'],
    'customers'             => ['Customer', 'Customer Master', 'customers', 't.customer_code', 't.customer_name'],
    'customer-documents'    => ['Customer Document', 'Customer Master', 'customer_documents', '(SELECT customer_code FROM customers WHERE id = t.customer_id)', 't.original_name'],
    'employees'             => ['Employee', 'Employee Management', 'employees', 't.emp_code', "TRIM(CONCAT(t.first_name, ' ', t.last_name))"],
    'employee-files'        => ['Employee Document', 'Employee Management', 'employee_documents', AUDIT_EMP_CODE, 't.original_name'],
    'documents'             => ['Company Document', 'Document Storage', 'company_documents', "''", 't.doc_name'],
    'leave-approvals'       => ['Leave Request', 'Employee Management', 'leave_requests', AUDIT_EMP_CODE, "CONCAT(" . AUDIT_EMPLOYEE . ", ' · ', t.leave_type)"],
    'my-leaves'             => ['Leave Request', 'Employee Management', 'leave_requests', AUDIT_EMP_CODE, "CONCAT(" . AUDIT_EMPLOYEE . ", ' · ', t.leave_type)"],
    'loans'                 => ['Loan Request', 'Employee Management', 'loan_requests', AUDIT_EMP_CODE, "CONCAT(" . AUDIT_EMPLOYEE . ", ' · ', t.loan_type)"],
    'users'                 => ['User', 'User Setting', 'users', 't.username', 't.full_name'],
    'purchase-requests'     => ['Purchase Request', 'Purchase Book', 'purchase_requests', 't.pr_code', "''"],
    'quotation-requests'    => ['Quotation Request', 'Purchase Book', 'quotation_requests', 't.rfq_code', "''"],
    'purchase-orders'       => ['Purchase Order', 'Purchase Book', 'purchase_orders', 't.po_code', AUDIT_SUPPLIER],
    'grns'                  => ['Goods Receipt Note', 'Purchase Book', 'grns', 't.grn_code', AUDIT_SUPPLIER],
    'purchase-entries'      => ['Purchase Entry', 'Purchase Book', 'purchase_entries', 't.pe_code', AUDIT_SUPPLIER],
    'purchase-returns'      => ['Purchase Return', 'Returns', 'purchase_returns', 't.prt_code', AUDIT_SUPPLIER],
    'purchase-replacements' => ['Purchase Replacement', 'Returns', 'purchase_replacements', 't.prp_code', AUDIT_SUPPLIER],
    'debit-notes'           => ['Debit Note', 'Accounting', 'debit_notes', 't.dbn_code', AUDIT_SUPPLIER],
    'quotations'            => ['Quotation', 'Trade', 'quotations', 't.qt_code', AUDIT_CUSTOMER],
    'sales-orders'          => ['Sales Order', 'Trade', 'sales_orders', 't.so_code', AUDIT_CUSTOMER],
    'delivery-notes'        => ['Delivery Note', 'Trade', 'delivery_notes', 't.dn_code', AUDIT_CUSTOMER],
    'proforma-invoices'     => ['Proforma Invoice', 'Transaction Entry', 'proforma_invoices', 't.pi_code', AUDIT_CUSTOMER],
    'tax-invoices'          => ['Tax Invoice', 'Transaction Entry', 'tax_invoices', 't.ti_code', AUDIT_CUSTOMER],
    'pos-invoices'          => ['POS Invoice', 'Transaction Entry', 'pos_invoices', 't.pos_code', 't.customer_name'],
    'souq-invoices'         => ['Souq Invoice', 'Transaction Entry', 'souq_invoices', 't.souq_code', AUDIT_CUSTOMER],
    'sales-entries'         => ['Sales Entry', 'Transaction Entry', 'sales_entries', 't.se_code', AUDIT_CUSTOMER],
    'sales-returns'         => ['Sales Return', 'Returns', 'sales_returns', 't.sr_code', AUDIT_CUSTOMER],
    'sales-replacements'    => ['Sales Replacement', 'Returns', 'sales_replacements', 't.srp_code', AUDIT_CUSTOMER],
    'credit-notes'          => ['Credit Note', 'Accounting', 'credit_notes', 't.cn_code', AUDIT_CUSTOMER],
    'payment-vouchers'      => ['Payment Voucher', 'Accounting', 'vouchers', 't.voucher_code', 't.party_name'],
    'receipt-vouchers'      => ['Receipt Voucher', 'Accounting', 'vouchers', 't.voucher_code', 't.party_name'],
    'stock-transfers'       => ['Stock Transfer', 'Supply Management', 'stock_transfers', 't.st_code', "''"],
    'stock-adjustments'     => ['Stock Adjustment', 'Supply Management', 'stock_adjustments', 't.sa_code', "''"],
    'stock-reservations'    => ['Stock Reservation', 'Supply Management', 'stock_reservations', 't.sr_code', AUDIT_CUSTOMER],
    'stock-levels'          => ['Stock Level', 'Supply Management', null, "''", "''"],
    'damage-restock'        => ['Damaged Stock', 'Supply Management', 'damage_restocks', 't.source_ref', 't.description'],
    'company-profile'       => ['Company Profile', 'Company', null, "''", "''"],
    'company-icon'          => ['Company Icon', 'Company', null, "''", "''"],
    'company-seal'          => ['Company Seal', 'Company', null, "''", "''"],
];

/* Another kind of record on the same endpoint, named by a request key: [noun, table, code, name]. */
const AUDIT_ALTERNATES = [
    'documents'      => ['employeeDoc' => ['Employee Document', 'employee_documents', AUDIT_EMP_CODE, 't.original_name'],
                         'employeeId'  => ['Employee Document', 'employees', 't.emp_code', "TRIM(CONCAT(t.first_name, ' ', t.last_name))"]],
    'employee-files' => ['photo'       => ['Employee Photo', 'employees', 't.emp_code', "TRIM(CONCAT(t.first_name, ' ', t.last_name))"]],
];

/* The record a file upload belongs to, by its request key: [table, code, name]. */
const AUDIT_PARENTS = [
    'employeeId' => ['employees', 't.emp_code', "TRIM(CONCAT(t.first_name, ' ', t.last_name))"],
    'itemId'     => ['items', 't.item_code', 't.item_name'],
    'supplierId' => ['suppliers', 't.supplier_code', 't.supplier_name'],
    'customerId' => ['customers', 't.customer_code', 't.customer_name'],
];

/* The past tense of a step's "action" (leave and loan approvals). */
const AUDIT_STEPS = ['approve' => 'Approved', 'reject' => 'Rejected', 'cancel' => 'Cancelled', 'accept' => 'Accepted',
    'decline' => 'Declined', 'pay' => 'Paid', 'verify' => 'Verified', 'revise' => 'Revised'];

/* The Audit Trail's status pill for each action. */
const AUDIT_STATUS = ['Deleted' => 'Deleted', 'Rejected' => 'Rejected', 'Declined' => 'Rejected', 'Cancelled' => 'Cancelled',
    'Updated' => 'Updated', 'Saved' => 'Updated', 'Revised' => 'Updated', 'Signed In' => 'Signed In', 'Signed Out' => 'Signed Out'];

$GLOBALS['audit_before'] = null;

/* The request's JSON body (or form fields), read once. */
function audit_input(): array
{
    static $input = null;
    if ($input === null) {
        $raw = (string) file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = is_array($json) ? $json : $_POST;
    }
    return $input;
}

/* The signed-in user as the audit names them: [id, name, role]. */
function audit_user(?int $userId = null): array
{
    $userId ??= (int) ($_SESSION['user']['id'] ?? 0);
    if ($userId < 1) {
        return [null, 'Not recorded', ''];
    }
    try {
        $row = query("SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))), ''), NULLIF(TRIM(u.full_name), ''), u.username) AS name,
                             u.is_admin, u.role FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?", [$userId])->fetch();
    } catch (PDOException) {
        $row = false;
    }
    if (!$row) {
        return [$userId, (string) ($_SESSION['user']['fullName'] ?? $_SESSION['user']['username'] ?? 'User'), ''];
    }
    $role = (int) $row['is_admin'] || $row['role'] === 'admin' ? 'Admin'
        : (['manager' => 'Manager', 'hr' => 'HR', 'accounts' => 'Accounts'][$row['role'] ?? ''] ?? 'Employee');
    return [$userId, trim((string) $row['name']), $role];
}

/* A record's [code, name] from its table; ['', ''] when it cannot be read. */
function audit_lookup(string $table, string $code, string $name, int $id): array
{
    foreach (["$code AS code, $name AS name", "$code AS code, '' AS name"] as $columns) {
        try {
            $row = query("SELECT $columns FROM `$table` t WHERE t.id = ?", [$id])->fetch();
            return $row ? [trim((string) $row['code']), trim((string) $row['name'])] : ['', ''];
        } catch (PDOException) {
            // a column this database does not have: try without the name
        }
    }
    return ['', ''];
}

/* A request key's positive integer value (query string first, then the body), or null. */
function audit_param(string $key): ?int
{
    $value = $_GET[$key] ?? audit_input()[$key] ?? null;
    return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
}

/* The record a request is about: [noun, id, code, name]. $data: the response (null before a delete). */
function audit_record(string $endpoint, mixed $data): array
{
    [$noun, , $table, $code, $name] = AUDIT_ENDPOINTS[$endpoint] ?? [audit_humanize($endpoint), '', null, "''", "''"];
    foreach (AUDIT_ALTERNATES[$endpoint] ?? [] as $key => [$altNoun, $altTable, $altCode, $altName]) {
        if (audit_param($key) !== null || ($key === 'photo' && isset($_FILES['photo']))) {
            $id = audit_param($key) ?? audit_param('employeeId');
            [$c, $n] = $id !== null ? audit_lookup($altTable, $altCode, $altName, $id) : ['', ''];
            return [$altNoun, $id, $c, $n];
        }
    }
    $id = is_array($data) && is_numeric($data['id'] ?? null) && !array_is_list($data) ? (int) $data['id'] : audit_param('id');
    if ($table !== null && $id !== null) {
        [$c, $n] = audit_lookup($table, $code, $name, $id);
        if ($c !== '' || $n !== '') {
            return [$noun, $id, $c, $n];
        }
    }
    // A file upload: the record it was added to.
    foreach (AUDIT_PARENTS as $key => [$parentTable, $parentCode, $parentName]) {
        if (($parentId = audit_param($key)) !== null) {
            [$c, $n] = audit_lookup($parentTable, $parentCode, $parentName, $parentId);
            return [$noun, $parentId, $c, $n];
        }
    }
    if (in_array($endpoint, ['company-profile', 'company-icon', 'company-seal'], true)) {
        return [$noun, null, (string) ($_SESSION['company'] ?? ''), (string) ($_SESSION['user']['company']['name'] ?? '')];
    }
    $fallback = is_array($data) && !array_is_list($data) ? (string) ($data['code'] ?? '') : '';
    return [$noun, $id, $fallback, is_array($data) && is_string($data['name'] ?? null) ? $data['name'] : ''];
}

/* "stock-levels" → "Stock Level". */
function audit_humanize(string $endpoint): string
{
    return preg_replace('/s$/', '', ucwords(str_replace('-', ' ', $endpoint))) ?? $endpoint;
}

/* A DELETE's record, read before it is gone. */
function audit_snapshot(): void
{
    try {
        $endpoint = data_version_name();
        $GLOBALS['audit_before'] = isset($_GET['bulk']) ? null : audit_record($endpoint, null);
    } catch (Throwable $e) {
        error_log('Audit snapshot: ' . $e->getMessage());
    }
}

/* What the request did: [action, count]. */
function audit_action(string $endpoint, string $method, int $status, mixed $data): array
{
    $input = audit_input();
    $step = is_string($input['action'] ?? null) ? strtolower($input['action']) : '';
    if (isset($_GET['bulk'])) {
        if ($method === 'DELETE') {
            $ids = $input['ids'] ?? [];
            return ['Deleted', is_array($ids) ? count($ids) : 0];
        }
        $done = is_array($data) ? count(array_filter($data, static fn ($r) => is_array($r) && ($r['ok'] ?? false))) : 0;
        return ['Imported', $done];
    }
    if ($step !== '' && isset(AUDIT_STEPS[$step])) {
        return [AUDIT_STEPS[$step], 1];
    }
    return match (true) {
        $method === 'DELETE' && $endpoint === 'my-leaves'         => ['Cancelled', 1],
        $method === 'DELETE' && in_array($endpoint, ['company-icon', 'company-seal'], true) => ['Removed', 1],
        $method === 'DELETE'                                      => ['Deleted', 1],
        $method === 'PUT'                                         => ['Updated', 1],
        $endpoint === 'damage-restock'                            => ['Moved to Stock', 1],
        (bool) $_FILES && $endpoint !== 'company-profile'         => ['Uploaded', 1],
        $status === 201                                           => ['Created', 1],
        default                                                   => ['Updated', 1],
    };
}

/* Writes one row; never fails the request. */
function audit_write(array $row): void
{
    try {
        query('INSERT INTO audit_log (user_id, user_name, user_role, action, endpoint, noun, module, record_id, record_code, record_label, item_count, ip_address)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $row['userId'], mb_substr($row['userName'], 0, 150), mb_substr($row['role'], 0, 40), $row['action'], mb_substr($row['endpoint'], 0, 60),
            mb_substr($row['noun'], 0, 80), mb_substr($row['module'], 0, 60), $row['recordId'], mb_substr($row['code'], 0, 60),
            mb_substr($row['label'], 0, 255), max(0, $row['count']), mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('Audit log not written: ' . $e->getMessage());   // e.g. migration 2027_01_01_001 not run yet
    }
}

/* A successful write of a signed-in user (json_out()). */
function audit_request(mixed $data, int $status): void
{
    try {
        $endpoint = data_version_name();
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'POST'));
        [$action, $count] = audit_action($endpoint, $method, $status, $data);
        [$noun, $recordId, $code, $label] = $method === 'DELETE' && $GLOBALS['audit_before'] !== null
            ? $GLOBALS['audit_before']
            : (isset($_GET['bulk']) ? [AUDIT_ENDPOINTS[$endpoint][0] ?? audit_humanize($endpoint), null, '', ''] : audit_record($endpoint, $data));
        [$userId, $userName, $role] = audit_user();
        audit_write(['userId' => $userId, 'userName' => $userName, 'role' => $role, 'action' => $action, 'endpoint' => $endpoint,
            'noun' => $noun, 'module' => AUDIT_ENDPOINTS[$endpoint][1] ?? 'Other', 'recordId' => $recordId, 'code' => $code,
            'label' => $label, 'count' => $count]);
    } catch (Throwable $e) {
        error_log('Audit log not written: ' . $e->getMessage());
    }
}

/* Signed In / Signed Out (api/login.php), while the session still holds the user. */
function audit_sign(string $action): void
{
    if ((int) ($_SESSION['user']['id'] ?? 0) < 1) {
        return;
    }
    [$userId, $userName, $role] = audit_user();
    audit_write(['userId' => $userId, 'userName' => $userName, 'role' => $role, 'action' => $action, 'endpoint' => 'login',
        'noun' => '', 'module' => 'Sign In', 'recordId' => null, 'code' => (string) ($_SESSION['user']['username'] ?? ''),
        'label' => '', 'count' => 1]);
}

/* "Purchase Entry" → "Purchase Entries". */
function audit_plural(string $noun): string
{
    return preg_match('/[^aeiou]y$/i', $noun) ? substr($noun, 0, -1) . 'ies' : (str_ends_with($noun, 's') ? $noun : $noun . 's');
}

/*
 * The logged activities, newest first, as the Audit Trail lists them; $limit 0: all. [] without the table.
 * Also returns the time of the first row (activities before it come from the records themselves) and the count.
 */
function audit_activities(int $limit = 0): array
{
    try {
        $first = query('SELECT MIN(logged_at) FROM audit_log')->fetchColumn();
        $total = (int) query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        $rows = query('SELECT * FROM audit_log ORDER BY logged_at DESC, id DESC' . ($limit > 0 ? ' LIMIT ' . $limit : ''))->fetchAll();
    } catch (PDOException) {
        return ['since' => null, 'total' => 0, 'activities' => []];
    }
    $out = [];
    foreach ($rows as $row) {
        $action = (string) $row['action'];
        $noun = (string) $row['noun'];
        $count = (int) $row['item_count'];
        $title = match (true) {
            $row['endpoint'] === 'login' => $action,
            $count !== 1                 => "$action $count " . audit_plural($noun),
            default                      => "$action " . (preg_match('/^[AEIOU]/', $noun) ? 'an ' : 'a ') . $noun,
        };
        $label = trim((string) $row['record_label']);
        $code = trim((string) $row['record_code']);
        $out[] = [
            'at' => date('c', strtotime((string) $row['logged_at'])),
            'user' => $row['user_name'] !== '' ? (string) $row['user_name'] : 'Not recorded',
            'role' => trim(implode(' · ', array_filter([(string) $row['user_role'], (string) $row['ip_address']]))),
            'title' => $title,
            'detail' => $row['endpoint'] === 'login' ? 'Username:' : ($label !== '' ? $label . ($code !== '' ? ':' : '') : ''),
            'ref' => $code !== '' ? ($row['endpoint'] === 'login' ? $code : '#' . $code) : '',
            'module' => (string) $row['module'],
            'status' => AUDIT_STATUS[$action] ?? 'Completed',
        ];
    }
    return ['since' => $first ?: null, 'total' => $total, 'activities' => $out];
}
