<?php
declare(strict_types=1);

/*
 * Accounts (Masters › Account Name), each under an account group.
 * GET list / one / next code, POST create, PUT update, DELETE: see serve_master() in src/api_bootstrap.php.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/accounts.php';

serve_master('accounts_list', 'account_find', 'account_next_code', 'account_save', 'account_delete');
