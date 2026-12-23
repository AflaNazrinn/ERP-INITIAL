<?php
declare(strict_types=1);

require_once __DIR__ . '/sales_book.php';
require_once __DIR__ . '/returns_common.php';     // the list's Filter: who made it (Employee)
require_once __DIR__ . '/vouchers.php';           // voucher_live_sql()

/*
 * Accounting › Credit Note (CN-0001, api/credit-notes.php): money the company owes back to a customer, always against
 * one of the customer's tax invoices ("ti:ID"; settled on the sales entry that records it, when there is one, as that
 * is where the receivable is booked). The invoice is never deleted; the credit note settles it:
 *   - the invoice still unpaid (in full or in part): the credit is set against what is left of it (adjusted_amount),
 *     so the invoice tallies: its balance = amount − receipts − credit notes adjusted against it;
 *   - the invoice already paid: what is left of the credit stays with the customer (credit_amount), given as a
 *     discount on their next purchase (it reads like an advance in the Receipt Voucher and Customer Outstanding).
 * Type "Sales Return" may name the customer's sales return (Return ID, optional) the goods came back on: a sales return gets one
 * credit note, and once it has one the Customer Ledger shows the credit note instead of the return.
 * Lines are priced (quantity × rate − discount, VAT % added on top). Total Credit Amount = subtotal − discount + VAT −
 * deduction. The credit notes of one invoice are settled in date order (cn_resettle()) whenever one is saved or deleted.
 */

const CN_TYPES = ['Sales Return', 'Price Adjustment', 'Discount / Rebate', 'Damaged Goods', 'Quality Issue', 'Other'];

/* "se:5" / "ti:3" → [kind, id] (null when it is neither). */
function cn_parse_ref(string $ref): ?array
{
    return preg_match('/^(ti):(\d+)$/', $ref, $m) ? [$m[1], (int) $m[2]] : null;     // tax invoices only
}

/* What was received on an invoice by live receipt vouchers. */
function cn_received(string $kind, int $id): float
{
    $column = $kind === 'se' ? 'sales_entry_id' : 'tax_invoice_id';
    return (float) query("SELECT COALESCE(SUM(l.amount), 0) FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                          WHERE l.$column = ? AND v.voucher_kind = 'receipt' AND " . voucher_live_sql(), [$id])->fetchColumn();
}

/*
 * The customer's tax invoices for the Invoice Number popup (id "ti:ID"). What the customer owes on a tax invoice is
 * booked on the sales entry that records it, when there is one (the Receipt Voucher, Customer Outstanding and the
 * Customer Ledger list that sales entry): its amount, receipts and credit notes are then the sales entry's, so the
 * balance shown is the one they show. Each with what was received, what credit notes (other than $exceptId) took off
 * it, and the balance; salesEntryId is the recording sales entry (null: none).
 */
function credit_note_invoices(int $customerId, int $exceptId = 0): array
{
    $out = [];
    foreach (query("SELECT t.id, t.customer_id, t.ti_code, t.ti_date, IF(t.customer_po <> '', t.customer_po, t.reference_no) AS party_ref,
                           t.currency, t.grand_total,
                           (SELECT s.id FROM sales_entries s WHERE s.tax_invoice_id = t.id ORDER BY s.id LIMIT 1) AS se_id
                    FROM tax_invoices t WHERE t.customer_id = ?", [$customerId])->fetchAll() as $row) {
        $seId = $row['se_id'] === null ? null : (int) $row['se_id'];
        [$kind, $docId, $column] = $seId !== null ? ['se', $seId, 'sales_entry_id'] : ['ti', (int) $row['id'], 'tax_invoice_id'];
        $amount = $seId !== null ? (float) query('SELECT grand_total FROM sales_entries WHERE id = ?', [$seId])->fetchColumn() : (float) $row['grand_total'];
        $notes = query("SELECT COALESCE(SUM(grand_total), 0) AS total, COALESCE(SUM(adjusted_amount), 0) AS adjusted
                        FROM credit_notes WHERE $column = ? AND id <> ?", [$docId, $exceptId])->fetch();
        $credit = (float) $notes['total'];
        $adjusted = (float) $notes['adjusted'];
        $received = cn_received($kind, $docId);
        $balance = max(0.0, round($amount - $received - $adjusted, 3));
        $out[] = [
            'id' => 'ti:' . $row['id'], 'type' => 'Tax Invoice', 'salesEntryId' => $seId,
            'code' => (string) $row['ti_code'], 'date' => (string) $row['ti_date'], 'customerId' => (int) $row['customer_id'],
            'customerPo' => (string) $row['party_ref'], 'currency' => (string) $row['currency'],
            'amount' => pb_money($amount), 'received' => pb_money($received), 'credited' => pb_money($credit),
            'balance' => pb_money($balance), 'creditable' => pb_money(max(0.0, $amount - $credit)),
            'status' => $balance <= 0.0005 ? 'Paid' : ($received + $adjusted > 0.0005 ? 'Partly Paid' : 'Unpaid'),
        ];
    }
    usort($out, static fn (array $a, array $b) => [$b['date'], $b['code']] <=> [$a['date'], $a['code']]);   // newest first
    return $out;
}

/* The customer's sales returns for the Return ID popup: those without a credit note yet (or this one's own). */
function credit_note_returns(int $customerId, int $exceptId = 0): array
{
    $rows = query('SELECT r.id, r.sr_code, r.sr_date, r.sales_entry_id, r.warehouse_id, r.grand_total, r.return_reason,
                          se.se_code, se.tax_invoice_id
                   FROM sales_returns r LEFT JOIN sales_entries se ON se.id = r.sales_entry_id
                   WHERE r.customer_id = ? AND NOT EXISTS (SELECT 1 FROM credit_notes c WHERE c.sales_return_id = r.id AND c.id <> ?)
                   ORDER BY r.sr_date DESC, r.id DESC', [$customerId, $exceptId])->fetchAll();
    return array_map(static fn (array $r) => [
        'id' => (int) $r['id'], 'code' => (string) $r['sr_code'], 'date' => (string) $r['sr_date'],
        'salesEntryId' => $r['sales_entry_id'] === null ? null : (int) $r['sales_entry_id'], 'salesEntryCode' => (string) ($r['se_code'] ?? ''),
        'reason' => (string) $r['return_reason'], 'total' => pb_money((float) $r['grand_total']),
    ], $rows);
}

function cn_format(array $row): array
{
    $lines = pb_line_totals('credit_note_items', 'credit_note_id', (int) $row['id']);
    $customer = $row['customer_id'] === null ? null : pb_row('customer_code, customer_name', 'customers', $row['customer_id']);
    // The tax invoice it is against (an older note may name only a sales entry).
    $invoice = $row['tax_invoice_id'] !== null ? pb_row('ti_code AS code, ti_date AS doc_date, grand_total', 'tax_invoices', $row['tax_invoice_id'])
        : ($row['sales_entry_id'] !== null ? pb_row('se_code AS code, se_date AS doc_date, grand_total', 'sales_entries', $row['sales_entry_id']) : false);
    $sr = $row['sales_return_id'] === null ? '' : (string) pb_value('sr_code', 'sales_returns', $row['sales_return_id']);
    $warehouse = $row['warehouse_id'] === null ? null : pb_row('warehouse_code, warehouse_name', 'warehouses', $row['warehouse_id']);
    $adjusted = (float) $row['adjusted_amount'];
    $credit = (float) $row['credit_amount'];
    return pb_common($row) + rr_list_extras($row, '') + [
        'code' => $row['cn_code'], 'creditNoteDate' => $row['cn_date'], 'date' => $row['cn_date'],
        'itemCount' => $lines[0], 'totalQty' => $lines[1], 'name' => $customer ? $customer['customer_name'] : 'No customer',
        'customerId' => $customer ? (int) $row['customer_id'] : null, 'customerCode' => $customer ? $customer['customer_code'] : '',
        'customerName' => $customer ? $customer['customer_name'] : '',
        'invoiceRef' => $row['tax_invoice_id'] !== null ? 'ti:' . $row['tax_invoice_id'] : '',
        'invoiceType' => $row['tax_invoice_id'] !== null ? 'Tax Invoice' : ($row['sales_entry_id'] !== null ? 'Sales Entry' : ''),
        'invoiceCode' => $invoice ? (string) $invoice['code'] : '', 'invoiceDate' => $invoice ? (string) $invoice['doc_date'] : '',
        'invoiceAmount' => $invoice ? pb_money((float) $invoice['grand_total']) : '0.000',
        'salesReturnId' => $row['sales_return_id'] === null ? null : (int) $row['sales_return_id'], 'salesReturnCode' => $sr,
        'customerPo' => $row['customer_po'], 'creditNoteType' => $row['cn_type'], 'currency' => $row['currency'],
        'warehouseId' => $warehouse ? (int) $row['warehouse_id'] : null, 'warehouseCode' => $warehouse ? $warehouse['warehouse_code'] : '',
        'warehouseName' => $warehouse ? $warehouse['warehouse_name'] : '',
        'vatMode' => $row['vat_mode'], 'subtotal' => $row['subtotal'], 'discountAmount' => '0.000', 'lineDiscount' => $row['discount_amount'],
        'vatAmount' => $row['vat_amount'], 'deductionAmount' => $row['deduction_amount'], 'shipping' => '0.000',
        'grandTotal' => $row['grand_total'], 'adjustedAmount' => $row['adjusted_amount'], 'creditAmount' => $row['credit_amount'],
        'settlement' => $credit <= 0.0005 ? 'Adjusted Against Invoice' : ($adjusted <= 0.0005 ? 'Customer Credit' : 'Partly Adjusted'),
    ];
}

function credit_notes_list(string $search = '', bool $all = false): array
{
    $sql = 'SELECT * FROM credit_notes';
    $params = [];
    if ($search !== '') {
        $sql .= ' WHERE cn_code LIKE ? OR customer_po LIKE ? OR customer_id IN (SELECT id FROM customers WHERE customer_name LIKE ?)';
        $params = [like($search), like($search), like($search)];
    }
    return pb_format_all('cn_format', query($sql . ' ORDER BY id DESC', $params)->fetchAll());
}

function credit_note_find(int $id): array
{
    $row = query('SELECT * FROM credit_notes WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Credit note not found.');
    }
    return cn_format($row) + ['items' => pb_find_lines('credit_note_items', 'credit_note_id', $id, 'po')];
}

function credit_note_next_code(): string
{
    return pb_next_code('credit_notes', 'cn_code', 'CN-', 4);
}

/*
 * Settles every credit note of one invoice again, oldest first: each takes what is left of the invoice after the
 * receipts and the credit notes before it (adjusted_amount); the rest of it is the customer's credit (credit_amount).
 */
function cn_resettle(?int $salesEntryId, ?int $taxInvoiceId): void
{
    [$kind, $id, $column, $table] = $salesEntryId !== null ? ['se', $salesEntryId, 'sales_entry_id', 'sales_entries']
        : ($taxInvoiceId !== null ? ['ti', $taxInvoiceId, 'tax_invoice_id', 'tax_invoices'] : [null, null, null, null]);
    if ($kind === null) {
        return;
    }
    $amount = (float) query("SELECT grand_total FROM `$table` WHERE id = ?", [$id])->fetchColumn();
    $left = max(0.0, $amount - cn_received($kind, $id));
    foreach (query("SELECT id, grand_total FROM credit_notes WHERE $column = ? ORDER BY cn_date, id", [$id])->fetchAll() as $note) {
        $total = (float) $note['grand_total'];
        $adjusted = min($total, $left);
        $left = round($left - $adjusted, 3);
        query('UPDATE credit_notes SET adjusted_amount = ?, credit_amount = ?, updated_at = updated_at WHERE id = ?',
            [pb_money($adjusted), pb_money($total - $adjusted), $note['id']]);
    }
}

function credit_note_save(array $data, ?int $id = null): array
{
    if ($id !== null) {
        $data = array_replace(pb_as_input(credit_note_find($id), ['creditNoteDate', 'customerId', 'invoiceRef', 'salesReturnId',
            'customerPo', 'creditNoteType', 'warehouseId', 'currency', 'deductionAmount']), $data);
    }
    $in = new Input($data);
    $customerId = $in->id('customerId', 'customer', 'customers');
    $type = $in->choice('creditNoteType', 'Credit note type', CN_TYPES, CN_TYPES[0]);
    $v = [
        'cn_date' => $in->date('creditNoteDate', 'Credit note date') ?? date('Y-m-d'),
        'customer_id' => $customerId,
        'sales_return_id' => $type === 'Sales Return' ? $in->id('salesReturnId', 'sales return', 'sales_returns') : null,
        'customer_po' => $in->text('customerPo', 'Customer PO number', 60),
        'cn_type' => $type,
        'warehouse_id' => $in->id('warehouseId', 'stock point', 'warehouses'),
        'currency' => sb_currency($in, $customerId),
        'vat_mode' => 'exclude',
        'remarks' => pb_clean_html($in->text('remarks', 'Remarks', 20000)),
        'include_signatory' => pb_flag($data, 'includeSignatory'), 'attach_seal' => pb_flag($data, 'attachSeal'),
        'extra_signatories' => pb_signatories($in, $data),
    ];
    $deduction = (float) ($in->decimal('deductionAmount', 'Deduction amount', 14, 3) ?? '0');
    $ref = cn_parse_ref(trim((string) $in->text('invoiceRef', 'Invoice number', 20)));
    if ($customerId === null) {
        $in->fail('customerId', 'Select the customer.');
    }

    // The invoice: one of this customer's sales entries, or a tax invoice no sales entry records.
    $invoice = null;
    if ($ref === null) {
        $in->fail('invoiceRef', 'Select the invoice the credit note is against.');
    } elseif ($customerId !== null) {
        foreach (credit_note_invoices($customerId, $id ?? 0) as $row) {
            if ($row['id'] === $ref[0] . ':' . $ref[1]) {
                $invoice = $row;
            }
        }
        if ($invoice === null) {
            $in->fail('invoiceRef', 'That invoice is not one of this customer\'s tax invoices.');
        } elseif ($v['cn_date'] < $invoice['date']) {
            $in->fail('creditNoteDate', 'The credit note date cannot be before the invoice date (' . date('d-m-Y', strtotime($invoice['date'])) . ').');
        }
    }
    // The tax invoice, and the sales entry that records it (what the customer owes is booked there): settled on it.
    $v['tax_invoice_id'] = $ref !== null ? $ref[1] : null;
    $v['sales_entry_id'] = $invoice['salesEntryId'] ?? null;

    // Type Sales Return: the customer's own sales return, without another credit note.
    if ($type === 'Sales Return') {
        if ($v['sales_return_id'] !== null && $customerId !== null) {     // optional: only when one is picked
            $sr = query('SELECT customer_id FROM sales_returns WHERE id = ?', [$v['sales_return_id']])->fetch();
            if (!$sr || (int) $sr['customer_id'] !== $customerId) {
                $in->fail('salesReturnId', 'That sales return is not this customer\'s.');
            } elseif (query('SELECT 1 FROM credit_notes WHERE sales_return_id = ? AND id <> ?', [$v['sales_return_id'], $id ?? 0])->fetchColumn()) {
                $in->fail('salesReturnId', 'That sales return already has a credit note.');
            }
        }
    }

    $lines = pb_read_lines($in, 'po');
    foreach ($lines as &$line) {
        $line['foc'] = false;
    }
    unset($line);
    $in->done();
    [$lines, $totals] = pb_totals($lines, 'po', 'exclude', 0.0, 0.0);
    $gross = 0.0;
    $lineDiscount = 0.0;
    foreach ($lines as $line) {
        $gross += (float) $line['quantity'] * (float) $line['price'];
        $lineDiscount += (float) $line['discountAmount'];
    }
    $beforeDeduction = (float) $totals['grandTotal'];
    $errors = [];
    if ($deduction > $beforeDeduction + 0.0005) {
        $errors['deductionAmount'] = 'The deduction cannot be more than the credit (' . pb_money($beforeDeduction) . ').';
    }
    $grand = round($beforeDeduction - $deduction, 3);
    if ($grand <= 0.0005 && !$errors) {
        $errors['items'] = 'The total credit amount must be more than 0.';
    }
    if ($invoice !== null && $grand > (float) $invoice['creditable'] + 0.0005) {
        $errors['items'] = 'The total credit (' . pb_money($grand) . ') cannot be more than what is left to credit on ' . $invoice['code']
            . ' (' . $invoice['creditable'] . ': invoice ' . $invoice['amount'] . ', earlier credit notes ' . $invoice['credited'] . ').';
    }
    if ($errors) {
        throw new ValidationError($errors);
    }
    $v += ['subtotal' => pb_money($gross), 'discount_amount' => pb_money($lineDiscount), 'vat_amount' => $totals['vatAmount'],
        'deduction_amount' => pb_money($deduction), 'grand_total' => pb_money($grand)];

    $before = $id === null ? false : query('SELECT sales_entry_id, tax_invoice_id FROM credit_notes WHERE id = ?', [$id])->fetch();
    $id = transaction(static function () use ($id, $v, $lines, $before): int {
        $id = pb_write_header('credit_notes', 'cn_code', $id, $v, 'credit_note_next_code');
        pb_save_lines('credit_note_items', 'credit_note_id', $id, 'po', $lines);
        cn_resettle($v['sales_entry_id'], $v['tax_invoice_id']);
        if ($before && ($before['sales_entry_id'] != $v['sales_entry_id'] || $before['tax_invoice_id'] != $v['tax_invoice_id'])) {
            cn_resettle($before['sales_entry_id'] === null ? null : (int) $before['sales_entry_id'],
                $before['tax_invoice_id'] === null ? null : (int) $before['tax_invoice_id']);   // the invoice it was against before
        }
        return $id;
    });
    return credit_note_find($id);
}

function credit_note_delete(int $id): void
{
    $row = query('SELECT sales_entry_id, tax_invoice_id FROM credit_notes WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Credit note not found.');
    }
    transaction(static function () use ($id, $row): void {
        delete_row('credit_notes', $id, 'Credit note not found.');
        cn_resettle($row['sales_entry_id'] === null ? null : (int) $row['sales_entry_id'],
            $row['tax_invoice_id'] === null ? null : (int) $row['tax_invoice_id']);
    });
}

/* The customer's credit left from credit notes (what they can take as a discount on their next purchase). */
function credit_note_customer_credit(int $customerId): float
{
    return (float) query('SELECT COALESCE(SUM(credit_amount), 0) FROM credit_notes WHERE customer_id = ?', [$customerId])->fetchColumn();
}
