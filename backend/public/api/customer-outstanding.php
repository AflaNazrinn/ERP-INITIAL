<?php
declare(strict_types=1);

/*
 * Customer Outstanding (Trade Management › Receivable): GET → { asOf, currency, customers, invoices }. Every invoice a
 * customer has not paid in full, with what was received against it (src/customer_outstanding.php). Needs the Customer
 * Outstanding view permission.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/customer_outstanding.php';

allow_methods('GET');
header('Cache-Control: no-store');
json_out(customer_outstanding());
