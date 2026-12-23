<?php
declare(strict_types=1);

/*
 * Customer Aging (Trade Management › Receivable): GET → { asOf, currency, overdue, notDue, totals, customers, invoices }.
 * Each customer's unpaid invoices by days past their due date (src/customer_aging.php). Needs the Customer Aging view
 * permission.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/customer_aging.php';

allow_methods('GET');
header('Cache-Control: no-store');
json_out(customer_aging());
