<?php
declare(strict_types=1);

/*
 * The Margin Report (Transaction Entry › Margin Report): GET → { generatedAt, sales }. Every sale with its lines' sales
 * value and average buying cost (src/margin_report.php). Needs the Margin Report's view permission.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/margin_report.php';

allow_methods('GET');
header('Cache-Control: no-store');
json_out(margin_report());
