# Cloud deployment: Render + Neon PostgreSQL

The POS runs as one Render Docker web service (PHP 8.2 + Apache) backed by a Neon PostgreSQL
database. The MariaDB data has been migrated to Neon, and the app runs on PostgreSQL in production.

## How PostgreSQL support works

- `config/database.php` connects to PostgreSQL whenever `DATABASE_URL` is set (and `DB_DRIVER` is
  empty, `postgres` or `postgresql`). Otherwise it falls back to the local MySQL/MariaDB settings
  (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`), so XAMPP development still works.
- `sslmode` and `channel_binding` from the URL are honoured, so Neon's connection string can be
  pasted as-is.
- `config/postgresql_compat.php` (`PostgreSQLPDO`) translates the app's MySQL-style SQL at runtime:
  backticks, `NOW()`, `CURDATE()`, `IFNULL`, `IF()`, `DATE_SUB/DATE_ADD`, `DATE_FORMAT`, `DATE()`,
  `TIMESTAMPDIFF`, `DATEDIFF`, `INSERT IGNORE`, `LIMIT a, b`, `SHOW TABLES/COLUMNS`, boolean `SUM()`s,
  MySQL `CREATE TABLE` syntax, and `lastInsertId()`. `LIKE` becomes `ILIKE` so searches stay
  case-insensitive as they were on MariaDB.
- Upserts are written per driver (`ON CONFLICT ... DO UPDATE` on PostgreSQL).
- The database session uses the shop time zone (`APP_TIMEZONE`, default `Africa/Harare`).

## Render settings

Service: Docker runtime, built from `Dockerfile`, health check `/login.php`.

Environment variables:

| Key | Value |
| --- | --- |
| `DB_DRIVER` | `postgres` |
| `DATABASE_URL` | Neon connection string, e.g. `postgresql://USER:PASSWORD@HOST-pooler.REGION.aws.neon.tech/neondb?sslmode=require&channel_binding=require` |
| `APP_TIMEZONE` | optional, defaults to `Africa/Harare` |
| `OPENAI_API_KEY` | only if Business Adviser is used |
| `BRAVE_SEARCH_API_KEY` | only if live research is used |
| `DB_PERSISTENT` | optional; `0` stops keeping database connections open between requests |
| `DB_EMULATE_PREPARES` | optional; `0` uses server-side prepared statements (two round trips per query) |

Speed: each page reuses one database connection, and each web worker keeps it open between
requests. Every query still crosses the network to Neon, so keep the Render service and the Neon
project in the same region (Render Oregon ↔ Neon `aws-us-west-2`, or Render Ohio/Virginia ↔ Neon
`aws-us-east-1`/`us-east-2`).

Never commit the connection string; set it only in Render's Environment tab.
Pushing to `main` triggers a Render redeploy when auto-deploy is on; otherwise use
**Manual Deploy → Deploy latest commit**.

## Migration scripts (already run; keep for re-use)

Run from a machine with Python 3, `pip install "psycopg[binary]" mysql-connector-python`, and
`DATABASE_URL` exported:

- `migrate_mysql_dump_to_neon.py` copies every table from local MariaDB database
  `inventory_db_migration_source` to Neon. **It drops and recreates each table in Neon**, so running
  it again erases anything entered on the live site since the last migration. Back up Neon first.
- `create_neon_additional_schema.py` creates the tables that only exist through PHP migrations
  (communication centre, invoices, customers, marketplace listings and others).
- `repair_neon_schema.py` fixes keys, defaults and sequences after a migration.
- `check_neon.py` lists Neon tables with row counts (read-only).
- `reset_admin_password.py` resets the admin password.

## Persistent files

Render containers are ephemeral. Product uploads in `uploads/`, communication media in
`storage/communication/`, and the catalogue cache are lost on every deploy unless a Render
persistent disk is mounted (paid plans) or the files are moved to object storage. Database data in
Neon is not affected.
