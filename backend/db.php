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

/* transaction() nests (a savepoint inside another transaction): src/bulk_delete.php asks before using it. */
const DB_NESTED_TRANSACTIONS = true;

/* Runs $work inside a transaction; rolls back and rethrows on any error. Inside another transaction (a bulk
   delete runs each record's delete in one) it is a savepoint: an error undoes only this part. */
function transaction(callable $work): mixed
{
    static $depth = 0;
    $pdo = db();
    if ($pdo->inTransaction()) {
        $point = 'tx_' . (++$depth);
        $pdo->exec("SAVEPOINT $point");
        try {
            $result = $work();
            $pdo->exec("RELEASE SAVEPOINT $point");
            return $result;
        } catch (Throwable $e) {
            $pdo->exec("ROLLBACK TO SAVEPOINT $point");
            throw $e;
        } finally {
            $depth--;
        }
    }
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
