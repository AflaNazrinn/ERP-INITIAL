<?php
declare(strict_types=1);

require_once __DIR__ . '/supplier_outstanding.php';   // so_rows(): the unpaid invoices and opening balances left

/*
 * Supplier Aging (Purchase Book › Payable › Supplier Aging): what is owed to each supplier, by how long past its due date.
 * The rows are Supplier Outstanding's (so_rows: the same invoices, payments and terms).
 *
 *   Due date       the supplier's invoice date + the credit days of the supplier's terms; no terms: due on the invoice date.
 *   Days overdue   today − the due date.
 *   Buckets        Not Due (0 or less), 1–30, 31–60, 61–90 and Above 90 days overdue.
 *   Opening        an opening balance left is dated the day the supplier was created (the Supplier master has no
 *                  opening balance date), and ages from there as an invoice does.
 */

const SAGE_BUCKETS = ['notDue', 'd30', 'd60', 'd90', 'over90'];

/* The bucket for a number of days past the due date. */
function sage_bucket(int $overdue): string
{
    return match (true) {
        $overdue <= 0 => 'notDue',
        $overdue <= 30 => 'd30',
        $overdue <= 60 => 'd60',
        $overdue <= 90 => 'd90',
        default => 'over90',
    };
}

/* The page: { today, baseCurrency, suppliers: [{ id, code, name, terms, buckets, total, invoices: […] }] }. */
function supplier_aging(): array
{
    $today = new DateTimeImmutable('today');
    $created = [];
    foreach (query('SELECT id, DATE(created_at) AS created FROM suppliers')->fetchAll() as $c) {
        $created[(int) $c['id']] = $c['created'] ?: $today->format('Y-m-d');
    }
    $suppliers = [];
    foreach (so_rows() as $r) {
        $id = $r['supplierId'];
        if (!isset($suppliers[$id])) {
            $suppliers[$id] = ['id' => $id, 'code' => $r['supplierCode'], 'name' => $r['supplierName'], 'terms' => $r['terms'],
                'buckets' => array_fill_keys(SAGE_BUCKETS, 0.0), 'total' => 0.0, 'invoices' => []];
        }
        $date = $r['date'] ?? ($created[$id] ?? $today->format('Y-m-d'));   // an opening balance: the supplier's creation date
        $dueDate = (new DateTimeImmutable($date))->modify('+' . (int) ($r['creditDays'] ?? 0) . ' days');
        $due = $dueDate->format('Y-m-d');
        $overdue = (int) $dueDate->diff($today)->format('%r%a');
        $bucket = sage_bucket($overdue);
        $balance = (float) $r['balance'];
        $suppliers[$id]['buckets'][$bucket] += $balance;
        $suppliers[$id]['total'] += $balance;
        $suppliers[$id]['invoices'][] = ['key' => $r['key'], 'kind' => $r['kind'], 'invoiceNo' => $r['invoiceNo'], 'entryCode' => $r['entryCode'],
            'date' => $date, 'dueDate' => $due, 'overdue' => $overdue, 'bucket' => $bucket, 'currency' => $r['currency'],
            'amount' => $r['amount'], 'paid' => $r['paid'], 'balance' => $r['balance']];
    }
    $out = [];
    foreach ($suppliers as $s) {
        $s['buckets'] = array_map('pb_money', $s['buckets']);
        $s['total'] = pb_money($s['total']);
        $out[] = $s;
    }
    // By supplier code (as the Supplier master lists them), then name.
    usort($out, static fn (array $a, array $b) => [mb_strtolower((string) $a['code']), mb_strtolower($a['name'])] <=> [mb_strtolower((string) $b['code']), mb_strtolower($b['name'])]);
    return ['today' => $today->format('Y-m-d'), 'baseCurrency' => company_base_currency(), 'suppliers' => $out];
}
