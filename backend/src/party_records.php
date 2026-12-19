<?php
declare(strict_types=1);

require_once __DIR__ . '/party_documents.php';
require_once __DIR__ . '/company_currency.php';

/*
 * The rows a party (supplier or customer) carries besides its own columns: contacts, quotation lines,
 * previous purchase / sales orders and the details of its uploaded documents. Suppliers and customers
 * have the same tables (supplier_* / customer_*), so one module serves both; $kind picks the tables.
 */

const PARTY_TABLES = [
    'supplier' => ['owner' => 'supplier_id', 'contacts' => 'supplier_contacts', 'quotations' => 'supplier_quotation_items', 'orders' => 'supplier_orders'],
    'customer' => ['owner' => 'customer_id', 'contacts' => 'customer_contacts', 'quotations' => 'customer_quotation_items', 'orders' => 'customer_orders'],
];
// Purchase orders (suppliers) and sales orders (customers) move through different statuses.
const PARTY_ORDER_STATUSES = ['supplier' => ['Pending', 'Fulfilled'], 'customer' => ['Pending', 'Delivered', 'Invoiced']];
// Payment terms a supplier or customer can have (blank: none set).
const PARTY_PAYMENT_TERMS = ['Cash', 'Advance', 'Net 15', 'Net 30', 'Net 45', 'Net 60', 'Net 90'];
const PARTY_CURRENCIES = ['OMR', 'AED', 'SAR', 'QAR', 'KWD', 'BHD', 'USD', 'EUR', 'INR', 'GBP', 'PKR', 'EGP', 'JOD', 'TRY', 'CNY', 'JPY', 'KRW'];
const PARTY_STATUSES = ['active', 'inactive'];

/*
 * The C.R No column of suppliers / customers (migration 2026_12_01_003). A server whose database has not had that
 * migration yet keeps the number in the comments instead (party_cr_no_row()). Asked once per request.
 */
function party_has_cr_no(string $table): bool
{
    static $has = [];
    return $has[$table] ??= (bool) query("SHOW COLUMNS FROM `$table` LIKE 'cr_no'")->fetch();
}

/* A C.R No is shown and saved without its bars: "12/23/444" is 1223444 (crNumber() in dashboard.js does the same). */
function party_cr_no(string $number): string
{
    return trim(preg_replace('~\s*[/\\\\|]\s*~', '', $number));
}

/*
 * $row ready to save: as it is, or without the C.R No column a database does not have yet. The number is then a
 * "C.R No: 1234567" line at the start of the comments ($notes: the column's name), where the migration finds it and
 * moves it to its own field.
 */
function party_cr_no_row(string $table, array $row, string $notes): array
{
    if (party_has_cr_no($table)) {
        return $row;
    }
    $note = 'C.R No: ' . $row['cr_no'];
    if ($row['cr_no'] !== '' && !preg_match('~' . preg_quote($note, '~') . '(?![\w/])~', $row[$notes])) {
        $row[$notes] = rtrim("$note\n" . $row[$notes]);
    }
    unset($row['cr_no']);
    return $row;
}

/* Reads each row of $key with $read(Input $row) → clean array, or null for a blank row. Errors name the row. */
function party_read_rows(Input $in, string $key, string $label, callable $read): array
{
    $clean = [];
    foreach ($in->rows($key) as $index => $line) {
        $row = new Input($line);
        $value = $read($row);
        try {
            $row->done();
        } catch (ValidationError $e) {
            $in->fail($key, "$label row " . ($index + 1) . ': ' . $e->getMessage());
            continue;
        }
        if ($value !== null) {
            $clean[] = $value;
        }
    }
    return $clean;
}

/* contacts, quotations, orders and documents from a save payload; blank rows are dropped. */
function party_rows_input(Input $in, string $kind): array
{
    $allBlank = static fn (array $values) => implode('', array_map(static fn ($v) => (string) $v, $values)) === '';
    $rows = [
        'contacts' => party_read_rows($in, 'contacts', 'Contact', static function (Input $r) use ($allBlank) {
            $v = ['name' => $r->text('name', 'Name', 100), 'designation' => $r->text('designation', 'Designation', 100),
                  'number' => $r->phone('number', 'Mobile number'), 'email' => $r->email('email', 'Email', 150)];
            return $allBlank($v) ? null : $v;
        }),
        'quotations' => party_read_rows($in, 'quotations', 'Quotation', static function (Input $r) use ($allBlank) {
            $v = ['itemName' => $r->text('itemName', 'Item name', 500), 'description' => $r->text('description', 'Description', 255),
                  'unit' => $r->text('unit', 'Unit', 40), 'rate' => $r->decimal('rate', 'Rate', 15, 3),
                  'deliveryTime' => $r->text('deliveryTime', 'Delivery time', 60), 'warranty' => $r->text('warranty', 'Warranty', 60)];
            return $allBlank($v) ? null : $v;
        }),
        'orders' => party_read_rows($in, 'orders', 'Order', static function (Input $r) use ($allBlank, $kind) {
            $v = ['number' => $r->text('number', 'Order number', 40), 'value' => $r->decimal('value', 'Total value', 15, 3),
                  'items' => $r->whole('items', 'Total items')];
            // Sales orders only: the quotation the order came from.
            $quotationRef = $kind === 'customer' ? $r->text('quotationRef', 'Quotation ref', 40) : '';
            $documentId = $r->whole('documentId', 'Order document');
            if ($allBlank($v) && $documentId === null) {
                return null;   // a row with only its default date and status is blank
            }
            if ($v['number'] === '') {
                $r->fail('number', 'Order number is required.');
            }
            return $v + ['date' => $r->date('date', 'Order date'), 'status' => $r->choice('status', 'Status', PARTY_ORDER_STATUSES[$kind], 'Pending'),
                         'quotationRef' => $quotationRef, 'documentId' => $documentId];
        }),
        // Stored documents kept on the form: [{ id, type, expiry }]. Only used on an update.
        'documents' => party_read_rows($in, 'documents', 'Document', static fn (Input $r) => [
            'id' => $r->whole('id', 'Document', true), 'type' => $r->text('type', 'Document type', 60), 'expiry' => $r->date('expiry', 'Expiry date'),
        ]),
    ];
    // An order number names one order of the party: its PO / SO document is linked by it after an upload.
    $seen = [];
    foreach ($rows['orders'] as $o) {
        $key = mb_strtoupper($o['number']);
        if (isset($seen[$key])) {
            $in->fail('orders', "Order {$o['number']} is listed twice.");
        }
        $seen[$key] = true;
    }
    return $rows;
}

/*
 * Writes the rows of one party inside the caller's transaction. Contacts, quotations and orders are
 * replaced. On an update, documents missing from the list are deleted; returns their stored paths so
 * the caller can remove the files once the transaction has committed.
 */
function party_rows_save(string $kind, int $ownerId, array $rows, bool $isUpdate): array
{
    $t = PARTY_TABLES[$kind];
    $owner = $t['owner'];
    foreach (['contacts', 'quotations', 'orders'] as $part) {
        query("DELETE FROM `{$t[$part]}` WHERE `$owner` = ?", [$ownerId]);
    }
    foreach ($rows['contacts'] as $order => $c) {
        query("INSERT INTO `{$t['contacts']}` (`$owner`, contact_name, designation, contact_number, email, sort_order) VALUES (?, ?, ?, ?, ?, ?)",
            [$ownerId, $c['name'], $c['designation'], $c['number'], $c['email'], $order + 1]);
    }
    foreach ($rows['quotations'] as $order => $q) {
        query("INSERT INTO `{$t['quotations']}` (`$owner`, item_name, description, unit, rate, delivery_time, warranty, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$ownerId, $q['itemName'], $q['description'], $q['unit'], $q['rate'], $q['deliveryTime'], $q['warranty'], $order + 1]);
    }
    $docs = PARTY_DOCUMENTS[$kind];
    // Only a document of this party can be an order's document.
    $ownDocs = array_flip(array_map('intval',
        query("SELECT id FROM `{$docs['table']}` WHERE `$owner` = ?", [$ownerId])->fetchAll(PDO::FETCH_COLUMN)));
    $kept = [];
    foreach ($rows['orders'] as $order => $o) {
        $documentId = isset($o['documentId'], $ownDocs[$o['documentId']]) ? $o['documentId'] : null;
        if ($documentId !== null) {
            $kept[$documentId] = true;   // an order's document stays while the order does
        }
        if ($kind === 'customer') {
            query("INSERT INTO customer_orders (customer_id, order_number, order_date, quotation_ref, total_value, total_items, status, document_id, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$ownerId, $o['number'], $o['date'], $o['quotationRef'], $o['value'], $o['items'], $o['status'], $documentId, $order + 1]);
        } else {
            query("INSERT INTO supplier_orders (supplier_id, order_number, order_date, total_value, total_items, status, document_id, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$ownerId, $o['number'], $o['date'], $o['value'], $o['items'], $o['status'], $documentId, $order + 1]);
        }
    }
    if (!$isUpdate) {
        return [];
    }
    foreach ($rows['documents'] as $d) {
        $kept[$d['id']] = true;
        query("UPDATE `{$docs['table']}` SET doc_type = ?, expiry_date = ? WHERE id = ? AND `$owner` = ?", [$d['type'], $d['expiry'], $d['id'], $ownerId]);
    }
    $removed = [];
    foreach (query("SELECT id, file_path FROM `{$docs['table']}` WHERE `$owner` = ?", [$ownerId])->fetchAll() as $doc) {
        if (!isset($kept[(int) $doc['id']])) {
            query("DELETE FROM `{$docs['table']}` WHERE id = ?", [$doc['id']]);
            $removed[] = $doc['file_path'];
        }
    }
    return $removed;
}

/* contacts, quotations, orders and documents of one party, as the form and the View popup show them. */
function party_rows_find(string $kind, int $ownerId): array
{
    $t = PARTY_TABLES[$kind];
    $owner = $t['owner'];
    $contacts = query("SELECT * FROM `{$t['contacts']}` WHERE `$owner` = ? ORDER BY sort_order, id", [$ownerId])->fetchAll();
    $quotations = query("SELECT * FROM `{$t['quotations']}` WHERE `$owner` = ? ORDER BY sort_order, id", [$ownerId])->fetchAll();
    $docs = PARTY_DOCUMENTS[$kind]['table'];
    $orders = query("SELECT o.*, d.original_name AS document_name FROM `{$t['orders']}` o LEFT JOIN `$docs` d ON d.id = o.document_id
                     WHERE o.`$owner` = ? ORDER BY o.sort_order, o.id", [$ownerId])->fetchAll();
    return [
        'contacts' => array_map(static fn ($c) => [
            'name' => $c['contact_name'], 'designation' => $c['designation'], 'number' => $c['contact_number'], 'email' => $c['email'],
        ], $contacts),
        'quotations' => array_map(static fn ($q) => [
            'itemName' => $q['item_name'], 'description' => $q['description'], 'unit' => $q['unit'], 'rate' => $q['rate'],
            'deliveryTime' => $q['delivery_time'], 'warranty' => $q['warranty'],
        ], $quotations),
        'orders' => array_map(static fn ($o) => [
            'number' => $o['order_number'], 'date' => $o['order_date'], 'quotationRef' => $o['quotation_ref'] ?? '', 'value' => $o['total_value'],
            'items' => $o['total_items'] === null ? null : (int) $o['total_items'], 'status' => $o['status'],
            'document' => $o['document_id'] === null ? null : ['id' => (int) $o['document_id'], 'name' => $o['document_name']],
        ], $orders),
        'documents' => party_documents_list($kind, $ownerId),
    ];
}

/* The rows of a found party in save-payload form (for updates that send only some keys). */
function party_rows_as_input(array $party): array
{
    return [
        'contacts' => $party['contacts'], 'quotations' => $party['quotations'],
        'orders' => array_map(static fn ($o) => array_diff_key($o, ['document' => 0]) + ['documentId' => $o['document']['id'] ?? null], $party['orders']),
        'documents' => array_map(static fn ($d) => ['id' => $d['id'], 'type' => $d['docType'], 'expiry' => $d['expiryDate']], $party['documents']),
    ];
}

/* Deletes a party and then its stored document files. 409 while items still name it as a supplier. */
function party_delete(string $kind, string $table, int $id, string $notFound): void
{
    $docs = PARTY_DOCUMENTS[$kind];
    $paths = query("SELECT file_path FROM `{$docs['table']}` WHERE `{$docs['owner']}` = ?", [$id])->fetchAll(PDO::FETCH_COLUMN);
    delete_row($table, $id, $notFound);   // contacts, documents, quotations and orders cascade
    foreach ($paths as $path) {
        delete_stored($path);
    }
}

/* A supplier's / customer's Account Head: the user who created it (an employee login: the employee's name).
   An update keeps the saved one; a record saved before this (or without one) takes the user saving it. */
function party_account_head(string $table, ?int $id): string
{
    if ($id !== null) {
        $saved = trim((string) query("SELECT account_head FROM $table WHERE id = ?", [$id])->fetchColumn());
        if ($saved !== '' && !in_array($saved, ['Sundry Creditors', 'Sundry Debtors'], true)) {
            return $saved;
        }
    }
    $user = $_SESSION['user'] ?? [];
    return mb_substr(trim((string) ($user['fullName'] ?? '')) ?: trim((string) ($user['username'] ?? '')) ?: 'admin', 0, 100);
}
