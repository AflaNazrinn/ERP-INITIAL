<?php
declare(strict_types=1);

/*
 * Supplier Outstanding (Purchase Book › Payable › Supplier Outstanding), src/supplier_outstanding.php. Needs its view permission.
 *   GET                          → { today, baseCurrency, rows }: every unpaid purchase entry and opening balance left
 *   GET ?supplier=N[&entry=N]    → View: the purchase entry's items and payments, and the supplier's total outstanding
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/supplier_outstanding.php';

allow_methods('GET');
header('Cache-Control: no-store');
$supplier = query_id('supplier');
json_out($supplier !== null ? supplier_outstanding_view($supplier, query_id('entry')) : supplier_outstanding());
