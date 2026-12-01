<?php
declare(strict_types=1);

/*
 * Demo data for the Stock Ledger (Supply Management › Stock Ledger), which is worked out from the stock documents:
 *   2 stock points, 3 suppliers and 3 customers (when the company has none named so),
 *   then over the last 30 days: 3 GRNs and 2 purchase entries (stock in), 3 delivery notes, 3 POS invoices and
 *   2 souq invoices (stock out), 1 purchase return and 1 stock transfer between the two stock points.
 * Saved through the same functions the API uses, so codes, stock checks and totals are the real ones. The items are
 * the company's own (the first ones on file); every demo document's remarks start with "Demo data", the masters'
 * names with "DEMO", so they are easy to find and delete.
 *
 *   php backend/bin/seed-stock-ledger.php --company=CODE [--user=USERNAME]
 * --user: who the documents are created by (the Audit Trail); default the company's first admin.
 * Refuses to run twice (when a demo GRN already exists).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../src/security.php';            // current_user(): who made a POS / souq sale
require_once __DIR__ . '/../src/master_validation.php';
require_once __DIR__ . '/../src/warehouses.php';
require_once __DIR__ . '/../src/suppliers.php';
require_once __DIR__ . '/../src/customers.php';
require_once __DIR__ . '/../src/purchase_book.php';
require_once __DIR__ . '/../src/purchase_entry.php';
require_once __DIR__ . '/../src/sales_book.php';
require_once __DIR__ . '/../src/purchase_return.php';
require_once __DIR__ . '/../src/supply.php';

const DEMO = 'Demo data';
$options = getopt('', ['company:', 'user:']);
if (empty($options['company'])) {
    fwrite(STDERR, "Usage: php backend/bin/seed-stock-ledger.php --company=CODE [--user=USERNAME]\n");
    exit(1);
}
use_company(strtoupper((string) $options['company']));
$say = static fn (string $line) => print($line . "\n");
$created = [];                                   // [table, id], removed again if a later step fails
$undo = static function () use (&$created): void {
    foreach (array_reverse($created) as [$table, $id]) {
        query("DELETE FROM `$table` WHERE id = ?", [$id]);
    }
};

try {
    if (query('SELECT COUNT(*) FROM grns WHERE remarks LIKE ?', [DEMO . '%'])->fetchColumn() > 0) {
        $say('Demo Stock Ledger documents already exist; nothing added.');
        exit(1);
    }
    // The signed-in user the documents are made by (created_user_id, the Audit Trail).
    $user = isset($options['user'])
        ? query('SELECT id, username, full_name FROM users WHERE username = ?', [(string) $options['user']])->fetch()
        : query('SELECT id, username, full_name FROM users WHERE is_admin = 1 ORDER BY id LIMIT 1')->fetch();
    if (!$user) {
        $say('No such user; nothing added.');
        exit(1);
    }
    $code = strtoupper((string) $options['company']);
    $_SESSION['company'] = $code;
    $_SESSION['user'] = ['id' => (int) $user['id'], 'username' => $user['username'], 'fullName' => $user['full_name'], 'company' => ['code' => $code, 'name' => $code]];

    // Ten items with a unit; their buying rate (else a made-up one) is the cost, and a quarter more the selling price.
    $items = query('SELECT id, uom_id, buying_rate FROM items WHERE uom_id IS NOT NULL ORDER BY id LIMIT 10')->fetchAll();
    if (count($items) < 4) {
        $say('Add at least 4 items with a unit first (Masters > Item); nothing added.');
        exit(1);
    }
    $cost = static fn (int $n): float => (float) ($items[$n % count($items)]['buying_rate'] ?: [12.5, 3.2, 0.35, 9.75, 1.1, 7.4, 22.0, 4.8, 15.25, 2.6][$n % 10]);
    $item = static fn (int $n): array => ['itemId' => (int) $items[$n % count($items)]['id'], 'uomId' => (int) $items[$n % count($items)]['uom_id']];
    $money = static fn (float $n): string => number_format($n, 3, '.', '');
    $day = static fn (int $ago): string => date('Y-m-d', strtotime("-$ago days"));

    // Masters: found by name, else created.
    $find = static fn (string $table, string $column, string $name) => query("SELECT id FROM `$table` WHERE $column = ?", [$name])->fetchColumn();
    $master = static function (string $table, string $column, string $name, callable $save) use ($find, &$created): int {
        $id = $find($table, $column, $name);
        if ($id !== false) {
            return (int) $id;
        }
        $id = (int) $save()['id'];
        $created[] = [$table, $id];
        return $id;
    };
    $wh = [];
    foreach ([['DEMO MUSCAT MAIN WAREHOUSE', 'Muscat'], ['DEMO SOHAR BRANCH STORE', 'Sohar']] as [$name, $city]) {
        $wh[] = $master('warehouses', 'warehouse_name', $name, static fn () => warehouse_save(['warehouseName' => $name, 'type' => 'Warehouse',
            'country' => 'Oman', 'city' => $city, 'remarks' => DEMO . '.']));
    }
    $sup = [];
    foreach (['DEMO GULF VALVES LLC', 'DEMO OMAN PIPES & FITTINGS', 'DEMO AL MAHA TRADING'] as $name) {
        $sup[] = $master('suppliers', 'supplier_name', $name, static fn () => supplier_save(['supplierName' => $name, 'country' => 'Oman', 'city' => 'Muscat']));
    }
    $cus = [];
    foreach (['DEMO AL NOOR TRADING LLC', 'DEMO GULF BUILDERS GROUP', 'DEMO SOHAR ENGINEERING CO'] as $name) {
        $cus[] = $master('customers', 'customer_name', $name, static fn () => customer_save(['customerName' => $name, 'country' => 'Oman', 'city' => 'Muscat']));
    }
    $made = [];
    $keep = static function (string $label, string $table, array $doc) use (&$made, &$created): array {
        $made[$label][] = $doc['code'];
        $created[] = [$table, (int) $doc['id']];
        return $doc;
    };

    // Stock in. GRNs: [days ago, supplier, stock point, [item => qty]]
    foreach ([[28, 0, 0, [0 => 120, 1 => 200, 2 => 500, 3 => 60]], [24, 1, 0, [4 => 300, 5 => 80, 6 => 40]], [20, 2, 1, [0 => 50, 1 => 80, 7 => 100, 8 => 30, 9 => 150]]]
             as $g => [$ago, $s, $w, $lines]) {
        $rows = [];
        foreach ($lines as $n => $qty) {
            $rejected = $g === 1 && $n === 4 ? 5 : 0;     // a few rejected on the second GRN
            $rows[] = $item($n) + ['receivedQty' => (string) $qty, 'acceptedQty' => (string) ($qty - $rejected), 'rejectedQty' => (string) $rejected,
                'rejectReason' => $rejected ? 'Damaged on Receipt' : '', 'unitCost' => $money($cost($n)), 'vatRate' => '5', 'discountPct' => '0'];
        }
        $keep('GRNs', 'grns', grn_save(['grnDate' => $day($ago), 'supplierId' => $sup[$s], 'warehouseId' => $wh[$w], 'vatMode' => 'exclude',
            'remarks' => DEMO . ': goods received.', 'items' => $rows]));
    }
    // Purchase entries with no GRN: goods taken in on the supplier's bill (at the item's own stock point).
    foreach ([[18, 0, [2 => 250, 3 => 40]], [12, 1, [5 => 60, 6 => 25]]] as $p => [$ago, $s, $lines]) {
        $rows = [];
        foreach ($lines as $n => $qty) {
            $rows[] = $item($n) + ['quantity' => (string) $qty, 'price' => $money($cost($n)), 'vatRate' => '5'];
        }
        $keep('Purchase Entries', 'purchase_entries', purchase_entry_save(['purchaseDate' => $day($ago), 'supplierId' => $sup[$s],
            'supplierInvoiceNo' => 'INV-DEMO-' . (2201 + $p), 'vatMode' => 'exclude', 'remarks' => DEMO . ': supplier bill.', 'items' => $rows]));
    }
    // A stock transfer: part of the main warehouse's stock to the branch.
    $rows = [];
    foreach ([0 => 30, 1 => 50, 2 => 100] as $n => $qty) {
        $rows[] = $item($n) + ['quantity' => (string) $qty, 'unitCost' => $money($cost($n))];
    }
    $keep('Stock Transfers', 'stock_transfers', stock_transfer_save(['transferDate' => $day(16), 'fromWarehouseId' => $wh[0], 'toWarehouseId' => $wh[1],
        'remarks' => DEMO . ': branch replenishment.', 'items' => $rows]));

    // Stock out, at a quarter over cost. Delivery notes: [days ago, customer, stock point, [item => qty]]
    $sale = static fn (int $n, int $qty): array => $item($n) + ['quantity' => (string) $qty, 'price' => $money($cost($n) * 1.25), 'vatRate' => '5', 'discountPct' => '0'];
    foreach ([[14, 0, 0, [0 => 20, 1 => 40]], [10, 1, 0, [3 => 15, 4 => 100, 5 => 10]], [6, 2, 1, [0 => 10, 7 => 25]]] as [$ago, $c, $w, $lines]) {
        $rows = [];
        foreach ($lines as $n => $qty) {
            $rows[] = $sale($n, $qty) + ['warehouseId' => $wh[$w]];   // a delivery note's goods leave each line's stock point
        }
        $keep('Delivery Notes', 'delivery_notes', sb_save('dn', ['deliveryNoteDate' => $day($ago), 'customerId' => $cus[$c],
            'salesman' => strtoupper($user['username']), 'vatMode' => 'exclude', 'remarks' => DEMO . ': goods delivered.', 'items' => $rows]));
    }
    // POS invoices at the main warehouse counter (a walk-in, paid in full).
    foreach ([[9, null, [2 => 30, 4 => 20]], [5, 0, [1 => 10]], [2, null, [5 => 4, 6 => 2, 2 => 15]]] as [$ago, $c, $lines]) {
        $rows = [];
        foreach ($lines as $n => $qty) {
            $rows[] = $sale($n, $qty);
        }
        $keep('POS Invoices', 'pos_invoices', sb_save('pos', ['invoiceDate' => $day($ago), 'documentTitle' => 'Tax Invoice',
            'customerId' => $c === null ? null : $cus[$c], 'warehouseId' => $wh[0], 'paymentMode' => 'Immediate / Cash & Card', 'vatMode' => 'exclude',
            'referenceNo' => 'Counter 1', 'remarks' => DEMO . ': counter sale.', 'items' => $rows]));
    }
    // Souq invoices from the branch, on 15 days' credit.
    foreach ([[7, 1, [8 => 6, 9 => 40]], [3, 2, [7 => 20, 1 => 10]]] as [$ago, $c, $lines]) {
        $rows = [];
        foreach ($lines as $n => $qty) {
            $rows[] = $sale($n, $qty);
        }
        $keep('Souq Invoices', 'souq_invoices', sb_save('souq', ['invoiceDate' => $day($ago), 'dueDate' => $day($ago - 15), 'documentTitle' => 'Souq Invoice',
            'customerId' => $cus[$c], 'warehouseId' => $wh[1], 'paymentMode' => 'Net 15 Days', 'vatMode' => 'exclude',
            'remarks' => DEMO . ': souq sale.', 'items' => $rows]));
    }
    // A purchase return: faulty pieces of the first GRN's items sent back to its supplier.
    $keep('Purchase Returns', 'purchase_returns', purchase_return_save(['returnDate' => $day(4), 'supplierId' => $sup[0], 'warehouseId' => $wh[0],
        'supplierInvoiceNo' => 'INV-DEMO-2101', 'returnReason' => 'Defective / Faulty', 'settlementMode' => 'Debit Note', 'createdBy' => strtoupper($user['username']),
        'vatMode' => 'exclude', 'remarks' => DEMO . ': faulty pieces returned.',
        'items' => [$item(0) + ['quantity' => '4', 'price' => $money($cost(0)), 'vatRate' => '5', 'condition' => 'Defective'],
            $item(3) + ['quantity' => '2', 'price' => $money($cost(3)), 'vatRate' => '5', 'condition' => 'Damaged']]]));

    $say("Demo Stock Ledger data added to {$options['company']} (created by {$user['username']}):");
    foreach ($made as $label => $codes) {
        $say(sprintf('  %-17s %s', $label . ':', implode(', ', $codes)));
    }
} catch (ValidationError $e) {
    $undo();
    $say('Not added, a document was refused: ' . json_encode($e->fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    exit(1);
} catch (Throwable $e) {
    $undo();
    $say('Not added: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    exit(1);
}
