<?php
declare(strict_types=1);

require_once __DIR__ . '/sales_book.php';     // sb_rate(): another currency in the company's own

/*
 * The Margin Report (Transaction Entry › Margin Report): what each sale earned over its buying cost.
 *
 *   A sale         a POS invoice (Shop), Souq invoice or tax invoice (Corporate), and a delivery note as far as it is not
 *                  invoiced yet (margin_uninvoiced()): once its tax invoice is made, the invoice takes its place.
 *                  Proforma invoices are not sales; a sales entry books an invoice again, so it is not counted twice.
 *   Sales value    before VAT, after the line's and the invoice's discounts (stock_sale_value()), without shipping
 *   Cost           quantity × the item's buying cost (margin_costs()): the GRN's, else the one set on the item. Free goods have no sales value but do cost.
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
    'delivery' => ['delivery_notes', 'delivery_note_items', 'delivery_note_id', 'dn_date', 'dn_code', "COALESCE(c.customer_name, '')"],
];

/*
 * What each delivery note line still has to be invoiced: [delivery note line id => quantity].
 * A tax invoice is made from the delivery note, or from the sales order or quotation the note also came from, so the
 * invoiced quantities of an item are taken off: first the note the invoice names, then the notes of the same quotation
 * (else sales order), oldest first. Free goods go with free lines first, priced with priced.
 */
function margin_uninvoiced(): array
{
    $orderQuotation = [];
    foreach (stk_rows('SELECT id, quotation_id FROM sales_orders WHERE quotation_id IS NOT NULL') as $r) {
        $orderQuotation[(int) $r['id']] = (int) $r['quotation_id'];
    }
    // The deal a document belongs to: its quotation, else its sales order's quotation, else its sales order.
    $deal = static function (array $r) use ($orderQuotation): ?string {
        $order = (int) $r['sales_order_id'];
        $quotation = (int) $r['quotation_id'] ?: ($orderQuotation[$order] ?? 0);
        return $quotation ? "qt-$quotation" : ($order ? "so-$order" : null);
    };
    $item = static fn (array $r): string => $r['item_id'] !== null ? "#{$r['item_id']}" : mb_strtolower(trim((string) $r['item_name']));

    $left = [];
    $notes = [];                 // the delivery note lines, oldest first
    $noteDeal = [];
    foreach (stk_rows('SELECT l.id, l.delivery_note_id, l.item_id, l.item_name, l.quantity, l.foc, d.sales_order_id, d.quotation_id
                       FROM delivery_note_items l JOIN delivery_notes d ON d.id = l.delivery_note_id
                       WHERE l.quantity > 0 ORDER BY d.dn_date, d.id, l.sort_order, l.id') as $r) {
        $note = (int) $r['delivery_note_id'];
        $noteDeal[$note] = $deal($r);
        $left[(int) $r['id']] = (float) $r['quantity'];
        $notes[$item($r)][] = ['id' => (int) $r['id'], 'note' => $note, 'deal' => $noteDeal[$note], 'free' => (int) $r['foc']];
    }
    $invoiced = [];
    foreach (stk_rows('SELECT l.item_id, l.item_name, l.quantity, l.foc, d.delivery_note_id, d.sales_order_id, d.quotation_id
                       FROM tax_invoice_items l JOIN tax_invoices d ON d.id = l.tax_invoice_id
                       WHERE l.quantity > 0 ORDER BY d.ti_date, d.id, l.sort_order, l.id') as $r) {
        $note = (int) $r['delivery_note_id'];
        $invoiced[] = ['item' => $item($r), 'qty' => (float) $r['quantity'], 'free' => (int) $r['foc'], 'note' => $note, 'deal' => $deal($r) ?? ($noteDeal[$note] ?? null)];
    }
    foreach (['note', 'deal'] as $by) {
        foreach ([true, false] as $sameFree) {
            foreach ($invoiced as &$line) {
                foreach ($line[$by] ? ($notes[$line['item']] ?? []) : [] as $to) {
                    if ($to[$by] === $line[$by] && (!$sameFree || $to['free'] === $line['free'])) {
                        $take = min($line['qty'], $left[$to['id']]);
                        $line['qty'] -= $take;
                        $left[$to['id']] -= $take;
                    }
                }
            }
            unset($line);
        }
    }
    return array_map(static fn (float $qty): float => round($qty, 3), $left);
}

/*
 * Each item's buying cost: [item id => cost], only items with one. The first of these that there is, never mixed:
 *   1. GRN      the unit costs typed on its GRNs, averaged by accepted quantity. A GRN line with no cost (0) is passed over.
 *   2. Item     only when no GRN has a cost: the cost set on the item. With several suppliers' costs: averaged by their
 *               opening stock, else the plain average; with none of those, its buying rate.
 *   3. Others   only when the item has no cost either: purchase entries without a GRN, and purchase replacements.
 * The Stock Ledger's and Item Report's Avg Buying Cost (dashboard.js stkRates()) averages all of these together, so it
 * can differ. A receipt's rate is in its purchase's currency (a GRN: its purchase order's): turned into the base currency.
 */
function margin_costs(): array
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
    $costs = [];                                                  // set on the item
    foreach (stk_rows('SELECT id, buying_rate FROM items WHERE buying_rate > 0') as $r) {
        $costs[(int) $r['id']] = (float) $r['buying_rate'];
    }
    foreach (stk_rows('SELECT item_id, AVG(price_per_unit) AS cost FROM item_brands WHERE price_per_unit > 0 GROUP BY item_id') as $r) {
        $costs[(int) $r['item_id']] = (float) $r['cost'];
    }
    $sources = ['Stock In (GRN)' => 'grn', 'Opening Stock' => 'item', 'Stock In (Purchase)' => 'other', 'Stock In (Replacement)' => 'other'];
    $bought = ['grn' => [], 'item' => [], 'other' => []];        // [source => [item id => [quantity, value]]]
    foreach (stock_ledger()[0] as $m) {
        $source = $sources[$m['type']] ?? null;
        if ($source !== null && $m['rate'] > 0) {
            $from = $currency[$m['doc']][$m['docId']] ?? '';
            $bought[$source][$m['itemId']] ??= [0.0, 0.0];
            $bought[$source][$m['itemId']][0] += $m['qty'];
            $bought[$source][$m['itemId']][1] += $m['qty'] * $m['rate'] * ($from !== '' ? sb_rate(strtoupper($from), $base) : 1.0);
        }
    }
    $average = static fn (array $sum): float => $sum[1] / $sum[0];
    // + keeps the first one found: the GRN's, the item's (by opening stock, else as set on it), then the others.
    return array_map($average, $bought['grn']) + array_map($average, $bought['item']) + $costs + array_map($average, $bought['other']);
}

/* { generatedAt, sales: [{ key, channel, ref, date, customer, salesman, partInvoiced, lines: [{ code, name, unit, qty, free, value, unitCost }] }] }, newest first.
   partInvoiced: a delivery note with some of its goods on a tax invoice already; its lines are the rest. */
function margin_report(): array
{
    $costs = margin_costs();
    $base = company_base_currency();
    $uninvoiced = margin_uninvoiced();
    $sales = [];
    $partInvoiced = [];
    foreach (MARGIN_SALES as $channel => [$docs, $lines, $owner, $date, $code, $customer]) {
        foreach (stk_rows("SELECT d.id, l.id AS line_id, d.$code AS ref, d.$date AS sale_date, d.salesman, $customer AS customer, d.subtotal,
                                  d.discount_amount AS doc_discount, d.vat_mode, d.currency, l.item_id, l.quantity, l.price, l.discount_amount, l.vat_rate, l.foc, l.unit,
                                  COALESCE(i.item_code, l.item_code) AS item_code, COALESCE(i.item_name, l.item_name) AS item_name
                           FROM $lines l JOIN $docs d ON d.id = l.$owner
                           LEFT JOIN customers c ON c.id = d.customer_id LEFT JOIN items i ON i.id = l.item_id
                           WHERE l.quantity > 0 ORDER BY d.id, l.sort_order, l.id") as $r) {
            $key = "$channel-{$r['id']}";
            $qty = $channel === 'delivery' ? $uninvoiced[(int) $r['line_id']] ?? 0.0 : (float) $r['quantity'];
            if ($qty < (float) $r['quantity']) {
                $partInvoiced[$key] = true;
            }
            if ($qty <= 0) {
                continue;
            }
            $value = stock_sale_value($r) * $qty / (float) $r['quantity'];
            $sales[$key] ??= ['key' => $key, 'id' => (int) $r['id'], 'channel' => $channel, 'ref' => $r['ref'], 'date' => $r['sale_date'],
                'customer' => (string) $r['customer'], 'salesman' => (string) $r['salesman'], 'partInvoiced' => false, 'lines' => []];
            $sales[$key]['lines'][] = ['code' => (string) $r['item_code'], 'name' => stk_plain_name($r['item_name']), 'unit' => (string) $r['unit'],
                'qty' => $qty, 'free' => (int) $r['foc'] === 1, 'value' => round($value * sb_rate(strtoupper((string) $r['currency'] ?: $base), $base), 6),
                'unitCost' => $r['item_id'] !== null && isset($costs[(int) $r['item_id']]) ? round($costs[(int) $r['item_id']], 6) : null];
        }
    }
    foreach (array_intersect_key($partInvoiced, $sales) as $key => $yes) {
        $sales[$key]['partInvoiced'] = $yes;
    }
    $sales = array_values($sales);
    usort($sales, static fn ($a, $b) => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);
    return ['generatedAt' => date('c'), 'sales' => $sales];
}
