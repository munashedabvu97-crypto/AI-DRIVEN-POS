<?php
require_once __DIR__ . '/postgresql_compat.php';

// Settings can come from a .env file in the project folder (KEY=value per line), so a copy of this
// folder connects to the same database without extra setup. Real environment variables (Render) win.
// .env holds the database password: it is kept out of git (.gitignore).
(function () {
    $file = dirname(__DIR__) . '/.env';
    if (!is_readable($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if ($key !== '' && getenv($key) === false) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
        }
    }
})();

// The shop's local time zone, used by PHP and by the database session so "today", receipts
// and record timestamps match the shop's clock (servers such as Render and Neon run on UTC).
// Override with the APP_TIMEZONE environment variable.
if (!defined('APP_TIMEZONE')) {
    $appTimezone = getenv('APP_TIMEZONE') ?: 'Africa/Harare';
    if (!@date_default_timezone_set($appTimezone)) {
        date_default_timezone_set('UTC');
    }
    define('APP_TIMEZONE', date_default_timezone_get());
}

class Database {
    private $host = "localhost";
    private $port = "3306";
    private $db_name = "inventory_db";
    private $username = "root";
    private $password = "";
    public $conn;

    /**
     * Connections already opened in this request, by channel. Pages, the navbar, the sidebar and
     * the session checks all call (new Database())->getConnection(); opening a fresh database
     * connection each time (TLS handshake + login, across regions to Neon) made every page slow.
     */
    private static $shared = [];

    /**
     * @param string $channel Callers that change connection settings (fetch mode, time zone) pass
     *                        their own channel so the change cannot leak into the rest of the app.
     */
    public function getConnection(string $channel = 'main') {
        if (isset(self::$shared[$channel])) {
            return $this->conn = self::$shared[$channel];
        }
        $this->conn = null;

        try {
            $host = getenv("DB_HOST") ?: $this->host;
            $port = getenv("DB_PORT") ?: $this->port;
            $db_name = getenv("DB_NAME") ?: $this->db_name;
            $username = getenv("DB_USER") ?: $this->username;
            $password = getenv("DB_PASSWORD");
            if ($password === false) {
                $password = $this->password;
            }

            $databaseUrl = getenv("DATABASE_URL");
            $databaseDriver = strtolower((string)(getenv("DB_DRIVER") ?: ''));

            if ($databaseUrl && ($databaseDriver === '' || $databaseDriver === 'postgres' || $databaseDriver === 'postgresql')) {
                $url = parse_url($databaseUrl);
                $pgHost = $url['host'] ?? '';
                $pgPort = $url['port'] ?? 5432;
                $pgDatabase = isset($url['path']) ? ltrim($url['path'], '/') : 'neondb';
                $pgUser = isset($url['user']) ? rawurldecode($url['user']) : '';
                $pgPassword = isset($url['pass']) ? rawurldecode($url['pass']) : '';
                parse_str($url['query'] ?? '', $pgOptions);
                $sslMode = $pgOptions['sslmode'] ?? 'require';
                $dsn = "pgsql:host=" . $pgHost . ";port=" . $pgPort . ";dbname=" . $pgDatabase . ";sslmode=" . $sslMode;
                // Neon connection strings add channel_binding=require; honour it when given.
                if (isset($pgOptions['channel_binding']) && preg_match('/^(disable|prefer|require)$/', $pgOptions['channel_binding'])) {
                    $dsn .= ";channel_binding=" . $pgOptions['channel_binding'];
                }

                $options = [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    // One network round trip per query instead of two (prepare, then execute).
                    PDO::ATTR_EMULATE_PREPARES => getenv('DB_EMULATE_PREPARES') !== '0',
                ];
                // Keep the connection open between requests in each web worker, so most page loads
                // skip the connection setup entirely. DB_PERSISTENT=0 turns this off.
                $persistent = getenv('DB_PERSISTENT') !== '0';
                if ($persistent) {
                    $options[PDO::ATTR_PERSISTENT] = 'pos-' . $channel;
                }
                $this->conn = new PostgreSQLPDO($dsn, $pgUser, $pgPassword, $options);
                try {
                    // Also checks a kept-open connection still works (Neon closes idle ones).
                    $this->conn->exec("SET TIME ZONE " . $this->conn->quote(APP_TIMEZONE));
                } catch (PDOException $stale) {
                    if (!$persistent) {
                        throw $stale;
                    }
                    unset($options[PDO::ATTR_PERSISTENT]);
                    $this->conn = new PostgreSQLPDO($dsn, $pgUser, $pgPassword, $options);
                    $this->conn->exec("SET TIME ZONE " . $this->conn->quote(APP_TIMEZONE));
                }
            } else {
                $this->conn = new PDO(
                    "mysql:host=" . $host . ";port=" . $port . ";dbname=" . $db_name . ";charset=utf8mb4",
                    $username,
                    $password
                );
                $this->conn->exec("SET time_zone = '" . date('P') . "'");
            }

            $this->conn->setAttribute(
                PDO::ATTR_ERRMODE,
                PDO::ERRMODE_EXCEPTION
            );

            // Ensure notifications table exists
            $this->initializeNotificationsTable();
            self::$shared[$channel] = $this->conn;

        } catch (PDOException $exception) {
            error_log("Database connection failed: " . $exception->getMessage());
            die("Database connection failed. Please check your configuration.");
        }

        return $this->conn;
    }

    private function initializeNotificationsTable() {
        if ($this->conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            return;
        }
        try {
            $this->conn->exec("CREATE TABLE IF NOT EXISTS notifications (
                id INT AUTO_INCREMENT PRIMARY KEY,
                type VARCHAR(50) NOT NULL DEFAULT 'info',
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                user_id INT NULL,
                priority ENUM('low', 'medium', 'high', 'critical') DEFAULT 'medium',
                is_read BOOLEAN DEFAULT FALSE,
                action_url VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_user_read (user_id, is_read),
                INDEX idx_created_at (created_at),
                INDEX idx_type (type)
            )");
        } catch (PDOException $e) {
            error_log("Failed to create notifications table: " . $e->getMessage());
        }
    }
}
