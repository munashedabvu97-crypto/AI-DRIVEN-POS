import os
import psycopg

with psycopg.connect(os.environ["DATABASE_URL"]) as conn:
    rows = conn.execute("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' ORDER BY table_name").fetchall()
    print([row[0] for row in rows])
    for (table_name,) in rows:
        count = conn.execute("SELECT COUNT(*) FROM " + '"' + table_name.replace('"', '""') + '"').fetchone()[0]
        print(f"{table_name}: {count} rows")
