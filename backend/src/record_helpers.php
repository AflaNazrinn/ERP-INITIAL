<?php
declare(strict_types=1);

/*
 * Small helpers for saving records. They are here in src/, beside the code that calls them, and not in db.php: an
 * update that uploads src/ without db.php still works. function_exists(): a server may have the db.php of
 * 2026-12-01, which declares them too.
 */

require_once __DIR__ . '/../db.php';

/*
 * Stores the signed-in user as the maker (created_user_id) of a record just created: documents (pb_write_header),
 * items, suppliers and customers. Shown in the Audit Trail and the lists' Filter › Employee. Nothing without a
 * signed-in user (a script), and nothing on a database without the column yet (migration 2026_12_01_001 not run).
 */
if (!function_exists('record_creator')) {
    function record_creator(string $table, int $id): void
    {
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($userId < 1) {
            return;
        }
        try {
            query("UPDATE `$table` SET created_user_id = ? WHERE id = ?", [$userId, $id]);
        } catch (PDOException) {
            // the column is not there yet: the record saves; the audit just cannot name its maker
        }
    }
}

/*
 * Stores the signed-in user as the one who last updated these items, when saving another record changed them: a brand
 * or category renamed, items moved in or out of a stock point. An item's own save uses record_updater() in
 * api_bootstrap.php. Nothing without a signed-in user, or without the column (migration 2026_12_16_002 not run).
 */
function items_updater(array $ids): void
{
    $userId = (int) ($_SESSION['user']['id'] ?? 0);
    if ($userId < 1 || !$ids) {
        return;
    }
    try {
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            query('UPDATE items SET updated_user_id = ?, updated_at = updated_at WHERE id IN (' . implode(',', $chunk) . ')', [$userId]);
        }
    } catch (PDOException) {
        // no updated_user_id column here
    }
}

/*
 * The code an import keeps for the record it is creating: the sheet's Code for a master ("ITM 1234"), or its Document
 * No for a document when that is a document number ("QUO-946182", "SO-20254"), so the record keeps it, and importing
 * the same sheet again finds it as a duplicate. Set by serve_bulk_save() around that one record's save
 * (import_document_code('QUO-946182') … null, with import_code_table() naming the record's table) and taken once by
 * take_import_code() in place of the next code. Called with no argument: the code, or null.
 */
if (!function_exists('import_document_code')) {
    function import_document_code(string|null|false $set = false): ?string
    {
        static $code = null;
        if ($set !== false) {
            $code = $set;
        }
        return $code;
    }
}

/* The table the kept code is for (see import_document_code()): a brand or category the save of an item adds on the way
   gets its own next code, never the item's. */
if (!function_exists('import_code_table')) {
    function import_code_table(string|null|false $set = false): ?string
    {
        static $table = null;
        if ($set !== false) {
            $table = $set;
        }
        return $table;
    }
}

/* The code an import keeps for a new row of $table, taken once (null: give it the next code of its series). */
if (!function_exists('take_import_code')) {
    function take_import_code(string $table): ?string
    {
        $code = import_document_code();
        $for = import_code_table();
        if ($code === null || ($for !== null && $for !== $table)) {
            return null;
        }
        import_document_code(null);              // this record's only: never a second one its save makes
        return $code;
    }
}
