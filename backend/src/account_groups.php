<?php
declare(strict_types=1);

require_once __DIR__ . '/master_validation.php';
require_once __DIR__ . '/record_helpers.php';

/*
 * Account groups (Masters › Account Group): what the accounts roll up into. Each group has one account type
 * (asset, liability, equity, income, expense), which every account under it takes. The standard groups
 * (is_system, migration 2026_12_10_001) keep their name, type and status; their description can still change.
 */

const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];
const ACCOUNT_TYPE_NAMES = ['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expense'];
const ACCOUNT_GROUP_STATUSES = ['active', 'inactive'];

function account_group_format(array $row): array
{
    return [
        'id'           => (int) $row['id'],
        'code'         => $row['group_code'],
        'name'         => $row['group_name'],
        'accountType'  => $row['account_type'],
        'typeName'     => ACCOUNT_TYPE_NAMES[$row['account_type']] ?? '',
        'description'  => $row['description'],
        'status'       => $row['status'],
        'isSystem'     => (int) $row['is_system'],
        'accountCount' => (int) ($row['account_count'] ?? 0),
        'createdAt'    => date_only($row['created_at']),
    ];
}

const ACCOUNT_GROUP_SELECT = 'SELECT g.*, (SELECT COUNT(*) FROM accounts a WHERE a.account_group_id = g.id) AS account_count FROM account_groups g';

/* Active groups for the dropdowns; every group when $all (the list page). By type, then name. */
function account_groups_list(string $search = '', bool $all = false): array
{
    $sql = ACCOUNT_GROUP_SELECT . ($all ? ' WHERE 1 = 1' : " WHERE g.status = 'active'");
    $params = [];
    if ($search !== '') {
        $sql .= ' AND (g.group_code LIKE ? OR g.group_name LIKE ?)';
        $params = [like($search), like($search)];
    }
    return array_map('account_group_format', query($sql . ' ORDER BY FIELD(g.account_type, \'asset\', \'liability\', \'equity\', \'income\', \'expense\'), g.group_name', $params)->fetchAll());
}

function account_group_find(int $id): array
{
    $row = query(ACCOUNT_GROUP_SELECT . ' WHERE g.id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Account group not found.');
    }
    return account_group_format($row);
}

function account_group_next_code(): string
{
    return next_code('account_groups', 'group_code', 'GRP', false);
}

function account_group_input(array $group): array
{
    return ['groupName' => $group['name'], 'accountType' => $group['accountType'], 'status' => $group['status'], 'description' => $group['description']];
}

/*
 * Payload: groupName, accountType (asset | liability | equity | income | expense), status, description.
 * A group's type can only change while no account is under it (their type would change with it).
 */
function account_group_save(array $data, ?int $id = null): array
{
    $saved = $id !== null ? account_group_find($id) : null;
    if ($saved !== null) {
        $data = array_replace(account_group_input($saved), $data);
    }
    $in = new Input($data);
    $name = $in->name('groupName', 'Group name', 120);
    $type = $in->choice('accountType', 'Account type', ACCOUNT_TYPES, '');
    if ($type === '') {
        $in->fail('accountType', 'Account type is required.');
    }
    $status = $in->choice('status', 'Record status', ACCOUNT_GROUP_STATUSES, 'active');
    $description = $in->text('description', 'Description', 255);
    if ($saved !== null && $saved['isSystem']) {
        if ($name !== '' && strcasecmp($name, $saved['name']) !== 0) {
            $in->fail('groupName', 'This is a standard group; its name cannot be changed.');
        }
        if ($type !== $saved['accountType']) {
            $in->fail('accountType', 'This is a standard group; its type cannot be changed.');
        }
        if ($status !== 'active') {
            $in->fail('status', 'This is a standard group; it must stay active.');
        }
    } elseif ($saved !== null && $type !== '' && $type !== $saved['accountType'] && $saved['accountCount'] > 0) {
        $in->fail('accountType', 'Accounts are saved under this group, so its type cannot be changed.');
    }
    $in->done();

    $values = [$name, $type, $description, $status];
    $id = transaction(static function () use ($id, $values): int {
        if ($id !== null) {
            query('UPDATE account_groups SET group_name = ?, account_type = ?, description = ?, status = ? WHERE id = ?', [...$values, $id]);
            return $id;
        }
        query('INSERT INTO account_groups (group_code, group_name, account_type, description, status) VALUES (?, ?, ?, ?, ?)',
            [account_group_next_code(), ...$values]);
        $newId = (int) db()->lastInsertId();
        record_creator('account_groups', $newId);
        return $newId;
    });
    return account_group_find($id);
}

/* 409 for a standard group, or while accounts are still under it. */
function account_group_delete(int $id): void
{
    if (account_group_find($id)['isSystem']) {
        throw new Conflict('This is a standard group and cannot be deleted.');
    }
    delete_row('account_groups', $id, 'Account group not found.');
}
