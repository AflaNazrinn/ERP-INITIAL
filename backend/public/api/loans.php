<?php
declare(strict_types=1);

/*
 * Employee Management › Loan Approval (and the header's My Loans): src/loans.php.
 *   GET ?mine=1            → the signed-in employee, their request limit, owed balance and requests
 *   GET ?queue=manager     → every request, for the Manager Approval tab (Loan Approval's view permission)
 *   GET ?queue=hr          → the requests past the manager, for the HR Approval tab (Loan HR Approval's view permission)
 *   GET ?queue=accounts    → the requests past HR, for the Accounts tab (Loan Payment's view permission)
 *   GET ?employees=1       → the employees a request can be raised for (admins; Loan Approval's create permission)
 *   GET ?waiting=1        → how many requests wait for this user, and what they may do (the header badge, the tabs)
 *   GET ?id=N              → one request with its history (its employee, or with either view permission)
 *   POST (JSON)            → Create a Request: the signed-in employee's own; 201 with it
 *   POST ?id=N (JSON)      → one step: { action: cancel | accept | decline | approve | reject | pay, …terms, remarks }
 * Each step checks who may take it (src/loans.php), so the endpoint is open to everyone signed in (permissions.php).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/loans.php';

$method = allow_methods('GET', 'POST');
if ($method === 'POST') {
    lock_writes();
    $id = query_id('id');
    if ($id !== null) {
        json_out(loan_act($id, json_input()));
    }
    json_out(loan_create(json_input()), 201);
}
if (isset($_GET['waiting'])) {
    json_out(loans_waiting());
}
if (isset($_GET['employees'])) {
    json_out(loans_employees());
}
if (isset($_GET['mine'])) {
    json_out(loans_mine());
}
$queue = $_GET['queue'] ?? null;
if ($queue !== null) {
    json_out(loans_queue(in_array($queue, ['hr', 'accounts'], true) ? $queue : 'manager'));
}
$id = query_id('id') ?? json_error('id is required.', 400);
// &as=manager / hr / accounts: opened from that tab's Review (notes when that step first saw it).
json_out(loan_find($id, in_array($_GET['as'] ?? '', ['manager', 'hr', 'accounts'], true) ? $_GET['as'] : null));
