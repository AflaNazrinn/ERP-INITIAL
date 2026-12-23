<?php
declare(strict_types=1);

/*
 * Credit notes (Accounting › Credit Note).
 * GET list / one / next code, POST create, PUT update, DELETE: see serve_master() in src/api_bootstrap.php.
 * GET ?invoices=1&customerId=N[&exceptId=M]  the customer's invoices with their balance (the Invoice Number popup)
 * GET ?returns=1&customerId=N[&exceptId=M]   the customer's sales returns without a credit note (the Return ID popup)
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/credit_note.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (isset($_GET['invoices']) || isset($_GET['returns']))) {
    header('Cache-Control: no-store');
    $customerId = query_id('customerId') ?? json_error('customerId is required.', 400);
    $exceptId = query_id('exceptId') ?? 0;
    json_out(isset($_GET['invoices']) ? credit_note_invoices($customerId, $exceptId) : credit_note_returns($customerId, $exceptId));
}

serve_master('credit_notes_list', 'credit_note_find', 'credit_note_next_code', 'credit_note_save', 'credit_note_delete');
