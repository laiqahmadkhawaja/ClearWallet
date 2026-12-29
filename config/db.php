<?php
// config/db.php - Dual-mode database connection (SQLite3 offline APK + MySQL cloud/WAMP)

require_once __DIR__ . '/sqlite_mysqli.php';

$localConfig = __DIR__ . '/cloud_config.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
}

function app_db_driver(): string {
    $envDriver = getenv('APP_DB_DRIVER') ?: getenv('KIRYANA_DB_DRIVER');
    if ($envDriver) {
        return strtolower($envDriver);
    }
    if (getenv('APP_SQLITE_PATH') || getenv('KIRYANA_SQLITE_PATH')) {
        return 'sqlite';
    }
    if (defined('MYSQL_HOST') && MYSQL_HOST !== '' && extension_loaded('mysqli')) {
        return 'mysql';
    }
    return 'sqlite';
}

function app_db() {
    static $conn = null;
    if ($conn !== null) {
        return $conn;
    }

    $driver = app_db_driver();
    if ($driver === 'mysql') {
        $host = defined('MYSQL_HOST') ? MYSQL_HOST : (getenv('MYSQL_HOST') ?: '127.0.0.1');
        $user = defined('MYSQL_USER') ? MYSQL_USER : (getenv('MYSQL_USER') ?: 'root');
        $pass = defined('MYSQL_PASS') ? MYSQL_PASS : (getenv('MYSQL_PASS') ?: '');
        $name = defined('MYSQL_DB')   ? MYSQL_DB   : (getenv('MYSQL_DB') ?: 'personal_finance');
        $port = defined('MYSQL_PORT') ? (int)MYSQL_PORT : (int)(getenv('MYSQL_PORT') ?: 3306);

        $conn = @new mysqli($host, $user, $pass, $name, $port);
        if ($conn->connect_error) {
            throw new RuntimeException('MySQL connection failed: ' . $conn->connect_error);
        }
        $conn->set_charset('utf8mb4');
    } else {
        $sqlitePath = getenv('APP_SQLITE_PATH')
            ?: getenv('KIRYANA_SQLITE_PATH')
            ?: (__DIR__ . '/../database/personal_finance.db');
        $conn = new SqliteMysqliConn($sqlitePath);
        if ($conn->connect_error) {
            throw new RuntimeException('SQLite connection failed: ' . $conn->connect_error);
        }
    }

    require_once __DIR__ . '/schema.php';
    ensure_schema($conn, $driver);

    return $conn;
}

function generate_uuid(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function utc_now(): string {
    return gmdate('Y-m-d H:i:s');
}

function db_esc($conn, $val): string {
    return $conn->real_escape_string((string)$val);
}
