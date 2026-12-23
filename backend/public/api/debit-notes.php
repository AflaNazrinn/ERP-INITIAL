<?php
declare(strict_types=1);

/*
 * Debit notes (Transaction Entry › Debit Note), src/debit_note.php.
 *   GET ?invoices=N[&except=N]  → supplier N's purchase entries for Purchase Invoice Number, with what is left on each
 *                                 (&except: the debit note being edited does not count)
 * GET list / one / next code, POST create, PUT update, DELETE: see serve_master() in src/api_bootstrap.php.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/debit_note.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['invoices'])) {
    header('Cache-Control: no-store');
    json_out(dbn_invoices(query_id('invoices') ?? json_error('invoices must be a supplier id.', 400), query_id('except') ?? 0));
}
serve_master('debit_notes_list', 'debit_note_find', 'debit_note_next_code', 'debit_note_save', 'debit_note_delete');
