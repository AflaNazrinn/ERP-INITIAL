<?php
declare(strict_types=1);

/*
 * POS invoices (Transaction Entry › Invoice › POS). Saving one takes its items out of the counter's stock point.
 * GET list / one / next code, POST create, PUT update, DELETE: see serve_master() in src/api_bootstrap.php.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/sales_book.php';

sb_serve('pos');
