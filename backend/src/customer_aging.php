<?php
declare(strict_types=1);

require_once __DIR__ . '/customer_outstanding.php';

/*
 * Customer Aging (Trade Management › Receivable › Customer Aging, api/customer-aging.php).
 *
 * The invoices Customer Outstanding lists (sales entries, tax invoices no sales entry records yet and opening
 * balances, less the receipts and the credit notes set against them), each placed by how many days it is past its
 * due date:
 *   due date      = invoice date + the customer's credit days (no credit days: due on the invoice date)
 *   days past due = the as-of date (today) − the due date
 *   Not Due (0 or less) · 1–30 · 31–60 · 61–90 · Above 90
 * Per customer: the balance in each bucket and the total; overall: the bucket totals, and the overdue / not due
 * invoice counts and amounts. Money is added in thousandths, so the totals tally with the rows.
 */

const CA_BUCKETS = ['notDue', 'd1_30', 'd31_60', 'd61_90', 'over90'];

function ca_bucket(int $daysPast): string
{
    return $daysPast <= 0 ? 'notDue' : ($daysPast <= 30 ? 'd1_30' : ($daysPast <= 60 ? 'd31_60' : ($daysPast <= 90 ? 'd61_90' : 'over90')));
}

function customer_aging(): array
{
    $data = customer_outstanding();
    $asOf = $data['asOf'];
    $asOfTime = strtotime($asOf . ' 00:00:00');
    $customers = [];
    foreach ($data['customers'] as $customer) {
        $customers[$customer['id']] = $customer;
    }

    $mils = static fn (string $money): int => (int) round((float) $money * 1000);
    $zero = array_fill_keys(CA_BUCKETS, 0);
    $rows = [];                                   // customer id → buckets (thousandths) and counts
    $totals = $zero;
    $count = ['overdue' => 0, 'notDue' => 0];
    $sum = ['overdue' => 0, 'notDue' => 0];
    $invoices = [];
    foreach ($data['invoices'] as $inv) {
        $customer = $customers[$inv['customerId']] ?? null;
        if ($customer === null) {
            continue;
        }
        $credit = (int) ($customer['creditDays'] ?? 0);
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $inv['date']) ? $inv['date'] : $asOf;
        $due = date('Y-m-d', strtotime($date . ' 00:00:00 +' . $credit . ' days'));
        $daysPast = (int) round(($asOfTime - strtotime($due . ' 00:00:00')) / 86400);
        $bucket = ca_bucket($daysPast);
        $balance = $mils($inv['balance']);

        $id = $inv['customerId'];
        $rows[$id] ??= ['buckets' => $zero, 'overdue' => 0, 'notDue' => 0, 'oldest' => null];
        $rows[$id]['buckets'][$bucket] += $balance;
        $totals[$bucket] += $balance;
        $side = $bucket === 'notDue' ? 'notDue' : 'overdue';
        $rows[$id][$side]++;
        $count[$side]++;
        $sum[$side] += $balance;
        if ($daysPast > 0 && ($rows[$id]['oldest'] === null || $daysPast > $rows[$id]['oldest'])) {
            $rows[$id]['oldest'] = $daysPast;
        }
        $invoices[] = $inv + ['dueDate' => $due, 'daysPast' => $daysPast, 'bucket' => $bucket];
    }

    $money = static fn (int $mils): string => pb_money($mils / 1000);
    $out = [];
    foreach ($rows as $id => $row) {
        $customer = $customers[$id];
        $line = ['id' => $id, 'code' => $customer['code'], 'name' => $customer['name'], 'organization' => $customer['organization'],
            'contact' => $customer['contact'], 'email' => $customer['email'], 'address' => $customer['address'], 'salesman' => $customer['salesman'],
            'creditDays' => $customer['creditDays'], 'paymentTerms' => $customer['paymentTerms'], 'creditLimit' => $customer['creditLimit'],
            'advance' => $customer['advance'], 'overdueCount' => $row['overdue'], 'notDueCount' => $row['notDue'], 'oldestDays' => $row['oldest']];
        foreach (CA_BUCKETS as $bucket) {
            $line[$bucket] = $money($row['buckets'][$bucket]);
        }
        $line['total'] = $money(array_sum($row['buckets']));
        $out[] = $line;
    }
    usort($out, static fn (array $a, array $b) => [$a['name'], $a['code']] <=> [$b['name'], $b['code']]);

    $bucketTotals = [];
    foreach (CA_BUCKETS as $bucket) {
        $bucketTotals[$bucket] = $money($totals[$bucket]);
    }
    $bucketTotals['total'] = $money(array_sum($totals));
    return [
        'asOf' => $asOf, 'currency' => $data['currency'],
        'overdue' => ['count' => $count['overdue'], 'amount' => $money($sum['overdue'])],
        'notDue' => ['count' => $count['notDue'], 'amount' => $money($sum['notDue'])],
        'totals' => $bucketTotals, 'customers' => $out, 'invoices' => $invoices,
    ];
}
