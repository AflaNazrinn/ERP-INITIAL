<?php
declare(strict_types=1);

require_once __DIR__ . '/purchase_book.php';

/*
 * The stock ledger: every movement of stock, worked out from the documents (there is no separate stock table).
 * One row per item line, in (+) or out (−) of a stock point:
 *
 *   Opening Stock               the opening stock on the Item page's sourcing lines (older items: the item's total)
 *   Stock In (GRN)              a GRN's accepted quantity, at the GRN's stock point
 *   Transfer Out / Transfer In  a GRN line's stock transfers, and Stock Transfers (Supply Management)
 *   Stock In (Purchase)         a Purchase Entry with no GRN (goods taken in on the bill itself)
 *   Stock Out (Delivery Note)   a delivery note line, from its stock point (else the note's)
 *   Stock Out (POS)             a POS invoice line, from the counter's stock point (else the item's)
 *   Stock Out (Souq)            a souq invoice line, from the invoice's stock point (else the item's)
 *   Stock Out (Purchase Return) goods sent back to the supplier (stock_supplier_returns() says which were in stock)
 *   Stock Out (Replacement)     a sales replacement's goods given to the buyer
 *   Stock In (Replacement)      a purchase replacement's goods received from the supplier
 *   Adjustment (+) / (−)        a stock adjustment's counted difference
 *   Damage Restock              damaged goods moved back to stock (Damaged Stock › Move to Stock)
 *
 * Sales returns never change the stock on hand, purchase returns take it out: every returned line is also listed as damaged stock
 * (the Stock Ledger's Damaged Stock, Sales Return / Purchase Return). So are a sales replacement's returned goods
 * collected from the buyer and a purchase replacement's returned goods held at the stock point.
 * Move to Stock (damage_restocks) takes a quantity off a damaged line and adds it to the stock on hand: the damaged
 * line keeps its original quantity (origQty) and shows what is still damaged (qty); a line with nothing left is gone.
 *
 * A line with no stock point of its own (a tax invoice, a purchase entry) uses the item's stock point: its first
 * sourcing line's, else the item's.
 */

/* Each table's source runs on its own: a company database without a newer table (its migration not run yet)
   simply has no rows from it. */
function stk_rows(string $sql, array $params = []): array
{
    try {
        return query($sql, $params)->fetchAll();
    } catch (PDOException) {
        return [];
    }
}

/*
 * [movements, damaged]. $except: ['adjustment' => id, 'transfer' => id] leaves that document out (the document
 * being edited, so its own figures are not counted twice).
 */
function stock_ledger(array $except = []): array
{
    $moves = [];
    $damaged = [];
    $defaultPoint = stock_default_points();
    $add = static function (array $m) use (&$moves): void {
        if ($m['itemId'] === null || (float) $m['qty'] <= 0) {
            return;
        }
        $m['itemId'] = (int) $m['itemId'];
        $m['warehouseId'] = $m['warehouseId'] === null ? null : (int) $m['warehouseId'];
        $m['qty'] = (float) $m['qty'];
        $m['rate'] = (float) ($m['rate'] ?? 0);
        $moves[] = $m + ['party' => '', 'remarks' => '', 'by' => ''];
    };
    $point = static fn ($itemId, $warehouseId) => $warehouseId !== null ? (int) $warehouseId : ($defaultPoint[(int) $itemId] ?? null);

    // Opening stock.
    foreach (stk_rows('SELECT ib.item_id, ib.warehouse_id, ib.opening_stock, ib.price_per_unit, i.item_code, i.buying_rate, DATE(i.created_at) AS d,
                              s.supplier_name
                       FROM item_brands ib JOIN items i ON i.id = ib.item_id LEFT JOIN suppliers s ON s.id = ib.supplier_id
                       WHERE ib.opening_stock IS NOT NULL') as $r) {
        $add(['date' => $r['d'], 'ref' => $r['item_code'], 'doc' => 'opening', 'docId' => 0, 'type' => 'Opening Stock', 'dir' => 'in',
            'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['opening_stock'],
            'rate' => (float) $r['price_per_unit'] ?: (float) $r['buying_rate'], 'remarks' => 'Opening stock',
            'supplier' => (string) $r['supplier_name']]);          // whose cost it is
    }
    foreach (stk_rows("SELECT i.id AS item_id, i.item_code, i.buying_rate, NULLIF(i.available_stock, '') AS qty, DATE(i.created_at) AS d FROM items i
                       WHERE NOT EXISTS (SELECT 1 FROM item_brands ib WHERE ib.item_id = i.id AND ib.opening_stock IS NOT NULL)") as $r) {
        if ($r['qty'] !== null && is_numeric($r['qty'])) {
            $add(['date' => $r['d'], 'ref' => $r['item_code'], 'doc' => 'opening', 'docId' => 0, 'type' => 'Opening Stock', 'dir' => 'in',
                'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], null), 'qty' => $r['qty'], 'rate' => $r['buying_rate'],
                'remarks' => 'Opening stock']);
        }
    }

    // GRNs and their stock transfers.
    foreach (stk_rows('SELECT g.id, g.grn_code, g.grn_date, g.warehouse_id, COALESCE(po.po_code, g.po_number) AS po, s.supplier_name,
                              gi.item_id, gi.accepted_qty, gi.unit_cost, gi.transfers
                       FROM grn_items gi JOIN grns g ON g.id = gi.grn_id
                       LEFT JOIN purchase_orders po ON po.id = g.purchase_order_id LEFT JOIN suppliers s ON s.id = g.supplier_id
                       ORDER BY g.grn_date, g.id, gi.sort_order') as $r) {
        $at = $point($r['item_id'], $r['warehouse_id']);
        $add(['date' => $r['grn_date'], 'ref' => $r['grn_code'], 'doc' => 'grn', 'docId' => (int) $r['id'], 'type' => 'Stock In (GRN)', 'dir' => 'in',
            'itemId' => $r['item_id'], 'warehouseId' => $at, 'qty' => $r['accepted_qty'], 'rate' => $r['unit_cost'], 'party' => (string) $r['supplier_name'],
            'remarks' => 'Stock in via GRN' . ($r['po'] ? ' against ' . $r['po'] : '')]);
        foreach (grn_find_transfers($r['transfers'] ?? null) as $t) {
            $add(['date' => $r['grn_date'], 'ref' => $r['grn_code'], 'doc' => 'grn', 'docId' => (int) $r['id'], 'type' => 'Transfer Out', 'dir' => 'out',
                'itemId' => $r['item_id'], 'warehouseId' => $at, 'qty' => $t['quantity'], 'rate' => $r['unit_cost'],
                'party' => 'To ' . $t['warehouseName'], 'remarks' => 'Stock transfer on receipt']);
            $add(['date' => $r['grn_date'], 'ref' => $r['grn_code'], 'doc' => 'grn', 'docId' => (int) $r['id'], 'type' => 'Transfer In', 'dir' => 'in',
                'itemId' => $r['item_id'], 'warehouseId' => $t['warehouseId'], 'qty' => $t['quantity'], 'rate' => $r['unit_cost'],
                'party' => 'From GRN ' . $r['grn_code'], 'remarks' => 'Stock transfer on receipt']);
        }
    }

    // Purchase entries without a GRN.
    foreach (stk_rows('SELECT p.id, p.pe_code, p.pe_date, s.supplier_name, pi.item_id, pi.quantity, pi.price
                       FROM purchase_entry_items pi JOIN purchase_entries p ON p.id = pi.purchase_entry_id
                       LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE p.grn_id IS NULL') as $r) {
        $add(['date' => $r['pe_date'], 'ref' => $r['pe_code'], 'doc' => 'pe', 'docId' => (int) $r['id'], 'type' => 'Stock In (Purchase)', 'dir' => 'in',
            'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], null), 'qty' => $r['quantity'], 'rate' => $r['price'],
            'party' => (string) $r['supplier_name'], 'remarks' => 'Purchased']);
    }

    // Delivery notes take the stock out. Tax invoices and sales entries are the billing only: they never move stock.
    foreach (stk_rows('SELECT d.id, d.dn_code, d.dn_date, d.salesman, c.customer_name, di.item_id, di.quantity, di.price,
                              COALESCE(di.warehouse_id, d.warehouse_id) AS warehouse_id
                       FROM delivery_note_items di JOIN delivery_notes d ON d.id = di.delivery_note_id
                       LEFT JOIN customers c ON c.id = d.customer_id') as $r) {
        $add(['date' => $r['dn_date'], 'ref' => $r['dn_code'], 'doc' => 'dn', 'docId' => (int) $r['id'], 'type' => 'Stock Out (Delivery Note)', 'dir' => 'out',
            'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'],
            'party' => (string) $r['customer_name'], 'remarks' => 'Stock out via delivery note', 'by' => (string) $r['salesman']]);
    }
    // POS and Souq invoices: from the invoice's stock point, else the item's own.
    foreach (stk_rows('SELECT p.id, p.pos_code, p.pos_date, p.salesman, p.warehouse_id, COALESCE(c.customer_name, p.customer_name) AS customer_name,
                              pi.item_id, pi.quantity, pi.price
                       FROM pos_invoice_items pi JOIN pos_invoices p ON p.id = pi.pos_invoice_id
                       LEFT JOIN customers c ON c.id = p.customer_id') as $r) {
        $add(['date' => $r['pos_date'], 'ref' => $r['pos_code'], 'doc' => 'pos', 'docId' => (int) $r['id'], 'type' => 'Stock Out (POS)', 'dir' => 'out',
            'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'],
            'party' => (string) $r['customer_name'], 'remarks' => 'Sold at the counter', 'by' => (string) $r['salesman']]);
    }
    foreach (stk_rows('SELECT s.id, s.souq_code, s.souq_date, s.salesman, s.warehouse_id, c.customer_name, si.item_id, si.quantity, si.price
                       FROM souq_invoice_items si JOIN souq_invoices s ON s.id = si.souq_invoice_id
                       LEFT JOIN customers c ON c.id = s.customer_id') as $r) {
        $add(['date' => $r['souq_date'], 'ref' => $r['souq_code'], 'doc' => 'souq', 'docId' => (int) $r['id'], 'type' => 'Stock Out (Souq)', 'dir' => 'out',
            'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'],
            'party' => (string) $r['customer_name'], 'remarks' => 'Souq sale', 'by' => (string) $r['salesman']]);
    }

    // Sales returns: damaged stock only (the stock on hand does not change).
    foreach (stk_rows('SELECT r.id, r.sr_code, r.sr_date, r.warehouse_id, r.return_reason, c.customer_name, ri.item_id, ri.quantity, ri.price, ri.item_condition
                       FROM sales_return_items ri JOIN sales_returns r ON r.id = ri.sales_return_id LEFT JOIN customers c ON c.id = r.customer_id') as $r) {
        $damaged[] = ['date' => $r['sr_date'], 'ref' => $r['sr_code'], 'doc' => 'sr', 'docId' => (int) $r['id'], 'itemId' => $r['item_id'],
            'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'], 'party' => (string) $r['customer_name'],
            'source' => 'Sales Return', 'side' => 'sales', 'condition' => $r['item_condition'],
            'remarks' => $r['return_reason'] ?: $r['item_condition'], 'by' => ''];
    }
    // Purchase returns: out of stock (what of it was in stock), and listed as damaged stock.
    $supplierReturns = stock_supplier_returns();
    foreach ($supplierReturns['lines'] as $r) {
        $add(['date' => $r['prt_date'], 'ref' => $r['prt_code'], 'doc' => 'prt', 'docId' => (int) $r['id'], 'type' => 'Stock Out (Purchase Return)',
            'dir' => 'out', 'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['out'], 'rate' => $r['price'],
            'party' => (string) $r['supplier_name'], 'by' => (string) $r['created_by'],
            'remarks' => 'Returned to the supplier' . ($r['return_reason'] ? ' · ' . $r['return_reason'] : '')
                . ($r['rejected'] > 0 ? ' · ' . stock_qty_text($r['rejected']) . ' more rejected on the GRN (never in stock)' : '')]);
        $damaged[] = ['date' => $r['prt_date'], 'ref' => $r['prt_code'], 'doc' => 'prt', 'docId' => (int) $r['id'], 'itemId' => $r['item_id'],
            'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'], 'party' => (string) $r['supplier_name'],
            'source' => 'Purchase Return', 'side' => 'purchase', 'condition' => $r['item_condition'],
            'remarks' => $r['return_reason'] ?: $r['item_condition'], 'by' => (string) $r['created_by']];
    }

    // Sales replacements: the replacement goes out; returned goods collected from the buyer are damaged stock
    // (unused ones go back into stock).
    foreach (stk_rows('SELECT r.id, r.srp_code, r.srp_date, r.warehouse_id, r.returned_goods, c.customer_name, ri.item_id, ri.replacement_item_id,
                              ri.quantity, ri.price, ri.old_price, ri.item_condition
                       FROM sales_replacement_items ri JOIN sales_replacements r ON r.id = ri.sales_replacement_id LEFT JOIN customers c ON c.id = r.customer_id') as $r) {
        $out = $r['replacement_item_id'] ?? $r['item_id'];
        $add(['date' => $r['srp_date'], 'ref' => $r['srp_code'], 'doc' => 'srp', 'docId' => (int) $r['id'], 'type' => 'Stock Out (Replacement)', 'dir' => 'out',
            'itemId' => $out, 'warehouseId' => $point($out, $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'],
            'party' => (string) $r['customer_name'], 'remarks' => 'Replacement given to the buyer']);
        if ($r['returned_goods'] === 'Collected from Buyer') {
            $row = ['date' => $r['srp_date'], 'ref' => $r['srp_code'], 'doc' => 'srp', 'docId' => (int) $r['id'], 'itemId' => $r['item_id'],
                'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['old_price'],
                'party' => (string) $r['customer_name'], 'remarks' => 'Returned goods collected · ' . $r['item_condition']];
            if ($r['item_condition'] === 'Unused') {
                $add($row + ['type' => 'Stock In (Replacement Return)', 'dir' => 'in']);
            } else {
                $damaged[] = $row + ['source' => 'Sales Replacement', 'side' => 'sales', 'condition' => $r['item_condition'], 'by' => ''];
            }
        }
    }

    // Purchase replacements: the replacement comes in; the returned goods leave stock (held at the stock point:
    // damaged stock), but for those a purchase return settled by Replacement has sent back already.
    $sentBack = $supplierReturns['toReplace'];
    foreach (stk_rows('SELECT r.id, r.prp_code, r.prp_date, r.warehouse_id, r.returned_goods, r.created_by, r.grn_id, r.purchase_order_id, s.supplier_name, ri.item_id,
                              ri.replacement_item_id, ri.quantity, ri.price, ri.old_price, ri.item_condition
                       FROM purchase_replacement_items ri JOIN purchase_replacements r ON r.id = ri.purchase_replacement_id
                       LEFT JOIN suppliers s ON s.id = r.supplier_id') as $r) {
        $in = $r['replacement_item_id'] ?? $r['item_id'];
        $add(['date' => $r['prp_date'], 'ref' => $r['prp_code'], 'doc' => 'prp', 'docId' => (int) $r['id'], 'type' => 'Stock In (Replacement)', 'dir' => 'in',
            'itemId' => $in, 'warehouseId' => $point($in, $r['warehouse_id']), 'qty' => $r['quantity'], 'rate' => $r['price'],
            'party' => (string) $r['supplier_name'], 'remarks' => 'Replacement received from the supplier', 'by' => (string) $r['created_by']]);
        $at = $point($r['item_id'], $r['warehouse_id']);
        $source = stock_purchase_source($r['grn_id'], $r['purchase_order_id'], $supplierReturns['grnOrder']);
        $already = $source === null ? 0.0 : min((float) $r['quantity'], $sentBack[$source][(int) $r['item_id']] ?? 0.0);
        if ($already > 0) {
            $sentBack[$source][(int) $r['item_id']] -= $already;
        }
        $add(['date' => $r['prp_date'], 'ref' => $r['prp_code'], 'doc' => 'prp', 'docId' => (int) $r['id'], 'type' => 'Stock Out (Replacement Return)', 'dir' => 'out',
            'itemId' => $r['item_id'], 'warehouseId' => $at, 'qty' => (float) $r['quantity'] - $already, 'rate' => $r['old_price'], 'party' => (string) $r['supplier_name'],
            'remarks' => 'Returned goods · ' . $r['returned_goods'] . ' · ' . $r['item_condition'], 'by' => (string) $r['created_by']]);
        if ($r['returned_goods'] === 'Held at Stock Point') {
            $damaged[] = ['date' => $r['prp_date'], 'ref' => $r['prp_code'], 'doc' => 'prp', 'docId' => (int) $r['id'], 'itemId' => $r['item_id'],
                'warehouseId' => $at, 'qty' => $r['quantity'], 'rate' => $r['old_price'], 'party' => (string) $r['supplier_name'],
                'remarks' => 'Returned goods held at the stock point', 'source' => 'Purchase Replacement', 'side' => 'purchase',
                'condition' => $r['item_condition'], 'by' => (string) $r['created_by']];
        }
    }

    // Stock transfers.
    foreach (stk_rows('SELECT t.id, t.st_code, t.st_date, t.transfer_reason, t.from_warehouse_id, t.to_warehouse_id, fw.warehouse_name AS from_name,
                              tw.warehouse_name AS to_name, ti.item_id, ti.quantity, ti.unit_cost
                       FROM stock_transfer_items ti JOIN stock_transfers t ON t.id = ti.stock_transfer_id
                       LEFT JOIN warehouses fw ON fw.id = t.from_warehouse_id LEFT JOIN warehouses tw ON tw.id = t.to_warehouse_id
                       WHERE t.id <> ?', [(int) ($except['transfer'] ?? 0)]) as $r) {
        $note = $r['transfer_reason'] ?: 'Stock transfer';
        $add(['date' => $r['st_date'], 'ref' => $r['st_code'], 'doc' => 'st', 'docId' => (int) $r['id'], 'type' => 'Transfer Out', 'dir' => 'out',
            'itemId' => $r['item_id'], 'warehouseId' => $r['from_warehouse_id'], 'qty' => $r['quantity'], 'rate' => $r['unit_cost'],
            'party' => 'To ' . $r['to_name'], 'remarks' => $note]);
        $add(['date' => $r['st_date'], 'ref' => $r['st_code'], 'doc' => 'st', 'docId' => (int) $r['id'], 'type' => 'Transfer In', 'dir' => 'in',
            'itemId' => $r['item_id'], 'warehouseId' => $r['to_warehouse_id'], 'qty' => $r['quantity'], 'rate' => $r['unit_cost'],
            'party' => 'From ' . $r['from_name'], 'remarks' => $note]);
    }

    // Stock adjustments.
    foreach (stk_rows("SELECT a.id, a.sa_code, a.sa_date, a.warehouse_id, a.reason, a.requested_by, ai.item_id, ai.quantity - ai.system_qty AS diff,
                              ai.unit_cost, ai.line_reason
                       FROM stock_adjustment_items ai JOIN stock_adjustments a ON a.id = ai.stock_adjustment_id
                       WHERE a.id <> ?", [(int) ($except['adjustment'] ?? 0)]) as $r) {
        $diff = (float) $r['diff'];
        $add(['date' => $r['sa_date'], 'ref' => $r['sa_code'], 'doc' => 'sa', 'docId' => (int) $r['id'],
            'type' => $diff >= 0 ? 'Adjustment (+)' : 'Adjustment (−)', 'dir' => $diff >= 0 ? 'in' : 'out',
            'itemId' => $r['item_id'], 'warehouseId' => $r['warehouse_id'], 'qty' => abs($diff), 'rate' => $r['unit_cost'],
            'party' => $r['line_reason'] ?: $r['reason'], 'remarks' => $r['line_reason'] ?: ($r['reason'] ?: 'Stock adjustment'), 'by' => (string) $r['requested_by']]);
    }

    // Damaged goods moved back to stock: a Damage Restock in, and off the damaged line(s) of that return.
    $restocked = [];
    foreach (stk_rows('SELECT d.id, d.restock_date, d.source_doc, d.source_id, d.source_ref, d.item_id, d.warehouse_id, d.quantity, d.rate,
                              d.description, d.created_by
                       FROM damage_restocks d ORDER BY d.restock_date, d.id') as $r) {
        $key = $r['source_doc'] . ':' . $r['source_id'] . ':' . $r['item_id'];
        $restocked[$key] = ($restocked[$key] ?? 0.0) + (float) $r['quantity'];
        $add(['date' => $r['restock_date'], 'ref' => $r['source_ref'], 'doc' => 'restock', 'docId' => (int) $r['id'], 'type' => 'Damage Restock',
            'dir' => 'in', 'itemId' => $r['item_id'], 'warehouseId' => $point($r['item_id'], $r['warehouse_id']), 'qty' => $r['quantity'],
            'rate' => $r['rate'], 'party' => 'From Damaged Stock (' . $r['source_ref'] . ')',
            'side' => in_array($r['source_doc'], ['sr', 'srp'], true) ? 'sales' : 'purchase',
            'remarks' => 'Stock adjustment – moved from Damaged Stock' . ($r['description'] !== '' ? ': ' . $r['description'] : ''),
            'by' => (string) $r['created_by']]);
    }
    $left = [];
    foreach ($damaged as $d) {
        $d['itemId'] = (int) $d['itemId'];
        $d['warehouseId'] = $d['warehouseId'] === null ? null : (int) $d['warehouseId'];
        $d['origQty'] = (float) $d['qty'];
        $d['rate'] = (float) $d['rate'];
        $key = $d['doc'] . ':' . $d['docId'] . ':' . $d['itemId'];
        $off = min($restocked[$key] ?? 0.0, $d['origQty']);
        $restocked[$key] = ($restocked[$key] ?? 0.0) - $off;
        $d['qty'] = round($d['origQty'] - $off, 3);
        $d['key'] = $key;
        if ($d['qty'] > 0) {
            $left[] = $d;
        }
    }
    $damaged = $left;

    usort($moves, static fn ($a, $b) => [$a['date'], $a['dir'] === 'in' ? 0 : 1] <=> [$b['date'], $b['dir'] === 'in' ? 0 : 1]);
    return [$moves, $damaged];
}

/* The purchase goods came in on, the same for a GRN and its purchase order: "po:3", else "grn:6"; null for none. */
function stock_purchase_source(mixed $grnId, mixed $orderId, array $grnOrder): ?string
{
    $orderId ??= $grnId === null ? null : ($grnOrder[(int) $grnId] ?? null);
    return $orderId !== null ? 'po:' . (int) $orderId : ($grnId !== null ? 'grn:' . (int) $grnId : null);
}

/*
 * The purchase returns' lines and what each takes out of stock ('out'). Not taken out, as it was never in stock:
 *   - a return of goods a customer sent back (reason Sales Return): a sales return never puts them back in stock;
 *   - goods rejected on the GRN it returns (or on the GRNs of its purchase order): only accepted goods come into
 *     stock. The rejected ones go back first, whichever return is the earlier ('rejected').
 * 'toReplace': [purchase => [itemId => quantity]] sent back on returns settled by Replacement, which a purchase
 * replacement for the same purchase does not take out again. 'rejects': [grnId => [itemId => quantity]] rejected and
 * not returned yet. $except leaves one return out (the one being edited).
 */
function stock_supplier_returns(?int $except = null): array
{
    $grnOrder = [];
    $orderGrns = [];
    foreach (stk_rows('SELECT id, purchase_order_id FROM grns ORDER BY id') as $g) {
        $grnOrder[(int) $g['id']] = $g['purchase_order_id'] === null ? null : (int) $g['purchase_order_id'];
        if ($g['purchase_order_id'] !== null) {
            $orderGrns[(int) $g['purchase_order_id']][] = (int) $g['id'];
        }
    }
    $rejects = [];
    foreach (stk_rows('SELECT grn_id, item_id, SUM(rejected_qty) AS qty FROM grn_items
                       WHERE item_id IS NOT NULL AND rejected_qty > 0 GROUP BY grn_id, item_id') as $g) {
        $rejects[(int) $g['grn_id']][(int) $g['item_id']] = (float) $g['qty'];
    }
    $lines = [];
    $toReplace = [];
    foreach (stk_rows('SELECT r.id, r.prt_code, r.prt_date, r.warehouse_id, r.return_reason, r.settlement_mode, r.grn_id, r.purchase_order_id,
                              r.sales_return_id, r.created_by, s.supplier_name, ri.item_id, ri.quantity, ri.price, ri.item_condition
                       FROM purchase_return_items ri JOIN purchase_returns r ON r.id = ri.purchase_return_id
                       LEFT JOIN suppliers s ON s.id = r.supplier_id WHERE r.id <> ? ORDER BY r.id, ri.sort_order', [$except ?? 0]) as $r) {
        $r['out'] = 0.0;
        $r['rejected'] = 0.0;
        if ($r['item_id'] !== null && $r['sales_return_id'] === null && $r['return_reason'] !== 'Sales Return') {
            $item = (int) $r['item_id'];
            $r['out'] = (float) $r['quantity'];
            $grns = $r['grn_id'] !== null ? [(int) $r['grn_id']] : ($orderGrns[(int) $r['purchase_order_id']] ?? []);
            foreach ($grns as $grn) {
                $part = min($r['out'], $rejects[$grn][$item] ?? 0.0);
                if ($part > 0) {
                    $rejects[$grn][$item] -= $part;
                    $r['rejected'] += $part;
                    $r['out'] = round($r['out'] - $part, 3);
                }
            }
            $source = stock_purchase_source($r['grn_id'], $r['purchase_order_id'], $grnOrder);
            if ($r['settlement_mode'] === 'Replacement' && $source !== null) {
                $toReplace[$source][$item] = ($toReplace[$source][$item] ?? 0.0) + (float) $r['quantity'];
            }
        }
        $lines[] = $r;
    }
    return ['lines' => $lines, 'toReplace' => $toReplace, 'rejects' => $rejects, 'grnOrder' => $grnOrder, 'orderGrns' => $orderGrns];
}

/* [itemId => warehouseId|null]: the stock point a line with none of its own uses (the item's first sourcing line's,
   else the item's). */
function stock_default_points(): array
{
    $points = [];
    foreach (stk_rows('SELECT i.id, COALESCE((SELECT ib.warehouse_id FROM item_brands ib WHERE ib.item_id = i.id AND ib.warehouse_id IS NOT NULL
                       ORDER BY ib.sort_order, ib.id LIMIT 1), i.warehouse_id) AS warehouse_id FROM items i') as $r) {
        $points[(int) $r['id']] = $r['warehouse_id'] === null ? null : (int) $r['warehouse_id'];
    }
    return $points;
}

/* [warehouseId|0 => [itemId => quantity]]: stock on hand per stock point (0: lines with no stock point).
   $except['doc'] / ['docId'] (e.g. 'dn', 12) also leaves out that document's own movements (the one being edited). */
function stock_on_hand_matrix(array $except = []): array
{
    [$moves] = stock_ledger($except);
    $out = [];
    foreach ($moves as $m) {
        if (isset($except['doc'], $except['docId']) && $m['doc'] === $except['doc'] && (int) $m['docId'] === (int) $except['docId']) {
            continue;
        }
        $w = $m['warehouseId'] ?? 0;
        $out[$w][$m['itemId']] = ($out[$w][$m['itemId']] ?? 0.0) + ($m['dir'] === 'in' ? $m['qty'] : -$m['qty']);
    }
    return $out;
}

/*
 * Stock never goes below zero. Every save or delete that moves stock runs through stock_safe_transaction(): the
 * stock on hand per stock point is worked out before, the change is made, and before it is committed the stock is
 * worked out again. An item that the change takes below zero at a stock point (and lower than it was, so stock that
 * was already short may still receive goods, and a document that does not touch it still saves) undoes the whole
 * change, with a message naming the item, the stock point and how much is there.
 */
function stock_safe_transaction(callable $work): mixed
{
    if (stock_checks_deferred()) {
        return transaction($work);              // a bulk delete checks the stock once, for the whole batch
    }
    $before = stock_on_hand_matrix();
    return transaction(static function () use ($work, $before) {
        $result = $work();
        $after = stock_on_hand_matrix();
        stock_check_not_negative($before, $after);
        stock_check_capacity($before, $after);
        return $result;
    });
}

/* [warehouseId => total quantity held]: every item's stock on hand at the stock point added up (an item short there
   counts as 0, not against the others). */
function stock_point_totals(array $matrix): array
{
    $out = [];
    foreach ($matrix as $warehouseId => $items) {
        $out[(int) $warehouseId] = array_sum(array_map(static fn ($q) => max(0.0, (float) $q), $items));
    }
    return $out;
}

function stock_qty_text(float $n): string
{
    return rtrim(rtrim(number_format($n, 3, '.', ','), '0'), '.');
}

/*
 * A stock point never holds more than its Total Storage Capacity (all its items' quantities added up). A change that
 * takes a stock point past it (and higher than it was, so a point already over may still send goods out) undoes the
 * whole change, naming the stock point, its capacity and how much room is left.
 */
function stock_check_capacity(array $before, array $after): void
{
    $was = stock_point_totals($before);
    $over = [];
    foreach (stock_point_totals($after) as $warehouseId => $held) {
        if ($warehouseId === 0 || $held <= ($was[$warehouseId] ?? 0.0) + 0.0005) {
            continue;
        }
        $point = stk_rows('SELECT warehouse_name, capacity FROM warehouses WHERE id = ?', [$warehouseId])[0] ?? null;
        if ($point === null || $point['capacity'] === null || $held <= (float) $point['capacity'] + 0.0005) {
            continue;
        }
        $capacity = (float) $point['capacity'];
        $room = max(0.0, $capacity - ($was[$warehouseId] ?? 0.0));
        $over[] = "{$point['warehouse_name']} can hold " . stock_qty_text($capacity) . ' in total and has room for only '
            . stock_qty_text($room) . ' more (this would bring it to ' . stock_qty_text($held) . ')';
    }
    if (!$over) {
        return;
    }
    $message = 'Stock point full: ' . implode('; ', $over) . '. Lower the quantity, use another stock point, or raise its Total Storage Capacity.';
    throw new ValidationError(['stock' => $message], $message);
}

function stock_check_not_negative(array $before, array $after): void
{
    $short = [];
    foreach ($after as $warehouseId => $items) {
        foreach ($items as $itemId => $qty) {
            $was = $before[$warehouseId][$itemId] ?? 0.0;
            if ($qty < -0.0005 && $qty < $was - 0.0005) {
                $short[] = [(int) $warehouseId, (int) $itemId, max(0.0, $was), $qty];
            }
        }
    }
    if (!$short) {
        return;
    }
    $fmt = static fn (float $n) => rtrim(rtrim(number_format($n, 3, '.', ','), '0'), '.');
    $lines = [];
    foreach (array_slice($short, 0, 3) as [$warehouseId, $itemId, $had, $left]) {
        $item = stk_rows('SELECT i.item_code, i.item_name, u.uom_name FROM items i LEFT JOIN uoms u ON u.id = i.uom_id WHERE i.id = ?', [$itemId])[0] ?? null;
        $point = $warehouseId ? (stk_rows('SELECT warehouse_name FROM warehouses WHERE id = ?', [$warehouseId])[0]['warehouse_name'] ?? '') : '';
        $name = $item ? trim(stk_plain_name($item['item_name']) . ' (' . $item['item_code'] . ')') : "Item #$itemId";
        $unit = $item && $item['uom_name'] ? ' ' . $item['uom_name'] : '';
        $where = $point !== '' ? "at $point" : 'with no stock point';
        $lines[] = "$name $where has only {$fmt($had)}$unit in stock (this would leave {$fmt($left)}$unit)";
    }
    $more = count($short) > 3 ? ' … and ' . (count($short) - 3) . ' more.' : '.';
    $message = 'Not enough stock: ' . implode('; ', $lines) . $more
        . ' Receive the goods first (GRN / Purchase Entry) or move them here with a Stock Transfer, or lower the quantity.'
        . ' A document whose goods have already gone out cannot be deleted or reduced.';
    throw new ValidationError(['stock' => $message], $message);
}

/*
 * What each item was sold for, from the three kinds of invoice: shop (POS invoices), souq (Souq invoices) and
 * corporate (tax invoices: billing only, so they are not in the ledger). One row per
 * invoice line of an Item master item. Its value is before VAT, after the line's discount and its share of the
 * invoice's (as pb_totals()), in the company's base currency: every invoice is priced in it, whatever the customer's
 * currency. Free lines are left out. Quotations, orders, proforma invoices, delivery notes and sales entries are not sales prices here.
 */
const STK_SALES = [
    'shop' => ['pos_invoices', 'pos_invoice_items', 'pos_invoice_id', 'pos_date'],
    'souq' => ['souq_invoices', 'souq_invoice_items', 'souq_invoice_id', 'souq_date'],
    'corporate' => ['tax_invoices', 'tax_invoice_items', 'tax_invoice_id', 'ti_date'],
];
/* An invoice line's value before VAT, after its discount and its share of the invoice's; a free line's is 0. */
function stock_sale_value(array $r): float
{
    if ((int) $r['foc'] === 1) {
        return 0.0;
    }
    $subtotal = (float) $r['subtotal'];
    $value = max(0.0, (float) $r['quantity'] * (float) $r['price'] - (float) $r['discount_amount']);
    if ($subtotal > 0) {
        $value -= min((float) $r['doc_discount'], $subtotal) * $value / $subtotal;
    }
    return $r['vat_mode'] === 'include' ? $value * 100 / (100 + (float) $r['vat_rate']) : $value;
}

function stock_sales(): array
{
    $sales = [];
    foreach (STK_SALES as $channel => [$docs, $lines, $owner, $date]) {
        foreach (stk_rows("SELECT d.id, d.$date AS sale_date, d.subtotal, d.discount_amount AS doc_discount, d.vat_mode,
                                  l.item_id, l.quantity, l.price, l.discount_amount, l.vat_rate, l.foc
                           FROM $lines l JOIN $docs d ON d.id = l.$owner
                           WHERE l.item_id IS NOT NULL AND l.foc = 0 AND l.quantity > 0") as $r) {
            $value = stock_sale_value($r);
            if ($value > 0) {
                $sales[] = ['channel' => $channel, 'date' => $r['sale_date'], 'docId' => (int) $r['id'],
                    'itemId' => (int) $r['item_id'], 'qty' => (float) $r['quantity'], 'value' => round($value, 6)];
            }
        }
    }
    return $sales;
}

/* An item name as plain text: HTML saved in it (tags such as <b> or <br>, and codes such as &amp;) taken out, so the
 * reports show the words only. A name without any is returned as it is. */
function stk_plain_name(?string $name): string
{
    $name = (string) $name;
    if (!preg_match('/<[a-z\/!]|&(#?[a-z0-9]+);/i', $name)) {
        return $name;
    }
    $name = preg_replace('/<\s*(br|\/p|\/div|\/li)\b[^>]*>/i', ' ', $name);
    $name = html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $name)));
}

/* The Stock Report's data: the ledger, the damaged stock, the sales prices, and the items and stock points it names. */
function stock_report(): array
{
    [$moves, $damaged] = stock_ledger();
    $items = [];
    foreach (stk_rows('SELECT i.id, i.item_code, i.item_name, i.buying_rate, i.selling_price, i.min_stock_level, u.uom_name AS unit,
                              COALESCE(NULLIF(i.brand_name, \'\'), b.brand_name, (SELECT ib.brand_name FROM item_brands ib
                                       WHERE ib.item_id = i.id AND ib.brand_name <> \'\' ORDER BY ib.sort_order, ib.id LIMIT 1), \'\') AS brand
                       FROM items i LEFT JOIN uoms u ON u.id = i.uom_id LEFT JOIN brands b ON b.id = i.brand_id') as $r) {
        $items[(int) $r['id']] = ['code' => $r['item_code'], 'name' => stk_plain_name($r['item_name']), 'brand' => (string) $r['brand'], 'unit' => (string) $r['unit'],
            'buyingRate' => (float) $r['buying_rate'], 'sellingPrice' => (float) $r['selling_price'],
            'minStock' => $r['min_stock_level'] === null || $r['min_stock_level'] === '' ? null : (float) $r['min_stock_level'],
            'costs' => []];
    }
    // The buying costs set on the item: one per stock point line with a cost, in the item's order.
    foreach (stk_rows('SELECT ib.item_id, ib.warehouse_id, ib.price_per_unit, s.supplier_name
                       FROM item_brands ib LEFT JOIN suppliers s ON s.id = ib.supplier_id
                       WHERE ib.price_per_unit > 0 ORDER BY ib.item_id, ib.sort_order, ib.id') as $r) {
        if (isset($items[(int) $r['item_id']])) {
            $items[(int) $r['item_id']]['costs'][] = ['cost' => (float) $r['price_per_unit'], 'supplier' => (string) $r['supplier_name'],
                'warehouseId' => $r['warehouse_id'] === null ? null : (int) $r['warehouse_id']];
        }
    }
    $points = [];
    foreach (stk_rows('SELECT id, warehouse_code, warehouse_name FROM warehouses ORDER BY warehouse_code') as $r) {
        $points[(int) $r['id']] = ['code' => $r['warehouse_code'], 'name' => $r['warehouse_name']];
    }
    $known = static fn (array $rows) => array_values(array_filter($rows, static fn ($m) => isset($items[$m['itemId']])));
    return ['generatedAt' => date('c'), 'movements' => $known($moves), 'damaged' => $known($damaged),
        'sales' => $known(stock_sales()), 'items' => (object) $items, 'stockPoints' => (object) $points];
}

/*
 * Move to Stock: { key: "sr:12:5" (a damaged line's key), qty, description } → the saved restock.
 * The quantity may not be more than is still damaged on that return's line(s) for the item.
 */
function damage_restock_save(array $data): array
{
    $key = trim((string) ($data['key'] ?? ''));
    $qty = $data['qty'] ?? null;
    $description = trim((string) ($data['description'] ?? ''));
    [, $damaged] = stock_ledger();
    $lines = array_values(array_filter($damaged, static fn ($d) => $d['key'] === $key));
    if (!$lines) {
        throw new ValidationError(['key' => 'Choose a damaged item.']);
    }
    // Only goods a customer sent back (sales return, sales replacement) go back into stock; a purchase return's goods
    // go back to the supplier.
    if (($lines[0]['side'] ?? '') !== 'sales') {
        throw new ValidationError(['key' => 'Only a sales return\'s damaged goods can be moved to stock.']);
    }
    $available = round(array_sum(array_column($lines, 'qty')), 3);
    if (!is_numeric($qty) || (float) $qty <= 0) {
        throw new ValidationError(['qty' => 'Enter a quantity more than 0.']);
    }
    $qty = round((float) $qty, 3);
    if ($qty > $available) {
        throw new ValidationError(['qty' => 'Only ' . rtrim(rtrim(number_format($available, 3, '.', ''), '0'), '.') . ' is in Damaged Stock.']);
    }
    if (mb_strlen($description) > 300) {
        throw new ValidationError(['description' => 'Keep the description within 300 characters.']);
    }
    $line = $lines[0];
    $user = current_user();
    $by = (string) ($user['fullName'] ?? '') ?: (string) ($user['username'] ?? '');
    // Goods moved back to stock still have to fit in the stock point (stock_safe_transaction).
    stock_safe_transaction(static fn () => query('INSERT INTO damage_restocks (restock_date, source_doc, source_id, source_ref, item_id, warehouse_id, quantity, rate, description, created_by)
           VALUES (CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$line['doc'], $line['docId'], $line['ref'], $line['itemId'], $line['warehouseId'], $qty, $line['rate'], $description, $by]));
    return ['key' => $key, 'qty' => $qty, 'left' => round($available - $qty, 3)];
}

/* On (true) / off (false) / asked (null): while on, stock_safe_transaction() leaves the stock check to its caller,
   which checks the whole batch at once (serve_bulk_delete()): working out the stock takes about a second on a
   large company, twice for every record otherwise. */
function stock_checks_deferred(?bool $on = null): bool
{
    static $deferred = false;
    if ($on !== null) {
        $deferred = $on;
    }
    return $deferred;
}
