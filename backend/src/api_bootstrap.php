<?php
declare(strict_types=1);

/*
 * Required first by every JSON endpoint in backend/public/api/.
 * Sends JSON headers, starts the session, answers 401 when nobody is signed in
 * (except endpoints that define PUBLIC_ENDPOINT), checks the CSRF token on writes,
 * and turns exceptions into JSON errors:
 *   ValidationError → 422 { "error": "...", "fields": { "field": "message" } }
 *   NotFound        → 404 { "error": "..." }
 *   anything else   → 500 { "error": "Something went wrong." } (details only in the PHP log)
 * Success responses are { "data": ... }. A successful write (POST / PUT / DELETE) also bumps this endpoint's
 * row in data_versions and names it in the X-Data-Version header ("uoms=42"), so other open browsers
 * (polling api/changes.php) reload it and this one knows the change was its own.
 */

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/master_validation.php';   // ValidationError, NotFound
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/audit_log.php';          // Dashboard › Audit Trail: every change, as it happens
require_once __DIR__ . '/company_currency.php';   // the company's base currency and VAT         // who may do what (User Setting)

function json_out(mixed $data, int $status = 200): never
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && !defined('PUBLIC_ENDPOINT') && $status < 400) {
        $name = data_version_name();
        header("X-Data-Version: $name=" . bump_data_version($name));
        audit_request($data, $status);                  // the Audit Trail: who did what, when
    }
    http_response_code($status);
    echo json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function json_error(string $message, int $status, array $fields = []): never
{
    http_response_code($status);
    $body = ['error' => $message];
    if ($fields) {
        $body['fields'] = $fields;
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* This endpoint's name in data_versions: its file name ("uoms", "item-documents" …). */
function data_version_name(): string
{
    return basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? 'unknown'), '.php');
}

/* Counts one more change to $name; returns the new version. Never fails the request it belongs to. */
function bump_data_version(string $name): int
{
    try {
        query('INSERT INTO data_versions (name, version) VALUES (?, 1) ON DUPLICATE KEY UPDATE version = version + 1', [$name]);
        return (int) query('SELECT version FROM data_versions WHERE name = ?', [$name])->fetchColumn();
    } catch (Throwable $e) {
        error_log((string) $e);   // e.g. the data_versions migration is not imported yet
        return 0;
    }
}

/* The request body as an array (JSON endpoints only). */
function json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_error('The request body must be a JSON object.', 400);
    }
    return $data;
}

/* Ends the request unless the method is one of $allowed. */
function allow_methods(string ...$allowed): string
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        json_error('Method not allowed.', 405);
    }
    return $method;
}

/* A positive whole-number query parameter, or null. */
function query_id(string $name): ?int
{
    $value = $_GET[$name] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    if (!ctype_digit((string) $value) || (int) $value < 1) {
        json_error("$name must be a positive whole number.", 400);
    }
    return (int) $value;
}

/* The ?q= search text ('' when absent). */
function query_search(): string
{
    $q = $_GET['q'] ?? '';
    return is_string($q) ? trim(mb_substr($q, 0, 100)) : '';
}

/*
 * The standard master endpoint:
 *   GET            → list (?q= search; ?all=1 also lists inactive records, for the list pages)
 *   GET ?id=N      → one record
 *   GET ?nextCode  → the code the next save will get (preview only)
 *   POST (JSON)    → create; 201 with the saved record, 422 with field errors
 *   PUT ?id=N      → update; only the keys sent change (an import can send a few columns)
 *   DELETE ?id=N   → delete; 409 when other records still use it
 * $save(array $data, ?int $id) creates when $id is null.
 */
function serve_master(callable $list, callable $find, callable $nextCode, callable $save, callable $delete): never
{
    $method = allow_methods('GET', 'POST', 'PUT', 'DELETE');
    if ($method !== 'GET') {
        lock_writes();
    }
    if ($method === 'POST' && isset($_GET['bulk'])) {
        json_out(serve_bulk_save($save));
    }
    if ($method === 'DELETE' && isset($_GET['bulk'])) {
        json_out(serve_bulk_delete($delete));
    }
    if ($method === 'POST') {
        $data = json_input();
        refuse_duplicate_name(data_version_name(), $data, null);
        json_out($save($data, null), 201);
    }
    if ($method === 'PUT' || $method === 'DELETE') {
        $id = query_id('id') ?? json_error('id is required.', 400);
        if ($method === 'DELETE') {
            $delete($id);
            json_out(['id' => $id]);
        }
        $data = json_input();
        refuse_duplicate_name(data_version_name(), $data, $id);
        $record = $save($data, $id);
        record_updater(data_version_name(), $id);   // the Audit Trail: who updated it
        json_out($record);
    }
    if (isset($_GET['nextCode'])) {
        json_out(['code' => $nextCode()]);
    }
    $id = query_id('id');
    json_out($id !== null ? $find($id) : $list(query_search(), isset($_GET['all'])));
}

/*
 * POST ?bulk=1 { "records": [ { "id": null | N, "data": { …the usual payload… } }, … ] } → one result per
 * record, in order: { "ok": true, "record": … } or { "ok": false, "error": "...", "fields": {…} }.
 * Each record is saved on its own (one bad row never undoes the others): an import of hundreds of rows
 * is one request instead of one per row. At most BULK_MAX_RECORDS records a request.
 */
const BULK_MAX_RECORDS = 200;

/*
 * No duplicate records: endpoint → [table, code column, name column, payload name key, noun].
 * Every create, and every update that changes the name, is refused when another saved record has the
 * same name (ignoring case; spaces count, "LOCK 1" is not "LOCK1"): from a form, an import or a quick create alike. Writes to one
 * endpoint run one at a time (lock_writes), so when two people save the same name at the same moment,
 * the first is saved and the second gets "already exists". Imports send "dedupe": true with
 * { "match": { code, name } }: a match there is a skip (duplicate: true), not an error.
 */
const MASTER_UNIQUE = [
    'uoms'               => ['uoms', 'uom_code', 'uom_name', 'unitName', 'unit'],
    'brands'             => ['brands', 'brand_code', 'brand_name', 'brandName', 'brand'],
    'categories'         => ['categories', 'category_code', 'category_name', 'categoryName', 'category'],
    'suppliers'          => ['suppliers', 'supplier_code', 'supplier_name', 'supplierName', 'supplier'],
    'customers'          => ['customers', 'customer_code', 'customer_name', 'customerName', 'customer'],
    'items'              => ['items', 'item_code', 'item_name', 'itemName', 'item'],
    'warehouses'         => ['warehouses', 'warehouse_code', 'warehouse_name', 'warehouseName', 'stock point'],
    'accounts'           => ['accounts', 'account_code', 'account_name', 'accountName', 'account'],
    'account-groups'     => ['account_groups', 'group_code', 'group_name', 'groupName', 'account group'],
    'banks'              => ['banks', 'bank_code', 'account_number', 'accountNumber', 'bank account'],   // a bank may repeat, an account number not
    'purchase-requests'  => ['purchase_requests', 'pr_code', null, null, 'purchase request'],
    'quotation-requests' => ['quotation_requests', 'rfq_code', null, null, 'quotation request'],
    'purchase-orders'    => ['purchase_orders', 'po_code', null, null, 'purchase order'],
    'grns'               => ['grns', 'grn_code', null, null, 'GRN'],
    'quotations'         => ['quotations', 'qt_code', null, null, 'quotation'],
    'sales-orders'       => ['sales_orders', 'so_code', null, null, 'sales order'],
    'delivery-notes'     => ['delivery_notes', 'dn_code', null, null, 'delivery note'],
    'proforma-invoices'  => ['proforma_invoices', 'pi_code', null, null, 'proforma invoice'],
    'tax-invoices'       => ['tax_invoices', 'ti_code', null, null, 'tax invoice'],
    'pos-invoices'       => ['pos_invoices', 'pos_code', null, null, 'POS invoice'],
    'souq-invoices'      => ['souq_invoices', 'souq_code', null, null, 'souq invoice'],
    'purchase-entries'   => ['purchase_entries', 'pe_code', null, null, 'purchase entry'],
    'sales-entries'      => ['sales_entries', 'se_code', null, null, 'sales entry'],
    'payment-vouchers'   => ['vouchers', 'voucher_code', null, null, 'payment voucher'],
    'receipt-vouchers'   => ['vouchers', 'voucher_code', null, null, 'receipt voucher'],
    'stock-adjustments'  => ['stock_adjustments', 'sa_code', null, null, 'stock adjustment'],
    'stock-transfers'    => ['stock_transfers', 'st_code', null, null, 'stock transfer'],
    'stock-reservations' => ['stock_reservations', 'sr_code', null, null, 'stock reservation'],
    'sales-returns'      => ['sales_returns', 'sr_code', null, null, 'sales return'],
    'credit-notes'       => ['credit_notes', 'cn_code', null, null, 'credit note'],
    'purchase-returns'   => ['purchase_returns', 'prt_code', null, null, 'purchase return'],
    'debit-notes'        => ['debit_notes', 'dbn_code', null, null, 'debit note'],
    'purchase-replacements' => ['purchase_replacements', 'prp_code', null, null, 'purchase replacement'],
    'sales-replacements' => ['sales_replacements', 'srp_code', null, null, 'sales replacement'],
    'employees'          => ['employees', 'emp_code', null, null, 'employee'],      // two people may share a name
    'users'              => ['users', 'username', null, null, 'user'],
];

/* A name as compared for duplicates: the spaces around it dropped and a run of them made one, as nameKey() in dashboard.js. */
function name_spacing(string $name): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $name));
}

/*
 * The saved record (other than $exceptId) with this name, as [id, code]; null when there is none. By code only for a
 * record without a name (documents: their number). A code alone is not the same record: an import's codes come from
 * another program (ITM-2026-0144 there may be another item here), so a row with another record's code and its own name
 * is a new record, not a duplicate to leave out: it is saved under the next code (a free code is kept: bulk_kept_code()).
 */
function find_existing(string $endpoint, string $code, string $name, int $exceptId = 0): ?array
{
    [$table, $codeColumn, $nameColumn] = MASTER_UNIQUE[$endpoint] ?? [null, null, null];
    if ($table === null) {
        return null;
    }
    $typed = trim($name);
    $name = name_spacing($name);
    $where = [];
    $params = [];
    if ($nameColumn !== null && $name !== '') {
        $where[] = "`$nameColumn` IN (?, ?)";     // as typed too: a form may have saved a run of spaces
        array_push($params, $name, $typed);
    } elseif (trim($code) !== '') {
        $where[] = "`$codeColumn` = ?";
        $params[] = trim($code);
    }
    if (!$where) {
        return null;
    }
    $row = query("SELECT id, `$codeColumn` AS code FROM `$table` WHERE (" . implode(' OR ', $where) . ') AND id <> ? LIMIT 1',
        [...$params, $exceptId])->fetch();
    return $row ? [(int) $row['id'], (string) $row['code']] : null;
}

/* Refuses (422 on the name field) a create, or a rename, that would repeat another record's name. */
function refuse_duplicate_name(string $endpoint, array $data, ?int $id): void
{
    [$table, , $nameColumn, $key, $noun] = MASTER_UNIQUE[$endpoint] ?? [null, null, null, null, null];
    if ($nameColumn === null || !is_string($data[$key] ?? null) || trim($data[$key]) === '') {
        return;
    }
    if ($id !== null) {
        $saved = query("SELECT `$nameColumn` FROM `$table` WHERE id = ?", [$id])->fetchColumn();
        if ($saved !== false && strcasecmp(name_spacing((string) $saved), name_spacing($data[$key])) === 0) {
            return;                              // the name is not changing (older look-alikes stay editable)
        }
    }
    $found = find_existing($endpoint, '', $data[$key], $id ?? 0);
    if ($found !== null) {
        throw new ValidationError([$key => ucfirst($noun) . " \"" . trim($data[$key]) . "\" already exists ({$found[1]})."]);
    }
}

/*
 * One write at a time per endpoint (MySQL GET_LOCK, held until the request ends): a save or an import
 * checks for duplicates and inserts without another request slipping in between. Other endpoints and
 * all reads are not held up. The lock name carries the database name: a shared MySQL server serves
 * other sites too.
 */
function lock_writes(): void
{
    $name = 'erp:' . query('SELECT DATABASE()')->fetchColumn() . ':' . data_version_name();
    if ((int) query('SELECT GET_LOCK(?, 30)', [mb_substr($name, 0, 64)])->fetchColumn() !== 1) {
        json_error('The server is busy saving other changes. Please try again.', 503);
    }
}

/* DELETE ?bulk=1 { "ids": [N, …] }: see bulk_delete_records() in src/bulk_delete.php. */
function serve_bulk_delete(callable $delete): array
{
    require_once __DIR__ . '/bulk_delete.php';
    $ids = json_input()['ids'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, static fn ($id) => !is_int($id) || $id < 1)) {
        json_error('ids must be a list of record ids.', 400);
    }
    if (count($ids) > BULK_MAX_DELETES) {
        json_error('Send at most ' . BULK_MAX_DELETES . ' records a request.', 413);
    }
    set_time_limit(600);
    return bulk_delete_records($ids, $delete);
}

/* A record an import created: imported = 1 (migration 2026_12_16_001), its updated_at left as it was. Nothing on a
   table without the column (a master the Audit Trail does not list, or a database without the migration yet). */
function bulk_mark_imported(string $endpoint, mixed $record): void
{
    $table = MASTER_UNIQUE[$endpoint][0] ?? null;
    $id = is_array($record) ? (int) ($record['id'] ?? 0) : 0;
    if ($table === null || $id < 1) {
        return;
    }
    try {
        query("UPDATE `$table` SET imported = 1, updated_at = updated_at WHERE id = ?", [$id]);
    } catch (PDOException) {
        // no imported column here
    }
}

/*
 * Stores the signed-in user as the one who last updated a record (updated_user_id, migration 2026_12_16_002), after
 * its save: the Audit Trail names them on "Updated a …". updated_at is kept as the save left it. Nothing without a
 * signed-in user, a table outside MASTER_UNIQUE or the column (the migration not run yet).
 */
function record_updater(string $endpoint, int $id): void
{
    $table = MASTER_UNIQUE[$endpoint][0] ?? null;
    $userId = (int) ($_SESSION['user']['id'] ?? 0);
    if ($table === null || $userId < 1) {
        return;
    }
    try {
        query("UPDATE `$table` SET updated_user_id = ?, updated_at = updated_at WHERE id = ?", [$userId, $id]);
    } catch (PDOException) {
        // no updated_user_id column here
    }
}

function serve_bulk_save(callable $save): array
{
    $records = json_input()['records'] ?? null;
    if (!is_array($records) || !array_is_list($records)) {
        json_error('records must be a list.', 400);
    }
    if (count($records) > BULK_MAX_RECORDS) {
        json_error('Send at most ' . BULK_MAX_RECORDS . ' records a request.', 413);
    }
    set_time_limit(120);
    $endpoint = data_version_name();
    $results = [];
    foreach ($records as $entry) {
        $id = $entry['id'] ?? null;
        $data = $entry['data'] ?? null;
        if (!is_array($data) || ($id !== null && (!is_int($id) || $id < 1))) {
            $results[] = ['ok' => false, 'error' => 'Each record needs data (and a whole-number id to update).'];
            continue;
        }
        // Each row as its own save: a new record needs Create, an update Edit (User Setting), as a form's save does.
        $key = PERMISSION_ENDPOINTS[$endpoint] ?? null;
        if ($key !== null && !can($key, $id === null ? 'create' : 'edit')) {
            $results[] = ['ok' => false, 'error' => PERMISSION_DENIED];
            continue;
        }
        if ($id === null && !empty($entry['dedupe']) && is_array($entry['match'] ?? null)
            && ($found = find_existing($endpoint, (string) ($entry['match']['code'] ?? ''), (string) ($entry['match']['name'] ?? ''))) !== null) {
            $results[] = ['ok' => false, 'duplicate' => true, 'error' => "Already exists ({$found[1]})."];
            continue;
        }
        try {
            refuse_duplicate_name($endpoint, $data, $id);
            $kept = $id === null ? bulk_kept_code($endpoint, $entry['keepCode'] ?? null) : null;
            import_document_code($kept);
            import_code_table($kept === null ? null : MASTER_UNIQUE[$endpoint][0]);
            $record = $save($data, $id);
            if ($id === null) {
                bulk_mark_imported($endpoint, $record);   // the Audit Trail: "Imported a …", not "Created a …"
            } else {
                record_updater($endpoint, $id);           // the Audit Trail: who updated it
            }
            $results[] = ['ok' => true, 'record' => $record];
        } catch (ValidationError $e) {
            $results[] = ['ok' => false, 'error' => $e->getMessage(), 'fields' => $e->fields];
        } catch (NotFound | Conflict $e) {
            $results[] = ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            $code = $e instanceof PDOException ? ($e->errorInfo[1] ?? null) : null;
            if ($code !== 1062 && $code !== 1451) {
                error_log((string) $e);          // the rows before it are saved; this one is reported
            }
            $results[] = ['ok' => false, 'error' => match ($code) {
                1062    => 'A record with the same code or name already exists.',
                1451    => 'This record is used by other records, so it cannot be changed this way.',
                default => 'Something went wrong saving this row.',
            }];
        } finally {
            import_document_code(null);
            import_code_table(null);
        }
    }
    return $results;
}

/*
 * The code an import asks to keep (keepCode) for a new record, so it is saved under the sheet's own code and not the
 * next one of the series: a master's Code ("ITM 1234", "CUS-0042"), or a document's Document No when that is a
 * document number ("QUO-946182", "SO-20254", "PO/24/117"). A Document No of digits only ("1", "12": the sheet's
 * Sl No) only groups the sheet's rows: the document gets the next number. Spaces inside are kept, runs of them made
 * one. Not for employees (their form takes the code itself) or users (the username is the code).
 * ValidationError when the code is too long for its column or another record already has it.
 */
function bulk_kept_code(string $endpoint, mixed $code): ?string
{
    [$table, $codeColumn, $nameColumn] = MASTER_UNIQUE[$endpoint] ?? [null, null, null];
    if ($table === null || in_array($endpoint, ['employees', 'users'], true) || !is_string($code)) {
        return null;
    }
    $code = trim((string) preg_replace('/\s+/u', ' ', $code));
    if ($code === '' || preg_match('/[\x00-\x1F\x7F]/', $code) || ($nameColumn === null && !preg_match('~\D~', $code))) {
        return null;
    }
    $max = $table === 'items' ? 30 : 20;
    if (mb_strlen($code) > $max) {
        throw new ValidationError(['code' => "Code \"$code\" is longer than $max characters."]);
    }
    if (query("SELECT 1 FROM `$table` WHERE `$codeColumn` = ? LIMIT 1", [$code])->fetchColumn()) {
        throw new ValidationError(['code' => "Code \"$code\" is already used by another record."]);
    }
    return $code;
}

/* What to fix when $e comes from missing settings, a database that cannot be reached, or a schema that is not up to date; null otherwise. */
function setup_problem(Throwable $e): ?string
{
    if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'companyconfig')) {
        return $e->getMessage();
    }
    if ($e instanceof Error && str_starts_with($e->getMessage(), 'Call to undefined function')) {
        return 'some of the program files are from an older version: upload the whole package again (public_html, src, migrations, bin, config.php and db.php together).';
    }
    if (!$e instanceof PDOException) {
        return null;
    }
    $code = (int) ($e->errorInfo[1] ?? $e->getCode());
    return match ($code) {
        1044       => "this company's database login may not open its database: check the company's entry in companyconfig.php.",
        1045       => "the database refused the login: check the company's entry (or 'server') in companyconfig.php.",
        1049       => "the company's database was not found: check its entry in companyconfig.php.",
        2002, 2005 => "the database server cannot be reached: check 'host' in companyconfig.php (localhost on Hostinger).",
        1146       => 'a database table is missing: import the files in migrations/ (see the deploy guide).',
        1054       => 'the database is not up to date: import the newest file in migrations/ (see the deploy guide).',
        default    => null,
    };
}

// Outside development, PHP warnings go to the error log only, never into a JSON response
// (shared hosts such as Hostinger often ship with display_errors on).
if (env('APP_ENV', 'production') !== 'development') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

set_exception_handler(static function (Throwable $e): void {
    // The session's company is gone from companyconfig.php (or there never was one): sign in again.
    if ($e instanceof CompanyMissing) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['user'], $_SESSION['company']);
        }
        json_error('Please sign in.', 401);
    }
    if ($e instanceof ValidationError) {
        json_error($e->getMessage(), 422, $e->fields);
    }
    if ($e instanceof NotFound) {
        json_error($e->getMessage(), 404);
    }
    if ($e instanceof Conflict) {
        json_error($e->getMessage(), 409);
    }
    // MySQL duplicate key: two people saved the same unique value at once.
    if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
        json_error('A record with the same code or name already exists.', 409);
    }
    // Server setup problems name the fix (no secrets: no names, hosts or passwords), so a fresh install on
    // Hostinger does not just say "Something went wrong". The full error still goes to the PHP log.
    if ($setup = setup_problem($e)) {
        error_log((string) $e);
        json_error("Server setup: $setup", 500);
    }
    // MySQL foreign key: the record is still used by other records (an item's unit, a stock point's racks ...).
    if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1451) {
        json_error('This record is used by other records, so it cannot be deleted or changed this way.', 409);
    }
    error_log((string) $e);
    json_error('Something went wrong. Please try again.', 500);
});

start_secure_session();

// Signed in, or 401. session.php and login.php define PUBLIC_ENDPOINT before requiring this file.
if (!defined('PUBLIC_ENDPOINT') && current_user() === null) {
    json_error('Please sign in.', 401);
}

// The page names the company it was opened for (X-Company). The session is shared by every tab, so after
// signing in to another company in one tab, an older tab would show that company's records under its own
// name: refuse (412), and the page reloads as the company now signed in.
$pageCompany = $_SERVER['HTTP_X_COMPANY'] ?? '';
if (!defined('PUBLIC_ENDPOINT') && $pageCompany !== '' && $pageCompany !== ($_SESSION['company'] ?? null)) {
    json_error('You are now signed in to another company. Reloading.', 412);
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)
    && !csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    json_error('Your session has expired. Reload the page and try again.', 403);
}

// What this user may do (User Setting): a write this user is not allowed answers 403 with the reason; a user turned
// off or removed is signed out.
if (!defined('PUBLIC_ENDPOINT')) {
    permission_enforce(data_version_name(), $_SERVER['REQUEST_METHOD'] ?? 'GET');
    // The Audit Trail names what a delete removed: read its code and name while it still exists.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'DELETE') {
        audit_snapshot();
    }
}

// Reads never change the session: release its file lock now, so one user's requests (a list, its lookups,
// the change poll) run side by side instead of waiting for each other.
if (!defined('PUBLIC_ENDPOINT') && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    session_write_close();
}
