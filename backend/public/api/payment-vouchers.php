<?php
declare(strict_types=1);

/*
 * Payment vouchers (Transaction Entry › Payment Voucher). The requests: serve_vouchers() in src/vouchers.php.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/vouchers.php';

serve_vouchers('payment');
