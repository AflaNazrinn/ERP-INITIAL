<?php
declare(strict_types=1);

/*
 * A list's Delete Selected (DELETE ?bulk=1 { "ids": [N, …] }, serve_bulk_delete() in api_bootstrap.php): hundreds of
 * records (a whole import) in one request instead of one each. One result per id, in order: { "id": N, "ok": true }
 * or { "id": N, "ok": false, "error": "..." }. Each record is deleted as its own Delete would be, and one refused
 * (used by other records …) never stops the others.
 *
 * Fast: all in one transaction, the stock worked out once before and once after the batch, not twice per record
 * (about a second each time on a large company). When the batch together would take stock below zero or past a stock
 * point's capacity, it is undone and the records are deleted one by one, each checked on its own, so exactly the
 * ones that cannot go are refused. A server whose db.php is older than this file (no nested transactions) deletes
 * one by one too.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/master_validation.php';    // ValidationError, NotFound, Conflict
require_once __DIR__ . '/stock_report.php';         // stock_on_hand_matrix(), stock_checks_deferred()
require_once __DIR__ . '/document_storage.php';     // stored_deletes_hold() …

const BULK_MAX_DELETES = 1000;

function bulk_delete_records(array $ids, callable $delete): array
{
    $ids = array_values(array_unique($ids));
    if (!defined('DB_NESTED_TRANSACTIONS')) {
        return bulk_delete_each($ids, $delete, false);
    }
    $pdo = db();
    $before = stock_on_hand_matrix();
    stock_checks_deferred(true);
    stored_deletes_hold();
    $pdo->beginTransaction();
    try {
        $results = bulk_delete_each($ids, $delete, true);
        $after = stock_on_hand_matrix();
        stock_check_not_negative($before, $after);
        stock_check_capacity($before, $after);
        $pdo->commit();
        stored_deletes_release(true);
        return $results;
    } catch (ValidationError) {
        $pdo->rollBack();                       // the batch as a whole breaks the stock: one by one instead
        stored_deletes_release(false);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        stored_deletes_release(false);
        throw $e;
    } finally {
        stock_checks_deferred(false);
    }
    return bulk_delete_each($ids, $delete, false);
}

/* Deletes the records one after another; $inBatch: inside the batch's transaction (each record a savepoint). */
function bulk_delete_each(array $ids, callable $delete, bool $inBatch): array
{
    $results = [];
    foreach ($ids as $id) {
        $mark = stored_deletes_mark();
        try {
            if ($inBatch) {
                transaction(static fn () => $delete($id));
            } else {
                $delete($id);
            }
            $results[] = ['id' => $id, 'ok' => true];
        } catch (NotFound) {
            $results[] = ['id' => $id, 'ok' => true];          // already gone (deleted in another tab)
        } catch (Throwable $e) {
            stored_deletes_forget($mark);
            $code = $e instanceof PDOException ? ($e->errorInfo[1] ?? null) : null;
            $known = $e instanceof ValidationError || $e instanceof Conflict;
            if (!$known && $code !== 1451) {
                error_log((string) $e);
            }
            $results[] = ['id' => $id, 'ok' => false, 'error' => match (true) {
                $known          => $e->getMessage(),
                $code === 1451  => 'This record is used by other records, so it cannot be deleted.',
                default         => 'Something went wrong deleting this record.',
            }];
        }
    }
    return $results;
}
