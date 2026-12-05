import os
import sys
import mysql.connector
import psycopg

MYSQL = {
    "host": "127.0.0.1",
    "port": 3306,
    "user": "root",
    "password": "",
    "database": "inventory_db_migration_source",
}
DATABASE_URL = os.environ.get("DATABASE_URL")
if not DATABASE_URL:
    raise SystemExit("DATABASE_URL is required")

mysql = mysql.connector.connect(**MYSQL)
pg = psycopg.connect(DATABASE_URL)


def pg_type(row):
    data_type = row["DATA_TYPE"].lower()
    if data_type in ("tinyint", "smallint", "mediumint", "int", "integer"):
        return "SMALLINT" if data_type == "tinyint" else "INTEGER"
    if data_type in ("bigint",):
        return "BIGINT"
    if data_type in ("decimal", "numeric"):
        return f"NUMERIC({row['NUMERIC_PRECISION'] or 10},{row['NUMERIC_SCALE'] or 0})"
    if data_type == "float":
        return "REAL"
    if data_type == "double":
        return "DOUBLE PRECISION"
    if data_type in ("char", "varchar"):
        length = row["CHARACTER_MAXIMUM_LENGTH"]
        return f"VARCHAR({length})" if length else "TEXT"
    if data_type in ("text", "tinytext", "mediumtext", "longtext"):
        return "TEXT"
    if data_type in ("enum", "set"):
        return "TEXT"
    if data_type in ("datetime", "timestamp"):
        return "TIMESTAMP"
    if data_type == "date":
        return "DATE"
    if data_type == "time":
        return "TIME"
    if data_type in ("bit", "binary", "varbinary", "tinyblob", "blob", "mediumblob", "longblob"):
        return "BYTEA"
    if data_type in ("json",):
        return "JSONB"
    return "TEXT"

with mysql.cursor(dictionary=True) as cur:
    cur.execute("SELECT table_name FROM information_schema.tables WHERE table_schema=%s AND table_type='BASE TABLE' ORDER BY table_name", (MYSQL["database"],))
    tables = [row["table_name"] for row in cur.fetchall()]

print(f"Migrating {len(tables)} tables")

with pg.cursor() as pc:
    pc.execute("BEGIN")
    try:
        for table in tables:
            with mysql.cursor(dictionary=True) as cur:
                cur.execute("SELECT * FROM information_schema.columns WHERE table_schema=%s AND table_name=%s ORDER BY ordinal_position", (MYSQL["database"], table))
                columns = cur.fetchall()

            definitions = []
            for col in columns:
                name = col["COLUMN_NAME"]
                typ = pg_type(col)
                if col["EXTRA"] and "auto_increment" in col["EXTRA"].lower():
                    typ = "BIGSERIAL" if typ in ("BIGINT", "INTEGER") else typ
                null_sql = " " + ("NULL" if col["IS_NULLABLE"] == "YES" else "NOT NULL")
                default = ""
                if col["COLUMN_DEFAULT"] is not None:
                    val = str(col["COLUMN_DEFAULT"])
                    if val.upper() == "NULL":
                        val_sql = None
                    elif val.lower() in ("current_timestamp", "current_timestamp()"):
                        val_sql = "CURRENT_TIMESTAMP"
                    else:
                        val_sql = "'" + val.replace("'", "''") + "'"
                    if val_sql is not None:
                        default = " DEFAULT " + val_sql
                definitions.append(f'"{name}" {typ}{null_sql}{default}')

            pc.execute(f'DROP TABLE IF EXISTS "{table}" CASCADE')
            pc.execute(f'CREATE TABLE "{table}" ({", ".join(definitions)})')

            with mysql.cursor() as cur:
                cur.execute(f'SHOW COLUMNS FROM `{table}`')
                column_info = cur.fetchall()
                primary = [row[0] for row in column_info if row[3] == "PRI"]
            if primary:
                quoted = ", ".join(f'"{name}"' for name in primary)
                pc.execute(f'ALTER TABLE "{table}" ADD PRIMARY KEY ({quoted})')

            with mysql.cursor() as cur:
                cur.execute(f"SELECT * FROM `{table}`")
                source_columns = [d[0] for d in cur.description]
                rows = cur.fetchall()

            if rows:
                quoted_columns = ", ".join(f'"{name}"' for name in source_columns)
                placeholders = ", ".join(["%s"] * len(source_columns))
                pc.executemany(f'INSERT INTO "{table}" ({quoted_columns}) VALUES ({placeholders})', rows)

            with mysql.cursor(dictionary=True) as cur:
                cur.execute("SELECT COUNT(*) AS n FROM " + f'`{table}`')
                source_count = cur.fetchone()["n"]
            pg_count = pc.execute(f'Select COUNT(*) FROM "{table}"').fetchone()[0]
            if source_count != pg_count:
                raise RuntimeError(f"Row count mismatch for {table}: MySQL={source_count}, PostgreSQL={pg_count}")

            print(f"{table}: {pg_count} rows")

        pc.execute("COMMIT")
    except Exception:
        pc.execute("ROLLBACK")
        raise

pg.close()
mysql.close()
print("Migration completed successfully")
