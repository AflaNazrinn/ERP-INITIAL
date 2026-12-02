# Leave API (for the mobile app)

The web page (Employee Management › Leave Approval) and the app both use these endpoints.

## Signing in

The app signs in the same way as the web page, with a session cookie and a CSRF token. Use HTTPS, because the cookie is `__Host-auth` and is only sent over HTTPS. The app must keep cookies between requests.

1. Call `GET /api/session.php`. It returns `{ data: { csrfToken, user } }` and sets the cookie. Once signed in, `user.employeeId` is the employee the login belongs to. If it is `null`, the login has no leave of its own: hide the leave screens.
2. Call `POST /api/login.php` with `{ "username", "password" }` and the header `X-CSRF-Token: <token>`. It returns `{ data: { user, csrfToken } }`. Keep this new token.
3. Send `X-CSRF-Token: <token>` on every POST, PUT and DELETE.
   - A 403 *"Your session has expired"* means: call `session.php` again for a new token, then retry once.
   - A 401 means the app is signed out: show the sign-in screen.
4. To sign out, call `DELETE /api/login.php`.

Every response looks like one of these:
- `{ "data": … }` for success.
- `{ "error": "message", "fields": { "fieldName": "message" } }` for an error. `fields` is only present on 422.

| Status | Meaning |
|---|---|
| 401 | Signed out |
| 403 | Not allowed |
| 404 | Not found |
| 409 | The request is no longer in a state that allows this (see each endpoint) |
| 422 | A field is wrong |

Date fields are `YYYY-MM-DD`. Times are `YYYY-MM-DD HH:MM:SS` in server time.

## A leave request

```json
{
  "id": 4, "code": "LV-00004",
  "employee": { "id": 2, "code": "EMP-0002", "name": "Afla Nazrin" },
  "leaveType": "Sick", "fromDate": "2026-12-16", "toDate": "2026-12-17", "halfDay": false, "dayPortion": "Full Day", "days": 2,
  "reason": "Doctor appointment", "status": "Pending", "stage": "Manager", "statusText": "Pending Manager",
  "approvals": [
    { "stage": "Manager", "status": "Pending", "by": null, "at": null, "note": "" },
    { "stage": "HR", "status": "Waiting", "by": null, "at": null, "note": "" }
  ],
  "source": "app",
  "appliedBy": "Afla Nazrin", "appliedAt": "2026-12-02 15:37:40",
  "decidedBy": null, "decidedAt": null, "decisionNote": "", "cancelledAt": null,
  "canCancel": true, "canDecide": false
}
```

- **Approval steps:** a request is approved in two steps: **Manager**, then **HR**.
  - While `status` is `Pending`, `stage` says which step it waits at (`Manager` or `HR`), and `statusText` reads "Pending Manager" or "Pending HR". Show `statusText` to people.
  - The Manager's approval sends the request to HR. HR's approval makes it `Approved`.
  - An **admin** can approve or reject any Pending request directly, at either step. An admin's decision is final.
  - Rejecting at any step makes it `Rejected`.
  - The employee can cancel it (`Cancelled`) while it is still Pending, at either step.
  - `approvals` is the trail: one entry for Manager and one for HR, each `Approved`, `Rejected` (with `by`, `at` and `note`), `Pending` (waiting there now), `Waiting` (a later step) or `Skipped`. An extra `Admin` entry appears when an admin decided the request.
- **Leave types:** `Annual`, `Casual`, `Sick`, `Maternity`, `Paternity`, `Official Duty`, `Unpaid`. Older requests may still have `Emergency` or `Other`.
- **Day portion:** `Full Day`, `First Half` or `Second Half`. A half is only allowed for a single day (`fromDate` = `toDate`). `halfDay` is `true` for either half.
- **Days:** the calendar days from `fromDate` to `toDate`, counting both. A half day counts as `0.5`, and `fromDate` must equal `toDate`.
- **Buttons:** use `canCancel` and `canDecide` to decide whether to show the Cancel, Approve and Reject buttons.

## Employee: my leave — `/api/my-leaves.php`

Any active login that is linked to an employee can use this. The link is set in User Setting. No permission is needed, and the login only ever sees its own employee's leave. A login that is not linked gets **409**.

| Request | Result |
|---|---|
| `GET` | `{ employee, leaveTypes, dayPortions, summary, leaves }`, newest first |
| `GET ?status=Pending` (or another status) | The same, showing only that status |
| `GET ?id=N` | One of their own requests (404 if it is someone else's) |
| `POST { leaveType, fromDate, toDate?, dayPortion?, reason? }` | Applies for leave and returns **201** with the request. `toDate` defaults to `fromDate`. |
| `DELETE ?id=N` | Cancels a Pending request. **409** once it is decided. |

`summary` is `{ year, pending, approvedDays: { Annual: 3, Sick: 0, … }, totalApprovedDays }` for the current year.

Applying is refused with **422** (the reason is in `fields`) when:
- a date is wrong
- the dates are the wrong way round
- the request is longer than 365 days
- the employee has resigned
- the dates overlap another Pending or Approved request of theirs

## Approver — `/api/leave-approvals.php`

Who can use it (permissions are set in User Setting):

| Step | To see its requests | To approve or reject |
|---|---|---|
| Manager | *Leave Approval* view | *Leave Approval* edit |
| HR | *Leave HR Approval* view | *Leave HR Approval* edit |
| Admin (every Pending request, at either step) | an admin login | an admin login |

Applying on an employee's behalf needs *Leave Approval* create.

| Request | Result |
|---|---|
| `GET ?pending=1&stage=Manager` (or `HR`, `Admin`) | The requests waiting at that step, oldest first (one approval tab). `Admin` gives every Pending request, for admins. **403** if the user can't see that tab. Without `stage`: every step the user can see. |
| `GET ?counts=1` | `{ "Manager": 2, "HR": 0, "Admin": 3 }`: how many requests wait for this user's decision, for each step they can see |
| `GET ?employees=1` | Every employee as a card, with `pendingCount` |
| `GET ?employeeId=N` | One employee's page: `{ employee, leaves, summary, activities, documents, attendance }` |
| `GET ?id=N` | One request |
| `PUT ?id=N { action: "approve" \| "reject", note?, stage? }` | Decides the request at the step it waits at, and returns it. Send the `stage` you showed: if the request has moved on since, you get **409**. Also **409** if it is no longer Pending, and **403** if the user can't act at that step. |
| `POST { employeeId, leaveType, fromDate, toDate?, dayPortion?, reason? }` | Applies on the employee's behalf (`source: "web"`) and returns **201** |

Approvers can't approve or reject their own leave (**403**). The person who approved a request as the manager can't approve it again at the HR step (**403**). An admin can do both.
