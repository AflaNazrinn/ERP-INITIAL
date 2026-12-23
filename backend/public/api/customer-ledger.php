<?php
declare(strict_types=1);

/*
 * Customer Ledger (Trade Management › Receivable):
 *   GET                                      → { customers: [{ id, code, name, organization }] } (the popup's list)
 *   GET ?customerId=7&from=YYYY-MM-DD&to=…   → the customer's account for the dates: details, opening balance,
 *                                              total debit, total credit, closing balance and the entries with the
 *                                              balance after each (src/customer_ledger.php).
 * Needs the Customer Ledger view permission.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/customer_ledger.php';

allow_methods('GET');
header('Cache-Control: no-store');
$customerId = query_id('customerId');
if ($customerId === null) {
    json_out(['customers' => customer_ledger_customers()]);
}
json_out(customer_ledger($customerId, customer_ledger_date($_GET['from'] ?? null, 'From date'), customer_ledger_date($_GET['to'] ?? null, 'To date')));
