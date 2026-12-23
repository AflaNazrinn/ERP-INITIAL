<?php
declare(strict_types=1);

require_once __DIR__ . '/vouchers.php';              // voucher_live_sql(), voucher_find(), pb_money()
require_once __DIR__ . '/supplier_outstanding.php';  // so_terms(): the supplier's credit days
require_once __DIR__ . '/debit_note_amounts.php';    // dbn_on_entry(): the debit notes against a purchase entry

/*
 * Supplier Ledger (Purchase Book › Payable › Supplier Ledger): one supplier's account between two dates.
 *
 * Credit (what we owe goes up)                         Debit (what we owe goes down)
 *   Purchase Entry   its grand total, on the supplier's   Payment Voucher  each line of a live voucher (not Bounced /
 *                    invoice date (else the purchase                       Cancelled / Failed: VOUCHER_VOID), on its
 *                    date), as the voucher module dates it                 payment date; the bank charges are not the
 *   GRN              one no purchase entry has recorded                    supplier's and stay out
 *                    yet (a recorded GRN is its entry,     Purchase Return  settled by Cash Refund only: its Total Return
 *                    never twice), on the GRN date                          Amount, on the return date. Other settlement
 *   Refund received  a Cash Refund return whose purchase                    modes reach the ledger through a debit note,
 *                    a payment voucher paid: the cash                       never from the return itself
 *                    the supplier gave back, same amount   Debit Note       its Total Debit Amount, on the note's date
 *                    and date as the return                                 (Transaction Entry › Debit Note)
 * Each source is one function below returning ledger entries; SL_SOURCES lists them.
 *
 * Opening Balance  the Supplier master's opening balance (it has no date: it comes before everything) + credits −
 *                  debits of every entry dated before the From date.
 * Closing Balance  opening + total credit − total debit of the rows shown. A positive balance is Cr (we owe the
 *                  supplier), a negative one Dr (the supplier owes us).
 * Transaction Type filters the rows (and so the totals); the opening balance is always every earlier entry.
 */

const SL_SOURCES = ['sl_purchase_entries', 'sl_grns', 'sl_payments', 'sl_cash_refund_returns', 'sl_refunds_received', 'sl_debit_notes'];
// A purchase return settled by a debit note reaches the ledger through the note only; sl_cash_refund_returns keeps to
// Cash Refund (and a debit note cannot be made from a Cash Refund return), so no return is counted twice.

// Transaction Type popup choices: [value, label]. "mode:…" a payment made by that mode.
const SL_TYPE_FILTERS = [
    ['', 'All transactions'],
    ['purchase', 'Purchases (Purchase Entry and GRN)'],
    ['payment', 'Payments (all modes)'],
    ['mode:Cash', 'Payment: Cash'],
    ['mode:Bank Transfer', 'Payment: Bank Transfer'],
    ['mode:Cheque', 'Payment: Cheque'],
    ['mode:Card', 'Payment: Card'],
    ['mode:Online Payment', 'Payment: Online Payment'],
    ['return', 'Purchase Returns (Cash Refund)'],
    ['refund', 'Refunds Received'],
    ['debitnote', 'Debit Notes'],
];

const SL_PRT_CASH_REFUND = 'Cash Refund';

/*
 * One ledger entry. group: purchase | payment | return | refund (the Transaction Type filter); view: what the View
 * button opens ("pe:9", "grn:2", "pv:5", "prt:3"); order: same-day order (purchases first, then payments, returns,
 * refunds), then id.
 */
function sl_entry(string $group, string $date, string $voucherNo, string $type, string $reference, float $debit, float $credit,
                  string $view, int $order, int $id, string $mode = ''): array
{
    return ['group' => $group, 'date' => $date, 'voucherNo' => $voucherNo, 'type' => $type, 'reference' => $reference, 'mode' => $mode,
        'debit' => round($debit, 3), 'credit' => round($credit, 3), 'view' => $view, 'sort' => [$date, $order, $id]];
}

/* Credit: the supplier's purchase entries, on the supplier's invoice date (else the purchase date). */
function sl_purchase_entries(int $supplierId): array
{
    $rows = query('SELECT id, pe_code, COALESCE(supplier_invoice_date, pe_date) AS d, supplier_invoice_no, grand_total
                   FROM purchase_entries WHERE supplier_id = ?', [$supplierId])->fetchAll();
    return array_map(static fn (array $r) => sl_entry('purchase', $r['d'], $r['pe_code'], 'Purchase', trim((string) $r['supplier_invoice_no']),
        0.0, (float) $r['grand_total'], 'pe:' . $r['id'], 0, (int) $r['id']), $rows);
}

/* Credit: the supplier's GRNs that no purchase entry has recorded yet (a recorded one is its purchase entry). */
function sl_grns(int $supplierId): array
{
    $rows = query('SELECT g.id, g.grn_code, g.grn_date, g.po_number, g.grand_total FROM grns g
                   WHERE g.supplier_id = ? AND NOT EXISTS (SELECT 1 FROM purchase_entries p WHERE p.grn_id = g.id)', [$supplierId])->fetchAll();
    return array_map(static fn (array $r) => sl_entry('purchase', $r['grn_date'], $r['grn_code'], 'Purchase (GRN)', (string) $r['po_number'],
        0.0, (float) $r['grand_total'], 'grn:' . $r['id'], 0, 100000000 + (int) $r['id']), $rows);
}

/*
 * Debit: every line of the supplier's live payment vouchers, on the payment date. Voucher No is the voucher's PV
 * number, Transaction Type its Payment Mode, Reference the line's Against (the invoice it pays), else Advance / On
 * Account.
 */
function sl_payments(int $supplierId): array
{
    $rows = query("SELECT v.id, v.voucher_code, v.txn_date, v.mode, l.id AS line_id, l.line_kind, l.ref_no, l.amount
                   FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                   WHERE v.voucher_kind = 'payment' AND v.supplier_id = ? AND " . voucher_live_sql(), [$supplierId])->fetchAll();
    return array_map(static function (array $r): array {
        $reference = match ($r['line_kind']) {
            'advance'    => 'Advance',
            'on_account' => 'On Account',
            default      => (string) $r['ref_no'],
        };
        return sl_entry('payment', $r['txn_date'], $r['voucher_code'], $r['mode'], $reference, (float) $r['amount'], 0.0,
            'pv:' . $r['id'], 1, (int) $r['line_id'], $r['mode']);
    }, $rows);
}

/*
 * Debit: the supplier's debit notes (src/debit_note.php), on the note's date. Transaction Type its note type, Reference
 * the invoice it is against (the supplier's invoice number, else the purchase entry's).
 */
function sl_debit_notes(int $supplierId): array
{
    try {
        $rows = query("SELECT d.id, d.dbn_code, d.dbn_date, d.note_type, d.grand_total, COALESCE(NULLIF(TRIM(p.supplier_invoice_no), ''), p.pe_code) AS invoice
                       FROM debit_notes d JOIN purchase_entries p ON p.id = d.purchase_entry_id WHERE d.supplier_id = ?", [$supplierId])->fetchAll();
    } catch (PDOException) {
        return [];                                    // a database without the debit notes table yet
    }
    return array_map(static fn (array $r) => sl_entry('debitnote', $r['dbn_date'], $r['dbn_code'], 'Debit Note · ' . $r['note_type'], (string) $r['invoice'],
        (float) $r['grand_total'], 0.0, 'dbn:' . $r['id'], 2, 200000000 + (int) $r['id']), $rows);
}

/* The supplier's purchase returns settled by Cash Refund, with what each one was for (its GRN, else its PO). */
function sl_cash_refunds(int $supplierId): array
{
    return query('SELECT r.id, r.prt_code, r.prt_date, r.grn_id, r.purchase_order_id, r.supplier_invoice_no, r.grand_total,
                         g.grn_code, po.po_code
                  FROM purchase_returns r LEFT JOIN grns g ON g.id = r.grn_id LEFT JOIN purchase_orders po ON po.id = r.purchase_order_id
                  WHERE r.supplier_id = ? AND r.settlement_mode = ?', [$supplierId, SL_PRT_CASH_REFUND])->fetchAll();
}

function sl_return_ref(array $r): string
{
    return (string) ($r['grn_code'] ?? $r['po_code'] ?? trim((string) $r['supplier_invoice_no']));
}

/* Debit: purchase returns settled by Cash Refund (the goods went back: we owe less), on the return date. */
function sl_cash_refund_returns(int $supplierId): array
{
    return array_map(static fn (array $r) => sl_entry('return', $r['prt_date'], $r['prt_code'], 'Purchase Return', sl_return_ref($r),
        (float) $r['grand_total'], 0.0, 'prt:' . $r['id'], 2, (int) $r['id']), sl_cash_refunds($supplierId));
}

/*
 * Was the purchase a return is for paid by a live payment voucher? Its GRN (paid as the GRN, or as the purchase entry
 * recording it), else its purchase order (any GRN or purchase entry of that order).
 */
function sl_return_purchase_paid(array $r): bool
{
    $live = voucher_live_sql();
    if ($r['grn_id'] !== null) {
        return (bool) query("SELECT 1 FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                             WHERE v.voucher_kind = 'payment' AND $live AND (l.grn_id = ?
                                   OR l.purchase_entry_id IN (SELECT id FROM purchase_entries WHERE grn_id = ?)) LIMIT 1",
            [(int) $r['grn_id'], (int) $r['grn_id']])->fetchColumn();
    }
    if ($r['purchase_order_id'] !== null) {
        return (bool) query("SELECT 1 FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                             WHERE v.voucher_kind = 'payment' AND $live AND (l.grn_id IN (SELECT id FROM grns WHERE purchase_order_id = ?)
                                   OR l.purchase_entry_id IN (SELECT id FROM purchase_entries WHERE purchase_order_id = ?)) LIMIT 1",
            [(int) $r['purchase_order_id'], (int) $r['purchase_order_id']])->fetchColumn();
    }
    return false;                                      // a return of goods a customer sent back: no purchase it was for
}

/*
 * Credit: the cash the supplier refunded on a Cash Refund return whose purchase a payment voucher had paid. With the
 * return's debit it nets to nothing: we had paid, the goods went back and the money came back.
 */
function sl_refunds_received(int $supplierId): array
{
    $out = [];
    foreach (sl_cash_refunds($supplierId) as $r) {
        if (sl_return_purchase_paid($r)) {
            $out[] = sl_entry('refund', $r['prt_date'], $r['prt_code'], 'Refund Received', SL_PRT_CASH_REFUND, 0.0, (float) $r['grand_total'],
                'prt:' . $r['id'], 3, (int) $r['id']);
        }
    }
    return $out;
}

/* Every ledger entry of the supplier, oldest first. */
function sl_entries(int $supplierId): array
{
    $all = [];
    foreach (SL_SOURCES as $source) {
        array_push($all, ...$source($supplierId));
    }
    usort($all, static fn (array $a, array $b) => $a['sort'] <=> $b['sort']);
    return $all;
}

function sl_type_matches(array $entry, string $type): bool
{
    if ($type === '') {
        return true;
    }
    if (str_starts_with($type, 'mode:')) {
        return $entry['group'] === 'payment' && $entry['mode'] === substr($type, 5);
    }
    return $entry['group'] === $type;
}

function sl_supplier(int $supplierId): array
{
    $s = query('SELECT id, supplier_code, supplier_name, payment_terms, debit_days, opening_balance, currency FROM suppliers WHERE id = ?',
        [$supplierId])->fetch();
    if (!$s) {
        throw new NotFound('Supplier not found.');
    }
    return $s;
}

/*
 * The ledger: { supplier, from, to, type, typeLabel, opening, totalDebit, totalCredit, closing, rows }. Each row:
 * { date, voucherNo, type, group, reference, debit, credit, balance, view }. Money as "0.000" strings; balance signed
 * (positive Cr).
 */
function supplier_ledger(int $supplierId, string $from, string $to, string $type): array
{
    $s = sl_supplier($supplierId);
    $labels = array_column(SL_TYPE_FILTERS, 1, 0);
    if (!isset($labels[$type])) {
        throw new ValidationError(['type' => 'Choose a transaction type from the list.']);
    }
    $opening = (float) $s['opening_balance'];
    $rows = [];
    $debit = $credit = 0.0;
    foreach (sl_entries($supplierId) as $e) {
        if ($e['date'] < $from) {
            $opening += $e['credit'] - $e['debit'];    // every earlier entry, whatever the type filter
            continue;
        }
        if ($e['date'] > $to || !sl_type_matches($e, $type)) {
            continue;
        }
        $rows[] = $e;
        $debit += $e['debit'];
        $credit += $e['credit'];
    }
    $balance = $opening;
    $out = [];
    foreach ($rows as $e) {
        $balance += $e['credit'] - $e['debit'];
        $out[] = ['date' => $e['date'], 'voucherNo' => $e['voucherNo'], 'type' => $e['type'], 'group' => $e['group'], 'reference' => $e['reference'],
            'debit' => pb_money($e['debit']), 'credit' => pb_money($e['credit']), 'balance' => pb_money($balance), 'view' => $e['view']];
    }
    [$days, $terms] = so_terms($s);
    return [
        'supplier' => ['id' => (int) $s['id'], 'code' => $s['supplier_code'], 'name' => $s['supplier_name'], 'currency' => $s['currency'],
            'creditDays' => $days, 'terms' => $terms],
        'from' => $from, 'to' => $to, 'type' => $type, 'typeLabel' => $labels[$type],
        'opening' => pb_money($opening), 'totalDebit' => pb_money($debit), 'totalCredit' => pb_money($credit),
        'closing' => pb_money($opening + $credit - $debit), 'rows' => $out,
    ];
}

/* ---------- View: one row's full details ---------- */

function sl_text(?string $html): string
{
    return trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], "\n", (string) $html)), ENT_QUOTES | ENT_HTML5));
}

/* Item lines of a purchase entry / GRN / purchase return: { code, name, brand, qty, unit, rate, vat, free, total }. */
function sl_items(string $table, string $fk, int $docId, string $qty, string $rate): array
{
    $hasFoc = $table !== 'grn_items';
    $rows = query("SELECT l.item_code, l.item_name, l.brand_name, l.$qty AS qty, l.unit, l.$rate AS rate, l.vat_rate, " . ($hasFoc ? 'l.foc' : '0 AS foc') . ",
                          l.line_total, it.item_code AS master_code, it.item_name AS master_name, b.brand_name AS master_brand
                   FROM $table l LEFT JOIN items it ON it.id = l.item_id LEFT JOIN brands b ON b.id = l.brand_id
                   WHERE l.$fk = ? ORDER BY l.sort_order, l.id", [$docId])->fetchAll();
    return array_map(static fn (array $l) => [
        'code' => (string) ($l['master_code'] ?? $l['item_code']), 'name' => (string) ($l['master_name'] ?? $l['item_name']),
        'brand' => (string) ($l['master_brand'] ?? $l['brand_name']), 'qty' => $l['qty'], 'unit' => (string) $l['unit'],
        'rate' => $l['rate'], 'vat' => $l['vat_rate'], 'free' => (bool) $l['foc'], 'total' => $l['line_total'],
    ], $rows);
}

/* The live payment voucher lines against a purchase entry and / or GRN: [{ code, date, mode, status, amount }]. */
function sl_paid_by(?int $entryId, ?int $grnId): array
{
    $cond = [];
    $params = [];
    if ($entryId !== null) {
        $cond[] = 'l.purchase_entry_id = ?';
        $params[] = $entryId;
    }
    if ($grnId !== null) {
        $cond[] = 'l.grn_id = ?';
        $params[] = $grnId;
    }
    if (!$cond) {
        return [];
    }
    return array_map(static fn (array $p) => ['code' => $p['voucher_code'], 'date' => $p['txn_date'], 'mode' => $p['mode'], 'status' => $p['status'],
        'amount' => pb_money((float) $p['amount'])],
        query("SELECT v.voucher_code, v.txn_date, v.mode, v.status, SUM(l.amount) AS amount FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
               WHERE v.voucher_kind = 'payment' AND " . voucher_live_sql() . ' AND (' . implode(' OR ', $cond) . ')
               GROUP BY v.id, v.voucher_code, v.txn_date, v.mode, v.status ORDER BY v.txn_date, v.id', $params)->fetchAll());
}

/*
 * One row's details, for the View popup: { kind, kicker, title, currency, fields: [[label, value]], items | null,
 * lines | null, totals: [[label, value, strong?]], payments | null, attachments | null }. Only the supplier's own
 * documents.
 */
function supplier_ledger_view(int $supplierId, string $ref): array
{
    sl_supplier($supplierId);
    [$kind, $id] = array_pad(explode(':', $ref, 2), 2, '');
    $id = (int) $id;
    $notFound = static fn () => throw new NotFound('This transaction was not found for the supplier.');
    $date = static fn (?string $d) => $d ?? '';
    if ($kind === 'pe') {
        $pe = query('SELECT p.*, po.po_code, g.grn_code FROM purchase_entries p LEFT JOIN purchase_orders po ON po.id = p.purchase_order_id
                     LEFT JOIN grns g ON g.id = p.grn_id WHERE p.id = ? AND p.supplier_id = ?', [$id, $supplierId])->fetch() ?: $notFound();
        $payments = sl_paid_by((int) $pe['id'], $pe['grn_id'] === null ? null : (int) $pe['grn_id']);
        foreach (dbn_on_entry((int) $pe['id']) as $note) {         // a debit note comes off the invoice as a payment does
            $payments[] = ['code' => $note['code'], 'date' => $note['date'], 'mode' => 'Debit Note', 'status' => 'Debit Note', 'amount' => $note['amount']];
        }
        $paid = array_sum(array_map(static fn (array $p) => (float) $p['amount'], $payments));
        return [
            'kind' => 'purchase', 'kicker' => 'Purchase Entry', 'title' => $pe['pe_code'], 'currency' => $pe['currency'],
            'fields' => [['Purchase Entry No', $pe['pe_code']], ['Purchase Date', ['date' => $pe['pe_date']]],
                ['Supplier Invoice No', trim((string) $pe['supplier_invoice_no'])], ['Invoice Date', ['date' => $date($pe['supplier_invoice_date'] ?? $pe['pe_date'])]],
                ['PO Number', (string) ($pe['po_code'] ?? '')], ['GRN Number', (string) ($pe['grn_code'] ?? '')], ['Currency', $pe['currency']],
                ['VAT', $pe['vat_mode'] === 'include' ? 'Rates include VAT' : 'Rates exclude VAT'], ['Remarks', sl_text($pe['remarks'])]],
            'items' => sl_items('purchase_entry_items', 'purchase_entry_id', $id, 'quantity', 'price'),
            'lines' => null,
            'totals' => [['Subtotal', pb_money((float) $pe['subtotal'])], ['VAT', pb_money((float) $pe['vat_amount'])],
                ['Discount', pb_money((float) $pe['discount_amount']), false, true], ['Shipping', pb_money((float) $pe['shipping'])],
                ['Grand Total', pb_money((float) $pe['grand_total']), true], ['Paid', pb_money($paid)], ['Balance', pb_money((float) $pe['grand_total'] - $paid), true]],
            'payments' => $payments, 'attachments' => null,
        ];
    }
    if ($kind === 'grn') {
        $g = query('SELECT g.*, w.warehouse_name FROM grns g LEFT JOIN warehouses w ON w.id = g.warehouse_id WHERE g.id = ? AND g.supplier_id = ?',
            [$id, $supplierId])->fetch() ?: $notFound();
        $payments = sl_paid_by(null, (int) $g['id']);
        $paid = array_sum(array_map(static fn (array $p) => (float) $p['amount'], $payments));
        return [
            'kind' => 'grn', 'kicker' => 'Goods Receipt Note (no purchase entry yet)', 'title' => $g['grn_code'], 'currency' => '',
            'fields' => [['GRN Number', $g['grn_code']], ['GRN Date', ['date' => $g['grn_date']]], ['PO Number', (string) $g['po_number']],
                ['Stock Point', (string) ($g['warehouse_name'] ?? '')], ['VAT', $g['vat_mode'] === 'include' ? 'Rates include VAT' : 'Rates exclude VAT'],
                ['Remarks', sl_text($g['remarks'])]],
            'items' => sl_items('grn_items', 'grn_id', $id, 'accepted_qty', 'unit_cost'),
            'lines' => null,
            'totals' => [['Subtotal', pb_money((float) $g['subtotal'])], ['VAT', pb_money((float) $g['vat_amount'])],
                ['Discount', pb_money((float) $g['discount_amount']), false, true], ['Shipping', pb_money((float) $g['shipping'])],
                ['Grand Total', pb_money((float) $g['grand_total']), true], ['Paid', pb_money($paid)], ['Balance', pb_money((float) $g['grand_total'] - $paid), true]],
            'payments' => $payments, 'attachments' => null,
        ];
    }
    if ($kind === 'pv') {
        $v = voucher_find('payment', $id);
        if ($v['partyId'] !== $supplierId || $v['partyType'] !== 'Supplier') {
            $notFound();
        }
        $cheque = $v['mode'] === 'Cheque';
        $kinds = ['against' => 'Agst Ref', 'opening' => 'Agst Ref (Opening Balance)', 'advance' => 'Advance', 'on_account' => 'On Account', 'account' => 'Account'];
        return [
            'kind' => 'payment', 'kicker' => 'Payment Voucher', 'title' => $v['code'], 'currency' => $v['currency'],
            'fields' => [['Voucher No', $v['code']], ['Payment Date', ['date' => $v['date']]], ['Voucher Date', ['date' => $v['voucherDate']]],
                ['Payment Type', $v['type']], ['Payment Mode', $v['mode']], ['Status', $v['status']],
                [$cheque ? 'Cheque No' : 'Reference No', $v['instrumentNo']], [$cheque ? 'Cheque Date' : 'Reference Date', ['date' => $v['instrumentDate']]],
                ['Paid From', $v['sourceName']], ['Payee', $v['name']], ['Contact', $v['contact']], ['Currency', $v['currency']],
                ['Project', $v['project']], ['Narration', $v['narration']]],
            'items' => null,
            'lines' => array_map(static fn (array $l) => ['kind' => $kinds[$l['kind']] ?? $l['kind'], 'against' => $l['number'], 'date' => $l['date'],
                'refAmount' => $l['refAmount'], 'amount' => $l['amount'], 'description' => $l['description']], $v['lines']),
            'totals' => [['Amount paid to supplier', $v['partyAmount'], true], ['Bank charges', $v['bankCharges']], ['Total paid out', $v['total'], true]],
            'payments' => null,
            'attachments' => array_map(static fn (array $d) => ['slot' => ['proof' => 'Payment Proof', 'cheque' => 'Cheque Copy', 'other' => 'Other'][$d['slot']] ?? $d['slot'],
                'name' => $d['originalName']], $v['documents']),
        ];
    }
    if ($kind === 'prt') {
        $r = query('SELECT r.*, g.grn_code, po.po_code, w.warehouse_name FROM purchase_returns r LEFT JOIN grns g ON g.id = r.grn_id
                    LEFT JOIN purchase_orders po ON po.id = r.purchase_order_id LEFT JOIN warehouses w ON w.id = r.warehouse_id
                    WHERE r.id = ? AND r.supplier_id = ?', [$id, $supplierId])->fetch() ?: $notFound();
        $refund = $r['settlement_mode'] === SL_PRT_CASH_REFUND && sl_return_purchase_paid($r);
        return [
            'kind' => 'return', 'kicker' => 'Purchase Return', 'title' => $r['prt_code'], 'currency' => $r['currency'],
            'fields' => [['Return No', $r['prt_code']], ['Return Date', ['date' => $r['prt_date']]], ['Settlement Mode', $r['settlement_mode']],
                ['Return Reason', $r['return_reason']], ['GRN Number', (string) ($r['grn_code'] ?? '')], ['PO Number', (string) ($r['po_code'] ?? '')],
                ['Supplier Invoice No', trim((string) $r['supplier_invoice_no'])], ['Stock Point', (string) ($r['warehouse_name'] ?? '')],
                ['Currency', $r['currency']], ['Remarks', sl_text($r['remarks'])],
                ['In the ledger', $refund ? 'Debit (goods returned) and Credit (cash refunded: the purchase had been paid by voucher)'
                    : 'Debit (goods returned)']],
            'items' => sl_items('purchase_return_items', 'purchase_return_id', $id, 'quantity', 'price'),
            'lines' => null,
            'totals' => [['Subtotal', pb_money((float) $r['subtotal'])], ['VAT', pb_money((float) $r['vat_amount'])],
                ['Discount', pb_money((float) $r['discount_amount']), false, true], ['Supplier Deduction', pb_money((float) $r['supplier_deduction']), false, true],
                ['Total Return Amount', pb_money((float) $r['grand_total']), true]],
            'payments' => null, 'attachments' => null,
        ];
    }
    if ($kind === 'dbn') {
        $d = query('SELECT d.*, p.pe_code, p.supplier_invoice_no, COALESCE(p.supplier_invoice_date, p.pe_date) AS invoice_date, r.prt_code, w.warehouse_name
                    FROM debit_notes d JOIN purchase_entries p ON p.id = d.purchase_entry_id LEFT JOIN purchase_returns r ON r.id = d.purchase_return_id
                    LEFT JOIN warehouses w ON w.id = d.warehouse_id WHERE d.id = ? AND d.supplier_id = ?', [$id, $supplierId])->fetch() ?: $notFound();
        return [
            'kind' => 'debitnote', 'kicker' => 'Debit Note', 'title' => $d['dbn_code'], 'currency' => $d['currency'],
            'fields' => [['Debit Note No', $d['dbn_code']], ['Debit Note Date', ['date' => $d['dbn_date']]], ['Debit Note Type', $d['note_type']],
                ['Purchase Invoice No', trim((string) $d['supplier_invoice_no']) !== '' ? trim((string) $d['supplier_invoice_no']) : $d['pe_code']],
                ['Purchase Entry', $d['pe_code']], ['Invoice Date', ['date' => $d['invoice_date']]], ['Return ID', (string) ($d['prt_code'] ?? '')],
                ['Stock Point', (string) ($d['warehouse_name'] ?? '')], ['Remarks', sl_text($d['remarks'])]],
            'items' => sl_items('debit_note_items', 'debit_note_id', $id, 'quantity', 'price'),
            'lines' => null,
            'totals' => [['Subtotal (Excl. VAT)', pb_money((float) $d['subtotal'])], ['Total Discount', pb_money((float) $d['discount_amount']), false, true],
                ['VAT', pb_money((float) $d['vat_amount'])], ['Deduction', pb_money((float) $d['deduction_amount']), false, true],
                ['Total Debit Amount', pb_money((float) $d['grand_total']), true]],
            'payments' => null, 'attachments' => null,
        ];
    }
    throw new NotFound('This transaction was not found for the supplier.');
}
