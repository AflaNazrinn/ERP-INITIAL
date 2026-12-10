<?php
declare(strict_types=1);

require_once __DIR__ . '/master_validation.php';
require_once __DIR__ . '/record_helpers.php';
require_once __DIR__ . '/party_records.php';     // PARTY_CURRENCIES

/*
 * Banks (Masters › Bank): the company's own bank accounts. A bank name may repeat (two accounts at one bank);
 * an account number may not (MASTER_UNIQUE['banks'] and uk_banks_account). The opening balance is in the
 * account's currency.
 */

function bank_format(array $row): array
{
    return [
        'id'             => (int) $row['id'],
        'code'           => $row['bank_code'],
        'name'           => $row['bank_name'],
        'branch'         => $row['branch'],
        'accountNumber'  => $row['account_number'],
        'accountHolder'  => $row['account_holder'],
        'currency'       => $row['currency'],
        'openingBalance' => $row['opening_balance'],
        'ifscCode'       => $row['ifsc_code'],
        'iban'           => $row['iban'],
        'swiftCode'      => $row['swift_code'],
        'createdAt'      => date_only($row['created_at']),
    ];
}

/* Every bank account, newest first (banks have no status: the lookups and the list page get the same rows). */
function banks_list(string $search = '', bool $all = false): array
{
    $sql = 'SELECT * FROM banks';
    $params = [];
    if ($search !== '') {
        $sql .= ' WHERE (bank_code LIKE ? OR bank_name LIKE ? OR branch LIKE ? OR account_number LIKE ?)';
        $params = [like($search), like($search), like($search), like($search)];
    }
    return array_map('bank_format', query($sql . ' ORDER BY id DESC', $params)->fetchAll());
}

function bank_find(int $id): array
{
    $row = query('SELECT * FROM banks WHERE id = ?', [$id])->fetch();
    if (!$row) {
        throw new NotFound('Bank not found.');
    }
    return bank_format($row);
}

function bank_next_code(): string
{
    return next_code('banks', 'bank_code', 'BNK', false);
}

function bank_input(array $bank): array
{
    return [
        'bankName' => $bank['name'], 'branch' => $bank['branch'], 'accountNumber' => $bank['accountNumber'],
        'accountHolder' => $bank['accountHolder'], 'currency' => $bank['currency'], 'openingBalance' => $bank['openingBalance'],
        'ifscCode' => $bank['ifscCode'], 'iban' => $bank['iban'], 'swiftCode' => $bank['swiftCode'],
    ];
}

/* A bank code (IFSC, IBAN, SWIFT): capitals, spaces as typed but single; checked without them against $pattern. */
function bank_code_field(Input $in, string $key, string $label, int $max, string $pattern, string $hint): string
{
    $value = strtoupper(preg_replace('/\s+/u', ' ', $in->text($key, $label, $max)));
    if ($value !== '' && !preg_match($pattern, str_replace(' ', '', $value))) {
        $in->fail($key, "$label $hint");
    }
    return $value;
}

/*
 * Payload: bankName, branch, accountNumber, accountHolder, currency, openingBalance, ifscCode, iban, swiftCode.
 * An update may send only some of them: the rest keep their saved values.
 */
function bank_save(array $data, ?int $id = null): array
{
    if ($id !== null) {
        $data = array_replace(bank_input(bank_find($id)), $data);
    }
    $in = new Input($data);
    $name = $in->name('bankName', 'Bank name', 150);
    $branch = $in->text('branch', 'Branch', 120);
    $number = preg_replace('/\s+/u', ' ', $in->text('accountNumber', 'Account number', 40, true));
    if ($number !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \/-]*$/', $number)) {
        $in->fail('accountNumber', 'Account number may have only letters, digits, spaces, - and /.');
    }
    $holder = $in->text('accountHolder', 'Account holder name', 150, true);
    $currency = $in->choice('currency', 'Currency', PARTY_CURRENCIES, company_base_currency());
    $opening = $in->decimal('openingBalance', 'Opening balance', 15, 3) ?? '0';
    $ifsc = bank_code_field($in, 'ifscCode', 'IFSC code', 20, '/^[A-Z]{4}0[A-Z0-9]{6}$/', 'must be 11 characters: 4 letters, 0, then 6 letters or digits (SBIN0001234).');
    $iban = bank_code_field($in, 'iban', 'IBAN', 40, '/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', 'must start with a country code and 2 digits (OM81 0270 …).');
    $swift = bank_code_field($in, 'swiftCode', 'SWIFT / BIC', 20, '/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', 'must be 8 or 11 letters or digits (BMUSOMRX).');
    $in->done();

    $values = [$name, $branch, $number, $holder, $currency, $opening, $ifsc, $iban, $swift];
    $id = transaction(static function () use ($id, $values): int {
        if ($id !== null) {
            query('UPDATE banks SET bank_name = ?, branch = ?, account_number = ?, account_holder = ?, currency = ?, opening_balance = ?,
                   ifsc_code = ?, iban = ?, swift_code = ? WHERE id = ?', [...$values, $id]);
            return $id;
        }
        query('INSERT INTO banks (bank_code, bank_name, branch, account_number, account_holder, currency, opening_balance, ifsc_code, iban, swift_code)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [bank_next_code(), ...$values]);
        $newId = (int) db()->lastInsertId();
        record_creator('banks', $newId);
        return $newId;
    });
    return bank_find($id);
}

function bank_delete(int $id): void
{
    delete_row('banks', $id, 'Bank not found.');
}
