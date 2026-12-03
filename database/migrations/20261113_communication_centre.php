<?php
/**
 * Communication Centre schema (Facebook Messenger / Page comments / WhatsApp Cloud API).
 *
 * Additive only: creates new comm_* tables. It never alters, truncates or deletes
 * existing customer, inventory, invoice or user records. Safe to run repeatedly.
 *
 * Run from the project folder:
 *   php database/migrations/20261113_communication_centre.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

$tables = [];

$tables['comm_accounts'] = "CREATE TABLE IF NOT EXISTS comm_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    platform ENUM('facebook','whatsapp') NOT NULL,
    external_id VARCHAR(64) NOT NULL COMMENT 'Facebook Page ID or WhatsApp phone_number_id',
    business_account_id VARCHAR(64) NULL COMMENT 'WhatsApp Business Account (WABA) ID',
    name VARCHAR(255) NULL,
    display_phone VARCHAR(40) NULL,
    access_token_enc TEXT NULL COMMENT 'Encrypted with COMM_ENCRYPTION_KEY; never sent to browsers',
    token_type VARCHAR(30) NULL,
    token_expires_at DATETIME NULL,
    token_scopes TEXT NULL,
    status ENUM('connected','token_expired','permission_error','error','disconnected') NOT NULL DEFAULT 'connected',
    last_error TEXT NULL,
    last_checked_at DATETIME NULL,
    settings JSON NULL,
    connected_by INT NULL,
    connected_at DATETIME NULL,
    disconnected_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_comm_account (platform, external_id),
    KEY idx_comm_account_status (platform, status),
    CONSTRAINT fk_comm_accounts_user FOREIGN KEY (connected_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_contacts'] = "CREATE TABLE IF NOT EXISTS comm_contacts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    platform ENUM('facebook','whatsapp') NOT NULL,
    external_id VARCHAR(64) NOT NULL COMMENT 'Messenger PSID, Facebook user id (comments) or WhatsApp wa_id',
    name VARCHAR(255) NULL,
    phone VARCHAR(40) NULL,
    profile_pic_url TEXT NULL,
    customer_id INT NULL,
    profile_fetched_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_comm_contact (account_id, external_id),
    KEY idx_comm_contact_customer (customer_id),
    KEY idx_comm_contact_phone (phone),
    CONSTRAINT fk_comm_contacts_account FOREIGN KEY (account_id) REFERENCES comm_accounts(id) ON DELETE RESTRICT,
    CONSTRAINT fk_comm_contacts_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_conversations'] = "CREATE TABLE IF NOT EXISTS comm_conversations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    contact_id INT NOT NULL,
    platform ENUM('facebook','whatsapp') NOT NULL,
    thread_type ENUM('message','comment') NOT NULL DEFAULT 'message',
    thread_key VARCHAR(191) NOT NULL COMMENT 'PSID / wa_id, or postId:userId for Page comments',
    post_id VARCHAR(100) NULL,
    post_permalink TEXT NULL,
    post_excerpt TEXT NULL,
    referral JSON NULL COMMENT 'Ad / post / link that started the conversation, when Meta provides it',
    status ENUM('pending','replied','closed') NOT NULL DEFAULT 'pending',
    unread_count INT NOT NULL DEFAULT 0,
    last_message_at DATETIME NULL,
    last_message_preview VARCHAR(255) NULL,
    last_inbound_at DATETIME NULL,
    last_outbound_at DATETIME NULL,
    assigned_user_id INT NULL,
    follow_up_status ENUM('none','required','scheduled','done') NOT NULL DEFAULT 'none',
    follow_up_at DATETIME NULL,
    sales_status ENUM('new','interested','quoted','won','lost') NOT NULL DEFAULT 'new',
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_comm_thread (account_id, thread_type, thread_key),
    KEY idx_comm_conv_last (last_message_at),
    KEY idx_comm_conv_platform (platform, last_message_at),
    KEY idx_comm_conv_status (status, last_message_at),
    KEY idx_comm_conv_unread (unread_count),
    KEY idx_comm_conv_assigned (assigned_user_id),
    KEY idx_comm_conv_contact (contact_id),
    CONSTRAINT fk_comm_conv_account FOREIGN KEY (account_id) REFERENCES comm_accounts(id) ON DELETE RESTRICT,
    CONSTRAINT fk_comm_conv_contact FOREIGN KEY (contact_id) REFERENCES comm_contacts(id) ON DELETE RESTRICT,
    CONSTRAINT fk_comm_conv_assigned FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_ai_suggestions'] = "CREATE TABLE IF NOT EXISTS comm_ai_suggestions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    conversation_id INT NOT NULL,
    requested_by INT NULL,
    suggestion TEXT NOT NULL,
    analysis JSON NULL COMMENT 'intent, products used, verified facts, items needing confirmation, warnings',
    model VARCHAR(80) NULL,
    status ENUM('generated','sent','discarded') NOT NULL DEFAULT 'generated',
    approved_by INT NULL,
    final_message_id INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_comm_ai_conv (conversation_id, created_at),
    CONSTRAINT fk_comm_ai_conv FOREIGN KEY (conversation_id) REFERENCES comm_conversations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_comm_ai_requested FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_comm_ai_approved FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_messages'] = "CREATE TABLE IF NOT EXISTS comm_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    conversation_id INT NOT NULL,
    platform ENUM('facebook','whatsapp') NOT NULL,
    direction ENUM('inbound','outbound') NOT NULL,
    external_message_id VARCHAR(191) NULL COMMENT 'Messenger mid, WhatsApp wamid or comment id',
    message_type VARCHAR(30) NOT NULL DEFAULT 'text',
    body TEXT NULL,
    payload JSON NULL,
    reply_to_external_id VARCHAR(191) NULL,
    status ENUM('received','sending','sent','delivered','read','failed') NOT NULL DEFAULT 'received',
    error_code VARCHAR(40) NULL,
    error_message TEXT NULL,
    source ENUM('customer','pos','pos_ai_approved','external') NOT NULL DEFAULT 'customer',
    sent_by_user_id INT NULL,
    ai_suggestion_id INT NULL,
    platform_timestamp DATETIME NULL,
    delivered_at DATETIME NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_comm_ext_message (platform, external_message_id),
    KEY idx_comm_msg_conv (conversation_id, id),
    KEY idx_comm_msg_status (status),
    FULLTEXT KEY ft_comm_msg_body (body),
    CONSTRAINT fk_comm_msg_conv FOREIGN KEY (conversation_id) REFERENCES comm_conversations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_comm_msg_user FOREIGN KEY (sent_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_comm_msg_ai FOREIGN KEY (ai_suggestion_id) REFERENCES comm_ai_suggestions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_attachments'] = "CREATE TABLE IF NOT EXISTS comm_attachments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    message_id INT NOT NULL,
    attachment_type VARCHAR(30) NOT NULL,
    mime_type VARCHAR(120) NULL,
    file_name VARCHAR(255) NULL,
    storage_path VARCHAR(255) NULL COMMENT 'Relative to storage/communication (not web-accessible)',
    remote_url TEXT NULL,
    external_media_id VARCHAR(191) NULL,
    size_bytes INT NULL,
    sha256 CHAR(64) NULL,
    download_status ENUM('pending','stored','failed','remote_only') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_comm_att_msg (message_id),
    CONSTRAINT fk_comm_att_msg FOREIGN KEY (message_id) REFERENCES comm_messages(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_message_status_events'] = "CREATE TABLE IF NOT EXISTS comm_message_status_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    message_id INT NULL,
    platform ENUM('facebook','whatsapp') NOT NULL,
    external_message_id VARCHAR(191) NULL,
    status VARCHAR(30) NOT NULL,
    details JSON NULL,
    occurred_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_comm_status_msg (message_id),
    KEY idx_comm_status_ext (platform, external_message_id),
    CONSTRAINT fk_comm_status_msg FOREIGN KEY (message_id) REFERENCES comm_messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_webhook_events'] = "CREATE TABLE IF NOT EXISTS comm_webhook_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    object_type VARCHAR(60) NULL,
    event_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the raw body; duplicate deliveries are ignored',
    payload MEDIUMTEXT NOT NULL,
    status ENUM('received','processed','failed','ignored') NOT NULL DEFAULT 'received',
    error TEXT NULL,
    attempts INT NOT NULL DEFAULT 0,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    UNIQUE KEY uq_comm_webhook_hash (event_hash),
    KEY idx_comm_webhook_status (status, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_conversation_products'] = "CREATE TABLE IF NOT EXISTS comm_conversation_products (
    conversation_id INT NOT NULL,
    product_id INT NOT NULL,
    source ENUM('manual','ai','quote') NOT NULL DEFAULT 'manual',
    added_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (conversation_id, product_id),
    KEY idx_comm_cp_product (product_id),
    CONSTRAINT fk_comm_cp_conv FOREIGN KEY (conversation_id) REFERENCES comm_conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_comm_cp_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_comm_cp_user FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_wa_templates'] = "CREATE TABLE IF NOT EXISTS comm_wa_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    template_id VARCHAR(64) NULL,
    name VARCHAR(512) NOT NULL,
    language VARCHAR(20) NOT NULL,
    category VARCHAR(40) NULL,
    status VARCHAR(30) NOT NULL,
    components JSON NULL,
    synced_at DATETIME NOT NULL,
    UNIQUE KEY uq_comm_template (account_id, name(191), language),
    CONSTRAINT fk_comm_tpl_account FOREIGN KEY (account_id) REFERENCES comm_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_settings'] = "CREATE TABLE IF NOT EXISTS comm_settings (
    setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL,
    updated_by INT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_comm_settings_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

$tables['comm_audit_log'] ="CREATE TABLE IF NOT EXISTS comm_audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    action VARCHAR(60) NOT NULL,
    account_id INT NULL,
    conversation_id INT NULL,
    message_id INT NULL,
    details JSON NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_comm_audit_user (user_id, created_at),
    KEY idx_comm_audit_conv (conversation_id, created_at),
    KEY idx_comm_audit_action (action, created_at),
    CONSTRAINT fk_comm_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

try {
    $db = (new Database())->getConnection();

    // customers is normally created on first use by api/get_customers.php; make sure the FK target exists.
    $db->exec("CREATE TABLE IF NOT EXISTS customers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        email VARCHAR(255) DEFAULT NULL,
        phone VARCHAR(30) DEFAULT NULL,
        address TEXT DEFAULT NULL,
        total_invoices INT NOT NULL DEFAULT 0,
        total_spent DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_name (name)
    )");

    foreach ($tables as $name => $sql) {
        $exists = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $exists->execute([$name]);
        $already = (int)$exists->fetchColumn() > 0;
        $db->exec($sql);
        echo ($already ? "  exists   " : "  created  ") . $name . PHP_EOL;
    }

    echo "Communication Centre tables are ready. No existing POS records were changed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
