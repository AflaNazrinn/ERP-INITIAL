<?php
declare(strict_types=1);

require_once __DIR__ . '/purchase_book.php';      // pb_money()

/*
 * What debit notes (src/debit_note.php) took off the supplier's purchase entries, for the pages that work out what is
 * still owed on an invoice: Supplier Outstanding / Aging (so_rows), the Payment Voucher's open invoices
 * (voucher_party_account) and the Supplier Ledger. Kept apart from debit_note.php so those load only this.
 */

/* What debit notes took off each purchase entry: [entry id => amount]. $exceptId leaves one note out (the one being
   edited). Empty on a database without the debit notes table yet. */
function dbn_debited(int $exceptId = 0): array
{
    try {
        $rows = query('SELECT purchase_entry_id, SUM(grand_total) AS amount FROM debit_notes WHERE id <> ? GROUP BY purchase_entry_id', [$exceptId])->fetchAll();
    } catch (PDOException) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['purchase_entry_id']] = (float) $r['amount'];
    }
    return $out;
}

/* The debit notes against one purchase entry: [{ code, date, amount }], for the Views that list what reduced it. */
function dbn_on_entry(int $entryId): array
{
    try {
        $rows = query('SELECT dbn_code, dbn_date, grand_total FROM debit_notes WHERE purchase_entry_id = ? ORDER BY dbn_date, id', [$entryId])->fetchAll();
    } catch (PDOException) {
        return [];
    }
    return array_map(static fn (array $r) => ['code' => $r['dbn_code'], 'date' => $r['dbn_date'], 'amount' => pb_money((float) $r['grand_total'])], $rows);
}
