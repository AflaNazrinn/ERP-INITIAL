<?php
declare(strict_types=1);

/*
 * Supplier Aging (Purchase Book › Payable › Supplier Aging), src/supplier_aging.php. Needs its view permission.
 *   GET → { today, baseCurrency, suppliers }: each supplier's unpaid balance in Not Due, 1–30, 31–60, 61–90 and
 *         Above 90 days past the due date, with the invoices behind it
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/supplier_aging.php';

allow_methods('GET');
header('Cache-Control: no-store');
json_out(supplier_aging());
