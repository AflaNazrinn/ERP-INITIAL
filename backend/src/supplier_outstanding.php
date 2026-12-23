<?php
declare(strict_types=1);

require_once __DIR__ . '/vouchers.php';          // voucher_live_sql(), pb_money()
require_once __DIR__ . '/debit_note_amounts.php';   // dbn_debited(), dbn_on_entry(): what debit notes took off an invoice

/*
 * Supplier Outstanding (Purchase Book › Payable › Supplier Outstanding): what is still owed to each supplier.
 *
 *   Invoice        a purchase entry: the supplier's own invoice number (else the entry's PUR- number), the supplier's
 *                  invoice date (else the purchase date) and its grand total (Bill Amount).
 *   Terms          from the Supplier master: the Credit Period (days) when set, else the Payment Terms (Net 30 → 30 days;
 *                  Cash / Advance → 0 days). No terms: the invoice is never past its terms.
 *   Paid           the payment vouchers' lines against the entry, and against the GRN it records (paid before the entry
 *                  was made); a voucher that bounced, was cancelled or failed counts for nothing (as in src/vouchers.php).
 *                  The debit notes against the entry (src/debit_note.php) count as paid too: they come off its balance.
 *   Balance        bill amount − paid; an invoice paid in full is not listed.
 *   Days           today − the supplier's invoice date; past the terms when more than the credit days.
 *   Opening        each supplier's opening balance (Supplier master) less what payment vouchers paid on it, as its own
 *                  row, so the totals include it.
 * Advances / on account amounts paid to a supplier are not taken off any invoice; the View shows them beside the total.
 */

/* The credit days a supplier's terms give: [days or null, label]. */
function so_terms(array $supplier): array
{
    $days = $supplier['debit_days'] === null ? null : (int) $supplier['debit_days'];
    $terms = trim((string) $supplier['payment_terms']);
    if (($days === null || $days <= 0) && preg_match('/^Net\s+(\d+)$/i', $terms, $m)) {
        $days = (int) $m[1];
    }
    if ($days !== null && $days > 0) {
        return [$days, "$days days credit"];
    }
    if (in_array($terms, ['Cash', 'Advance'], true)) {
        return [0, $terms];
    }
    return [null, ''];
}

/* What live payment vouchers paid, by purchase entry, GRN and supplier (opening balance; advances / on account). */
function so_paid(): array
{
    $paid = ['pe' => [], 'grn' => [], 'opening' => [], 'advance' => []];
    $rows = query("SELECT l.line_kind, l.purchase_entry_id, l.grn_id, v.supplier_id, SUM(l.amount) AS amount
                   FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                   WHERE v.voucher_kind = 'payment' AND " . voucher_live_sql() . '
                   GROUP BY l.line_kind, l.purchase_entry_id, l.grn_id, v.supplier_id')->fetchAll();
    foreach ($rows as $r) {
        $amount = (float) $r['amount'];
        if ($r['purchase_entry_id'] !== null) {
            $paid['pe'][(int) $r['purchase_entry_id']] = ($paid['pe'][(int) $r['purchase_entry_id']] ?? 0) + $amount;
        } elseif ($r['grn_id'] !== null) {
            $paid['grn'][(int) $r['grn_id']] = ($paid['grn'][(int) $r['grn_id']] ?? 0) + $amount;
        } elseif ($r['supplier_id'] !== null && $r['line_kind'] === 'opening') {
            $paid['opening'][(int) $r['supplier_id']] = ($paid['opening'][(int) $r['supplier_id']] ?? 0) + $amount;
        } elseif ($r['supplier_id'] !== null && in_array($r['line_kind'], ['advance', 'on_account'], true)) {
            $paid['advance'][(int) $r['supplier_id']] = ($paid['advance'][(int) $r['supplier_id']] ?? 0) + $amount;
        }
    }
    return $paid;
}

/* Every supplier's unpaid invoices and opening balance left, as rows; $supplierId: one supplier only. */
function so_rows(?int $supplierId = null): array
{
    $today = new DateTimeImmutable('today');
    $paid = so_paid();
    $debited = dbn_debited();
    $where = $supplierId === null ? '' : ' WHERE id = ?';
    $suppliers = [];
    foreach (query('SELECT id, supplier_code, supplier_name, payment_terms, debit_days, opening_balance, currency FROM suppliers' . $where,
        $supplierId === null ? [] : [$supplierId])->fetchAll() as $s) {
        $suppliers[(int) $s['id']] = $s;
    }
    $rows = [];
    $row = static function (array $s, array $fields) use ($today): array {
        [$days, $label] = so_terms($s);
        $since = null;
        if ($fields['date']) {
            $since = (int) (new DateTimeImmutable($fields['date']))->diff($today)->format('%r%a');
        }
        return $fields + [
            'supplierId' => (int) $s['id'], 'supplierCode' => $s['supplier_code'], 'supplierName' => $s['supplier_name'],
            'creditDays' => $days, 'terms' => $label, 'daysSince' => $since,
            'overdue' => $since !== null && $days !== null && $since > $days,
        ];
    };
    foreach ($suppliers as $id => $s) {
        $opening = (float) $s['opening_balance'];
        $left = round($opening - ($paid['opening'][$id] ?? 0), 3);
        if ($left > 0.0005) {
            $rows[] = $row($s, ['key' => "ob-$id", 'kind' => 'opening', 'entryId' => null, 'invoiceNo' => 'Opening Balance', 'entryCode' => '',
                'date' => null, 'currency' => $s['currency'], 'amount' => pb_money($opening),
                'paid' => pb_money($paid['opening'][$id] ?? 0), 'balance' => pb_money($left)]);
        }
    }
    $sql = 'SELECT id, pe_code, COALESCE(supplier_invoice_date, pe_date) AS pe_date, supplier_id, supplier_invoice_no, grn_id, currency, grand_total FROM purchase_entries
            WHERE supplier_id IS NOT NULL' . ($supplierId === null ? '' : ' AND supplier_id = ?') . ' ORDER BY COALESCE(supplier_invoice_date, pe_date), id';
    foreach (query($sql, $supplierId === null ? [] : [$supplierId])->fetchAll() as $pe) {
        $s = $suppliers[(int) $pe['supplier_id']] ?? null;
        if (!$s) {
            continue;
        }
        $amount = (float) $pe['grand_total'];
        $done = ($paid['pe'][(int) $pe['id']] ?? 0) + ($pe['grn_id'] !== null ? ($paid['grn'][(int) $pe['grn_id']] ?? 0) : 0)
            + ($debited[(int) $pe['id']] ?? 0);
        $left = round($amount - $done, 3);
        if ($left <= 0.0005) {
            continue;
        }
        $number = trim((string) $pe['supplier_invoice_no']);
        $rows[] = $row($s, ['key' => 'pe-' . $pe['id'], 'kind' => 'invoice', 'entryId' => (int) $pe['id'],
            'invoiceNo' => $number !== '' ? $number : $pe['pe_code'], 'entryCode' => $pe['pe_code'], 'date' => $pe['pe_date'],
            'currency' => $pe['currency'], 'amount' => pb_money($amount), 'paid' => pb_money($done), 'balance' => pb_money($left)]);
    }
    // By supplier (name), the opening balance first, then the invoices oldest first.
    usort($rows, static fn (array $a, array $b) => [mb_strtolower($a['supplierName']), $a['supplierId'], $a['kind'] === 'opening' ? 0 : 1, $a['date'] ?? '', $a['key']]
        <=> [mb_strtolower($b['supplierName']), $b['supplierId'], $b['kind'] === 'opening' ? 0 : 1, $b['date'] ?? '', $b['key']]);
    return $rows;
}

/* The page: { today, baseCurrency, rows }. The cards are worked out on the page, from the rows it shows. */
function supplier_outstanding(): array
{
    return ['today' => date('Y-m-d'), 'baseCurrency' => company_base_currency(), 'rows' => so_rows()];
}

/*
 * View: one purchase entry with what was bought (item, brand, quantity, rate, total) and the vouchers that paid it, and
 * the supplier's account: opening balance left + unpaid invoices = total outstanding, less advances paid.
 * No entry (the Opening Balance row): the supplier's account only.
 */
function supplier_outstanding_view(int $supplierId, ?int $entryId): array
{
    $supplier = query('SELECT id, supplier_code, supplier_name, payment_terms, debit_days, phone, telephone, currency FROM suppliers WHERE id = ?', [$supplierId])->fetch();
    if (!$supplier) {
        throw new NotFound('Supplier not found.');
    }
    $rows = so_rows($supplierId);
    $opening = 0.0;
    $invoices = 0.0;
    $count = 0;
    foreach ($rows as $r) {
        if ($r['kind'] === 'opening') {
            $opening += (float) $r['balance'];
        } else {
            $invoices += (float) $r['balance'];
            $count++;
        }
    }
    $advance = (float) query("SELECT COALESCE(SUM(l.amount), 0) FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                              WHERE v.voucher_kind = 'payment' AND v.supplier_id = ? AND l.line_kind IN ('advance', 'on_account') AND " . voucher_live_sql(),
        [$supplierId])->fetchColumn();
    [$days, $terms] = so_terms($supplier);
    $out = [
        'supplier' => ['id' => (int) $supplier['id'], 'code' => $supplier['supplier_code'], 'name' => $supplier['supplier_name'],
            'terms' => $terms, 'creditDays' => $days, 'currency' => $supplier['currency'],
            'contact' => $supplier['phone'] !== '' ? $supplier['phone'] : $supplier['telephone']],
        'account' => ['opening' => pb_money($opening), 'invoices' => pb_money($invoices), 'invoiceCount' => $count,
            'total' => pb_money($opening + $invoices), 'advance' => pb_money($advance), 'net' => pb_money($opening + $invoices - $advance)],
        'entry' => null,
    ];
    if ($entryId === null) {
        return $out;
    }
    $pe = query('SELECT * FROM purchase_entries WHERE id = ? AND supplier_id = ?', [$entryId, $supplierId])->fetch();
    if (!$pe) {
        throw new NotFound('Purchase entry not found.');
    }
    $lines = query('SELECT l.item_code, l.item_name, l.brand_name, l.quantity, l.unit, l.price, l.foc, l.line_total,
                           it.item_code AS master_code, it.item_name AS master_name, b.brand_name AS master_brand
                    FROM purchase_entry_items l LEFT JOIN items it ON it.id = l.item_id LEFT JOIN brands b ON b.id = l.brand_id
                    WHERE l.purchase_entry_id = ? ORDER BY l.sort_order, l.id', [$entryId])->fetchAll();
    $payments = query("SELECT v.id, v.voucher_code, v.txn_date, v.mode, v.status, SUM(l.amount) AS amount
                       FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                       WHERE v.voucher_kind = 'payment' AND " . voucher_live_sql() . ' AND (l.purchase_entry_id = ?' . ($pe['grn_id'] !== null ? ' OR l.grn_id = ?' : '') . ')
                       GROUP BY v.id, v.voucher_code, v.txn_date, v.mode, v.status ORDER BY v.txn_date, v.id',
        $pe['grn_id'] !== null ? [$entryId, (int) $pe['grn_id']] : [$entryId])->fetchAll();
    $payments = array_map(static fn (array $p) => ['id' => (int) $p['id'], 'code' => $p['voucher_code'], 'date' => $p['txn_date'],
        'mode' => $p['mode'], 'status' => $p['status'], 'amount' => pb_money((float) $p['amount'])], $payments);
    // The debit notes against the entry come off it as a payment does.
    foreach (dbn_on_entry($entryId) as $note) {
        $payments[] = ['id' => null, 'code' => $note['code'], 'date' => $note['date'], 'mode' => 'Debit Note', 'status' => 'Debit Note', 'amount' => $note['amount']];
    }
    $paid = array_sum(array_map(static fn (array $p) => (float) $p['amount'], $payments));
    $number = trim((string) $pe['supplier_invoice_no']);
    $invoiceDate = $pe['supplier_invoice_date'] ?? $pe['pe_date'];
    $since = (int) (new DateTimeImmutable($invoiceDate))->diff(new DateTimeImmutable('today'))->format('%r%a');
    $out['entry'] = [
        'id' => (int) $pe['id'], 'code' => $pe['pe_code'], 'invoiceNo' => $number !== '' ? $number : $pe['pe_code'], 'date' => $invoiceDate,
        'purchaseDate' => $pe['pe_date'], 'currency' => $pe['currency'], 'daysSince' => $since, 'overdue' => $days !== null && $since > $days,
        'subtotal' => pb_money((float) $pe['subtotal']), 'discount' => pb_money((float) $pe['discount_amount']),
        'amount' => pb_money((float) $pe['grand_total']), 'paid' => pb_money($paid), 'balance' => pb_money((float) $pe['grand_total'] - $paid),
        'items' => array_map(static fn (array $l) => [
            'code' => (string) ($l['master_code'] ?? $l['item_code']), 'name' => (string) ($l['master_name'] ?? $l['item_name']),
            'brand' => (string) ($l['master_brand'] ?? $l['brand_name']), 'qty' => $l['quantity'], 'unit' => $l['unit'],
            'rate' => $l['price'], 'free' => (bool) $l['foc'], 'total' => $l['line_total'],
        ], $lines),
        'payments' => $payments,
    ];
    return $out;
}
