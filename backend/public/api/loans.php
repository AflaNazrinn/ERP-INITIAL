<?php
declare(strict_types=1);

/*
 * Employee Management › Loan Approval (and the header's My Loans): src/loans.php.
 *   GET ?mine=1            → the signed-in employee, their request limit, owed balance and requests
 *   GET ?queue=all         → every request, for Employee Requests (admins)
 *   GET ?queue=manager     → the requests at the manager's step, for Manager Approval (Loan Approval's view permission)
 *   GET ?queue=hr          → the requests at HR's step, for HR Approval (Loan HR Approval's view permission)
 *   GET ?queue=accounts    → the requests to verify or pay, for Accounts (Loan Payment's view permission)
 *   Each step's list holds only what is that step's now (and what it decided, once finished): src/loans.php.
 *   GET ?employees=1       → the employees a request can be raised for (admins; Loan Approval's create permission)
 *   GET ?waiting=1        → how many requests wait for this user, and what they may do (the header badge, the tabs)
 *   GET ?id=N              → one request with its history (its employee, or with either view permission)
 *   POST (JSON)            → Create a Request: the signed-in employee's own; 201 with it
 *   POST ?id=N (JSON)      → one step: { action: cancel | accept | decline | approve | reject | pay, …terms, remarks }
 * The steps a request takes depend on who asks (src/loans.php LOAN_ROUTES).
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
    json_out(loans_queue(in_array($queue, LOAN_QUEUES, true) ? $queue : 'manager'));
}
$id = query_id('id') ?? json_error('id is required.', 400);
// &as=…: opened from an approver's list (notes when the step it waits at first saw it, if this user takes that step).
json_out(loan_find($id, in_array($_GET['as'] ?? '', LOAN_QUEUES, true) ? $_GET['as'] : null));
