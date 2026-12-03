import os
import secrets
import bcrypt
import psycopg

password = "POS-" + secrets.token_urlsafe(12)
hashed = bcrypt.hashpw(password.encode("utf-8"), bcrypt.gensalt()).decode("utf-8")

with psycopg.connect(os.environ["DATABASE_URL"]) as conn:
    with conn.cursor() as cur:
        cur.execute(
            "UPDATE users SET password=%s, status='active', failed_login_attempts=0, locked_until=NULL WHERE username='admin'",
            (hashed,),
        )
        if cur.rowcount != 1:
            raise RuntimeError("admin account was not found or was updated more than once")

print(password)
