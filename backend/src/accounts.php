<?php
declare(strict_types=1);

require_once __DIR__ . '/master_validation.php';
require_once __DIR__ . '/record_helpers.php';
require_once __DIR__ . '/account_groups.php';

/*
 * Accounts (Masters › Account Name): the ledger accounts of the chart of accounts, each under one account group.
 * An account's type (Asset, Liability, Equity, Income, Expense) is its group's: read through the group, never stored.
 */

function account_format(array $row): array
{
    return [
        'id'          => (int) $row['id'],
        'code'        => $row['account_code'],
        'name'        => $row['account_name'],
        'groupId'     => (int) $row['account_group_id'],
        'groupCode'   => $row['group_code'] ?? '',
        'groupName'   => $row['group_name'] ?? '',
        'accountType' => $row['account_type'] ?? '',
        'typeName'    => ACCOUNT_TYPE_NAMES[$row['account_type'] ?? ''] ?? '',
        'createdAt'   => date_only($row['created_at']),
    ];
}

const ACCOUNT_SELECT = 'SELECT a.*, g.group_code, g.group_name, g.account_type FROM accounts a JOIN account_groups g ON g.id = a.account_group_id';

/* Every account, newest first (accounts have no status: the lookups and the list page get the same rows). */
function accounts_list(string $search = '', bool $all = false): array
{
    $sql = ACCOUNT_SELECT;
    $params = [];
    if ($search !== '') {
        $sql .= ' WHERE (a.account_code LIKE ? OR a.account_name LIKE ? OR g.group_name LIKE ?)';
        $params = [like($search), like($search), like($search)];
    }
    return array_map('account_format', query($sql . ' ORDER BY a.id DESC', $params)->fetchAll());
}

function account_find(int $id): array
{
    $row = query(ACCOUNT_SELECT . ' WHERE a.id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Account not found.');
    }
    return account_format($row);
}

function account_next_code(): string
{
    return next_code('accounts', 'account_code', 'ACC', false);
}

function account_input(array $account): array
{
    return ['accountName' => $account['name'], 'groupId' => $account['groupId']];
}

/* Payload: accountName, groupId (an active account group; a saved account may keep an inactive one). */
function account_save(array $data, ?int $id = null): array
{
    $saved = $id !== null ? account_find($id) : null;
    if ($saved !== null) {
        $data = array_replace(account_input($saved), $data);
    }
    $in = new Input($data);
    $name = $in->name('accountName', 'Account name', 150);
    $groupId = $in->id('groupId', 'Group', 'account_groups', true);
    if ($groupId !== null && $groupId !== ($saved['groupId'] ?? null)
        && query("SELECT status FROM account_groups WHERE id = ?", [$groupId])->fetchColumn() !== 'active') {
        $in->fail('groupId', 'The selected group is inactive.');
    }
    $in->done();

    $id = transaction(static function () use ($id, $name, $groupId): int {
        if ($id !== null) {
            query('UPDATE accounts SET account_name = ?, account_group_id = ? WHERE id = ?', [$name, $groupId, $id]);
            return $id;
        }
        query('INSERT INTO accounts (account_code, account_name, account_group_id) VALUES (?, ?, ?)', [account_next_code(), $name, $groupId]);
        $newId = (int) db()->lastInsertId();
        record_creator('accounts', $newId);
        return $newId;
    });
    return account_find($id);
}

function account_delete(int $id): void
{
    delete_row('accounts', $id, 'Account not found.');
}
