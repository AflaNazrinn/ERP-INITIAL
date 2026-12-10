<?php
declare(strict_types=1);

/*
 * Account groups (Masters › Account Group), each of one account type.
 * GET list / one / next code, POST create, PUT update, DELETE: see serve_master() in src/api_bootstrap.php.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/account_groups.php';

serve_master('account_groups_list', 'account_group_find', 'account_group_next_code', 'account_group_save', 'account_group_delete');
