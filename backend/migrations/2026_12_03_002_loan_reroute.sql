-- Loan Approval: requests made before the routes (2026_12_03_001) all took the staff route. Those still waiting for
-- the manager (nobody has decided them yet) now take the route of who asked (their login's Role on User Setting):
--   manager   → waits for Accounts to verify (pending_verify)
--   hr        → waits for Accounts to verify (pending_verify)
--   accounts  → waits for HR (pending_hr)
-- Staff requests, and requests already past the manager, are left as they are.
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

UPDATE loan_requests l
  JOIN users u ON u.employee_id = l.employee_id
   SET l.route  = u.role,
       l.status = CASE u.role WHEN 'accounts' THEN 'pending_hr' ELSE 'pending_verify' END
 WHERE l.status = 'pending_manager'
   AND l.route = 'staff'
   AND u.role IN ('manager', 'hr', 'accounts');
