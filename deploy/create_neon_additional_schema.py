import os
import psycopg

DATABASE_URL = os.environ["DATABASE_URL"]

sql_statements = [
"""CREATE TABLE IF NOT EXISTS customers (
 id BIGSERIAL PRIMARY KEY, name VARCHAR(255) NOT NOT NULL, email VARCHAR(255), phone VARCHAR(30), address TEXT,
 total_invoices INTEGER NOT NULL DEFAULT 0, total_spent NUMERIC(14,2) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)""".replace("NOT NOT", "NOT"),
"""CREATE TABLE IF NOT EXISTS business_adviser_profile (
 id SMALLINT PRIMARY KEY, business_type VARCHAR(100), location VARCHAR(120), offerings TEXT, target_customers TEXT,
 investment_budget NUMERIC(12,2), challenges TEXT, short_term_goals TEXT, long_term_goals TEXT,
 currency VARCHAR(5) NOT NULL DEFAULT 'USD', updated_by INTEGER, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_business_adviser_profile_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS inventory_request_tokens (
 request_token CHAR(64) PRIMARY KEY, product_id INTEGER NOT NULL, action VARCHAR(20) NOT NULL, quantity INTEGER NOT NULL,
 user_id INTEGER, stock_before INTEGER, stock_after INTEGER, created_at TIMESTAMP
)""",
"""CREATE TABLE IF NOT EXISTS comm_accounts (
 id BIGSERIAL PRIMARY KEY, platform TEXT NOT NULL, external_id VARCHAR(64) NOT NULL,
 business_account_id VARCHAR(64), name VARCHAR(255), display_phone VARCHAR(40), access_token_enc TEXT,
 token_type VARCHAR(30), token_expires_at TIMESTAMP, token_scopes TEXT,
 status TEXT NOT NULL DEFAULT 'connected', last_error TEXT, last_checked_at TIMESTAMP, settings JSONB,
 connected_by INTEGER, connected_at TIMESTAMP, disconnected_at TIMESTAMP,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT uq_comm_account UNIQUE (platform, external_id),
 CONSTRAINT fk_comm_accounts_user FOREIGN KEY (connected_by) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_contacts (
 id BIGSERIAL PRIMARY KEY, account_id INTEGER NOT NULL, platform TEXT NOT NULL, external_id VARCHAR(64) NOT NULL,
 name VARCHAR(255), phone VARCHAR(40), profile_pic_url TEXT, customer_id INTEGER, profile_fetched_at TIMESTAMP,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT uq_comm_contact UNIQUE (account_id, external_id),
 CONSTRAINT fk_comm_contacts_account FOREIGN KEY (account_id) REFERENCES comm_accounts(id) ON DELETE RESTRICT,
 CONSTRAINT fk_comm_contacts_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_conversations (
 id BIGSERIAL PRIMARY KEY, account_id INTEGER NOT NULL, contact_id INTEGER NOT NULL, platform TEXT NOT NULL,
 thread_type TEXT NOT NULL DEFAULT 'message', thread_key VARCHAR(191) NOT NULL, post_id VARCHAR(100),
 post_permalink TEXT, post_excerpt TEXT, referral JSONB, status TEXT NOT NULL DEFAULT 'pending', unread_count INTEGER NOT NULL DEFAULT 0,
 last_message_at TIMESTAMP, last_message_preview VARCHAR(255), last_inbound_at TIMESTAMP, last_outbound_at TIMESTAMP,
 assigned_user_id INTEGER, follow_up_status TEXT NOT NULL DEFAULT 'none', follow_up_at TIMESTAMP,
 sales_status TEXT NOT NULL DEFAULT 'new', notes TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT uq_comm_thread UNIQUE (account_id, thread_type, thread_key),
 CONSTRAINT fk_comm_conv_account FOREIGN KEY (account_id) REFERENCES comm_accounts(id) ON DELETE RESTRICT,
 CONSTRAINT fk_comm_conv_contact FOREIGN KEY (contact_id) REFERENCES comm_contacts(id) ON DELETE RESTRICT,
 CONSTRAINT fk_comm_conv_assigned FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_ai_suggestions (
 id BIGSERIAL PRIMARY KEY, conversation_id INTEGER NOT NULL, requested_by INTEGER, suggestion TEXT NOT NULL,
 analysis JSONB, model VARCHAR(80), status TEXT NOT NULL DEFAULT 'generated', approved_by INTEGER,
 final_message_id INTEGER, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_ai_conv FOREIGN KEY (conversation_id) REFERENCES comm_conversations(id) ON DELETE RESTRICT,
 CONSTRAINT fk_comm_ai_requested FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_comm_ai_approved FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_messages (
 id BIGSERIAL PRIMARY KEY, conversation_id INTEGER NOT NULL, platform TEXT NOT NULL, direction TEXT NOT NULL,
 external_message_id VARCHAR(191), message_type VARCHAR(30) NOT NULL DEFAULT 'text', body TEXT, payload JSONB,
 reply_to_external_id VARCHAR(191), status TEXT NOT NULL DEFAULT 'received', error_code VARCHAR(40), error_message TEXT,
 source TEXT NOT NULL DEFAULT 'customer', sent_by_user_id INTEGER, ai_suggestion_id INTEGER,
 platform_timestamp TIMESTAMP, delivered_at TIMESTAMP, read_at TIMESTAMP,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT uq_comm_ext_message UNIQUE (platform, external_message_id),
 CONSTRAINT fk_comm_msg_conv FOREIGN KEY (conversation_id) REFERENCES comm_conversations(id) ON DELETE RESTRICT,
 CONSTRAINT fk_comm_msg_user FOREIGN KEY (sent_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_comm_msg_ai FOREIGN KEY (ai_suggestion_id) REFERENCES comm_ai_suggestions(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_attachments (
 id BIGSERIAL PRIMARY KEY, message_id INTEGER NOT NULL, attachment_type VARCHAR(30) NOT NULL, mime_type VARCHAR(120),
 file_name VARCHAR(255), storage_path VARCHAR(255), remote_url TEXT, external_media_id VARCHAR(191), size_bytes INTEGER,
 sha256 CHAR(64), download_status TEXT NOT NULL DEFAULT 'pending', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_att_msg FOREIGN KEY (message_id) REFERENCES comm_messages(id) ON DELETE RESTRICT
)""",
"""CREATE TABLE IF NOT EXISTS comm_message_status_events (
 id BIGSERIAL PRIMARY KEY, message_id INTEGER, platform TEXT NOT NULL, external_message_id VARCHAR(191),
 status VARCHAR(30) NOT NULL, details JSONB, occurred_at TIMESTAMP, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_status_msg FOREIGN KEY (message_id) REFERENCES comm_messages(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_webhook_events (
 id BIGSERIAL PRIMARY KEY, object_type VARCHAR(60), event_hash CHAR(64) NOT NULL,
 payload TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'received', error TEXT, attempts INTEGER NOT NULL DEFAULT 0,
 received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, processed_at TIMESTAMP,
 CONSTRAINT uq_comm_webhook_hash UNIQUE (event_hash)
)""",
"""CREATE TABLE IF NOT EXISTS comm_conversation_products (
 conversation_id INTEGER NOT NULL, product_id INTEGER NOT NULL, source TEXT NOT NULL DEFAULT 'manual', added_by INTEGER,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (conversation_id, product_id),
 CONSTRAINT fk_comm_cp_conv FOREIGN KEY (conversation_id) REFERENCES comm_conversations(id) ON DELETE CASCADE,
 CONSTRAINT fk_comm_cp_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
 CONSTRAINT fk_comm_cp_user FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_wa_templates (
 id BIGSERIAL PRIMARY KEY, account_id INTEGER NOT NULL, template_id VARCHAR(64), name VARCHAR(512) NOT NULL,
 language VARCHAR(20) NOT NULL, category VARCHAR(40), status VARCHAR(30) NOT NULL, components JSONB, synced_at TIMESTAMP NOT NULL,
 CONSTRAINT uq_comm_template UNIQUE (account_id, name, language),
 CONSTRAINT fk_comm_tpl_account FOREIGN KEY (account_id) REFERENCES comm_accounts(id) ON DELETE CASCADE
)""",
"""CREATE TABLE IF NOT EXISTS comm_settings (
 setting_key VARCHAR(80) PRIMARY KEY, setting_value TEXT, updated_by INTEGER,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_settings_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_audit_log (
 id BIGSERIAL PRIMARY KEY, user_id INTEGER, action VARCHAR(60) NOT NULL, account_id INTEGER,
 conversation_id INTEGER, message_id INTEGER, details JSONB, ip_address VARCHAR(45), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
)""",
"""CREATE TABLE IF NOT EXISTS comm_webchat_messages (
 id BIGSERIAL PRIMARY KEY, session_id VARCHAR(64) NOT NULL, role VARCHAR(20) NOT NULL,
 body TEXT NOT NULL, ip_hash VARCHAR(64), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)""",
"""CREATE TABLE IF NOT EXISTS comm_adverts (
 id BIGSERIAL PRIMARY KEY, product_id INTEGER, product_name VARCHAR(255) NOT NULL, price NUMERIC(10,2),
 channel TEXT NOT NULL, account_id INTEGER, conversation_id INTEGER, message_id INTEGER, caption TEXT,
 status TEXT NOT NULL, external_id VARCHAR(191), permalink VARCHAR(500), error_message TEXT,
 created_by INTEGER, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)""",
"""CREATE TABLE IF NOT EXISTS marketplace_listings (
 id BIGSERIAL PRIMARY KEY, product_id INTEGER, product_name VARCHAR(255) NOT NULL,
 listing_type TEXT NOT NULL DEFAULT 'item', title VARCHAR(150) NOT NULL, price NUMERIC(12,2), currency VARCHAR(12),
 item_condition VARCHAR(40), category_hint VARCHAR(100), description TEXT, tags VARCHAR(600),
 status TEXT NOT NULL DEFAULT 'draft', listing_url VARCHAR(500), listed_at TIMESTAMP, removed_at TIMESTAMP,
 created_by INTEGER, updated_by INTEGER, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)""",
"""ALTER TABLE products ADD COLUMN IF NOT EXISTS is_active INTEGER NOT NULL DEFAULT 1""",
"""ALTER TABLE products ADD COLUMN IF NOT EXISTS description TEXT""",
"""ALTER TABLE inventory_logs ADD COLUMN IF NOT EXISTS stock_before INTEGER""",
"""ALTER TABLE inventory_logs ADD COLUMN IF NOT EXISTS stock_after INTEGER""",
"""ALTER TABLE inventory_logs ADD COLUMN IF NOT EXISTS request_token VARCHAR(64)""",
"""ALTER TABLE users ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP""",
"""ALTER TABLE users ADD COLUMN IF NOT EXISTS status VARCHAR(20) DEFAULT 'active'""",
"""ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_token VARCHAR(255)""",
"""ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_token_expiry TIMESTAMP""",
"""CREATE UNIQUE INDEX IF NOT EXISTS uq_inventory_logs_request_token ON inventory_logs(request_token)""",
"""INSERT INTO inventory_request_tokens (request_token, product_id, action, quantity, user_id, stock_before, stock_after, created_at)
SELECT request_token, product_id, action, quantity, user_id, stock_before, stock_after, created_at
FROM inventory_logs WHERE request_token IS NOT NULL
ON CONFLICT (request_token) DO NOTHING""",
]

with psycopg.connect(DATABASE_URL) as conn:
    with conn.cursor() as cur:
        for statement in sql_statements:
            cur.execute(statement)
print(f"Created/verified {len(sql_statements)} Neon schema operations")
