"""
Repair a PostgreSQL (Neon) database that was migrated from the MySQL dump.

The migration copied tables and rows but left out two things the app relies on:
  1. ID sequences were not advanced past the copied rows, so new inserts collide with
     existing ids ("duplicate key value violates unique constraint ..._pkey").
  2. MySQL UNIQUE keys were not recreated (usernames, emails, barcodes, PO numbers, ...),
     which also breaks every INSERT ... ON CONFLICT that targets them.
It also sets the database's default time zone to the shop's local zone.

Safe to run more than once. Nothing is deleted; a unique key is skipped (and reported)
if existing rows would violate it.

Usage:
    set DATABASE_URL=postgresql://...        (Windows)   export DATABASE_URL=... (bash)
    python deploy/repair_neon_schema.py --dry-run     # report only
    python deploy/repair_neon_schema.py               # apply
Optional: APP_TIMEZONE (default Africa/Harare)
"""
import os
import sys

import psycopg
from psycopg import sql

DRY_RUN = "--dry-run" in sys.argv
TIMEZONE = os.environ.get("APP_TIMEZONE", "Africa/Harare")

# table -> list of (constraint name, columns); mirrors the UNIQUE keys in database/inventory_db.sql
UNIQUE_KEYS = {
    "forecast_data": [("forecast_data_unique_product", ["product_id"])],
    "forecast_data_advanced": [("forecast_data_advanced_product_id_key", ["product_id"])],
    "locations": [("locations_code_key", ["code"])],
    "notification_settings": [("notification_settings_unique_user", ["user_id"])],
    "products": [("products_barcode_key", ["barcode"])],
    "product_locations": [("product_locations_unique_product_location", ["product_id", "location_id"])],
    "purchase_orders": [("purchase_orders_po_number_key", ["po_number"])],
    "reservations": [("reservations_reservation_id_key", ["reservation_id"])],
    "stock_transfers": [("stock_transfers_transfer_number_key", ["transfer_number"])],
    "users": [("users_email_key", ["email"]), ("users_username_key", ["username"])],
    "user_permissions": [("user_permissions_unique_user_permission", ["user_id", "permission"])],
}


def table_exists(cur, table):
    cur.execute("SELECT to_regclass(%s) IS NOT NULL", (f"public.{table}",))
    return cur.fetchone()[0]


def fix_sequences(cur):
    cur.execute(
        """SELECT c.table_name, c.column_name, pg_get_serial_sequence(quote_ident(c.table_name), c.column_name)
           FROM information_schema.columns c
           WHERE c.table_schema = 'public'
             AND pg_get_serial_sequence(quote_ident(c.table_name), c.column_name) IS NOT NULL
           ORDER BY 1"""
    )
    for table, column, seq in cur.fetchall():
        cur.execute(sql.SQL("SELECT COALESCE(MAX({}), 0) FROM {}").format(sql.Identifier(column), sql.Identifier(table)))
        max_id = cur.fetchone()[0]
        cur.execute(sql.SQL("SELECT last_value, is_called FROM {}").format(sql.SQL(seq)))
        last, called = cur.fetchone()
        next_id = last + 1 if called else last
        if next_id > max_id:
            continue
        print(f"  sequence {table}.{column}: next id {next_id} -> {max_id + 1}")
        if not DRY_RUN:
            cur.execute("SELECT setval(%s, %s, true)", (seq, max_id))


def add_unique_keys(cur):
    for table, keys in UNIQUE_KEYS.items():
        if not table_exists(cur, table):
            print(f"  skip {table}: table not found")
            continue
        for name, cols in keys:
            cur.execute(
                """SELECT 1 FROM pg_constraint k JOIN pg_class r ON r.oid = k.conrelid
                   WHERE r.relname = %s AND k.contype IN ('u', 'p')
                     AND (SELECT array_agg(a.attname::text ORDER BY a.attname)
                          FROM pg_attribute a WHERE a.attrelid = r.oid AND a.attnum = ANY(k.conkey)) = %s""",
                (table, sorted(cols)),
            )
            if cur.fetchone():
                continue  # already unique
            col_ids = sql.SQL(", ").join(sql.Identifier(c) for c in cols)
            not_null = sql.SQL(" AND ").join(sql.SQL("{} IS NOT NULL").format(sql.Identifier(c)) for c in cols)
            cur.execute(
                sql.SQL("SELECT {cols}, COUNT(*) FROM {t} WHERE {nn} GROUP BY {cols} HAVING COUNT(*) > 1 LIMIT 5").format(
                    cols=col_ids, t=sql.Identifier(table), nn=not_null
                )
            )
            dupes = cur.fetchall()
            if dupes:
                print(f"  SKIPPED unique {table}({', '.join(cols)}): duplicate values exist, e.g. {dupes}")
                continue
            print(f"  add unique {table}({', '.join(cols)})")
            if not DRY_RUN:
                cur.execute(
                    sql.SQL("ALTER TABLE {} ADD CONSTRAINT {} UNIQUE ({})").format(
                        sql.Identifier(table), sql.Identifier(name), col_ids
                    )
                )


def set_timezone(cur):
    cur.execute("SELECT current_database()")
    db = cur.fetchone()[0]
    print(f"  database {db} default time zone -> {TIMEZONE}")
    if not DRY_RUN:
        cur.execute(sql.SQL("ALTER DATABASE {} SET timezone TO {}").format(sql.Identifier(db), sql.Literal(TIMEZONE)))


def main():
    url = os.environ.get("DATABASE_URL")
    if not url:
        raise SystemExit("DATABASE_URL is required")
    print("DRY RUN - nothing will be changed" if DRY_RUN else "Applying repairs")
    with psycopg.connect(url) as conn:
        with conn.cursor() as cur:
            print("ID sequences:")
            fix_sequences(cur)
            print("Unique keys:")
            add_unique_keys(cur)
            print("Time zone:")
            set_timezone(cur)
        if DRY_RUN:
            conn.rollback()
    print("done")


if __name__ == "__main__":
    main()
