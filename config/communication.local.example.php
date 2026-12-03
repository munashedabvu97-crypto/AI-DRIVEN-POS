<?php
/**
 * Communication Centre server configuration (example).
 * Copy to config/communication.local.php and fill in. Environment variables with the
 * same names take precedence. This file must never be committed, shared or served.
 */
return [
    // Meta App Dashboard → App settings → Basic
    'META_APP_ID' => '',
    'META_APP_SECRET' => '',
    // Any long random string; type the same value into the Meta webhook "Verify token" field.
    'META_WEBHOOK_VERIFY_TOKEN' => '',
    // Public HTTPS address of this POS, without trailing slash, e.g. https://pos.example.co.zw
    'APP_BASE_URL' => '',
    // Graph API version used for all calls.
    'META_GRAPH_VERSION' => 'v24.0',
    // base64 of 32 random bytes: php -r "echo base64_encode(random_bytes(32));"
    // Encrypts stored Page/WhatsApp tokens. If lost, reconnect the accounts (history is not affected).
    'COMM_ENCRYPTION_KEY' => '',
    // Optional: only if WhatsApp uses a different Meta app than the Facebook Page.
    'WHATSAPP_APP_SECRET' => '',
    // Optional: '1' to send appsecret_proof with every Graph call (enable if "Require App Secret" is on).
    'COMM_USE_APPSECRET_PROOF' => '0',
    // Optional: AI drafts. Leave empty to reuse the OPENAI_API_KEY environment variable.
    'OPENAI_API_KEY' => '',
];
