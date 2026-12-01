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
 * The number an import keeps for the document it is creating: the sheet's Document No when it is another program's
 * document number ("QUO-946182", "SO-20254"), so the document keeps it, and importing the same sheet again finds it
 * as a duplicate. Set by serve_bulk_save() around that one record's save (import_document_code('QUO-946182') … null)
 * and taken once by pb_write_header() in place of the next code. Called with no argument: the number, or null.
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
