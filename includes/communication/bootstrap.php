<?php
/**
 * Communication Centre core: configuration, secret encryption, permissions,
 * audit logging and shared helpers.
 *
 * Secrets (Meta app secret, verify token, encryption key) come from environment
 * variables or config/communication.local.php — never from the database and
 * never sent to the browser. Page / WhatsApp access tokens obtained at runtime
 * are stored encrypted (libsodium secretbox) in comm_accounts.access_token_enc.
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/permissions.php';

const COMM_DEFAULT_GRAPH_VERSION = 'v24.0';
const COMM_STORAGE_DIR = __DIR__ . '/../../storage/communication';
const COMM_MAX_MEDIA_BYTES = 26214400; // 25 MB

/** Read a configuration value: environment first, then config/communication.local.php. */
function commConfig(string $key, ?string $default = null): ?string
{
    $env = getenv($key);
    if ($env !== false && trim($env) !== '') {
        return trim($env);
    }
    static $local = null;
    if ($local === null) {
        $file = __DIR__ . '/../../config/communication.local.php';
        $local = is_file($file) ? (include $file) : [];
        if (!is_array($local)) {
            $local = [];
        }
    }
    $value = $local[$key] ?? null;
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_scalar($value) && trim((string)$value) !== '') {
        return trim((string)$value);
    }
    // Finally, values an administrator entered on the Communication Settings page.
    // The app secret is stored encrypted with COMM_ENCRYPTION_KEY (which itself never lives in the database).
    if (isset(COMM_DB_CONFIG_KEYS[$key])) {
        $stored = commSetting('cfg_' . strtolower($key));
        if ($stored !== null && $stored !== '') {
            return COMM_DB_CONFIG_KEYS[$key] ? commDecrypt($stored) : $stored;
        }
    }
    return $default;
}

/** Configuration keys that may be entered in the admin UI => whether the value is stored encrypted. */
const COMM_DB_CONFIG_KEYS = [
    'META_APP_ID' => false,
    'META_APP_SECRET' => true,
    'APP_BASE_URL' => false,
    'OPENAI_API_KEY' => true,
    'META_LOGIN_CONFIG_ID' => false, // Facebook Login for Business configuration (Business-type apps)
];

/** Where a configuration value comes from: 'env', 'file', 'settings' or null (not set). */
function commConfigSource(string $key): ?string
{
    $env = getenv($key);
    if ($env !== false && trim($env) !== '') {
        return 'env';
    }
    $file = __DIR__ . '/../../config/communication.local.php';
    $local = is_file($file) ? (include $file) : [];
    if (is_array($local) && is_scalar($local[$key] ?? null) && trim((string)$local[$key]) !== '') {
        return 'file';
    }
    return isset(COMM_DB_CONFIG_KEYS[$key]) && commSetting('cfg_' . strtolower($key)) ? 'settings' : null;
}

function commGraphVersion(): string
{
    $version = commConfig('META_GRAPH_VERSION', COMM_DEFAULT_GRAPH_VERSION);
    return preg_match('/^v\d+\.\d+$/', $version) ? $version : COMM_DEFAULT_GRAPH_VERSION;
}

/**
 * Host names the visitor's browser may be using for this request: the Host header and, behind a proxy or
 * ngrok's --host-header rewrite (which replaces Host with the local site name), X-Forwarded-Host.
 * Lower-case, without port. Used only for "which address is this page on?" decisions, never for authorisation.
 */
function commRequestHosts(): array
{
    $hosts = [];
    foreach ([$_SERVER['HTTP_X_FORWARDED_HOST'] ?? '', $_SERVER['HTTP_HOST'] ?? ''] as $value) {
        $first = strtolower(trim(explode(',', (string)$value)[0]));
        $first = (string)preg_replace('/:\d+$/', '', $first);
        if ($first !== '') {
            $hosts[] = $first;
        }
    }
    return array_values(array_unique($hosts));
}

/** Public HTTPS base URL used for webhooks and the Facebook Login redirect. */
function commBaseUrl(): string
{
    $configured = commConfig('APP_BASE_URL');
    if ($configured) {
        return rtrim($configured, '/');
    }
    // Render (and other proxies) end HTTPS before Apache and report it in X-Forwarded-Proto.
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $dir = preg_replace('#/(api|webhooks)$#', '', $dir);
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/** A PDO connection whose session time zone matches PHP, so NOW() and DATETIME values agree. */
function commDb(): PDO
{
    static $db = null;
    if ($db === null) {
        $db = (new Database())->getConnection('comm'); // own connection: the settings below stay here
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec("SET time_zone = '" . date('P') . "'");
    }
    return $db;
}

function commNow(): string
{
    return date('Y-m-d H:i:s');
}

/** Convert a stored DATETIME/TIMESTAMP (PHP time zone) into ISO-8601 for the browser. */
function commIso(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    $ts = strtotime($value);
    return $ts === false ? null : date('c', $ts);
}

// ---------------------------------------------------------------------------
// Secret encryption
// ---------------------------------------------------------------------------

function commEncryptionKey(): ?string
{
    $raw = commConfig('COMM_ENCRYPTION_KEY');
    if (!$raw) {
        return null;
    }
    $key = base64_decode($raw, true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        error_log('COMM_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
        return null;
    }
    return $key;
}

function commEncrypt(string $plain): string
{
    $key = commEncryptionKey();
    if ($key === null) {
        throw new RuntimeException('COMM_ENCRYPTION_KEY is not configured. Access tokens cannot be stored securely.');
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
}

function commDecrypt(?string $stored): ?string
{
    if ($stored === null || $stored === '' || strpos($stored, 'v1:') !== 0) {
        return null;
    }
    $key = commEncryptionKey();
    if ($key === null) {
        return null;
    }
    $bin = base64_decode(substr($stored, 3), true);
    if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return null;
    }
    $plain = sodium_crypto_secretbox_open(
        substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        $key
    );
    return $plain === false ? null : $plain;
}

// ---------------------------------------------------------------------------
// Settings (non-secret, editable by administrators)
// ---------------------------------------------------------------------------

function commSetting(string $key, ?string $default = null): ?string
{
    $cache = &$GLOBALS['__comm_settings_cache'];
    if ($cache === null) {
        $cache = [];
        try {
            foreach (commDb()->query('SELECT setting_key, setting_value FROM comm_settings') as $row) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {
            error_log('comm_settings unavailable: ' . $e->getMessage());
        }
    }
    $value = $cache[$key] ?? null;
    return ($value === null || $value === '') ? $default : $value;
}

function commSaveSetting(string $key, ?string $value, ?int $userId): void
{
    $stmt = commDb()->prepare(
        'INSERT INTO comm_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
         ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value, updated_by = EXCLUDED.updated_by'
    );
    $stmt->execute([$key, $value, $userId]);
    $GLOBALS['__comm_settings_cache'] = null; // re-read on next commSetting()
}

/** Display currency: Communication setting, then Business Adviser profile, then USD. */
function commCurrency(): string
{
    $currency = commSetting('currency');
    if ($currency) {
        return $currency;
    }
    try {
        $value = commDb()->query('SELECT currency FROM business_adviser_profile WHERE id = 1')->fetchColumn();
        if (is_string($value) && trim($value) !== '' && $value !== 'OTHER') {
            return trim($value);
        }
    } catch (Throwable $e) {
        // Business Adviser profile table may not exist yet.
    }
    return 'USD';
}

// ---------------------------------------------------------------------------
// Audit log & notifications
// ---------------------------------------------------------------------------

function commAudit(string $action, array $details = [], ?int $conversationId = null, ?int $messageId = null, ?int $accountId = null, ?int $userId = null): void
{
    try {
        $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        $stmt = commDb()->prepare(
            'INSERT INTO comm_audit_log (user_id, action, account_id, conversation_id, message_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            substr($action, 0, 60),
            $accountId,
            $conversationId,
            $messageId,
            $details ? json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) : null,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('Communication audit log failed: ' . $e->getMessage());
    }
}

/**
 * Create a POS notification for each user who may view the Communication Centre.
 * Message bodies are deliberately not copied into notifications.
 */
function commNotifyStaff(string $title, string $message, string $priority = 'medium', ?string $actionUrl = 'communication_centre.php', bool $adminsOnly = false): void
{
    try {
        $db = commDb();
        $ids = $db->query("SELECT id FROM users WHERE role = 'admin' AND (status IS NULL OR status = 'active')")->fetchAll(PDO::FETCH_COLUMN);
        if (!$adminsOnly) {
            $ids = array_merge(
                $ids,
                $db->query("SELECT id FROM users WHERE role = 'manager' AND (status IS NULL OR status = 'active')")->fetchAll(PDO::FETCH_COLUMN),
                $db->query("SELECT u.id FROM users u JOIN user_permissions p ON p.user_id = u.id
                            WHERE p.permission IN ('comm_view','comm_reply') AND (u.status IS NULL OR u.status = 'active')")->fetchAll(PDO::FETCH_COLUMN)
            );
        }
        $stmt = $db->prepare('INSERT INTO notifications (type, title, message, user_id, priority, action_url) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $stmt->execute(['system', substr($title, 0, 255), $message, $id, $priority, $actionUrl]);
        }
    } catch (Throwable $e) {
        error_log('Communication notification failed: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------------------

function commJson($value): ?string
{
    if ($value === null) {
        return null;
    }
    $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === false ? null : $encoded;
}

function commPreview(?string $text, int $length = 120): string
{
    $text = trim(preg_replace('/\s+/u', ' ', (string)$text));
    return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
}

function commDigits(?string $phone): string
{
    return preg_replace('/\D+/', '', (string)$phone);
}

/** Configuration checklist for the settings page (booleans only — never values). */
function commConfigStatus(): array
{
    return [
        'meta_app_id' => (bool)commConfig('META_APP_ID'),
        'meta_app_secret' => (bool)commConfig('META_APP_SECRET'),
        'webhook_verify_token' => (bool)commConfig('META_WEBHOOK_VERIFY_TOKEN'),
        'encryption_key' => commEncryptionKey() !== null,
        'app_base_url' => (bool)commConfig('APP_BASE_URL'),
        'app_base_url_https' => strpos((string)commConfig('APP_BASE_URL'), 'https://') === 0,
        'openai_key' => trim((string)getenv('OPENAI_API_KEY')) !== '' || (bool)commConfig('OPENAI_API_KEY'),
        'curl' => function_exists('curl_init'),
        'sodium' => function_exists('sodium_crypto_secretbox'),
        'storage_writable' => commEnsureStorage(),
    ];
}

function commEnsureStorage(): bool
{
    if (!is_dir(COMM_STORAGE_DIR) && !@mkdir(COMM_STORAGE_DIR, 0750, true)) {
        return false;
    }
    return is_writable(COMM_STORAGE_DIR);
}
