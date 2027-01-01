-- Dashboard › Audit Trail (January 2027): every change anyone makes, as it happens. One row per successful create,
-- update, delete, upload, approval or import, from every page (json_out() in src/api_bootstrap.php writes it), and per
-- sign-in and sign-out. Who did it (the user, their name and role at that moment, so a user removed later is still
-- named), what (the action, the kind of record, its code and name), when, and from which IP address.
-- Nothing refers to other tables: a deleted record or user keeps its rows here.
-- Activities before this table are still shown from the records themselves (api/dashboard.php).
-- Applied by backend/bin/migrate.php. MySQL 8 / MariaDB 10.6+.

CREATE TABLE IF NOT EXISTS audit_log (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  logged_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id       INT UNSIGNED    NULL,
  user_name     VARCHAR(150)    NOT NULL DEFAULT '',
  user_role     VARCHAR(40)     NOT NULL DEFAULT '',
  action        VARCHAR(40)     NOT NULL,
  endpoint      VARCHAR(60)     NOT NULL DEFAULT '',
  noun          VARCHAR(80)     NOT NULL DEFAULT '',
  module        VARCHAR(60)     NOT NULL DEFAULT '',
  record_id     INT UNSIGNED    NULL,
  record_code   VARCHAR(60)     NOT NULL DEFAULT '',
  record_label  VARCHAR(255)    NOT NULL DEFAULT '',
  item_count    INT UNSIGNED    NOT NULL DEFAULT 1,
  ip_address    VARCHAR(45)     NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY idx_audit_log_at (logged_at),
  KEY idx_audit_log_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
