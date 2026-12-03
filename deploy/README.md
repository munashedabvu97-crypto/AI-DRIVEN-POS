# Cloud deployment plan

## Important compatibility status

This application is a PHP/MySQL monolith. Neon is PostgreSQL, so the current database layer and SQL are not directly deployable to Neon. There is no one-time dump/import path that is sufficient: MySQL-specific tables, functions, transactions, migrations, and PHP queries must be converted.

The included Docker and Render configuration is a hosting skeleton for a Render web service. It does not claim that Neon migration is complete.

## Recommended architecture

Use one Render Docker web service for the PHP pages and APIs. Do not split the PHP frontend and backend onto Vercel/Render because this codebase is server-rendered PHP with relative API calls and PHP sessions.

Use Neon PostgreSQL after the code conversion. Until that conversion exists, use a managed MySQL provider for the app.

## Render

1. Push this workspace to a Git repository.
2. In Render, create a Blueprint from `render.yaml`, or create a Docker Web Service pointing to this repository.
3. Set the database and secret environment variables.
4. Attach a persistent disk if permanent local uploads, communication media, or catalogue cache are required.
5. Mount it outside the container and adapt file paths before production use.

Render Docker port binding defaults to port 80, as provided by Apache.

## Required environment variables

- `DB_HOST`
- `DB_PORT`
- `DB_NAME`
- `DB_USER`
- `DB_PASSWORD`
- `OPENAI_API_KEY` if Business Adviser is used
- `BRAVE_SEARCH_API_KEY` if live research is used

For Neon after conversion, use `DATABASE_URL` or Neon's PostgreSQL host/user/database credentials. Add SSL mode as required by Neon.

## Neon conversion work still required

1. Convert MariaDB/MySQL DDL to PostgreSQL.
2. Replace `ENUM`, `AUTO_INCREMENT`, backticks, `LAST_INSERT_ID()`, `ON DUPLICATE KEY`, `INSERT IGNORE`, `IFNULL`, `NOW()`, `CURDATE()`, `DATE_SUB`, `DATE_FORMAT`, `SHOW TABLES/COLUMNS`, and MySQL-specific information-schema queries.
3. Replace transactions and locking where generated MySQL SQL differs.
4. Add a PostgreSQL PDO DSN path and convert all PDO compatibility assumptions.
5. Run migrations against a disposable Neon branch or database.
6. Validate every feature; automated smoke tests alone are insufficient.

## Persistent data

Render containers are ephemeral. Product uploads in `uploads/` and communication media in `storage/communication/` require persistent object storage or a mounted Render disk. `/tmp` is not durable.

## Vercel

Vercel is not the best deployment target for this PHP monolith. Host the complete app on Render. Vercel may be used only later for a separately rewritten static or framework frontend.
