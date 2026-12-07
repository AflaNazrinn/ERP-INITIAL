<?php
declare(strict_types=1);

require_once __DIR__ . '/sales_book.php';     // sb_rate(): another currency in the company's own

/*
 * The Margin Report (Transaction Entry › Margin Report): what each sale earned over the average buying cost.
 *
 *   A sale         a POS invoice (Shop), Souq invoice or tax invoice (Corporate), as the Stock Ledger's selling costs.
 *                  Proforma invoices are not sales; a sales entry books an invoice again, so it is not counted twice.
 *   Sales value    before VAT, after the line's and the invoice's discounts (stock_sale_value()), without shipping
 *   Cost           quantity × the item's Avg Buying Cost. Free goods have no sales value but do cost.
 *   Margin profit  sales value − cost; margin % = profit ÷ sales value
 *
 * Money is in the company's base currency: a tax invoice in the customer's currency, and goods bought in the supplier's
 * (a purchase order's, a purchase entry's or a purchase replacement's currency), are turned into it first.
 *
 * A line with no known buying cost (a typed item, or one never bought and with no cost set) has cost null. It is left
 * out of the profit, rather than counted as all profit; the page says how much was left out.
 */

const MARGIN_SALES = [
    'shop' => ['pos_invoices', 'pos_invoice_items', 'pos_invoice_id', 'pos_date', 'pos_code', "COALESCE(c.customer_name, NULLIF(d.customer_name, ''), '')"],
    'souq' => ['souq_invoices', 'souq_invoice_items', 'souq_invoice_id', 'souq_date', 'souq_code', "COALESCE(c.customer_name, '')"],
    'corporate' => ['tax_invoices', 'tax_invoice_items', 'tax_invoice_id', 'ti_date', 'ti_code', "COALESCE(c.customer_name, '')"],
];

/*
 * Each item's Avg Buying Cost: [item id => cost], only items with one. The Stock Ledger's and Item Report's rule
 * (dashboard.js stkRates(); keep the two the same): the cost of all opening stock and goods received ÷ their quantity;
 * nothing received with a cost yet: the average of the costs set on the item, else its buying rate. Each receipt's
 * rate is in its purchase's currency (a GRN: its purchase order's), so it is turned into the base currency first.
 */
function margin_average_costs(): array
{
    $base = company_base_currency();
    $currency = ['grn' => [], 'pe' => [], 'prp' => []];          // [document => [id => currency]]; opening stock: base
    foreach (stk_rows('SELECT g.id, po.currency FROM grns g LEFT JOIN purchase_orders po ON po.id = g.purchase_order_id') as $r) {
        $currency['grn'][(int) $r['id']] = (string) $r['currency'];
    }
    foreach (['pe' => 'purchase_entries', 'prp' => 'purchase_replacements'] as $doc => $table) {
        foreach (stk_rows("SELECT id, currency FROM $table") as $r) {
            $currency[$doc][(int) $r['id']] = (string) $r['currency'];
        }
    }
    $costs = [];
    foreach (stk_rows('SELECT id, buying_rate FROM items WHERE buying_rate > 0') as $r) {
        $costs[(int) $r['id']] = (float) $r['buying_rate'];
    }
    foreach (stk_rows('SELECT item_id, AVG(price_per_unit) AS cost FROM item_brands WHERE price_per_unit > 0 GROUP BY item_id') as $r) {
        $costs[(int) $r['item_id']] = (float) $r['cost'];
    }
    $bought = [];
    foreach (stock_ledger()[0] as $m) {
        if ($m['rate'] > 0 && in_array($m['type'], ['Opening Stock', 'Stock In (GRN)', 'Stock In (Purchase)', 'Stock In (Replacement)'], true)) {
            $bought[$m['itemId']] ??= [0.0, 0.0];
            $bought[$m['itemId']][0] += $m['qty'];
            $from = $currency[$m['doc']][$m['docId']] ?? '';
            $bought[$m['itemId']][1] += $m['qty'] * $m['rate'] * ($from !== '' ? sb_rate(strtoupper($from), $base) : 1.0);
        }
    }
    foreach ($bought as $itemId => [$qty, $value]) {
        $costs[$itemId] = $value / $qty;
    }
    return $costs;
}

/* { generatedAt, sales: [{ key, channel, ref, date, customer, salesman, lines: [{ code, name, unit, qty, free, value, unitCost }] }] }, newest first. */
function margin_report(): array
{
    $costs = margin_average_costs();
    $base = company_base_currency();
    $sales = [];
    foreach (MARGIN_SALES as $channel => [$docs, $lines, $owner, $date, $code, $customer]) {
        foreach (stk_rows("SELECT d.id, d.$code AS ref, d.$date AS sale_date, d.salesman, $customer AS customer, d.subtotal,
                                  d.discount_amount AS doc_discount, d.vat_mode, d.currency, l.item_id, l.quantity, l.price, l.discount_amount, l.vat_rate, l.foc, l.unit,
                                  COALESCE(i.item_code, l.item_code) AS item_code, COALESCE(i.item_name, l.item_name) AS item_name
                           FROM $lines l JOIN $docs d ON d.id = l.$owner
                           LEFT JOIN customers c ON c.id = d.customer_id LEFT JOIN items i ON i.id = l.item_id
                           WHERE l.quantity > 0 ORDER BY d.id, l.sort_order, l.id") as $r) {
            $key = "$channel-{$r['id']}";
            $sales[$key] ??= ['key' => $key, 'id' => (int) $r['id'], 'channel' => $channel, 'ref' => $r['ref'], 'date' => $r['sale_date'],
                'customer' => (string) $r['customer'], 'salesman' => (string) $r['salesman'], 'lines' => []];
            $sales[$key]['lines'][] = ['code' => (string) $r['item_code'], 'name' => (string) $r['item_name'], 'unit' => (string) $r['unit'],
                'qty' => (float) $r['quantity'], 'free' => (int) $r['foc'] === 1, 'value' => round(stock_sale_value($r) * sb_rate(strtoupper((string) $r['currency'] ?: $base), $base), 6),
                'unitCost' => $r['item_id'] !== null && isset($costs[(int) $r['item_id']]) ? round($costs[(int) $r['item_id']], 6) : null];
        }
    }
    $sales = array_values($sales);
    usort($sales, static fn ($a, $b) => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);
    return ['generatedAt' => date('c'), 'sales' => $sales];
}
