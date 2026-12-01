<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/company_registry.php';

/*
 * One PDO connection per request, to the database of the company this request works on
 * (active_company() in src/company_registry.php): never to another company's.
 * Real prepared statements, exceptions on error.
 */
function db(): PDO
{
    static $pdo = null;
    static $for = null;
    $company = active_company();
    if ($pdo === null || $for !== $company['code']) {
        $pdo = db_connect($company['database']);
        $for = $company['code'];
    }
    return $pdo;
}

/* Runs a prepared statement and returns it. */
function query(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

/*
 * Stores the signed-in user as the maker (created_user_id) of a record just created: documents (pb_write_header),
 * items, suppliers and customers. Shown in the Audit Trail and the lists' Filter › Employee. Nothing without a
 * signed-in user (a script), and nothing on a database without the column yet (migration 2026_12_01_001 not run).
 */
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

/*
 * The number an import keeps for the document it is creating: the sheet's Document No when it is another program's
 * document number ("QUO-946182", "SO-20254"), so the document keeps it, and importing the same sheet again finds it
 * as a duplicate. Set by serve_bulk_save() around that one record's save (import_document_code('QUO-946182') … null)
 * and taken once by pb_write_header() in place of the next code. Called with no argument: the number, or null.
 */
function import_document_code(string|null|false $set = false): ?string
{
    static $code = null;
    if ($set !== false) {
        $code = $set;
    }
    return $code;
}

/* Runs $work inside a transaction; rolls back and rethrows on any error. */
function transaction(callable $work): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
