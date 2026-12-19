<?php
declare(strict_types=1);

require_once __DIR__ . '/document_storage.php';
require_once __DIR__ . '/stock_report.php';          // the stock on hand (stock_on_hand_matrix)
require_once __DIR__ . '/item_documents.php';

/*
 * Item master. Every lookup on the item form is a foreign key: uom_id, category_id,
 * sub_category_id, brand_id, warehouse_id (stock point), rack_id. The model also keeps the category,
 * sub-category and brand names as text on the item; they are filled from the chosen rows.
 * Sourcing rows become item_brands (brand + supplier + cost), item_brand_suppliers and
 * item_suppliers (one price per supplier).
 */

const ITEM_STATUSES = ['ACTIVE / RELEASED', 'QUALITY HOLD', 'OBSOLETE', 'DRAFT'];
const ITEM_TAXABILITY = ['Taxable', 'Exempt', 'Zero Rated'];
const ITEM_PACKAGE_TYPES = ['Box', 'Carton', 'Pallet', 'Bag', 'Drum', 'Crate', 'Bundle', 'Roll', 'Case', 'Other'];
const ITEM_CONTAINER_SIZES = ['20 FT', '40 FT', '40 FT HC', '45 FT'];

// line_stock_points: the stock points picked on the item's sourcing lines (item_brands), for the Item list.
const ITEM_SELECT = 'SELECT i.*, u.uom_name, au.uom_name AS alt_uom_name, w.warehouse_code, w.warehouse_name, r.location_code,
      (SELECT GROUP_CONCAT(DISTINCT lw.warehouse_name ORDER BY lw.warehouse_name SEPARATOR \', \')
         FROM item_brands ib JOIN warehouses lw ON lw.id = ib.warehouse_id WHERE ib.item_id = i.id) AS line_stock_points
    FROM items i
    LEFT JOIN uoms u ON u.id = i.uom_id
    LEFT JOIN uoms au ON au.id = i.alt_uom_id
    LEFT JOIN warehouses w ON w.id = i.warehouse_id
    LEFT JOIN rack_bins r ON r.id = i.rack_id';

function item_format(array $row): array
{
    $id = static fn ($value) => $value === null ? null : (int) $value;
    $qty = static fn ($value) => $value === null ? null : (rtrim(rtrim((string) $value, '0'), '.') ?: '0');
    return [
        'id'            => (int) $row['id'],
        'code'          => $row['item_code'],
        'name'          => $row['item_name'],
        'barcode'       => $row['barcode'] ?? '',
        'containerNumber' => $row['container_number'] ?? '',
        'sealNumber'    => $row['seal_number'] ?? '',
        'containerSize' => $row['container_size'] ?? '',
        'vatPercent'    => $row['vat_percent'],
        'vatDescription'=> $row['vat_description'] ?? '',
        'packageCount'  => $id($row['package_count'] ?? null),
        'packageType'   => $row['package_type'] ?? '',
        'unitsPerPackage' => $qty($row['units_per_package'] ?? null),
        'unit'          => $row['uom_name'] ?? '',
        'uomId'         => $id($row['uom_id']),
        // Alternative Units (More › Alternative Units Are Present): quantity of the alternative unit = baseQuantity of the item's unit.
        'altUnit'       => ($row['alt_uom_id'] ?? null) === null ? null : [
            'uomId'        => (int) $row['alt_uom_id'],
            'unit'         => $row['alt_uom_name'] ?? '',
            'quantity'     => $qty($row['alt_uom_qty']),
            'baseQuantity' => $qty($row['alt_base_qty']),
            'price'        => $row['alt_unit_price'],
            'taxability'   => $row['alt_taxability'],
        ],
        'categoryId'    => $id($row['category_id']),
        'category'      => $row['category'],
        'subCategoryId' => $id($row['sub_category_id']),
        'subCategory'   => $row['sub_category'],
        'brandId'       => $id($row['brand_id']),
        'brandName'     => $row['brand_name'],
        'warehouseId'   => $id($row['warehouse_id']),
        'warehouseCode' => $row['warehouse_code'] ?? null,
        'warehouseName' => $row['warehouse_name'] ?? '',
        // Shown in the Item list: the sourcing lines' stock points, else the item's own (from its rack).
        'stockPoints'   => ($row['line_stock_points'] ?? '') !== '' ? $row['line_stock_points'] : ($row['warehouse_name'] ?? ''),
        'rackId'        => $id($row['rack_id']),
        'rackCode'      => $row['location_code'] ?? null,
        'buyingRate'    => $row['buying_rate'],
        'sellingPrice'  => $row['selling_price'],
        'availableStock'=> $row['available_stock'],
        'description'   => $row['description'] ?? '',
        'webLink'       => $row['web_link'],
        'imagePath'     => $row['image_path'],
        'status'        => $row['status'],
        'createdAt'     => date_only($row['created_at']),
    ];
}

/* Items for the lookups (not obsolete); every item when $all (the Item list page). */
/*
 * The stock on hand, worked out from the documents (src/stock_report.php: opening stock, GRNs, purchase entries,
 * transfers, adjustments, delivery notes, invoices, replacements, damaged goods moved back) — not the opening stock
 * saved on the Item page (availableStock, which the Item form edits). [itemId => ['total' => qty, 'points' => [id => qty]]].
 */
function item_stock_on_hand(): array
{
    static $stock = null;
    if ($stock !== null) {
        return $stock;
    }
    $stock = [];
    try {
        foreach (stock_on_hand_matrix() as $warehouseId => $items) {
            foreach ($items as $itemId => $qty) {
                $entry = &$stock[(int) $itemId];
                $entry['total'] = ($entry['total'] ?? 0.0) + $qty;
                if ($warehouseId) {
                    $entry['points'][(int) $warehouseId] = ($entry['points'][(int) $warehouseId] ?? 0.0) + $qty;
                }
                unset($entry);
            }
        }
    } catch (Throwable $e) {
        error_log('Item stock on hand: ' . $e->getMessage());   // the item lists still load (stock from the opening stock)
        $stock = [];
    }
    return $stock;
}

/* { stockOnHand: "57", stockByPoint: { warehouseId: "45", … } } for an item (only stock points that hold some). */
function item_stock_fields(int $itemId): array
{
    $entry = item_stock_on_hand()[$itemId] ?? null;
    $qty = static fn (float $n): string => rtrim(rtrim(number_format(round($n, 3), 3, '.', ''), '0'), '.') ?: '0';
    $points = [];
    foreach ($entry['points'] ?? [] as $id => $n) {
        if (abs($n) > 0.0005) {
            $points[(string) $id] = $qty($n);
        }
    }
    return ['stockOnHand' => $qty((float) ($entry['total'] ?? 0.0)), 'stockByPoint' => (object) $points];
}

function items_list(string $search = '', bool $all = false): array
{
    $sql = ITEM_SELECT . ($all ? ' WHERE 1 = 1' : " WHERE i.status <> 'OBSOLETE'");
    $params = [];
    if ($search !== '') {
        $sql .= ' AND (i.item_code LIKE ? OR i.item_name LIKE ? OR i.barcode LIKE ? OR i.container_number LIKE ?)';
        $params = [like($search), like($search), like($search), like($search)];
    }
    $items = array_map(static fn ($row) => item_format($row) + item_stock_fields((int) $row['id']), query($sql . ' ORDER BY i.id DESC', $params)->fetchAll());
    if (!$all) {
        return $items;                               // the lookups: as before
    }
    // The Item list (?all=1): each item's sourcing lines too, for its Export (one query for every item).
    $lines = [];
    $num = static fn ($value) => $value === null ? '' : (rtrim(rtrim((string) $value, '0'), '.') ?: '0');
    foreach (query('SELECT ib.item_id, w.warehouse_name, ib.brand_name, s.supplier_name, ib.price_per_unit, ib.opening_stock, ib.selling_price
                    FROM item_brands ib LEFT JOIN warehouses w ON w.id = ib.warehouse_id LEFT JOIN suppliers s ON s.id = ib.supplier_id
                    ORDER BY ib.item_id, ib.sort_order, ib.id')->fetchAll() as $line) {
        $lines[(int) $line['item_id']][] = [
            'stockPoint' => $line['warehouse_name'] ?? '', 'brand' => $line['brand_name'] ?? '', 'supplier' => $line['supplier_name'] ?? '',
            'cost' => $num($line['price_per_unit']), 'openingStock' => $num($line['opening_stock']), 'sellingPrice' => $num($line['selling_price']),
        ];
    }
    foreach ($items as &$item) {
        $item['sourcingLines'] = $lines[$item['id']] ?? [];
    }
    unset($item);
    return $items;
}

function item_find(int $id): array
{
    $row = query(ITEM_SELECT . ' WHERE i.id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Item not found.');
    }
    $sourcing = query(
        'SELECT ib.brand_id, ib.brand_name, ib.supplier_id, s.supplier_name, ib.warehouse_id, w.warehouse_code, w.warehouse_name, ib.price_per_unit, ib.selling_price, ib.opening_stock
         FROM item_brands ib LEFT JOIN suppliers s ON s.id = ib.supplier_id LEFT JOIN warehouses w ON w.id = ib.warehouse_id
         WHERE ib.item_id = ? ORDER BY ib.sort_order, ib.id',
        [$id]
    )->fetchAll();
    // documents: the Doc / PDF Spec and CAD / Image files (the View popup shows them).
    return item_format($row) + item_stock_fields($id) + ['documents' => item_documents_list($id), 'sourcing' => array_map(static fn ($s) => [
        'brandId'      => $s['brand_id'] === null ? null : (int) $s['brand_id'],
        'brandName'    => $s['brand_name'],
        'supplierId'   => $s['supplier_id'] === null ? null : (int) $s['supplier_id'],
        'supplierName' => $s['supplier_name'],
        'warehouseId'   => $s['warehouse_id'] === null ? null : (int) $s['warehouse_id'],
        'warehouseCode' => $s['warehouse_code'],
        'warehouseName' => $s['warehouse_name'] ?? '',
        'cost'         => $s['price_per_unit'],
        'sellingPrice' => $s['selling_price'],      // null on lines saved before it was kept per line
        'openingStock' => $s['opening_stock'] === null ? null : rtrim(rtrim($s['opening_stock'], '0'), '.'),
    ], $sourcing)];
}

function item_next_code(): string
{
    return next_code('items', 'item_code', 'ITM');
}

function name_of(string $table, string $column, ?int $id): string
{
    return $id === null ? '' : (string) query("SELECT `$column` FROM `$table` WHERE id = ?", [$id])->fetchColumn();
}

/* A saved item as a save payload. Each line keeps its selling price; lines saved before that get the item's on the first. */
function item_input(array $item): array
{
    $sourcing = array_map(static fn ($s) => ['warehouseId' => $s['warehouseId'], 'brandId' => $s['brandId'], 'supplierId' => $s['supplierId'],
        'cost' => $s['cost'], 'sellingPrice' => $s['sellingPrice'] ?? null, 'openingStock' => $s['openingStock']], $item['sourcing']);
    if ($sourcing) {
        $sourcing[0]['sellingPrice'] ??= $item['sellingPrice'];
        // Lines saved before opening stock was kept per line: the item's total goes on the first.
        if (!array_filter($sourcing, static fn ($s) => $s['openingStock'] !== null)) {
            $sourcing[0]['openingStock'] = $item['availableStock'];
        }
    }
    return [
        'itemName' => $item['name'], 'barcode' => $item['barcode'], 'containerNumber' => $item['containerNumber'], 'sealNumber' => $item['sealNumber'],
        'containerSize' => $item['containerSize'], 'vatPercent' => $item['vatPercent'], 'vatDescription' => $item['vatDescription'],
        'packageCount' => $item['packageCount'], 'packageType' => $item['packageType'], 'unitsPerPackage' => $item['unitsPerPackage'], 'uomId' => $item['uomId'], 'categoryId' => $item['categoryId'], 'subCategoryId' => $item['subCategoryId'],
        'brandId' => $item['brandId'], 'comments' => $item['description'], 'warehouseId' => $item['warehouseId'], 'rackId' => $item['rackId'],
        'status' => $item['status'], 'imageLink' => $item['imagePath'], 'supplierUrl' => $item['webLink'], 'sourcing' => $sourcing,
        'altUnit' => $item['altUnit'] === null ? null : ['uomId' => $item['altUnit']['uomId'], 'quantity' => $item['altUnit']['quantity'],
            'baseQuantity' => $item['altUnit']['baseQuantity'], 'price' => $item['altUnit']['price'], 'taxability' => $item['altUnit']['taxability']],
    ];
}

/*
 * Payload: itemName, barcode, containerNumber, sealNumber, containerSize, vatPercent, vatDescription, packageCount, packageType,
 * unitsPerPackage, uomId, categoryId, subCategoryId, brandId, comments, warehouseId, rackId,
 * status, imageLink, supplierUrl,
 * sourcing: [{ warehouseId (stock point), brandId, supplierId, cost, openingStock, sellingPrice, batchExpiry }, …],
 * altUnit: null or { uomId, quantity, baseQuantity, price, taxability } (quantity of uomId = baseQuantity of the item's unit).
 * The first sourcing row's cost and selling price become the item's buying rate and selling price,
 * and the opening stock of all rows its available stock. On an update the rows replace the old ones.
 */
function item_save(array $data, ?int $id = null): array
{
    if ($id !== null) {
        $data = array_replace(item_input(item_find($id)), $data);
    }
    // Import: openingStock is the item's whole quantity, sellingPrice its selling price and buyingRate its cost. All go on the first
    // sourcing line (a new line at the item's stock point when there is none); the other lines' opening stock is
    // cleared, so the item's stock is that quantity. The lines' brands, suppliers and costs stay as they are.
    $quantity = $data['openingStock'] ?? null;
    $price = $data['sellingPrice'] ?? null;
    $cost = $data['buyingRate'] ?? null;            // the buying rate: the first sourcing line's cost
    $brand = $data['importBrandId'] ?? null;        // the brand: on the first sourcing line, see below
    unset($data['openingStock'], $data['sellingPrice'], $data['buyingRate'], $data['importBrandId']);
    if (($quantity !== null && $quantity !== '') || ($price !== null && $price !== '') || ($cost !== null && $cost !== '') || $brand !== null) {
        $lines = is_array($data['sourcing'] ?? null) && $data['sourcing'] ? array_values($data['sourcing']) : [['warehouseId' => $data['warehouseId'] ?? null]];
        if ($quantity !== null && $quantity !== '') {
            foreach ($lines as $index => $line) {
                $lines[$index]['openingStock'] = $index === 0 ? $quantity : null;
            }
        }
        if ($price !== null && $price !== '') {
            $lines[0]['sellingPrice'] = $price;
        }
        if ($cost !== null && $cost !== '') {
            $lines[0]['cost'] = $cost;
        }
        // The first line's brand when it has none; an item with other brands gets a line for this one. None is replaced.
        if ($brand !== null && !in_array($brand, array_column($lines, 'brandId'))) {
            if (($lines[0]['brandId'] ?? null) === null) {
                $lines[0]['brandId'] = $brand;
            } else {
                $lines[] = ['brandId' => $brand];
            }
        }
        $data['sourcing'] = $lines;
    }
    $in = new Input($data);
    $name = $in->name('itemName', 'Item designation', 500);
    $barcode = trim((string) preg_replace('/\s+/u', ' ', $in->text('barcode', 'Barcode', 64)));
    $uomId = $in->id('uomId', 'unit of measure', 'uoms');
    // More functionality: container, VAT description, packages.
    $containerNumber = mb_strtoupper(preg_replace('/\s+/u', '', $in->text('containerNumber', 'Container number', 20)));
    $sealNumber = mb_strtoupper(trim($in->text('sealNumber', 'Seal number', 30)));
    $containerSize = trim((string) ($data['containerSize'] ?? '')) === '' ? '' : $in->choice('containerSize', 'Container size', ITEM_CONTAINER_SIZES, '');
    $vatPercent = $in->decimal('vatPercent', 'VAT rate', 5, 2, false, '100');
    $vatDescription = $in->text('vatDescription', 'VAT additional description', 2000);
    $packageCount = $in->whole('packageCount', 'Number of packages', false, 99999999);
    $packageType = trim((string) ($data['packageType'] ?? '')) === '' ? '' : $in->choice('packageType', 'Package type', ITEM_PACKAGE_TYPES, '');
    $unitsPerPackage = $in->decimal('unitsPerPackage', 'Units per package', 12, 3);
    $categoryId = $in->id('categoryId', 'category', 'categories');
    $subCategoryId = $in->id('subCategoryId', 'subcategory', 'sub_categories');
    $brandId = $in->id('brandId', 'brand', 'brands');
    $warehouseId = $in->id('warehouseId', 'stock point', 'warehouses');
    $rackId = $in->id('rackId', 'rack / bin', 'rack_bins');
    $status = $in->choice('status', 'Inventory status', ITEM_STATUSES, 'ACTIVE / RELEASED');
    $description = $in->text('comments', 'Comments', 65535);
    $imagePath = $in->url('imageLink', 'CAD / image URL');
    $webLink = $in->url('supplierUrl', 'Supplier URL');

    if ($subCategoryId !== null) {
        $parent = (int) query('SELECT category_id FROM sub_categories WHERE id = ?', [$subCategoryId])->fetchColumn();
        if ($categoryId === null) {
            $categoryId = $parent;
        } elseif ($parent !== $categoryId) {
            $in->fail('subCategoryId', 'The subcategory does not belong to the selected category.');
        }
    }
    if ($rackId !== null) {
        $rackWarehouse = (int) query('SELECT warehouse_id FROM rack_bins WHERE id = ?', [$rackId])->fetchColumn();
        if ($warehouseId === null) {
            $warehouseId = $rackWarehouse;
        } elseif ($rackWarehouse !== $warehouseId) {
            $in->fail('rackId', 'The rack / bin is not in the selected stock point.');
        }
    }

    $sourcing = [];
    $openingStock = 0.0;
    foreach ($in->rows('sourcing') as $index => $line) {
        $row = new Input($line);
        $source = [
            'warehouseId'  => $row->id('warehouseId', 'stock point', 'warehouses'),
            'brandId'      => $row->id('brandId', 'brand', 'brands'),
            'supplierId'   => $row->id('supplierId', 'supplier', 'suppliers'),
            'cost'         => $row->decimal('cost', 'Cost', 14, 4),
            'sellingPrice' => $row->decimal('sellingPrice', 'Selling price', 12, 3),
            'openingStock' => $row->decimal('openingStock', 'Opening stock', 12, 3),
        ];
        try {
            $row->done();
        } catch (ValidationError $e) {
            $in->fail('sourcing', 'Sourcing row ' . ($index + 1) . ': ' . $e->getMessage());
            continue;
        }
        if ($source['warehouseId'] === null && $source['brandId'] === null && $source['supplierId'] === null && $source['cost'] === null
            && $source['sellingPrice'] === null && $source['openingStock'] === null) {
            continue;   // blank row
        }
        $openingStock += (float) ($source['openingStock'] ?? 0);
        $sourcing[] = $source;
    }

    $alt = ['uomId' => null, 'quantity' => null, 'baseQuantity' => null, 'price' => null, 'taxability' => ''];
    $altRaw = $data['altUnit'] ?? null;
    if (is_array($altRaw)) {
        $a = new Input($altRaw);
        $alt = [
            'uomId'        => $a->id('uomId', 'alternate unit', 'uoms', true),
            'quantity'     => $a->decimal('quantity', 'Alternate unit quantity', 12, 3, true),
            'baseQuantity' => $a->decimal('baseQuantity', 'Unit quantity', 12, 3, true),
            'price'        => $a->decimal('price', 'Alternate unit price', 14, 3),
            'taxability'   => $a->choice('taxability', 'Taxability', ITEM_TAXABILITY, 'Taxable'),
        ];
        try {
            $a->done();
            if ((float) $alt['quantity'] <= 0 || (float) $alt['baseQuantity'] <= 0) {
                throw new ValidationError(['altUnit' => 'The conversion rule needs quantities above 0.']);
            }
            if ($uomId === null) {
                throw new ValidationError(['altUnit' => 'Select the item\'s unit before its alternate unit.']);
            }
            if ($alt['uomId'] === $uomId) {
                throw new ValidationError(['altUnit' => 'The alternate unit must differ from the item\'s unit.']);
            }
        } catch (ValidationError $e) {
            $in->fail('altUnit', 'Alternative units: ' . $e->getMessage());
        }
    } elseif ($altRaw !== null) {
        $in->fail('altUnit', 'Alternative units must be an object or null.');
    }
    $in->done();

    $first = $sourcing[0] ?? null;
    $row = [
        'item_name'       => $name,
        'barcode'         => $barcode,
        'container_number' => $containerNumber,
        'seal_number'     => $sealNumber,
        'container_size'  => $containerSize,
        'vat_percent'     => $vatPercent,
        'vat_description' => $vatDescription === '' ? null : $vatDescription,
        'package_count'   => $packageCount,
        'package_type'    => $packageType,
        'units_per_package' => $unitsPerPackage,
        'uom_id'          => $uomId,
        'alt_uom_id'      => $alt['uomId'],
        'alt_uom_qty'     => $alt['quantity'],
        'alt_base_qty'    => $alt['baseQuantity'],
        'alt_unit_price'  => $alt['price'],
        'alt_taxability'  => $alt['uomId'] === null ? '' : $alt['taxability'],
        'category_id'     => $categoryId,
        'category'        => mb_substr(name_of('categories', 'category_name', $categoryId), 0, 100),
        'sub_category_id' => $subCategoryId,
        'sub_category'    => mb_substr(name_of('sub_categories', 'sub_category_name', $subCategoryId), 0, 100),
        'brand_id'        => $brandId,
        'brand_name'      => name_of('brands', 'brand_name', $brandId),
        'warehouse_id'    => $warehouseId,
        'rack_id'         => $rackId,
        'status'          => $status,
        'description'     => $description,
        'image_path'      => $imagePath,
        'web_link'        => $webLink,
        'buying_rate'     => $first['cost'] ?? null,
        'selling_price'   => $first['sellingPrice'] ?? null,
        'available_stock' => $sourcing ? rtrim(rtrim(number_format($openingStock, 3, '.', ''), '0'), '.') : '',
    ];

    $id = stock_safe_transaction(static function () use ($id, $row, $sourcing): int {
        if ($id === null) {
            $row['item_code'] = item_next_code();
            query(
                'INSERT INTO items (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
                array_values($row)
            );
            $id = (int) db()->lastInsertId();
            record_creator('items', $id);   // who made it (Audit Trail)
        } else {
            query('UPDATE items SET ' . implode(' = ?, ', array_keys($row)) . ' = ? WHERE id = ?', [...array_values($row), $id]);
            query('DELETE FROM item_brands WHERE item_id = ?', [$id]);      // item_brand_suppliers go with them
            query('DELETE FROM item_suppliers WHERE item_id = ?', [$id]);
        }
        $priced = [];
        foreach ($sourcing as $order => $source) {
            query(
                'INSERT INTO item_brands (item_id, brand_id, brand_name, supplier_id, warehouse_id, price_per_unit, selling_price, opening_stock, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $source['brandId'], name_of('brands', 'brand_name', $source['brandId']), $source['supplierId'], $source['warehouseId'],
                 $source['cost'], $source['sellingPrice'], $source['openingStock'], $order + 1]
            );
            $itemBrandId = (int) db()->lastInsertId();
            if ($source['supplierId'] === null) {
                continue;
            }
            query('INSERT INTO item_brand_suppliers (item_brand_id, supplier_id) VALUES (?, ?)', [$itemBrandId, $source['supplierId']]);
            if (!isset($priced[$source['supplierId']])) {   // item_suppliers holds one price per supplier: the first row's
                $priced[$source['supplierId']] = true;
                query('INSERT INTO item_suppliers (item_id, supplier_id, price) VALUES (?, ?, ?)', [$id, $source['supplierId'], $source['cost']]);
            }
        }
        return $id;
    });
    return item_find($id);
}

function item_create(array $data): array
{
    return item_save($data);
}

/* Its sourcing rows and documents go with it, and the documents' stored files too. */
function item_delete(int $id): void
{
    $files = query('SELECT file_path FROM item_documents WHERE item_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN);
    // Deleting it may take stock below zero (goods already delivered): refused then.
    stock_safe_transaction(static fn () => delete_row('items', $id, 'Item not found.'));
    foreach ($files as $path) {
        delete_stored($path);
    }
}
