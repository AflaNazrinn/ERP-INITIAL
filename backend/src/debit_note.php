<?php
declare(strict_types=1);

require_once __DIR__ . '/purchase_book.php';
require_once __DIR__ . '/supplier_outstanding.php';   // so_paid(): what payment vouchers paid on each purchase entry / GRN
require_once __DIR__ . '/debit_note_amounts.php';     // dbn_debited()

/*
 * Transaction Entry › Debit Note (DBN-0001): what a supplier owes back against one of its invoices.
 *
 *   Purchase invoice  a purchase entry of the supplier (its Purchase Invoice Number is the supplier's own invoice number
 *                     on the entry, else the entry's PUR- number). Its date and PO number are the entry's, shown only.
 *   Note type         Purchase Return (Return ID: a purchase return of the same supplier, not settled by Cash Refund,
 *                     which the Supplier Ledger already counts, and on no other debit note), Rate Difference, Short
 *                     Supply, Damaged Goods, Discount / Rebate or Other. A debit note moves no stock: a purchase return
 *                     already took its goods out.
 *   Lines             priced as a purchase order's ('po' lines): quantity × rate − the line's discount, its VAT % added
 *                     on top (vat_mode 'exclude').
 *   Totals            Subtotal (excl. VAT) = Σ quantity × rate; Total Discount = Σ line discounts; VAT; Deduction;
 *                     Total Debit Amount = subtotal − discount + VAT − deduction (never below 0).
 *   Effect            the Total Debit Amount comes off the invoice's balance, as a payment does: Supplier Outstanding,
 *                     Supplier Aging, the Payment Voucher's Select Invoice (dbn_debited()) and a Debit in the Supplier
 *                     Ledger (sl_debit_notes). It can be at most what is left on the invoice.
 */

const DBN_PURCHASE_RETURN = 'Purchase Return';
const DBN_TYPES = [DBN_PURCHASE_RETURN, 'Rate Difference', 'Short Supply', 'Damaged Goods', 'Discount / Rebate', 'Other'];
const DBN_CASH_REFUND = 'Cash Refund';

/*
 * The supplier's purchase entries, for Purchase Invoice Number: [{ id, code, invoiceNo, invoiceDate, poCode, amount,
 * paid, debited, balance }], oldest first. paid: payment vouchers (on the entry and on the GRN it records); debited:
 * the other debit notes ($exceptId: the note being edited is not one of them).
 */
function dbn_invoices(int $supplierId, int $exceptId = 0): array
{
    $paid = so_paid();
    $debited = dbn_debited($exceptId);
    $rows = query('SELECT p.id, p.pe_code, COALESCE(p.supplier_invoice_date, p.pe_date) AS d, p.supplier_invoice_no, p.grn_id, p.grand_total,
                          COALESCE(po.po_code, g.po_number, \'\') AS po_code
                   FROM purchase_entries p LEFT JOIN purchase_orders po ON po.id = p.purchase_order_id LEFT JOIN grns g ON g.id = p.grn_id
                   WHERE p.supplier_id = ? ORDER BY COALESCE(p.supplier_invoice_date, p.pe_date), p.id', [$supplierId])->fetchAll();
    return array_map(static function (array $r) use ($paid, $debited): array {
        $id = (int) $r['id'];
        $done = ($paid['pe'][$id] ?? 0) + ($r['grn_id'] !== null ? ($paid['grn'][(int) $r['grn_id']] ?? 0) : 0);
        $less = $debited[$id] ?? 0;
        $number = trim((string) $r['supplier_invoice_no']);
        return ['id' => $id, 'code' => $r['pe_code'], 'invoiceNo' => $number !== '' ? $number : $r['pe_code'], 'invoiceDate' => $r['d'],
            'poCode' => (string) $r['po_code'], 'grnId' => $r['grn_id'] === null ? null : (int) $r['grn_id'], 'amount' => pb_money((float) $r['grand_total']), 'paid' => pb_money($done),
            'debited' => pb_money($less), 'balance' => pb_money(max(0.0, (float) $r['grand_total'] - $done - $less))];
    }, $rows);
}

function dbn_format(array $row): array
{
    $lines = pb_line_totals('debit_note_items', 'debit_note_id', (int) $row['id']);
    $supplier = pb_row('supplier_code, supplier_name', 'suppliers', $row['supplier_id']);
    $pe = pb_row('pe_code, supplier_invoice_no, pe_date, supplier_invoice_date, purchase_order_id, grn_id', 'purchase_entries', $row['purchase_entry_id']);
    $po = $pe && $pe['purchase_order_id'] !== null ? (string) pb_value('po_code', 'purchase_orders', $pe['purchase_order_id']) : '';
    if ($po === '' && $pe && $pe['grn_id'] !== null) {
        $po = (string) pb_value('po_number', 'grns', $pe['grn_id']);
    }
    $return = $row['purchase_return_id'] === null ? '' : (string) pb_value('prt_code', 'purchase_returns', $row['purchase_return_id']);
    $warehouse = $row['warehouse_id'] === null ? null : pb_row('warehouse_code, warehouse_name', 'warehouses', $row['warehouse_id']);
    $invoiceNo = $pe ? (trim((string) $pe['supplier_invoice_no']) !== '' ? trim((string) $pe['supplier_invoice_no']) : $pe['pe_code']) : '';
    $gross = (float) $row['subtotal'];
    $lineDiscount = (float) $row['discount_amount'];
    return pb_common($row) + [
        'code' => $row['dbn_code'], 'noteDate' => $row['dbn_date'], 'date' => $row['dbn_date'],
        'itemCount' => $lines[0], 'totalQty' => $lines[1],
        'supplierId' => (int) $row['supplier_id'], 'supplierCode' => $supplier ? $supplier['supplier_code'] : '',
        'supplierName' => $supplier ? $supplier['supplier_name'] : '', 'name' => $supplier ? $supplier['supplier_name'] : 'No supplier',
        'purchaseEntryId' => (int) $row['purchase_entry_id'], 'purchaseEntryCode' => $pe ? $pe['pe_code'] : '',
        'invoiceNo' => $invoiceNo, 'invoiceDate' => $pe ? ($pe['supplier_invoice_date'] ?? $pe['pe_date']) : '', 'poNumber' => $po,
        'noteType' => $row['note_type'],
        'purchaseReturnId' => $row['purchase_return_id'] === null ? null : (int) $row['purchase_return_id'], 'purchaseReturnCode' => $return,
        'warehouseId' => $warehouse ? (int) $row['warehouse_id'] : null, 'warehouseCode' => $warehouse ? $warehouse['warehouse_code'] : '',
        'warehouseName' => $warehouse ? $warehouse['warehouse_name'] : '',
        'currency' => $row['currency'], 'vatMode' => $row['vat_mode'],
        // The form's and the PDF's totals: Subtotal (Net) after the line discounts, no document discount or shipping.
        'grossAmount' => pb_money($gross), 'lineDiscount' => pb_money($lineDiscount), 'subtotal' => pb_money($gross - $lineDiscount),
        'vatAmount' => $row['vat_amount'], 'discountAmount' => '0.000', 'shipping' => '0.000',
        'deductionAmount' => $row['deduction_amount'], 'grandTotal' => $row['grand_total'],
    ];
}

function debit_notes_list(string $search = '', bool $all = false): array
{
    $sql = 'SELECT * FROM debit_notes';
    $params = [];
    if ($search !== '') {
        $sql .= ' WHERE dbn_code LIKE ? OR note_type LIKE ? OR supplier_id IN (SELECT id FROM suppliers WHERE supplier_name LIKE ?)
                  OR purchase_entry_id IN (SELECT id FROM purchase_entries WHERE supplier_invoice_no LIKE ? OR pe_code LIKE ?)';
        $params = [like($search), like($search), like($search), like($search), like($search)];
    }
    return pb_format_all('dbn_format', query($sql . ' ORDER BY id DESC', $params)->fetchAll());
}

function debit_note_find(int $id): array
{
    $row = query('SELECT * FROM debit_notes WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Debit note not found.');
    }
    return dbn_format($row) + ['items' => pb_find_lines('debit_note_items', 'debit_note_id', $id, 'po')];
}

function debit_note_next_code(): string
{
    return pb_next_code('debit_notes', 'dbn_code', 'DBN-', 4);
}

function debit_note_save(array $data, ?int $id = null): array
{
    if ($id !== null) {
        $data = array_replace(pb_as_input(debit_note_find($id), ['noteDate', 'supplierId', 'purchaseEntryId', 'noteType', 'purchaseReturnId',
            'warehouseId', 'deductionAmount']), $data);
    }
    $in = new Input($data);
    $supplierId = $in->id('supplierId', 'supplier', 'suppliers');
    $v = [
        'dbn_date' => $in->date('noteDate', 'Debit note date') ?? date('Y-m-d'),
        'supplier_id' => $supplierId,
        'purchase_entry_id' => $in->id('purchaseEntryId', 'purchase invoice', 'purchase_entries'),
        'note_type' => $in->choice('noteType', 'Debit note type', ['', ...DBN_TYPES], ''),
        'purchase_return_id' => $in->id('purchaseReturnId', 'purchase return', 'purchase_returns'),
        'warehouse_id' => $in->id('warehouseId', 'stock point', 'warehouses'),
        'vat_mode' => 'exclude',
        'remarks' => pb_clean_html($in->text('remarks', 'Remarks', 20000)),
        'include_signatory' => pb_flag($data, 'includeSignatory'), 'attach_seal' => pb_flag($data, 'attachSeal'),
        'extra_signatories' => pb_signatories($in, $data),
    ];
    if ($supplierId === null) {
        $in->fail('supplierId', 'Select the supplier.');
    }
    $entry = null;
    if ($v['purchase_entry_id'] === null) {
        $in->fail('purchaseEntryId', 'Select the purchase invoice.');
    } else {
        $entry = query('SELECT id, supplier_id, currency FROM purchase_entries WHERE id = ?', [$v['purchase_entry_id']])->fetch();
        if ($supplierId !== null && (int) $entry['supplier_id'] !== $supplierId) {
            $in->fail('purchaseEntryId', "That invoice is not the selected supplier's.");
        }
    }
    $v['currency'] = $entry ? (string) $entry['currency'] : company_base_currency();
    if ($v['note_type'] === '') {
        $in->fail('noteType', 'Select the debit note type.');
    }
    // A purchase return's note: the return it is for, of the same supplier, not refunded in cash, on no other note.
    if ($v['note_type'] === DBN_PURCHASE_RETURN) {
        if ($v['purchase_return_id'] === null) {
            $in->fail('purchaseReturnId', 'Select the purchase return.');
        } else {
            $return = query('SELECT supplier_id, settlement_mode FROM purchase_returns WHERE id = ?', [$v['purchase_return_id']])->fetch();
            $other = query('SELECT dbn_code FROM debit_notes WHERE purchase_return_id = ? AND id <> ?', [$v['purchase_return_id'], $id ?? 0])->fetchColumn();
            if ($supplierId !== null && (int) $return['supplier_id'] !== $supplierId) {
                $in->fail('purchaseReturnId', "That purchase return is not the selected supplier's.");
            } elseif ($return['settlement_mode'] === DBN_CASH_REFUND) {
                $in->fail('purchaseReturnId', 'That purchase return is settled by Cash Refund, which the Supplier Ledger already counts; a debit note would count it twice.');
            } elseif ($other !== false) {
                $in->fail('purchaseReturnId', "That purchase return is already on debit note $other.");
            }
        }
    } else {
        $v['purchase_return_id'] = null;
    }
    $deduction = (float) ($in->decimal('deductionAmount', 'Deduction amount', 14, 3) ?? '0');
    $lines = pb_read_lines($in, 'po');
    foreach ($lines as &$line) {
        $line['foc'] = false;
    }
    unset($line);
    $in->done();
    [$lines, $totals] = pb_totals($lines, 'po', 'exclude', 0.0, 0.0);
    $gross = 0.0;
    foreach ($lines as $line) {
        $gross += (float) $line['quantity'] * (float) $line['price'];
    }
    $net = (float) $totals['subtotal'];
    $deduction = min($deduction, max(0.0, (float) $totals['grandTotal']));      // the deduction never makes the amount negative
    $grand = round((float) $totals['grandTotal'] - $deduction, 3);
    // At most what is left on the invoice (after payments and the other debit notes).
    $invoice = null;
    foreach (dbn_invoices((int) $supplierId, $id ?? 0) as $row) {
        if ($row['id'] === (int) $v['purchase_entry_id']) {
            $invoice = $row;
        }
    }
    if ($invoice && $grand > (float) $invoice['balance'] + 0.0005) {
        throw new ValidationError(['purchaseEntryId' => "The Total Debit Amount (" . pb_money($grand) . ") is more than the {$invoice['balance']} left on invoice {$invoice['invoiceNo']}."]);
    }
    $v += ['subtotal' => pb_money($gross), 'discount_amount' => pb_money(max(0.0, $gross - $net)), 'vat_amount' => $totals['vatAmount'],
        'deduction_amount' => pb_money($deduction), 'grand_total' => pb_money($grand)];
    $id = transaction(static function () use ($id, $v, $lines): int {
        $id = pb_write_header('debit_notes', 'dbn_code', $id, $v, 'debit_note_next_code');
        pb_save_lines('debit_note_items', 'debit_note_id', $id, 'po', $lines);
        return $id;
    });
    return debit_note_find($id);
}

function debit_note_delete(int $id): void
{
    delete_row('debit_notes', $id, 'Debit note not found.');
}
