<?php
declare(strict_types=1);

require_once __DIR__ . '/vouchers.php';          // voucher_live_sql(); pb_money() via purchase_book.php

/*
 * Customer Ledger (Trade Management › Receivable › Customer Ledger, api/customer-ledger.php).
 *
 * One customer's account between two dates:
 *   Debit  (what the customer owes more): each sales entry, and each tax invoice no sales entry records yet (a recorded
 *          one is its sales entry, so it is not counted twice).
 *   Credit (what the customer owes less): each receipt voucher from the customer (its party amount, what the lines add
 *          up to; a bounced, cancelled or failed one counts for nothing), and each sales return settled by Credit Note.
 *   Opening balance on the From date = the customer's opening balance (Customer master) + debits before that date
 *          − credits before it.
 *   Closing balance = opening balance + total debit − total credit. A positive balance is Dr (the customer owes the
 *          company), a negative one Cr (the company owes the customer, e.g. an advance).
 * Every row carries the running balance after it. The transaction type only narrows the rows listed; the summary is
 * always the whole account for the dates.
 */

const CUSTOMER_LEDGER_TYPES = ['invoice', 'receipt', 'credit'];

function customer_ledger_customers(): array
{
    return array_map(static fn (array $row) => [
        'id' => (int) $row['id'], 'code' => (string) $row['customer_code'], 'name' => (string) $row['customer_name'],
        'organization' => (string) $row['organization_name'],
    ], query('SELECT id, customer_code, customer_name, organization_name FROM customers ORDER BY customer_name, customer_code')->fetchAll());
}

function customer_ledger_date(?string $value, string $label): ?string
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        json_error("$label is not a valid date.", 422);
    }
    return $value;
}

function customer_ledger(int $customerId, ?string $from, ?string $to): array
{
    $stmt = query('SELECT id, customer_code, customer_name, organization_name, phone, telephone, email, address, city, country,
                          currency, credit_days, payment_terms, opening_balance, DATE(created_at) AS opened_on
                   FROM customers WHERE id = ?', [$customerId]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('The customer was not found.', 404);
    }
    if ($from !== null && $to !== null && $from > $to) {
        json_error('From date is after To date.', 422);
    }
    $address = implode(', ', array_filter([trim((string) $row['address']), trim((string) $row['city']), trim((string) $row['country'])],
        static fn (string $part) => $part !== ''));
    $customer = [
        'id' => (int) $row['id'], 'code' => (string) $row['customer_code'], 'name' => (string) $row['customer_name'],
        'organization' => (string) $row['organization_name'],
        'contact' => (string) ($row['phone'] !== '' ? $row['phone'] : $row['telephone']),
        'email' => (string) $row['email'], 'address' => $address,
        'currency' => (string) ($row['currency'] ?: company_base_currency()),
        'creditDays' => $row['credit_days'] !== null && (int) $row['credit_days'] > 0 ? (int) $row['credit_days'] : null,
        'paymentTerms' => trim((string) ($row['payment_terms'] ?? '')),
        'openingBalance' => pb_money((float) $row['opening_balance']),
        'openedOn' => (string) ($row['opened_on'] ?? ''),
    ];

    // For the View of an invoice: the receipts set against it and the credit notes (sales returns) against it, at any date.
    $live = voucher_live_sql();
    $paid = [];                     // "se:12" / "ti:3" → [{ code, date, mode, status, amount }]
    foreach (query("SELECT l.sales_entry_id, l.tax_invoice_id, l.amount, v.voucher_code, v.txn_date, v.mode, v.status
                    FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                    WHERE v.voucher_kind = 'receipt' AND v.customer_id = ? AND $live AND (l.sales_entry_id IS NOT NULL OR l.tax_invoice_id IS NOT NULL)
                    ORDER BY v.txn_date, v.id, l.sort_order", [$customerId])->fetchAll() as $r) {
        $key = $r['sales_entry_id'] !== null ? 'se:' . $r['sales_entry_id'] : 'ti:' . $r['tax_invoice_id'];
        $paid[$key][] = ['code' => (string) $r['voucher_code'], 'date' => (string) $r['txn_date'], 'mode' => (string) $r['mode'],
            'status' => (string) $r['status'], 'amount' => pb_money((float) $r['amount'])];
    }
    $credited = [];                 // "se:12" → [{ code, date, amount }]
    // A sales return that has a credit note (Accounting › Credit Note) is that credit note, never both.
    $noNote = 'NOT EXISTS (SELECT 1 FROM credit_notes c WHERE c.sales_return_id = r.id)';
    foreach (query("SELECT r.sr_code, r.sr_date, r.sales_entry_id, r.grand_total FROM sales_returns r
                    WHERE r.customer_id = ? AND r.refund_mode = 'Credit Note' AND r.sales_entry_id IS NOT NULL AND $noNote
                    ORDER BY r.sr_date, r.id", [$customerId])->fetchAll() as $r) {
        $credited['se:' . $r['sales_entry_id']][] = ['code' => (string) $r['sr_code'], 'date' => (string) $r['sr_date'], 'amount' => pb_money((float) $r['grand_total'])];
    }
    $notes = query('SELECT id, cn_code, cn_date, cn_type, sales_entry_id, tax_invoice_id, grand_total, adjusted_amount, credit_amount, created_at
                    FROM credit_notes WHERE customer_id = ? ORDER BY cn_date, id', [$customerId])->fetchAll();
    foreach ($notes as $r) {
        $key = $r['sales_entry_id'] !== null ? 'se:' . $r['sales_entry_id'] : 'ti:' . $r['tax_invoice_id'];
        $credited[$key][] = ['code' => (string) $r['cn_code'], 'date' => (string) $r['cn_date'], 'amount' => pb_money((float) $r['grand_total']),
            'adjusted' => pb_money((float) $r['adjusted_amount']), 'credit' => pb_money((float) $r['credit_amount'])];
    }

    // Every entry of the account, oldest first.
    $entries = [];
    foreach (query('SELECT id, se_code, se_date, customer_ref_no, grand_total, created_at FROM sales_entries WHERE customer_id = ?',
        [$customerId])->fetchAll() as $r) {
        $entries[] = ['type' => 'invoice', 'doc' => 'se', 'id' => (int) $r['id'], 'date' => (string) $r['se_date'],
            'number' => (string) $r['se_code'], 'reference' => trim((string) $r['customer_ref_no']),
            'debit' => (float) $r['grand_total'], 'credit' => 0.0, 'order' => 1, 'stamp' => (string) $r['created_at']];
    }
    foreach (query('SELECT t.id, t.ti_code, t.ti_date, t.customer_po, t.reference_no, t.grand_total, t.created_at FROM tax_invoices t
                    WHERE t.customer_id = ? AND NOT EXISTS (SELECT 1 FROM sales_entries s WHERE s.tax_invoice_id = t.id)',
        [$customerId])->fetchAll() as $r) {
        $entries[] = ['type' => 'invoice', 'doc' => 'ti', 'id' => (int) $r['id'], 'date' => (string) $r['ti_date'],
            'number' => (string) $r['ti_code'], 'reference' => trim((string) ($r['customer_po'] !== '' ? $r['customer_po'] : $r['reference_no'])),
            'debit' => (float) $r['grand_total'], 'credit' => 0.0, 'order' => 1, 'stamp' => (string) $r['created_at']];
    }
    foreach (query("SELECT v.id, v.voucher_code, v.txn_date, v.mode, v.status, v.instrument_no, v.party_amount, v.created_at
                    FROM vouchers v WHERE v.voucher_kind = 'receipt' AND v.customer_id = ? AND $live", [$customerId])->fetchAll() as $r) {
        $entries[] = ['type' => 'receipt', 'doc' => 'rv', 'id' => (int) $r['id'], 'date' => (string) $r['txn_date'],
            'number' => (string) $r['voucher_code'],
            'reference' => trim($r['mode'] . ($r['instrument_no'] !== '' ? ' ' . $r['instrument_no'] : '')),
            'status' => (string) $r['status'],
            'debit' => 0.0, 'credit' => (float) $r['party_amount'], 'order' => 2, 'stamp' => (string) $r['created_at']];
    }
    foreach (query("SELECT r.id, r.sr_code, r.sr_date, r.grand_total, r.created_at, s.se_code
                    FROM sales_returns r LEFT JOIN sales_entries s ON s.id = r.sales_entry_id
                    WHERE r.customer_id = ? AND r.refund_mode = 'Credit Note' AND $noNote", [$customerId])->fetchAll() as $r) {
        $entries[] = ['type' => 'credit', 'doc' => 'sr', 'id' => (int) $r['id'], 'date' => (string) $r['sr_date'],
            'number' => (string) $r['sr_code'], 'reference' => (string) ($r['se_code'] ?? ''),
            'debit' => 0.0, 'credit' => (float) $r['grand_total'], 'order' => 3, 'stamp' => (string) $r['created_at']];
    }
    foreach ($notes as $r) {
        $invoice = $r['tax_invoice_id'] !== null ? (string) pb_value('ti_code', 'tax_invoices', $r['tax_invoice_id'])
            : (string) pb_value('se_code', 'sales_entries', $r['sales_entry_id']);       // the tax invoice it names
        $entries[] = ['type' => 'credit', 'doc' => 'cn', 'id' => (int) $r['id'], 'date' => (string) $r['cn_date'],
            'number' => (string) $r['cn_code'], 'reference' => trim($invoice . ' · ' . $r['cn_type'], ' ·'),
            'debit' => 0.0, 'credit' => (float) $r['grand_total'], 'order' => 3, 'stamp' => (string) $r['created_at']];
    }
    usort($entries, static fn (array $a, array $b) => [$a['date'], $a['order'], $a['stamp'], $a['id']] <=> [$b['date'], $b['order'], $b['stamp'], $b['id']]);

    // The opening balance on the From date, then the entries of the dates with the balance after each. Worked in whole
    // thousandths (baisa), so the sums are exact: Closing = Opening + Total Debit − Total Credit, to the last 0.001.
    $milli = static fn (float $amount): int => (int) round($amount * 1000);
    $money = static fn (int $thousandths): string => pb_money($thousandths / 1000);
    $balance = $milli((float) $row['opening_balance']);
    $debit = 0;
    $credit = 0;
    $rows = [];
    $opening = null;
    foreach ($entries as $entry) {
        $dr = $milli($entry['debit']);
        $cr = $milli($entry['credit']);
        if ($from !== null && $entry['date'] < $from) {
            $balance += $dr - $cr;
            continue;
        }
        if ($to !== null && $entry['date'] > $to) {
            continue;
        }
        $opening ??= $balance;
        $balance += $dr - $cr;
        $debit += $dr;
        $credit += $cr;
        $rows[] = [
            'type' => $entry['type'], 'doc' => $entry['doc'], 'id' => $entry['id'], 'date' => $entry['date'],
            'number' => $entry['number'], 'reference' => $entry['reference'], 'status' => $entry['status'] ?? '',
            'debit' => $money($dr), 'credit' => $money($cr), 'balance' => $money($balance),
        ];
        if ($entry['type'] === 'invoice') {
            $key = $entry['doc'] . ':' . $entry['id'];
            $rows[array_key_last($rows)] += ['receipts' => $paid[$key] ?? [], 'credits' => $credited[$key] ?? []];
        }
    }
    $opening ??= $balance;                              // nothing in the dates: the balance carried in is the opening and closing

    return [
        'customer' => $customer, 'from' => $from, 'to' => $to, 'asOf' => date('Y-m-d'),
        'openingBalance' => $money($opening), 'totalDebit' => $money($debit), 'totalCredit' => $money($credit),
        'closingBalance' => $money($opening + $debit - $credit), 'rows' => $rows,
    ];
}
