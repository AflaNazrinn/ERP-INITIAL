<?php
declare(strict_types=1);

/*
 * Banks (Masters › Bank): the company's bank accounts.
 * GET list / one / next code, POST create, PUT update, DELETE: see serve_master() in src/api_bootstrap.php.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/banks.php';

serve_master('banks_list', 'bank_find', 'bank_next_code', 'bank_save', 'bank_delete');
