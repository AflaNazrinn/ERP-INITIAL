<?php
declare(strict_types=1);

/*
 * Supplier Ledger (Purchase Book › Payable › Supplier Ledger), src/supplier_ledger.php. Needs its view permission.
 *   GET ?types=1                                   → { types: [[value, label]], today }: the Transaction Type choices
 *   GET ?supplier=N&from=YYYY-MM-DD&to=YYYY-MM-DD[&type=…]
 *                                                  → the ledger: opening balance, rows with the running balance, totals
 *   GET ?supplier=N&view=pe:9 | grn:2 | pv:5 | prt:3  → View: that transaction's full details
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/supplier_ledger.php';

allow_methods('GET');
header('Cache-Control: no-store');
if (isset($_GET['types'])) {
    json_out(['types' => SL_TYPE_FILTERS, 'today' => date('Y-m-d')]);
}
$supplier = query_id('supplier') ?? json_error('supplier is required.', 400);
if (isset($_GET['view'])) {
    json_out(supplier_ledger_view($supplier, (string) $_GET['view']));
}
$date = static function (string $name, string $label): string {
    $value = (string) ($_GET[$name] ?? '');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$d || $d->format('Y-m-d') !== $value) {
        throw new ValidationError([$name => "$label must be a date."]);
    }
    return $value;
};
$from = $date('from', 'From date');
$to = $date('to', 'To date');
if ($from > $to) {
    throw new ValidationError(['to' => 'To date cannot be before the From date.']);
}
json_out(supplier_ledger($supplier, $from, $to, (string) ($_GET['type'] ?? '')));
