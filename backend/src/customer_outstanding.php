<?php
declare(strict_types=1);

require_once __DIR__ . '/vouchers.php';          // voucher_live_sql(); pb_money() via purchase_book.php

/*
 * Customer Outstanding (Trade Management › Receivable › Customer Outstanding, api/customer-outstanding.php).
 *
 * Every invoice a customer has not paid in full, worked out as the Receipt Voucher works out a customer's open
 * invoices (voucher_party_account), but for all customers at once with a few grouped queries:
 *   the opening balance (OB- and the customer's code, dated the day the customer was entered), less what receipts
 *   allocated to it; each sales entry, less what receipts allocated to it; each tax invoice no sales entry records yet,
 *   less what receipts allocated to it. A bounced, cancelled or failed receipt (VOUCHER_VOID) counts for nothing.
 * Each invoice comes with its receipts (voucher, date, amount) and the customer's credit terms, so the page can tell
 * the days since the invoice and how far past the terms it is. A customer's advances / on account receipts (money
 * not set against an invoice) come with the customer.
 */

function customer_outstanding(): array
{
    $live = voucher_live_sql();
    $customers = [];
    foreach (query('SELECT id, customer_code, customer_name, organization_name, phone, telephone, email, address, city, country,
                           credit_days, payment_terms, credit_limit, opening_balance, salesman, DATE(created_at) AS opened_on
                    FROM customers')->fetchAll() as $row) {
        $address = implode(', ', array_filter([trim((string) $row['address']), trim((string) $row['city']), trim((string) $row['country'])],
            static fn (string $part) => $part !== ''));
        $customers[(int) $row['id']] = [
            'id' => (int) $row['id'], 'code' => (string) $row['customer_code'], 'name' => (string) $row['customer_name'],
            'organization' => (string) ($row['organization_name'] ?? ''),
            'contact' => (string) ($row['phone'] !== '' && $row['phone'] !== null ? $row['phone'] : ($row['telephone'] ?? '')),
            'email' => (string) ($row['email'] ?? ''), 'address' => $address, 'salesman' => (string) ($row['salesman'] ?? ''),
            'creditDays' => $row['credit_days'] !== null && (int) $row['credit_days'] > 0 ? (int) $row['credit_days'] : null,
            'paymentTerms' => trim((string) ($row['payment_terms'] ?? '')),
            'creditLimit' => pb_money((float) ($row['credit_limit'] ?? 0)),
            'advance' => '0.000',
            '_opening' => (float) $row['opening_balance'], '_openedOn' => (string) ($row['opened_on'] ?? ''),
        ];
    }

    // Every live receipt line set against an invoice or the opening balance, with its voucher (the View's receipts).
    $receipts = [];                 // "se:12" / "ti:3" / "opening:7" → [{ code, date, mode, amount }]
    $advance = [];                  // customer id → advance / on account total
    foreach (query("SELECT l.line_kind, l.sales_entry_id, l.tax_invoice_id, l.amount, v.customer_id, v.voucher_code, v.txn_date, v.mode, v.status
                    FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                    WHERE v.voucher_kind = 'receipt' AND v.customer_id IS NOT NULL AND $live
                    ORDER BY v.txn_date, v.id, l.sort_order")->fetchAll() as $line) {
        $customerId = (int) $line['customer_id'];
        $kind = (string) $line['line_kind'];
        if ($kind === 'advance' || $kind === 'on_account') {
            $advance[$customerId] = ($advance[$customerId] ?? 0.0) + (float) $line['amount'];
            continue;
        }
        $key = $line['sales_entry_id'] !== null ? 'se:' . $line['sales_entry_id']
            : ($line['tax_invoice_id'] !== null ? 'ti:' . $line['tax_invoice_id'] : ($kind === 'opening' ? 'opening:' . $customerId : null));
        if ($key === null) {
            continue;
        }
        $receipts[$key][] = ['code' => (string) $line['voucher_code'], 'date' => (string) $line['txn_date'], 'mode' => (string) $line['mode'],
            'status' => (string) $line['status'], 'amount' => (float) $line['amount']];
    }

    // Credit notes (Accounting › Credit Note): the part adjusted against an invoice is listed with its receipts (mode
    // "Credit Note"), so the invoice tallies; the credit left over (the invoice was already paid) is the customer's, like
    // an advance.
    foreach (query('SELECT cn_code, cn_date, customer_id, sales_entry_id, tax_invoice_id, adjusted_amount, credit_amount
                    FROM credit_notes WHERE customer_id IS NOT NULL ORDER BY cn_date, id')->fetchAll() as $note) {
        $customerId = (int) $note['customer_id'];
        if ((float) $note['credit_amount'] > 0.0005) {
            $advance[$customerId] = ($advance[$customerId] ?? 0.0) + (float) $note['credit_amount'];
        }
        $key = $note['sales_entry_id'] !== null ? 'se:' . $note['sales_entry_id'] : ($note['tax_invoice_id'] !== null ? 'ti:' . $note['tax_invoice_id'] : null);
        if ($key !== null && (float) $note['adjusted_amount'] > 0.0005) {
            $receipts[$key][] = ['code' => (string) $note['cn_code'], 'date' => (string) $note['cn_date'], 'mode' => 'Credit Note',
                'status' => 'Adjusted', 'amount' => (float) $note['adjusted_amount']];
        }
    }

    // The invoices: sales entries, and the tax invoices no sales entry records yet (a recorded one is its sales entry).
    $docs = [];
    foreach (query('SELECT id, customer_id, se_code AS number, se_date AS doc_date, customer_ref_no AS party_ref, grand_total
                    FROM sales_entries WHERE customer_id IS NOT NULL')->fetchAll() as $row) {
        $docs[] = ['key' => 'se:' . $row['id'], 'type' => 'Sales Entry'] + $row;
    }
    foreach (query("SELECT t.id, t.customer_id, t.ti_code AS number, t.ti_date AS doc_date, '' AS party_ref, t.grand_total
                    FROM tax_invoices t
                    WHERE t.customer_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sales_entries s WHERE s.tax_invoice_id = t.id)")->fetchAll() as $row) {
        $docs[] = ['key' => 'ti:' . $row['id'], 'type' => 'Tax Invoice'] + $row;
    }
    foreach ($customers as $id => $customer) {
        if ($customer['_opening'] > 0.0005) {
            $docs[] = ['key' => 'opening:' . $id, 'type' => 'Opening Balance', 'customer_id' => $id, 'number' => 'OB-' . $customer['code'],
                'doc_date' => $customer['_openedOn'], 'party_ref' => 'Opening Balance', 'grand_total' => $customer['_opening']];
        }
    }

    $invoices = [];
    foreach ($docs as $doc) {
        $customerId = (int) $doc['customer_id'];
        if (!isset($customers[$customerId])) {
            continue;
        }
        $paidLines = $receipts[$doc['key']] ?? [];
        $paid = array_sum(array_map(static fn (array $r) => $r['amount'], $paidLines));
        $amount = (float) $doc['grand_total'];
        $left = round($amount - $paid, 3);
        if ($left <= 0.0005) {
            continue;                                   // paid in full
        }
        $invoices[] = [
            'key' => $doc['key'], 'customerId' => $customerId, 'type' => $doc['type'], 'number' => (string) $doc['number'],
            'partyRef' => (string) ($doc['party_ref'] ?? ''), 'date' => (string) ($doc['doc_date'] ?? ''),
            'amount' => pb_money($amount), 'received' => pb_money($paid), 'balance' => pb_money($left),
            'receipts' => array_map(static fn (array $r) => ['code' => $r['code'], 'date' => $r['date'], 'mode' => $r['mode'],
                'status' => $r['status'], 'amount' => pb_money($r['amount'])], $paidLines),
        ];
    }
    usort($invoices, static fn (array $a, array $b) => [$customers[$a['customerId']]['name'], $a['date'], $a['number']]
        <=> [$customers[$b['customerId']]['name'], $b['date'], $b['number']]);

    // Only the customers with something outstanding (or an advance on account), without the working fields.
    $owing = array_flip(array_map(static fn (array $row) => $row['customerId'], $invoices));
    $out = [];
    foreach ($customers as $id => $customer) {
        unset($customer['_opening'], $customer['_openedOn']);
        $customer['advance'] = pb_money($advance[$id] ?? 0);
        if (isset($owing[$id]) || ($advance[$id] ?? 0) > 0.0005) {
            $out[] = $customer;
        }
    }
    return ['asOf' => date('Y-m-d'), 'currency' => company_base_currency(), 'customers' => $out, 'invoices' => $invoices];
}
