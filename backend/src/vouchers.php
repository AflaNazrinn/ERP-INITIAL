<?php
declare(strict_types=1);

require_once __DIR__ . '/master_validation.php';
require_once __DIR__ . '/record_helpers.php';
require_once __DIR__ . '/document_storage.php';
require_once __DIR__ . '/company_currency.php';
require_once __DIR__ . '/purchase_book.php';     // PB_CURRENCIES, pb_money()
require_once __DIR__ . '/debit_note_amounts.php';   // dbn_debited(): debit notes come off a purchase entry's balance

/*
 * Accounting vouchers (Transaction Entry › Payment Voucher, Receipt Voucher). Migration 2026_12_21_001.
 *
 * A payment takes money out of a bank or cash account; a receipt brings it in. The other side is the party:
 *   Supplier (payment) / Customer (receipt): lines against their open invoices (purchase entries; sales entries and the
 *            tax invoices no sales entry records), their opening balance, or an advance / on account amount.
 *   Anyone else (an employee, a landlord, a government authority …): lines on ledger accounts (rent, salary, tax …).
 * Money has 3 decimals. The party amount is the lines' sum; bank charges are added to a payment (they leave the bank
 * too) and taken off a receipt (the bank keeps them): total = party amount ± bank charges.
 * A voucher that bounced, was cancelled or failed (VOUCHER_VOID) counts for nothing: its invoices stay outstanding,
 * the bank or cash balance leaves it out.
 */

const VOUCHER_KINDS = ['payment', 'receipt'];
const VOUCHER_PREFIX = ['payment' => 'PV', 'receipt' => 'RV'];
const VOUCHER_NOUN = ['payment' => 'Payment voucher', 'receipt' => 'Receipt voucher'];

const VOUCHER_TYPES = [
    'payment' => ['Supplier Payment', 'Expense Payment', 'Salary', 'Advance', 'Tax Payment', 'Loan Repayment', 'Other Payment'],
    'receipt' => ['Customer Receipt', 'Advance Received', 'Other Income', 'Loan Received', 'Refund Received', 'Other Receipt'],
];
const VOUCHER_PARTY_TYPES = [
    'payment' => ['Supplier', 'Employee', 'Government Authority', 'Bank / Financial Institution', 'Landlord', 'Transporter',
                  'Insurance Company', 'Sales / Commission Agent', 'Other Party'],
    'receipt' => ['Customer', 'Employee', 'Bank / Financial Institution', 'Tenant', 'Supplier Refund', 'Other Party'],
];
// Cash, Bank Transfer, Cheque, Card or Online Payment (the order the popup lists them).
const VOUCHER_MODES = ['Cash', 'Bank Transfer', 'Cheque', 'Card', 'Online Payment'];
// The statuses each mode offers, the first the usual one: Issued, Pending, Cleared or Bounced where they apply.
// VOUCHER_VOID: those that count for nothing.
const VOUCHER_STATUSES = [
    'payment' => ['Cash' => ['Paid'], 'Bank Transfer' => ['Cleared', 'Pending'], 'Cheque' => ['Issued', 'Pending', 'Cleared', 'Bounced'],
                  'Card' => ['Cleared', 'Pending'], 'Online Payment' => ['Cleared', 'Pending']],
    'receipt' => ['Cash' => ['Received'], 'Bank Transfer' => ['Cleared', 'Pending'], 'Cheque' => ['Received', 'Deposited', 'Pending', 'Cleared', 'Bounced'],
                  'Card' => ['Cleared', 'Pending'], 'Online Payment' => ['Cleared', 'Pending']],
];
const VOUCHER_VOID = ['Bounced', 'Cancelled', 'Failed'];
const VOUCHER_SLOTS = ['proof', 'cheque', 'other'];
const VOUCHER_FILE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];
const VOUCHER_FOLDER = 'voucher-documents';

function voucher_kind_of(string $kind): string
{
    if (!in_array($kind, VOUCHER_KINDS, true)) {
        throw new InvalidArgumentException("Unknown voucher kind $kind");
    }
    return $kind;
}

/* "… AND status NOT IN (…)": vouchers that count. */
function voucher_live_sql(string $alias = 'v'): string
{
    return "$alias.status NOT IN ('" . implode("','", VOUCHER_VOID) . "')";
}

function voucher_party_is_book(string $kind, string $partyType): bool
{
    return ($kind === 'payment' && $partyType === 'Supplier') || ($kind === 'receipt' && $partyType === 'Customer');
}

/* ---------- Bank and cash accounts with their balances ---------- */

/*
 * Every account money can be paid from / received in: the banks (opening balance + receipts − payments) and the cash
 * accounts under CASH IN HAND (receipts − payments), or the plain CASH when there are none. id "bank:3", "cash:7",
 * "cash:0". balance > 0 is Dr (money in the account). $exceptId leaves one voucher out (the one being edited).
 */
function voucher_sources(int $exceptId = 0): array
{
    $flow = [];
    $rows = query("SELECT account_kind, COALESCE(bank_id, cash_account_id, 0) AS ref,
                          SUM(CASE WHEN voucher_kind = 'receipt' THEN total_amount ELSE -total_amount END) AS net
                   FROM vouchers v WHERE " . voucher_live_sql() . ' AND v.id <> ? GROUP BY account_kind, ref', [$exceptId])->fetchAll();
    foreach ($rows as $row) {
        $flow[$row['account_kind'] . ':' . $row['ref']] = (float) $row['net'];
    }
    $sources = [];
    foreach (query('SELECT * FROM banks ORDER BY bank_name, id')->fetchAll() as $bank) {
        $key = 'bank:' . $bank['id'];
        $sources[] = [
            'id' => $key, 'kind' => 'bank', 'refId' => (int) $bank['id'], 'code' => $bank['bank_code'], 'name' => $bank['bank_name'],
            'detail' => trim($bank['account_number'] . ($bank['branch'] !== '' ? ' · ' . $bank['branch'] : '')),
            'currency' => $bank['currency'], 'balance' => pb_money((float) $bank['opening_balance'] + ($flow[$key] ?? 0)),
        ];
    }
    $cash = query("SELECT a.id, a.account_code, a.account_name FROM accounts a JOIN account_groups g ON g.id = a.account_group_id
                   WHERE g.group_name = 'CASH IN HAND' ORDER BY a.account_name, a.id")->fetchAll();
    foreach ($cash as $account) {
        $key = 'cash:' . $account['id'];
        $sources[] = ['id' => $key, 'kind' => 'cash', 'refId' => (int) $account['id'], 'code' => $account['account_code'],
            'name' => $account['account_name'], 'detail' => 'Cash in hand', 'currency' => company_base_currency(),
            'balance' => pb_money($flow[$key] ?? 0)];
    }
    if (!$cash || isset($flow['cash:0'])) {
        $sources[] = ['id' => 'cash:0', 'kind' => 'cash', 'refId' => 0, 'code' => 'CASH', 'name' => 'CASH', 'detail' => 'Cash in hand',
            'currency' => company_base_currency(), 'balance' => pb_money($flow['cash:0'] ?? 0)];
    }
    return $sources;
}

/* ---------- A party's open invoices and balance ---------- */

/*
 * What a supplier (payment) or customer (receipt) still owes / is owed: each open invoice with what is left of it,
 * the opening balance left, their advances, and the balance (positive: Cr for a supplier, Dr for a customer).
 * $exceptId leaves one voucher out, so editing a voucher offers back what it allocated.
 */
function voucher_party_account(string $kind, int $partyId, int $exceptId = 0): array
{
    $kind = voucher_kind_of($kind);
    $supplier = $kind === 'payment';
    $party = $supplier
        ? query('SELECT id, supplier_code AS code, supplier_name AS name, account_head, phone, telephone, address, city, country, opening_balance,
                        DATE(created_at) AS opened_on
                 FROM suppliers WHERE id = ?', [$partyId])->fetch()
        : query('SELECT id, customer_code AS code, customer_name AS name, account_head, phone, telephone, address, city, country, opening_balance,
                        DATE(created_at) AS opened_on
                 FROM customers WHERE id = ?', [$partyId])->fetch();
    if (!$party) {
        throw new NotFound($supplier ? 'Supplier not found.' : 'Customer not found.');
    }
    $paidOn = static function (string $column, int $docId) use ($exceptId): float {
        return (float) query("SELECT COALESCE(SUM(l.amount), 0) FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                              WHERE l.$column = ? AND " . voucher_live_sql() . ' AND v.id <> ?', [$docId, $exceptId])->fetchColumn();
    };
    $partyColumn = $supplier ? 'supplier_id' : 'customer_id';
    $sumLines = static function (array $lineKinds) use ($partyColumn, $partyId, $exceptId, $kind): float {
        $marks = implode(',', array_fill(0, count($lineKinds), '?'));
        return (float) query("SELECT COALESCE(SUM(l.amount), 0) FROM voucher_lines l JOIN vouchers v ON v.id = l.voucher_id
                              WHERE v.$partyColumn = ? AND v.voucher_kind = ? AND l.line_kind IN ($marks) AND " . voucher_live_sql() . ' AND v.id <> ?',
            [$partyId, $kind, ...$lineKinds, $exceptId])->fetchColumn();
    };

    $docs = [];
    if ($supplier) {
        // Purchase entries, dated by the supplier's invoice date (else the purchase date); what was paid against the GRN an entry records counts as paid on the entry,
        // and so do the debit notes against it (src/debit_note.php).
        $debited = dbn_debited();
        foreach (query('SELECT id, pe_code, COALESCE(supplier_invoice_date, pe_date) AS pe_date, supplier_invoice_no, grand_total, grn_id FROM purchase_entries
                        WHERE supplier_id = ? ORDER BY COALESCE(supplier_invoice_date, pe_date), id', [$partyId])->fetchAll() as $row) {
            $paid = $paidOn('purchase_entry_id', (int) $row['id']) + ($row['grn_id'] !== null ? $paidOn('grn_id', (int) $row['grn_id']) : 0.0)
                + ($debited[(int) $row['id']] ?? 0.0);
            $docs[] = ['ref' => 'pe:' . $row['id'], 'number' => $row['pe_code'], 'partyRef' => $row['supplier_invoice_no'], 'date' => $row['pe_date'],
                'amount' => (float) $row['grand_total'], 'paid' => $paid];
        }
        // GRNs no purchase entry has recorded yet (a recorded one is its purchase entry above, never twice).
        foreach (query('SELECT g.id, g.grn_code, g.grn_date, g.po_number, g.grand_total FROM grns g
                        WHERE g.supplier_id = ? AND NOT EXISTS (SELECT 1 FROM purchase_entries p WHERE p.grn_id = g.id)
                        ORDER BY g.grn_date, g.id', [$partyId])->fetchAll() as $row) {
            $docs[] = ['ref' => 'grn:' . $row['id'], 'number' => $row['grn_code'], 'partyRef' => $row['po_number'], 'date' => $row['grn_date'],
                'amount' => (float) $row['grand_total'], 'paid' => $paidOn('grn_id', (int) $row['id'])];
        }
    } else {
        // Credit notes (Accounting › Credit Note) adjusted against an invoice count as paid on it: the invoice tallies.
        $creditedOn = static fn (string $column, int $docId): float => (float) query(
            "SELECT COALESCE(SUM(adjusted_amount), 0) FROM credit_notes WHERE $column = ?", [$docId])->fetchColumn();
        foreach (query('SELECT id, se_code, se_date, customer_ref_no, grand_total FROM sales_entries WHERE customer_id = ? ORDER BY se_date, id', [$partyId])->fetchAll() as $row) {
            $docs[] = ['ref' => 'se:' . $row['id'], 'number' => $row['se_code'], 'partyRef' => $row['customer_ref_no'], 'date' => $row['se_date'],
                'amount' => (float) $row['grand_total'], 'paid' => $paidOn('sales_entry_id', (int) $row['id']) + $creditedOn('sales_entry_id', (int) $row['id'])];
        }
        // Tax invoices no sales entry has recorded yet (a recorded one is its sales entry above, never twice).
        foreach (query('SELECT t.id, t.ti_code, t.ti_date, t.grand_total FROM tax_invoices t
                        WHERE t.customer_id = ? AND NOT EXISTS (SELECT 1 FROM sales_entries s WHERE s.tax_invoice_id = t.id)
                        ORDER BY t.ti_date, t.id', [$partyId])->fetchAll() as $row) {
            $docs[] = ['ref' => 'ti:' . $row['id'], 'number' => $row['ti_code'], 'partyRef' => '', 'date' => $row['ti_date'],
                'amount' => (float) $row['grand_total'], 'paid' => $paidOn('tax_invoice_id', (int) $row['id']) + $creditedOn('tax_invoice_id', (int) $row['id'])];
        }
        usort($docs, static fn (array $a, array $b) => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);
    }
    $opening = (float) $party['opening_balance'];
    $openingLeft = round($opening - $sumLines(['opening']), 3);
    $invoices = [];
    if ($openingLeft > 0.0005) {
        // The opening balance reads like an invoice: its own number (OB- and the party's code) and the date it was
        // entered with the party (the master keeps no other date for it).
        $invoices[] = ['ref' => 'opening', 'number' => 'OB-' . $party['code'], 'partyRef' => 'Opening Balance',
            'date' => (string) ($party['opened_on'] ?? ''), 'amount' => pb_money($opening),
            'balance' => pb_money($openingLeft)];
    }
    foreach ($docs as $doc) {
        $left = round($doc['amount'] - $doc['paid'], 3);
        if ($left > 0.0005) {
            $invoices[] = ['ref' => $doc['ref'], 'number' => $doc['number'], 'partyRef' => $doc['partyRef'], 'date' => $doc['date'],
                'amount' => pb_money($doc['amount']), 'balance' => pb_money($left)];
        }
    }
    $outstanding = array_sum(array_map(static fn (array $row) => (float) $row['balance'], $invoices));
    $advance = $sumLines(['advance', 'on_account']);
    if (!$supplier) {
        // A credit note's credit left over (its invoice was already paid) is the customer's, like an advance.
        $advance += (float) query('SELECT COALESCE(SUM(credit_amount), 0) FROM credit_notes WHERE customer_id = ?', [$partyId])->fetchColumn();
    }
    $phone = $party['phone'] !== '' ? $party['phone'] : $party['telephone'];
    $address = implode(', ', array_filter([trim((string) $party['address']), trim((string) $party['city']), trim((string) $party['country'])],
        static fn (string $part) => $part !== ''));
    return [
        'id' => (int) $party['id'], 'code' => $party['code'], 'name' => $party['name'], 'ledger' => $party['account_head'] ?? '',
        'contact' => $phone, 'address' => $address,
        'outstanding' => pb_money($outstanding), 'advance' => pb_money($advance), 'balance' => pb_money($outstanding - $advance),
        'invoices' => $invoices,
    ];
}

/* Employees for the payee popup (the employee list itself is guarded: only names and contacts here). */
function voucher_employees(): array
{
    return array_map(static fn (array $row) => [
        'id' => (int) $row['id'], 'code' => $row['emp_code'], 'name' => trim($row['first_name'] . ' ' . $row['last_name']),
        'contact' => $row['phone'], 'address' => $row['address'],
    ], query('SELECT id, emp_code, first_name, last_name, phone, address FROM employees ORDER BY first_name, last_name, id')->fetchAll());
}

/* Payees / payers typed before (anyone not a supplier, customer or employee), newest first, once each. */
function voucher_named_parties(string $kind): array
{
    $rows = query('SELECT party_type, party_name, party_contact, party_address FROM vouchers
                   WHERE voucher_kind = ? AND supplier_id IS NULL AND customer_id IS NULL AND employee_id IS NULL AND party_name <> \'\'
                   ORDER BY id DESC LIMIT 300', [voucher_kind_of($kind)])->fetchAll();
    $seen = [];
    $out = [];
    foreach ($rows as $row) {
        $key = mb_strtoupper($row['party_name']);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = ['id' => $row['party_name'], 'name' => $row['party_name'], 'type' => $row['party_type'],
            'contact' => $row['party_contact'], 'address' => $row['party_address']];
    }
    return $out;
}

/* The projects vouchers have used, the latest first. */
function voucher_projects(): array
{
    return query("SELECT project FROM vouchers WHERE project <> '' GROUP BY project ORDER BY MAX(id) DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
}

/* ---------- Reading ---------- */

function voucher_documents(int $voucherId): array
{
    return array_map(static fn (array $row) => ['id' => (int) $row['id'], 'slot' => $row['doc_slot'], 'originalName' => $row['original_name']],
        query('SELECT * FROM voucher_documents WHERE voucher_id = ? ORDER BY id', [$voucherId])->fetchAll());
}

function voucher_format(array $row, bool $full = false): array
{
    $sourceId = $row['account_kind'] . ':' . (int) ($row['bank_id'] ?? $row['cash_account_id'] ?? 0);
    $partyId = $row['supplier_id'] ?? $row['customer_id'] ?? $row['employee_id'];
    $out = [
        'id' => (int) $row['id'], 'kind' => $row['voucher_kind'], 'code' => $row['voucher_code'], 'voucherDate' => $row['voucher_date'],
        'date' => $row['txn_date'], 'financialYear' => $row['financial_year'], 'type' => $row['voucher_type'], 'currency' => $row['currency'],
        'project' => $row['project'], 'sourceId' => $sourceId, 'sourceName' => $row['account_name'], 'mode' => $row['mode'],
        'status' => $row['status'], 'instrumentNo' => $row['instrument_no'], 'instrumentDate' => $row['instrument_date'] ?? '',
        'partyType' => $row['party_type'], 'partyId' => $partyId === null ? null : (int) $partyId, 'name' => $row['party_name'],
        'contact' => $row['party_contact'], 'address' => $row['party_address'], 'partyAmount' => $row['party_amount'],
        'bankCharges' => $row['bank_charges'], 'total' => $row['total_amount'], 'narration' => (string) ($row['narration'] ?? ''),
        'createdAt' => date_only($row['created_at']), 'invoices' => (string) ($row['invoice_refs'] ?? ''),
    ];
    if ($full) {
        $out['lines'] = array_map(static function (array $line): array {
            $ref = match (true) {
                $line['purchase_entry_id'] !== null => 'pe:' . $line['purchase_entry_id'],
                $line['grn_id'] !== null            => 'grn:' . $line['grn_id'],
                $line['sales_entry_id'] !== null    => 'se:' . $line['sales_entry_id'],
                $line['tax_invoice_id'] !== null    => 'ti:' . $line['tax_invoice_id'],
                $line['line_kind'] === 'opening'    => 'opening',
                default                             => '',
            };
            return ['kind' => $line['line_kind'], 'ref' => $ref, 'number' => $line['ref_no'], 'date' => $line['ref_date'] ?? '',
                'refAmount' => $line['ref_amount'], 'accountId' => $line['account_id'] === null ? null : (int) $line['account_id'],
                'accountName' => $line['account_name'] ?? '', 'description' => $line['description'], 'amount' => $line['amount']];
        }, query('SELECT l.*, a.account_name FROM voucher_lines l LEFT JOIN accounts a ON a.id = l.account_id
                  WHERE l.voucher_id = ? ORDER BY l.sort_order, l.id', [(int) $row['id']])->fetchAll());
        $out['documents'] = voucher_documents((int) $row['id']);
    }
    return $out;
}

function vouchers_list(string $kind, string $search = ''): array
{
    // Each voucher with the invoice numbers it pays / receives against (the listing searches them too).
    $sql = "SELECT v.*, (SELECT GROUP_CONCAT(l.ref_no ORDER BY l.sort_order, l.id SEPARATOR ', ') FROM voucher_lines l
                         WHERE l.voucher_id = v.id AND l.ref_no <> '') AS invoice_refs
            FROM vouchers v WHERE v.voucher_kind = ?";
    $params = [voucher_kind_of($kind)];
    if ($search !== '') {
        $sql .= ' AND (v.voucher_code LIKE ? OR v.party_name LIKE ? OR v.instrument_no LIKE ? OR v.account_name LIKE ?)';
        array_push($params, like($search), like($search), like($search), like($search));
    }
    return array_map('voucher_format', query($sql . ' ORDER BY v.id DESC', $params)->fetchAll());
}

function voucher_find(string $kind, int $id): array
{
    $row = query('SELECT * FROM vouchers WHERE id = ? AND voucher_kind = ?', [$id, voucher_kind_of($kind)])->fetch();
    if (!$row) {
        throw new NotFound(VOUCHER_NOUN[$kind] . ' not found.');
    }
    return voucher_format($row, true);
}

function voucher_next_code(string $kind): string
{
    return next_code('vouchers', 'voucher_code', VOUCHER_PREFIX[voucher_kind_of($kind)]);
}

/* ---------- Saving ---------- */

/* A money amount ≥ 0 with up to 3 decimals ("1,250.5" is taken as 1250.5); null when it is not one. */
function voucher_amount(mixed $value): ?float
{
    $text = str_replace([',', ' '], '', trim((string) ($value ?? '')));
    if ($text === '') {
        return 0.0;
    }
    if (!preg_match('/^\d{1,11}(\.\d{1,3})?$/', $text)) {
        return null;
    }
    return round((float) $text, 3);
}

/*
 * Payload: voucherDate, date, type, currency, project, sourceId ("bank:3" / "cash:7" / "cash:0"), mode, status,
 * instrumentNo, instrumentDate, partyType, partyId (supplier / customer / employee), name, contact, address,
 * bankCharges, narration, lines: [{ kind, ref, accountId, description, amount }].
 */
function voucher_save(string $kind, array $data, ?int $id = null): array
{
    $kind = voucher_kind_of($kind);
    $payment = $kind === 'payment';
    $savedDate = $id !== null ? voucher_find($kind, $id)['voucherDate'] : null;   // an update keeps the day it was made
    $in = new Input($data);
    $date = $in->date('date', $payment ? 'Payment date' : 'Receipt date');
    if ($date === null) {
        $in->fail('date', ($payment ? 'Payment date' : 'Receipt date') . ' is required.');
    }
    $voucherDate = $savedDate ?? $in->date('voucherDate', 'Voucher date') ?? date('Y-m-d');
    $type = $in->choice('type', $payment ? 'Payment type' : 'Receipt type', VOUCHER_TYPES[$kind], VOUCHER_TYPES[$kind][0]);
    $currency = $in->choice('currency', 'Currency', PB_CURRENCIES, company_base_currency());
    $project = $in->text('project', 'Project', 120);
    $mode = $in->choice('mode', $payment ? 'Payment mode' : 'Receipt mode', VOUCHER_MODES, '');
    if ($mode === '') {
        $in->fail('mode', 'Choose the ' . ($payment ? 'payment' : 'receipt') . ' mode.');
        $mode = 'Cash';
    }
    $statuses = VOUCHER_STATUSES[$kind][$mode];
    $status = $in->choice('status', $payment ? 'Payment status' : 'Receipt status', $statuses, $statuses[0]);
    $instrumentNo = $mode === 'Cash' ? '' : strtoupper($in->text('instrumentNo', $mode === 'Cheque' ? 'Cheque number' : 'Reference number', 40));
    $instrumentDate = $mode === 'Cash' ? null : $in->date('instrumentDate', $mode === 'Cheque' ? 'Cheque date' : 'Reference date');
    if ($mode === 'Cheque' && $instrumentNo === '') {
        $in->fail('instrumentNo', 'Cheque number is required.');
    }
    if ($mode === 'Cheque' && $instrumentDate === null) {
        $in->fail('instrumentDate', 'Cheque date is required.');
    }

    // The bank or cash account.
    $sourceId = (string) ($data['sourceId'] ?? '');
    $source = null;
    foreach (voucher_sources($id ?? 0) as $row) {
        if ($row['id'] === $sourceId) {
            $source = $row;
        }
    }
    if ($source === null) {
        $in->fail('sourceId', $payment ? 'Choose the bank or cash account it is paid from.' : 'Choose the bank or cash account it is received in.');
    } elseif ($source['kind'] === 'cash' && $mode !== 'Cash') {
        $in->fail('mode', "A cash account takes Cash only: choose a bank for $mode.");
    } elseif ($source['kind'] === 'bank' && $mode === 'Cash') {
        $in->fail('mode', 'Cash goes to a cash account: choose Cheque, Bank Transfer, Card or Online for a bank.');
    }

    // The party.
    $partyType = $in->choice('partyType', $payment ? 'Payee type' : 'Payer type', VOUCHER_PARTY_TYPES[$kind], VOUCHER_PARTY_TYPES[$kind][0]);
    $book = voucher_party_is_book($kind, $partyType);
    $supplierId = $customerId = $employeeId = null;
    $name = $in->text('name', $payment ? 'Payee name' : 'Payer name', 150);
    $contact = $in->text('contact', 'Contact number', 40);
    $address = $in->text('address', 'Address', 255);
    $account = null;
    if ($book) {
        $partyId = $in->id('partyId', $payment ? 'Supplier' : 'Customer', $payment ? 'suppliers' : 'customers', true);
        if ($partyId !== null) {
            $account = voucher_party_account($kind, $partyId, $id ?? 0);
            if ($payment) {
                $supplierId = $partyId;
            } else {
                $customerId = $partyId;
            }
            $name = $account['name'];
            $contact = $account['contact'];
            $address = $account['address'];
        }
    } elseif ($partyType === 'Employee') {
        $employeeId = $in->id('partyId', 'Employee', 'employees', true);
        if ($employeeId !== null) {
            $employee = array_values(array_filter(voucher_employees(), static fn (array $row) => $row['id'] === $employeeId))[0];
            $name = $employee['name'];
        }
    } else {
        $name = mb_strtoupper($name);
        if ($name === '') {
            $in->fail('name', ($payment ? 'Payee' : 'Payer') . ' name is required.');
        }
    }

    // The lines.
    $open = [];
    foreach ($account['invoices'] ?? [] as $invoice) {
        $open[$invoice['ref']] = $invoice;
    }
    $lines = [];
    $usedRefs = [];
    foreach ($in->rows('lines') as $i => $row) {
        $amount = voucher_amount($row['amount'] ?? '');
        $lineKind = (string) ($row['kind'] ?? '');
        if ($amount === null) {
            $in->fail("lines.$i.amount", 'Amount must be a number with up to 3 decimals.');
            continue;
        }
        if ($amount <= 0) {
            continue;                                  // an empty row
        }
        $line = ['kind' => $lineKind, 'pe' => null, 'grn' => null, 'se' => null, 'ti' => null, 'number' => '', 'date' => null, 'refAmount' => '0',
            'account' => null, 'description' => mb_substr(trim((string) ($row['description'] ?? '')), 0, 255), 'amount' => $amount];
        if ($book) {
            if ($lineKind === 'against') {
                $ref = (string) ($row['ref'] ?? '');
                $invoice = $open[$ref] ?? null;
                if ($invoice === null) {
                    $in->fail("lines.$i.ref", 'This invoice is no longer outstanding: choose it again.');
                    continue;
                }
                if (isset($usedRefs[$ref])) {
                    $in->fail("lines.$i.ref", "{$invoice['number']} is on two lines.");
                    continue;
                }
                $usedRefs[$ref] = true;
                if ($amount > (float) $invoice['balance'] + 0.0005) {
                    $in->fail("lines.$i.amount", "More than the {$invoice['balance']} left on {$invoice['number']}.");
                }
                [$refKind, $refId] = array_pad(explode(':', $ref), 2, null);
                if ($ref === 'opening') {
                    $line['kind'] = 'opening';
                } else {
                    $line[$refKind] = (int) $refId;
                }
                $line['number'] = $invoice['number'];
                $line['date'] = $invoice['date'] !== '' ? $invoice['date'] : null;
                $line['refAmount'] = $invoice['amount'];
            } elseif (!in_array($lineKind, ['advance', 'on_account'], true)) {
                $in->fail("lines.$i.kind", 'Choose Agst Ref, Advance or On Account.');
                continue;
            }
        } else {
            $line['kind'] = 'account';
            $accountId = $row['accountId'] ?? null;
            if ($accountId === null || $accountId === '' || !row_exists('accounts', (int) $accountId)) {
                $in->fail("lines.$i.accountId", 'Choose the ledger account.');
                continue;
            }
            $line['account'] = (int) $accountId;
        }
        $lines[] = $line;
    }
    if (!$lines && !$in->rows('lines')) {
        $in->fail('lines', 'Add at least one line with an amount.');
    } elseif (!$lines) {
        $in->fail('lines', 'Enter the amount ' . ($payment ? 'paid.' : 'received.'));
    }
    $charges = voucher_amount($data['bankCharges'] ?? '');
    if ($charges === null) {
        $in->fail('bankCharges', 'Bank charges must be a number with up to 3 decimals.');
        $charges = 0.0;
    }
    if ($mode === 'Cash' && $charges > 0) {
        $in->fail('bankCharges', 'A cash ' . ($payment ? 'payment' : 'receipt') . ' has no bank charges.');
    }
    $partyAmount = round(array_sum(array_column($lines, 'amount')), 3);
    if (!$payment && $charges > $partyAmount) {
        $in->fail('bankCharges', 'Bank charges cannot be more than the amount received.');
    }
    $total = round($payment ? $partyAmount + $charges : $partyAmount - $charges, 3);
    $narration = $in->text('narration', 'Narration', 2000);
    $in->done();

    $year = substr((string) $date, 0, 4);
    $values = [$voucherDate, $date, $year, $type, $currency, $project, $source['kind'], $source['kind'] === 'bank' ? $source['refId'] : null,
        $source['kind'] === 'cash' && $source['refId'] > 0 ? $source['refId'] : null, $source['name'], $mode, $status, $instrumentNo, $instrumentDate,
        $partyType, $supplierId, $customerId, $employeeId, $name, $contact, $address, pb_money($partyAmount), pb_money($charges), pb_money($total),
        $narration === '' ? null : $narration];
    $id = transaction(static function () use ($kind, $id, $values, $lines): int {
        $columns = 'voucher_date = ?, txn_date = ?, financial_year = ?, voucher_type = ?, currency = ?, project = ?, account_kind = ?, bank_id = ?,
                    cash_account_id = ?, account_name = ?, mode = ?, status = ?, instrument_no = ?, instrument_date = ?, party_type = ?, supplier_id = ?,
                    customer_id = ?, employee_id = ?, party_name = ?, party_contact = ?, party_address = ?, party_amount = ?, bank_charges = ?,
                    total_amount = ?, narration = ?';
        $invoices = $id !== null ? voucher_invoice_refs($id) : [];      // a receipt's invoices before the edit
        if ($id !== null) {
            query("UPDATE vouchers SET $columns WHERE id = ?", [...$values, $id]);
            query('DELETE FROM voucher_lines WHERE voucher_id = ?', [$id]);
        } else {
            query("INSERT INTO vouchers SET voucher_kind = ?, voucher_code = ?, $columns", [$kind, voucher_next_code($kind), ...$values]);
            $id = (int) db()->lastInsertId();
            record_creator('vouchers', $id);
        }
        foreach ($lines as $i => $line) {
            query('INSERT INTO voucher_lines (voucher_id, sort_order, line_kind, purchase_entry_id, grn_id, sales_entry_id, tax_invoice_id, ref_no, ref_date,
                   ref_amount, account_id, description, amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $i, $line['kind'], $line['pe'], $line['grn'], $line['se'], $line['ti'], $line['number'], $line['date'], $line['refAmount'], $line['account'],
                 $line['description'], pb_money($line['amount'])]);
        }
        voucher_resettle_credit_notes(array_merge($invoices, voucher_invoice_refs($id)));
        return $id;
    });
    return voucher_find($kind, $id);
}

/* The sales entries and tax invoices a voucher's lines are set against: [['se', 5], ['ti', 3] …]. */
function voucher_invoice_refs(int $voucherId): array
{
    $refs = [];
    foreach (query('SELECT sales_entry_id, tax_invoice_id FROM voucher_lines WHERE voucher_id = ?', [$voucherId])->fetchAll() as $row) {
        if ($row['sales_entry_id'] !== null) {
            $refs['se:' . $row['sales_entry_id']] = ['se', (int) $row['sales_entry_id']];
        } elseif ($row['tax_invoice_id'] !== null) {
            $refs['ti:' . $row['tax_invoice_id']] = ['ti', (int) $row['tax_invoice_id']];
        }
    }
    return $refs;
}

/* A receipt changed what was received on these invoices: their credit notes are settled again (cn_resettle()). */
function voucher_resettle_credit_notes(array $refs): void
{
    if (!$refs) {
        return;
    }
    require_once __DIR__ . '/credit_note.php';
    foreach ($refs as [$kind, $docId]) {
        cn_resettle($kind === 'se' ? $docId : null, $kind === 'ti' ? $docId : null);
    }
}

function voucher_delete(string $kind, int $id): void
{
    voucher_find($kind, $id);
    $paths = query('SELECT file_path FROM voucher_documents WHERE voucher_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN);
    $invoices = voucher_invoice_refs($id);
    delete_row('vouchers', $id, VOUCHER_NOUN[$kind] . ' not found.');
    voucher_resettle_credit_notes($invoices);
    foreach ($paths as $path) {
        delete_stored((string) $path);
    }
}

/* ---------- Attachments ---------- */

function voucher_documents_upload(string $kind, int $voucherId, string $slot, array $files): array
{
    voucher_find($kind, $voucherId);
    if (!in_array($slot, VOUCHER_SLOTS, true)) {
        throw new ValidationError(['slot' => 'Choose proof, cheque or other.']);
    }
    validate_uploads($files, VOUCHER_FILE_TYPES);
    $stored = [];
    try {
        transaction(static function () use ($voucherId, $slot, $files, &$stored): void {
            foreach ($files as $file) {
                [$path, $original] = store_upload($file, VOUCHER_FOLDER);
                $stored[] = $path;
                query('INSERT INTO voucher_documents (voucher_id, doc_slot, file_path, original_name) VALUES (?, ?, ?, ?)',
                    [$voucherId, $slot, $path, $original]);
            }
        });
    } catch (Throwable $e) {
        foreach ($stored as $path) {
            delete_stored($path);
        }
        throw $e;
    }
    return voucher_documents($voucherId);
}

function voucher_document_row(string $kind, int $docId): array
{
    $row = query('SELECT d.* FROM voucher_documents d JOIN vouchers v ON v.id = d.voucher_id WHERE d.id = ? AND v.voucher_kind = ?',
        [$docId, voucher_kind_of($kind)])->fetch();
    if (!$row) {
        throw new NotFound('File not found.');
    }
    return $row;
}

function voucher_document_delete(string $kind, int $docId): void
{
    $row = voucher_document_row($kind, $docId);
    query('DELETE FROM voucher_documents WHERE id = ?', [$docId]);
    delete_stored($row['file_path']);
}

/* ---------- The endpoint (api/payment-vouchers.php, api/receipt-vouchers.php) ---------- */

/*
 *   GET                      → list (?q= search)
 *   GET ?id=N                → one voucher with its lines and attachments
 *   GET ?nextCode=1          → the next number (preview)
 *   GET ?setup=1             → the choices (types, payee types, modes, statuses), the bank / cash accounts with their
 *                              balances, the employees and the names typed before (&except=N: leave voucher N out)
 *   GET ?party=N             → the supplier's / customer's open invoices and balance (&except=N)
 *   GET ?file=N              → download an attachment (&inline=1 opens a PDF or image)
 *   POST (JSON)              → create;  PUT ?id=N → update;  DELETE ?id=N → delete
 *   POST ?id=N&upload=1 (multipart: slot, files[]) → attach files;  DELETE ?file=N → remove one
 * Writes need the page's create / edit / delete permission (permission_enforce; an upload is a create or an edit).
 */
function serve_vouchers(string $kind): never
{
    $method = allow_methods('GET', 'POST', 'PUT', 'DELETE');
    if ($method !== 'GET') {
        lock_writes();
    }
    $id = query_id('id');
    $fileId = query_id('file');
    if ($method === 'POST' && isset($_GET['upload'])) {
        json_out(voucher_documents_upload($kind, $id ?? json_error('id is required.', 400), (string) ($_POST['slot'] ?? ''), uploaded_files('files')), 201);
    }
    if ($method === 'POST') {
        json_out(voucher_save($kind, json_input(), null), 201);
    }
    if ($method === 'DELETE' && $fileId !== null) {
        voucher_document_delete($kind, $fileId);
        json_out(['id' => $fileId]);
    }
    if ($method === 'PUT' || $method === 'DELETE') {
        $id ??= json_error('id is required.', 400);
        if ($method === 'DELETE') {
            voucher_delete($kind, $id);
            json_out(['id' => $id]);
        }
        $record = voucher_save($kind, json_input(), $id);
        record_updater(data_version_name(), $id);
        json_out($record);
    }
    header('Cache-Control: no-store');
    if ($fileId !== null) {
        $row = voucher_document_row($kind, $fileId);
        send_stored_file($row['file_path'], $row['original_name'], ($_GET['inline'] ?? '') === '1');
    }
    if (isset($_GET['nextCode'])) {
        json_out(['code' => voucher_next_code($kind)]);
    }
    $except = query_id('except') ?? 0;
    if (isset($_GET['setup'])) {
        json_out([
            'types' => VOUCHER_TYPES[$kind], 'partyTypes' => VOUCHER_PARTY_TYPES[$kind], 'modes' => VOUCHER_MODES,
            'statuses' => VOUCHER_STATUSES[$kind], 'void' => VOUCHER_VOID, 'currencies' => PB_CURRENCIES, 'baseCurrency' => company_base_currency(),
            'sources' => voucher_sources($except), 'employees' => voucher_employees(), 'named' => voucher_named_parties($kind),
            'projects' => voucher_projects(),
            'today' => date('Y-m-d'),
        ]);
    }
    if (($party = query_id('party')) !== null) {
        json_out(voucher_party_account($kind, $party, $except));
    }
    json_out($id !== null ? voucher_find($kind, $id) : vouchers_list($kind, query_search()));
}
