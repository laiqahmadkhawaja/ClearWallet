<?php
// config/schema.php - Dual-mode SQLite3 & MySQL schema + initial seed data

function ensure_schema($conn, string $driver): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $hasSettings = false;
    if ($driver === 'sqlite') {
        $res = $conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name='app_settings'");
        $hasSettings = $res && $res->num_rows > 0;
    } else {
        $res = $conn->query("SHOW TABLES LIKE 'app_settings'");
        $hasSettings = $res && $res->num_rows > 0;
    }

    if (!$hasSettings) {
        $idCol = $driver === 'sqlite'
            ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
            : 'INT AUTO_INCREMENT PRIMARY KEY';
        $tblSuffix = $driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        $queries = [
            "CREATE TABLE IF NOT EXISTS app_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT,
                updated_at VARCHAR(30) NOT NULL
            ){$tblSuffix}",

            "CREATE TABLE IF NOT EXISTS wallets (
                id {$idCol},
                uuid VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL,
                wallet_type VARCHAR(40) NOT NULL DEFAULT 'cash',
                opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0,
                is_default TINYINT(1) NOT NULL DEFAULT 0,
                updated_at VARCHAR(30) NOT NULL,
                deleted_at VARCHAR(30) NULL,
                sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
            ){$tblSuffix}",

            "CREATE TABLE IF NOT EXISTS income_sources (
                id {$idCol},
                uuid VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL,
                source_type VARCHAR(30) NOT NULL DEFAULT 'other',
                default_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
                color VARCHAR(20) NOT NULL DEFAULT '#134632',
                updated_at VARCHAR(30) NOT NULL,
                deleted_at VARCHAR(30) NULL,
                sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
            ){$tblSuffix}",

            "CREATE TABLE IF NOT EXISTS expense_categories (
                id {$idCol},
                uuid VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL,
                icon VARCHAR(40) NOT NULL DEFAULT 'tag',
                color VARCHAR(20) NOT NULL DEFAULT '#C62828',
                monthly_budget DECIMAL(14,2) NOT NULL DEFAULT 0,
                updated_at VARCHAR(30) NOT NULL,
                deleted_at VARCHAR(30) NULL,
                sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
            ){$tblSuffix}",

            "CREATE TABLE IF NOT EXISTS receivables (
                id {$idCol},
                uuid VARCHAR(64) NOT NULL UNIQUE,
                payer_name VARCHAR(160) NOT NULL,
                source_uuid VARCHAR(64) NULL,
                expected_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
                received_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
                due_date VARCHAR(20) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                notes TEXT NULL,
                created_at VARCHAR(30) NOT NULL,
                updated_at VARCHAR(30) NOT NULL,
                deleted_at VARCHAR(30) NULL,
                sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
            ){$tblSuffix}",

            "CREATE TABLE IF NOT EXISTS transactions (
                id {$idCol},
                uuid VARCHAR(64) NOT NULL UNIQUE,
                tx_type VARCHAR(20) NOT NULL,
                amount DECIMAL(14,2) NOT NULL,
                wallet_uuid VARCHAR(64) NOT NULL,
                source_uuid VARCHAR(64) NULL,
                category_uuid VARCHAR(64) NULL,
                receivable_uuid VARCHAR(64) NULL,
                payable_uuid VARCHAR(64) NULL,
                tx_date VARCHAR(20) NOT NULL,
                notes TEXT NULL,
                created_at VARCHAR(30) NOT NULL,
                updated_at VARCHAR(30) NOT NULL,
                deleted_at VARCHAR(30) NULL,
                sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
            ){$tblSuffix}",
        ];

        foreach ($queries as $sql) {
            if (!$conn->query($sql)) {
                throw new RuntimeException('Schema error: ' . $conn->error);
            }
        }

        seed_defaults($conn);
    }

    ensure_payables_upgrade($conn, $driver);
    ensure_v2_upgrade($conn, $driver);
    ensure_multitenant_upgrade($conn, $driver);
}

function ensure_column_exists($conn, string $driver, string $table, string $column, string $definition): void {
    $hasCol = false;
    if ($driver === 'sqlite') {
        $cols = $conn->query("PRAGMA table_info({$table})");
        while ($cols && ($c = $cols->fetch_assoc())) {
            if (($c['name'] ?? '') === $column) { $hasCol = true; break; }
        }
    } else {
        $cols = $conn->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
        $hasCol = $cols && $cols->num_rows > 0;
    }
    if (!$hasCol) {
        $conn->query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
}

function ensure_v2_upgrade($conn, string $driver): void {
    $idCol = $driver === 'sqlite'
        ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
        : 'INT AUTO_INCREMENT PRIMARY KEY';
    $tblSuffix = $driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $conn->query("CREATE TABLE IF NOT EXISTS parties (
        id {$idCol},
        uuid VARCHAR(64) NOT NULL UNIQUE,
        name VARCHAR(160) NOT NULL,
        phone VARCHAR(40) NULL,
        party_type VARCHAR(30) NOT NULL DEFAULT 'person',
        notes TEXT NULL,
        created_at VARCHAR(30) NOT NULL,
        updated_at VARCHAR(30) NOT NULL,
        deleted_at VARCHAR(30) NULL,
        sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
    ){$tblSuffix}");

    $conn->query("CREATE TABLE IF NOT EXISTS recurring_rules (
        id {$idCol},
        uuid VARCHAR(64) NOT NULL UNIQUE,
        title VARCHAR(160) NOT NULL,
        rule_type VARCHAR(20) NOT NULL,
        post_mode VARCHAR(20) NOT NULL DEFAULT 'pending',
        amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        wallet_uuid VARCHAR(64) NOT NULL,
        to_wallet_uuid VARCHAR(64) NULL,
        source_uuid VARCHAR(64) NULL,
        category_uuid VARCHAR(64) NULL,
        party_uuid VARCHAR(64) NULL,
        day_of_month INT NOT NULL DEFAULT 1,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        last_generated_ym VARCHAR(10) NULL,
        last_status VARCHAR(120) NULL,
        notes TEXT NULL,
        created_at VARCHAR(30) NOT NULL,
        updated_at VARCHAR(30) NOT NULL,
        deleted_at VARCHAR(30) NULL,
        sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
    ){$tblSuffix}");

    ensure_column_exists($conn, $driver, 'transactions', 'party_uuid', 'VARCHAR(64) NULL');
    ensure_column_exists($conn, $driver, 'receivables', 'party_uuid', 'VARCHAR(64) NULL');
    ensure_column_exists($conn, $driver, 'payables', 'party_uuid', 'VARCHAR(64) NULL');
}

function ensure_multitenant_upgrade($conn, string $driver): void {
    $idCol = $driver === 'sqlite'
        ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
        : 'INT AUTO_INCREMENT PRIMARY KEY';
    $tblSuffix = $driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $conn->query("CREATE TABLE IF NOT EXISTS sync_users (
        id {$idCol},
        uuid VARCHAR(64) NOT NULL UNIQUE,
        label VARCHAR(160) NOT NULL,
        sync_token VARCHAR(120) NOT NULL UNIQUE,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        last_sync_at VARCHAR(30) NULL,
        created_at VARCHAR(30) NOT NULL
    ){$tblSuffix}");

    $syncTables = [
        'wallets', 'income_sources', 'expense_categories',
        'parties', 'receivables', 'payables', 'transactions', 'recurring_rules'
    ];
    foreach ($syncTables as $tbl) {
        ensure_column_exists($conn, $driver, $tbl, 'tenant_uuid', "VARCHAR(64) NOT NULL DEFAULT 'default'");
        if ($driver === 'mysql') {
            $hasIdx = $conn->query("SHOW INDEX FROM {$tbl} WHERE Key_name = 'uniq_tenant_uuid'");
            if (!$hasIdx || $hasIdx->num_rows === 0) {
                $oldIdx = $conn->query("SHOW INDEX FROM {$tbl} WHERE Key_name = 'uuid'");
                if ($oldIdx && $oldIdx->num_rows > 0) {
                    $conn->query("ALTER TABLE {$tbl} DROP INDEX uuid");
                }
                $conn->query("ALTER TABLE {$tbl} ADD UNIQUE KEY uniq_tenant_uuid (tenant_uuid, uuid)");
            }
        }
    }
}

function ensure_payables_upgrade($conn, string $driver): void {
    $idCol = $driver === 'sqlite'
        ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
        : 'INT AUTO_INCREMENT PRIMARY KEY';
    $tblSuffix = $driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $conn->query("CREATE TABLE IF NOT EXISTS payables (
        id {$idCol},
        uuid VARCHAR(64) NOT NULL UNIQUE,
        payee_name VARCHAR(160) NOT NULL,
        category_uuid VARCHAR(64) NULL,
        expected_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        paid_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        due_date VARCHAR(20) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        notes TEXT NULL,
        created_at VARCHAR(30) NOT NULL,
        updated_at VARCHAR(30) NOT NULL,
        deleted_at VARCHAR(30) NULL,
        sync_status VARCHAR(20) NOT NULL DEFAULT 'pending'
    ){$tblSuffix}");

    $hasPayCol = false;
    if ($driver === 'sqlite') {
        $cols = $conn->query("PRAGMA table_info(transactions)");
        while ($cols && ($c = $cols->fetch_assoc())) {
            if (($c['name'] ?? '') === 'payable_uuid') { $hasPayCol = true; break; }
        }
    } else {
        $cols = $conn->query("SHOW COLUMNS FROM transactions LIKE 'payable_uuid'");
        $hasPayCol = $cols && $cols->num_rows > 0;
    }
    if (!$hasPayCol) {
        $conn->query("ALTER TABLE transactions ADD COLUMN payable_uuid VARCHAR(64) NULL");
    }
}

function seed_defaults($conn): void {
    $now = utc_now();

    $settings = [
        'app_title'        => 'ClearWallet',
        'currency_symbol'  => 'Rs.',
        'language'         => 'en',
        'pin_hash'         => '',
        'cloud_sync_url'   => '',
        'cloud_sync_token' => '',
        'last_synced_at'   => '',
    ];
    foreach ($settings as $k => $v) {
        $ek = db_esc($conn, $k);
        $ev = db_esc($conn, $v);
        $conn->query("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('{$ek}', '{$ev}', '{$now}')");
    }

    $wallets = [
        ['uuid' => 'w-cash-default', 'name' => 'Cash in Hand', 'type' => 'cash', 'default' => 1],
        ['uuid' => 'w-bank-default', 'name' => 'Bank Account', 'type' => 'bank', 'default' => 0],
        ['uuid' => 'w-mobile-default', 'name' => 'Mobile Wallet', 'type' => 'mobile', 'default' => 0],
    ];
    foreach ($wallets as $w) {
        $conn->query("INSERT INTO wallets (uuid, name, wallet_type, opening_balance, is_default, updated_at, sync_status)
                      VALUES ('{$w['uuid']}', '{$w['name']}', '{$w['type']}', 0, {$w['default']}, '{$now}', 'synced')");
    }

    $sources = [
        ['uuid' => 'src-salary',    'name' => 'Monthly Salary', 'type' => 'salary', 'color' => '#134632'],
        ['uuid' => 'src-freelance', 'name' => 'Freelance / Project', 'type' => 'other', 'color' => '#1B5E43'],
        ['uuid' => 'src-business',  'name' => 'Business / Profit', 'type' => 'other', 'color' => '#2E7D32'],
        ['uuid' => 'src-other',     'name' => 'Other Income', 'type' => 'other', 'color' => '#558B2F'],
    ];
    foreach ($sources as $s) {
        $conn->query("INSERT INTO income_sources (uuid, name, source_type, default_amount, color, updated_at, sync_status)
                      VALUES ('{$s['uuid']}', '{$s['name']}', '{$s['type']}', 0, '{$s['color']}', '{$now}', 'synced')");
    }

    $categories = [
        ['uuid' => 'cat-food',      'name' => 'Food & Groceries',  'color' => '#C62828'],
        ['uuid' => 'cat-bills',     'name' => 'Bills & Utilities', 'color' => '#AD1457'],
        ['uuid' => 'cat-transport', 'name' => 'Transport & Fuel',  'color' => '#6A1B9A'],
        ['uuid' => 'cat-rent',      'name' => 'Home & Rent',       'color' => '#283593'],
        ['uuid' => 'cat-health',    'name' => 'Health & Medical',  'color' => '#00695C'],
        ['uuid' => 'cat-family',    'name' => 'Family & Gifts',    'color' => '#EF6C00'],
        ['uuid' => 'cat-shopping',  'name' => 'Shopping',          'color' => '#4E342E'],
        ['uuid' => 'cat-misc',      'name' => 'Miscellaneous',     'color' => '#455A64'],
    ];
    foreach ($categories as $c) {
        $conn->query("INSERT INTO expense_categories (uuid, name, icon, color, monthly_budget, updated_at, sync_status)
                      VALUES ('{$c['uuid']}', '{$c['name']}', 'tag', '{$c['color']}', 0, '{$now}', 'synced')");
    }
}
