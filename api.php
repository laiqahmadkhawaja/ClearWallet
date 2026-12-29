<?php
// api.php - Unified JSON API for Offline Android (SQLite3) & Cloud Sync Server (MySQL)

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Sync-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/config/db.php';

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function get_input(): array {
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return $_POST ?: [];
}

function require_cloud_token(): void {
    if (defined('CLOUD_API_TOKEN') && CLOUD_API_TOKEN !== '') {
        $hdr = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
        if (!hash_equals(CLOUD_API_TOKEN, $hdr)) {
            json_out(['ok' => false, 'error' => 'Unauthorized sync token'], 401);
        }
    }
}

function fetch_all_assoc($res): array {
    $rows = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
    return $rows;
}

function recalc_receivable($conn, string $recUuid): void {
    $eu = db_esc($conn, $recUuid);
    $sumRes = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM transactions WHERE receivable_uuid = '{$eu}' AND tx_type = 'income' AND deleted_at IS NULL");
    $paid = 0.0;
    if ($sumRes && ($r = $sumRes->fetch_assoc())) {
        $paid = (float)$r['total_paid'];
    }
    $recRes = $conn->query("SELECT expected_amount FROM receivables WHERE uuid = '{$eu}' LIMIT 1");
    if ($recRes && ($rec = $recRes->fetch_assoc())) {
        $expected = (float)$rec['expected_amount'];
        $status = 'pending';
        if ($paid >= $expected && $expected > 0) {
            $status = 'settled';
        } elseif ($paid > 0) {
            $status = 'partial';
        }
        $now = utc_now();
        $conn->query("UPDATE receivables SET received_amount = {$paid}, status = '{$status}', updated_at = '{$now}', sync_status = 'pending' WHERE uuid = '{$eu}'");
    }
}

function recalc_payable($conn, string $payUuid): void {
    $eu = db_esc($conn, $payUuid);
    $sumRes = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM transactions WHERE payable_uuid = '{$eu}' AND tx_type = 'expense' AND deleted_at IS NULL");
    $paid = 0.0;
    if ($sumRes && ($r = $sumRes->fetch_assoc())) {
        $paid = (float)$r['total_paid'];
    }
    $payRes = $conn->query("SELECT expected_amount FROM payables WHERE uuid = '{$eu}' LIMIT 1");
    if ($payRes && ($pay = $payRes->fetch_assoc())) {
        $expected = (float)$pay['expected_amount'];
        $status = 'pending';
        if ($paid >= $expected && $expected > 0) {
            $status = 'settled';
        } elseif ($paid > 0) {
            $status = 'partial';
        }
        $now = utc_now();
        $conn->query("UPDATE payables SET paid_amount = {$paid}, status = '{$status}', updated_at = '{$now}', sync_status = 'pending' WHERE uuid = '{$eu}'");
    }
}

function compute_wallets_with_balance($conn): array {
    $wallets = fetch_all_assoc($conn->query("SELECT * FROM wallets WHERE deleted_at IS NULL ORDER BY is_default DESC, id ASC"));
    $balRes = $conn->query("SELECT wallet_uuid,
        COALESCE(SUM(CASE WHEN tx_type = 'income' THEN amount ELSE 0 END), 0) AS total_in,
        COALESCE(SUM(CASE WHEN tx_type = 'expense' THEN amount ELSE 0 END), 0) AS total_out
        FROM transactions WHERE deleted_at IS NULL GROUP BY wallet_uuid");
    $map = [];
    if ($balRes) {
        while ($b = $balRes->fetch_assoc()) {
            $map[$b['wallet_uuid']] = (float)$b['total_in'] - (float)$b['total_out'];
        }
    }
    foreach ($wallets as &$w) {
        $w['opening_balance'] = (float)$w['opening_balance'];
        $w['balance'] = round($w['opening_balance'] + ($map[$w['uuid']] ?? 0.0), 2);
    }
    unset($w);
    return $wallets;
}

function get_settings_map($conn): array {
    $rows = fetch_all_assoc($conn->query("SELECT setting_key, setting_value FROM app_settings"));
    $out = [];
    foreach ($rows as $r) {
        $out[$r['setting_key']] = $r['setting_value'];
    }
    return $out;
}

$SYNC_TABLES = [
    'wallets' => ['uuid', 'name', 'wallet_type', 'opening_balance', 'is_default', 'updated_at', 'deleted_at'],
    'income_sources' => ['uuid', 'name', 'source_type', 'default_amount', 'color', 'updated_at', 'deleted_at'],
    'expense_categories' => ['uuid', 'name', 'icon', 'color', 'monthly_budget', 'updated_at', 'deleted_at'],
    'receivables' => ['uuid', 'payer_name', 'source_uuid', 'expected_amount', 'received_amount', 'due_date', 'status', 'notes', 'created_at', 'updated_at', 'deleted_at'],
    'payables' => ['uuid', 'payee_name', 'category_uuid', 'expected_amount', 'paid_amount', 'due_date', 'status', 'notes', 'created_at', 'updated_at', 'deleted_at'],
    'transactions' => ['uuid', 'tx_type', 'amount', 'wallet_uuid', 'source_uuid', 'category_uuid', 'receivable_uuid', 'payable_uuid', 'tx_date', 'notes', 'created_at', 'updated_at', 'deleted_at'],
];

function upsert_sync_row($conn, string $table, array $cols, array $row, string $targetSyncStatus, bool $preferIncomingIfSynced = false): void {
    $uuid = db_esc($conn, $row['uuid'] ?? '');
    if ($uuid === '') return;

    $incomingUpdated = (string)($row['updated_at'] ?? utc_now());
    $existingRes = $conn->query("SELECT updated_at, sync_status FROM {$table} WHERE uuid = '{$uuid}' LIMIT 1");
    if ($existingRes && ($existing = $existingRes->fetch_assoc())) {
        $isLocalPending = ($existing['sync_status'] ?? '') === 'pending';
        if ((!$preferIncomingIfSynced || $isLocalPending) && $existing['updated_at'] >= $incomingUpdated) {
            return; // Keep newer or equal record
        }
        $sets = [];
        foreach ($cols as $c) {
            if ($c === 'uuid') continue;
            $val = $row[$c] ?? null;
            $sets[] = $val === null ? "{$c} = NULL" : "{$c} = '" . db_esc($conn, $val) . "'";
        }
        $sets[] = "sync_status = '{$targetSyncStatus}'";
        $conn->query("UPDATE {$table} SET " . implode(', ', $sets) . " WHERE uuid = '{$uuid}'");
    } else {
        $insertCols = array_merge($cols, ['sync_status']);
        $vals = [];
        foreach ($cols as $c) {
            $val = $row[$c] ?? null;
            $vals[] = $val === null ? "NULL" : "'" . db_esc($conn, $val) . "'";
        }
        $vals[] = "'{$targetSyncStatus}'";
        $conn->query("INSERT INTO {$table} (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $vals) . ")");
    }
}

try {
    $conn = app_db();
    $action = $_GET['action'] ?? '';
    $input = get_input();
    if ($action === '' && isset($input['action'])) {
        $action = (string)$input['action'];
    }

    switch ($action) {
        case 'ping':
            json_out(['ok' => true, 'driver' => app_db_driver(), 'time' => utc_now()]);

        case 'bootstrap':
            $monthStart = date('Y-m-01');
            $monthEnd   = date('Y-m-t');
            $settings   = get_settings_map($conn);
            $wallets    = compute_wallets_with_balance($conn);
            $sources    = fetch_all_assoc($conn->query("SELECT * FROM income_sources WHERE deleted_at IS NULL ORDER BY id ASC"));
            $categories = fetch_all_assoc($conn->query("SELECT * FROM expense_categories WHERE deleted_at IS NULL ORDER BY id ASC"));
            $receivables = fetch_all_assoc($conn->query("SELECT r.*, s.name AS source_name FROM receivables r LEFT JOIN income_sources s ON r.source_uuid = s.uuid WHERE r.deleted_at IS NULL ORDER BY CASE WHEN r.status = 'settled' THEN 1 ELSE 0 END, r.due_date ASC, r.id DESC"));
            foreach ($receivables as &$rec) {
                $rec['expected_amount'] = (float)$rec['expected_amount'];
                $rec['received_amount'] = (float)$rec['received_amount'];
                $rec['remaining_amount'] = max(0, round($rec['expected_amount'] - $rec['received_amount'], 2));
            }
            unset($rec);

            $payables = fetch_all_assoc($conn->query("SELECT p.*, c.name AS category_name FROM payables p LEFT JOIN expense_categories c ON p.category_uuid = c.uuid WHERE p.deleted_at IS NULL ORDER BY CASE WHEN p.status = 'settled' THEN 1 ELSE 0 END, p.due_date ASC, p.id DESC"));
            foreach ($payables as &$pay) {
                $pay['expected_amount'] = (float)$pay['expected_amount'];
                $pay['paid_amount'] = (float)$pay['paid_amount'];
                $pay['remaining_amount'] = max(0, round($pay['expected_amount'] - $pay['paid_amount'], 2));
            }
            unset($pay);

            $recent = fetch_all_assoc($conn->query("
                SELECT t.*, w.name AS wallet_name, s.name AS source_name, s.source_type, c.name AS category_name, c.color AS category_color
                FROM transactions t
                LEFT JOIN wallets w ON t.wallet_uuid = w.uuid
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid
                LEFT JOIN expense_categories c ON t.category_uuid = c.uuid
                WHERE t.deleted_at IS NULL
                ORDER BY t.tx_date DESC, t.id DESC
                LIMIT 25
            "));

            $mRes = $conn->query("
                SELECT
                    COALESCE(SUM(CASE WHEN t.tx_type='income' THEN t.amount ELSE 0 END), 0) AS month_income,
                    COALESCE(SUM(CASE WHEN t.tx_type='income' AND s.source_type='salary' THEN t.amount ELSE 0 END), 0) AS month_salary,
                    COALESCE(SUM(CASE WHEN t.tx_type='income' AND (s.source_type IS NULL OR s.source_type!='salary') THEN t.amount ELSE 0 END), 0) AS month_other_income,
                    COALESCE(SUM(CASE WHEN t.tx_type='expense' THEN t.amount ELSE 0 END), 0) AS month_expense
                FROM transactions t
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid
                WHERE t.deleted_at IS NULL AND t.tx_date >= '{$monthStart}' AND t.tx_date <= '{$monthEnd}'
            ");
            $mRow = $mRes ? $mRes->fetch_assoc() : [];

            $netBalance = 0.0;
            foreach ($wallets as $w) {
                $netBalance += $w['balance'];
            }
            $pendingRecTotal = 0.0;
            foreach ($receivables as $rec) {
                if ($rec['status'] !== 'settled') {
                    $pendingRecTotal += $rec['remaining_amount'];
                }
            }
            $pendingPayTotal = 0.0;
            foreach ($payables as $pay) {
                if ($pay['status'] !== 'settled') {
                    $pendingPayTotal += $pay['remaining_amount'];
                }
            }

            $pendingSync = 0;
            foreach (array_keys($SYNC_TABLES) as $tbl) {
                $pRes = $conn->query("SELECT COUNT(*) AS cnt FROM {$tbl} WHERE sync_status = 'pending'");
                if ($pRes && ($pr = $pRes->fetch_assoc())) {
                    $pendingSync += (int)$pr['cnt'];
                }
            }

            json_out([
                'ok' => true,
                'driver' => app_db_driver(),
                'settings' => $settings,
                'wallets' => $wallets,
                'income_sources' => $sources,
                'expense_categories' => $categories,
                'receivables' => $receivables,
                'payables' => $payables,
                'recent_transactions' => $recent,
                'summary' => [
                    'net_balance' => round($netBalance, 2),
                    'month_income' => round((float)($mRow['month_income'] ?? 0), 2),
                    'month_salary' => round((float)($mRow['month_salary'] ?? 0), 2),
                    'month_other_income' => round((float)($mRow['month_other_income'] ?? 0), 2),
                    'month_expense' => round((float)($mRow['month_expense'] ?? 0), 2),
                    'pending_receivables' => round($pendingRecTotal, 2),
                    'pending_payables' => round($pendingPayTotal, 2),
                    'pending_sync' => $pendingSync,
                ],
            ]);

        case 'save_transaction':
            $txType = ($input['tx_type'] ?? '') === 'income' ? 'income' : 'expense';
            $amount = round((float)($input['amount'] ?? 0), 2);
            if ($amount <= 0) json_out(['ok' => false, 'error' => 'Amount must be greater than 0'], 400);

            $walletUuid = db_esc($conn, $input['wallet_uuid'] ?? 'w-cash-default');
            $sourceUuid = !empty($input['source_uuid']) ? "'" . db_esc($conn, $input['source_uuid']) . "'" : 'NULL';
            $catUuid    = !empty($input['category_uuid']) ? "'" . db_esc($conn, $input['category_uuid']) . "'" : 'NULL';
            $txDate     = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $notes      = db_esc($conn, $input['notes'] ?? '');
            $now        = utc_now();
            $uuid       = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            $conn->begin_transaction();
            try {
                if ($txType === 'expense') {
                    $wRes = $conn->query("SELECT name, opening_balance FROM wallets WHERE uuid='{$walletUuid}' AND deleted_at IS NULL LIMIT 1");
                    $wRow = $wRes ? $wRes->fetch_assoc() : null;
                    if (!$wRow) {
                        $conn->rollback();
                        json_out(['ok' => false, 'error' => 'Wallet not found'], 400);
                    }
                    $excludeClause = $uuid !== '' ? " AND uuid != '{$uuid}'" : '';
                    $balSql = "SELECT
                        COALESCE(SUM(CASE WHEN tx_type='income' THEN amount ELSE 0 END), 0) -
                        COALESCE(SUM(CASE WHEN tx_type='expense' THEN amount ELSE 0 END), 0) AS net
                        FROM transactions WHERE wallet_uuid='{$walletUuid}' AND deleted_at IS NULL{$excludeClause}";
                    $balRow = $conn->query($balSql)->fetch_assoc();
                    $avail = round((float)$wRow['opening_balance'] + (float)($balRow['net'] ?? 0), 2);
                    if ($avail < $amount) {
                        $conn->rollback();
                        json_out(['ok' => false, 'error' => "Insufficient balance in {$wRow['name']} (Available: {$avail})"], 400);
                    }
                }

                if ($uuid !== '') {
                    $conn->query("UPDATE transactions SET tx_type='{$txType}', amount={$amount}, wallet_uuid='{$walletUuid}', source_uuid={$sourceUuid}, category_uuid={$catUuid}, tx_date='{$txDate}', notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO transactions (uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, tx_date, notes, created_at, updated_at, sync_status)
                                  VALUES ('{$uuid}', '{$txType}', {$amount}, '{$walletUuid}', {$sourceUuid}, {$catUuid}, NULL, '{$txDate}', '{$notes}', '{$now}', '{$now}', 'pending')");
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'delete_transaction':
            $uuid = db_esc($conn, $input['uuid'] ?? '');
            if ($uuid === '') json_out(['ok' => false, 'error' => 'Missing uuid'], 400);
            $rowRes = $conn->query("SELECT receivable_uuid, payable_uuid FROM transactions WHERE uuid = '{$uuid}' LIMIT 1");
            $row = $rowRes ? $rowRes->fetch_assoc() : [];
            $recUuid = $row['receivable_uuid'] ?? '';
            $payUuid = $row['payable_uuid'] ?? '';
            $now = utc_now();
            $conn->query("UPDATE transactions SET deleted_at = '{$now}', updated_at = '{$now}', sync_status = 'pending' WHERE uuid = '{$uuid}'");
            if ($recUuid !== '' && $recUuid !== null) {
                recalc_receivable($conn, $recUuid);
            }
            if ($payUuid !== '' && $payUuid !== null) {
                recalc_payable($conn, $payUuid);
            }
            json_out(['ok' => true]);

        case 'save_receivable':
            $payer = trim((string)($input['payer_name'] ?? ''));
            $expected = round((float)($input['expected_amount'] ?? 0), 2);
            if ($payer === '' || $expected <= 0) json_out(['ok' => false, 'error' => 'Payer and expected amount are required'], 400);

            $ep = db_esc($conn, $payer);
            $sourceUuid = !empty($input['source_uuid']) ? "'" . db_esc($conn, $input['source_uuid']) . "'" : 'NULL';
            $dueDate = !empty($input['due_date']) ? "'" . db_esc($conn, $input['due_date']) . "'" : 'NULL';
            $notes = db_esc($conn, $input['notes'] ?? '');
            $now = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            if ($uuid !== '') {
                $conn->query("UPDATE receivables SET payer_name='{$ep}', source_uuid={$sourceUuid}, expected_amount={$expected}, due_date={$dueDate}, notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                recalc_receivable($conn, $uuid);
            } else {
                $uuid = generate_uuid();
                $conn->query("INSERT INTO receivables (uuid, payer_name, source_uuid, expected_amount, received_amount, due_date, status, notes, created_at, updated_at, sync_status)
                              VALUES ('{$uuid}', '{$ep}', {$sourceUuid}, {$expected}, 0, {$dueDate}, 'pending', '{$notes}', '{$now}', '{$now}', 'pending')");
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'receive_payment':
            $recUuid = db_esc($conn, $input['receivable_uuid'] ?? '');
            $amount  = round((float)($input['amount'] ?? 0), 2);
            if ($recUuid === '' || $amount <= 0) json_out(['ok' => false, 'error' => 'Invalid receivable or amount'], 400);

            $recRes = $conn->query("SELECT * FROM receivables WHERE uuid = '{$recUuid}' AND deleted_at IS NULL LIMIT 1");
            $rec = $recRes ? $recRes->fetch_assoc() : null;
            if (!$rec) json_out(['ok' => false, 'error' => 'Receivable not found'], 404);

            $walletUuid = db_esc($conn, $input['wallet_uuid'] ?? 'w-cash-default');
            $txDate     = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $noteText   = trim((string)($input['notes'] ?? ''));
            $finalNote  = db_esc($conn, $noteText !== '' ? $noteText : ('Received from ' . $rec['payer_name']));
            $sourceUuid = !empty($rec['source_uuid']) ? "'" . db_esc($conn, $rec['source_uuid']) . "'" : "'src-other'";
            $now        = utc_now();
            $txUuid     = generate_uuid();

            $conn->begin_transaction();
            try {
                $conn->query("INSERT INTO transactions (uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$txUuid}', 'income', {$amount}, '{$walletUuid}', {$sourceUuid}, NULL, '{$recUuid}', '{$txDate}', '{$finalNote}', '{$now}', '{$now}', 'pending')");
                recalc_receivable($conn, $recUuid);
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true, 'tx_uuid' => $txUuid]);

        case 'delete_receivable':
            $uuid = db_esc($conn, $input['uuid'] ?? '');
            if ($uuid === '') json_out(['ok' => false, 'error' => 'Missing uuid'], 400);
            $now = utc_now();
            $conn->query("UPDATE receivables SET deleted_at = '{$now}', updated_at = '{$now}', sync_status = 'pending' WHERE uuid = '{$uuid}'");
            json_out(['ok' => true]);

        case 'save_payable':
            $payee = trim((string)($input['payee_name'] ?? ''));
            $expected = round((float)($input['expected_amount'] ?? 0), 2);
            if ($payee === '' || $expected <= 0) json_out(['ok' => false, 'error' => 'Payee and amount are required'], 400);

            $ep = db_esc($conn, $payee);
            $catUuid = !empty($input['category_uuid']) ? "'" . db_esc($conn, $input['category_uuid']) . "'" : 'NULL';
            $dueDate = !empty($input['due_date']) ? "'" . db_esc($conn, $input['due_date']) . "'" : 'NULL';
            $notes = db_esc($conn, $input['notes'] ?? '');
            $now = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            if ($uuid !== '') {
                $conn->query("UPDATE payables SET payee_name='{$ep}', category_uuid={$catUuid}, expected_amount={$expected}, due_date={$dueDate}, notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                recalc_payable($conn, $uuid);
            } else {
                $uuid = generate_uuid();
                $conn->query("INSERT INTO payables (uuid, payee_name, category_uuid, expected_amount, paid_amount, due_date, status, notes, created_at, updated_at, sync_status)
                              VALUES ('{$uuid}', '{$ep}', {$catUuid}, {$expected}, 0, {$dueDate}, 'pending', '{$notes}', '{$now}', '{$now}', 'pending')");
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'pay_payable':
            $payUuid = db_esc($conn, $input['payable_uuid'] ?? '');
            $amount  = round((float)($input['amount'] ?? 0), 2);
            if ($payUuid === '' || $amount <= 0) json_out(['ok' => false, 'error' => 'Invalid payable or amount'], 400);

            $payRes = $conn->query("SELECT * FROM payables WHERE uuid = '{$payUuid}' AND deleted_at IS NULL LIMIT 1");
            $pay = $payRes ? $payRes->fetch_assoc() : null;
            if (!$pay) json_out(['ok' => false, 'error' => 'Payable not found'], 404);

            $walletUuid = db_esc($conn, $input['wallet_uuid'] ?? 'w-cash-default');
            $txDate     = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $noteText   = trim((string)($input['notes'] ?? ''));
            $finalNote  = db_esc($conn, $noteText !== '' ? $noteText : ('Paid to ' . $pay['payee_name']));
            $catUuid    = !empty($pay['category_uuid']) ? "'" . db_esc($conn, $pay['category_uuid']) . "'" : "'cat-misc'";
            $now        = utc_now();
            $txUuid     = generate_uuid();

            $conn->begin_transaction();
            try {
                $wRes = $conn->query("SELECT name, opening_balance FROM wallets WHERE uuid='{$walletUuid}' AND deleted_at IS NULL LIMIT 1");
                $wRow = $wRes ? $wRes->fetch_assoc() : null;
                if (!$wRow) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => 'Wallet not found'], 400);
                }
                $balRow = $conn->query("SELECT COALESCE(SUM(CASE WHEN tx_type='income' THEN amount ELSE 0 END), 0) - COALESCE(SUM(CASE WHEN tx_type='expense' THEN amount ELSE 0 END), 0) AS net FROM transactions WHERE wallet_uuid='{$walletUuid}' AND deleted_at IS NULL")->fetch_assoc();
                $avail = round((float)$wRow['opening_balance'] + (float)($balRow['net'] ?? 0), 2);
                if ($avail < $amount) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => "Insufficient balance in {$wRow['name']} (Available: {$avail})"], 400);
                }

                $conn->query("INSERT INTO transactions (uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, payable_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$txUuid}', 'expense', {$amount}, '{$walletUuid}', NULL, {$catUuid}, NULL, '{$payUuid}', '{$txDate}', '{$finalNote}', '{$now}', '{$now}', 'pending')");
                recalc_payable($conn, $payUuid);
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true, 'tx_uuid' => $txUuid]);

        case 'delete_payable':
            $uuid = db_esc($conn, $input['uuid'] ?? '');
            if ($uuid === '') json_out(['ok' => false, 'error' => 'Missing uuid'], 400);
            $now = utc_now();
            $conn->query("UPDATE payables SET deleted_at = '{$now}', updated_at = '{$now}', sync_status = 'pending' WHERE uuid = '{$uuid}'");
            json_out(['ok' => true]);

        case 'list_ledger':
            $where = ["t.deleted_at IS NULL"];
            $type = $_GET['type'] ?? ($input['type'] ?? 'all');
            if ($type === 'income' || $type === 'expense') {
                $where[] = "t.tx_type = '{$type}'";
            }
            $sourceType = $_GET['source_type'] ?? ($input['source_type'] ?? 'all');
            if ($sourceType === 'salary') {
                $where[] = "t.tx_type = 'income' AND s.source_type = 'salary'";
            } elseif ($sourceType === 'other') {
                $where[] = "t.tx_type = 'income' AND (s.source_type IS NULL OR s.source_type != 'salary')";
            }
            $from = $_GET['from_date'] ?? ($input['from_date'] ?? '');
            $to   = $_GET['to_date'] ?? ($input['to_date'] ?? '');
            if ($from !== '') $where[] = "t.tx_date >= '" . db_esc($conn, $from) . "'";
            if ($to !== '')   $where[] = "t.tx_date <= '" . db_esc($conn, $to) . "'";
            $wUuid = trim((string)($_GET['wallet_uuid'] ?? ($input['wallet_uuid'] ?? '')));
            if ($wUuid !== '') $where[] = "t.wallet_uuid = '" . db_esc($conn, $wUuid) . "'";

            $q = trim((string)($_GET['q'] ?? ($input['q'] ?? '')));
            if ($q !== '') {
                $eq = db_esc($conn, $q);
                $where[] = "(t.notes LIKE '%{$eq}%' OR s.name LIKE '%{$eq}%' OR c.name LIKE '%{$eq}%' OR w.name LIKE '%{$eq}%')";
            }

            $sql = "SELECT t.*, w.name AS wallet_name, s.name AS source_name, s.source_type, c.name AS category_name, c.color AS category_color
                    FROM transactions t
                    LEFT JOIN wallets w ON t.wallet_uuid = w.uuid
                    LEFT JOIN income_sources s ON t.source_uuid = s.uuid
                    LEFT JOIN expense_categories c ON t.category_uuid = c.uuid
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY t.tx_date DESC, t.id DESC
                    LIMIT 300";
            $rows = fetch_all_assoc($conn->query($sql));
            json_out(['ok' => true, 'transactions' => $rows]);

        case 'get_reports':
            $from = $_GET['from_date'] ?? ($input['from_date'] ?? date('Y-m-01'));
            $to   = $_GET['to_date']   ?? ($input['to_date']   ?? date('Y-m-t'));
            $ef = db_esc($conn, $from);
            $et = db_esc($conn, $to);

            $incomeBySource = fetch_all_assoc($conn->query("
                SELECT COALESCE(s.name, 'Uncategorized') AS name, COALESCE(s.source_type, 'other') AS source_type,
                       COALESCE(s.color, '#134632') AS color, SUM(t.amount) AS total, COUNT(*) AS tx_count
                FROM transactions t
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid
                WHERE t.deleted_at IS NULL AND t.tx_type = 'income' AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$et}'
                GROUP BY t.source_uuid, s.name, s.source_type, s.color
                ORDER BY total DESC
            "));

            $expenseByCategory = fetch_all_assoc($conn->query("
                SELECT COALESCE(c.name, 'Uncategorized') AS name, COALESCE(c.color, '#C62828') AS color,
                       COALESCE(c.monthly_budget, 0) AS monthly_budget, SUM(t.amount) AS total, COUNT(*) AS tx_count
                FROM transactions t
                LEFT JOIN expense_categories c ON t.category_uuid = c.uuid
                WHERE t.deleted_at IS NULL AND t.tx_type = 'expense' AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$et}'
                GROUP BY t.category_uuid, c.name, c.color, c.monthly_budget
                ORDER BY total DESC
            "));

            $recRow = $conn->query("
                SELECT COALESCE(SUM(expected_amount), 0) AS total_expected,
                       COALESCE(SUM(received_amount), 0) AS total_received
                FROM receivables WHERE deleted_at IS NULL
            ")->fetch_assoc();

            $payRow = $conn->query("
                SELECT COALESCE(SUM(expected_amount), 0) AS total_expected,
                       COALESCE(SUM(paid_amount), 0) AS total_paid
                FROM payables WHERE deleted_at IS NULL
            ")->fetch_assoc();

            json_out([
                'ok' => true,
                'from_date' => $from,
                'to_date' => $to,
                'income_by_source' => $incomeBySource,
                'expense_by_category' => $expenseByCategory,
                'receivables_summary' => [
                    'expected' => round((float)($recRow['total_expected'] ?? 0), 2),
                    'received' => round((float)($recRow['total_received'] ?? 0), 2),
                    'remaining' => max(0, round((float)($recRow['total_expected'] ?? 0) - (float)($recRow['total_received'] ?? 0), 2)),
                ],
                'payables_summary' => [
                    'expected' => round((float)($payRow['total_expected'] ?? 0), 2),
                    'paid' => round((float)($payRow['total_paid'] ?? 0), 2),
                    'remaining' => max(0, round((float)($payRow['total_expected'] ?? 0) - (float)($payRow['total_paid'] ?? 0), 2)),
                ],
            ]);

        case 'transfer_wallet':
            $fromUuid = db_esc($conn, $input['from_wallet_uuid'] ?? '');
            $toUuid   = db_esc($conn, $input['to_wallet_uuid'] ?? '');
            $amount   = round((float)($input['amount'] ?? 0), 2);
            if ($fromUuid === '' || $toUuid === '' || $fromUuid === $toUuid || $amount <= 0) {
                json_out(['ok' => false, 'error' => 'Select two different accounts and a valid amount'], 400);
            }
            $txDate = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $notes  = trim((string)($input['notes'] ?? ''));
            $now    = utc_now();

            $conn->begin_transaction();
            try {
                $fRes = $conn->query("SELECT name, opening_balance FROM wallets WHERE uuid='{$fromUuid}' AND deleted_at IS NULL LIMIT 1");
                $tRes = $conn->query("SELECT name FROM wallets WHERE uuid='{$toUuid}' AND deleted_at IS NULL LIMIT 1");
                $fRow = $fRes ? $fRes->fetch_assoc() : null;
                $tRow = $tRes ? $tRes->fetch_assoc() : null;
                if (!$fRow || !$tRow) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => 'Account not found'], 404);
                }
                $balRow = $conn->query("SELECT COALESCE(SUM(CASE WHEN tx_type='income' THEN amount ELSE 0 END), 0) - COALESCE(SUM(CASE WHEN tx_type='expense' THEN amount ELSE 0 END), 0) AS net FROM transactions WHERE wallet_uuid='{$fromUuid}' AND deleted_at IS NULL")->fetch_assoc();
                $avail = round((float)$fRow['opening_balance'] + (float)($balRow['net'] ?? 0), 2);
                if ($avail < $amount) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => "Insufficient balance in {$fRow['name']} (Available: {$avail})"], 400);
                }
                $outNote = db_esc($conn, $notes !== '' ? "Transfer to {$tRow['name']}: {$notes}" : "Transfer to {$tRow['name']}");
                $inNote  = db_esc($conn, $notes !== '' ? "Transfer from {$fRow['name']}: {$notes}" : "Transfer from {$fRow['name']}");
                $u1 = generate_uuid();
                $u2 = generate_uuid();
                $conn->query("INSERT INTO transactions (uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$u1}', 'expense', {$amount}, '{$fromUuid}', NULL, 'cat-misc', NULL, '{$txDate}', '{$outNote}', '{$now}', '{$now}', 'pending')");
                $conn->query("INSERT INTO transactions (uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$u2}', 'income', {$amount}, '{$toUuid}', 'src-other', NULL, NULL, '{$txDate}', '{$inNote}', '{$now}', '{$now}', 'pending')");
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true]);

        case 'save_master':
            $kind = $input['kind'] ?? '';
            $op   = $input['op'] ?? 'save';
            $now  = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            $allowed = ['wallet' => 'wallets', 'source' => 'income_sources', 'category' => 'expense_categories'];
            if (!isset($allowed[$kind])) json_out(['ok' => false, 'error' => 'Invalid master kind'], 400);
            $tbl = $allowed[$kind];

            if ($op === 'delete' && $uuid !== '') {
                $conn->query("UPDATE {$tbl} SET deleted_at='{$now}', updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                json_out(['ok' => true]);
            }

            $name = trim((string)($input['name'] ?? ''));
            if ($name === '') json_out(['ok' => false, 'error' => 'Name is required'], 400);
            $en = db_esc($conn, $name);

            if ($kind === 'wallet') {
                $wType = db_esc($conn, $input['wallet_type'] ?? 'cash');
                $open  = (float)($input['opening_balance'] ?? 0);
                if ($uuid !== '') {
                    $conn->query("UPDATE wallets SET name='{$en}', wallet_type='{$wType}', opening_balance={$open}, updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO wallets (uuid, name, wallet_type, opening_balance, is_default, updated_at, sync_status) VALUES ('{$uuid}', '{$en}', '{$wType}', {$open}, 0, '{$now}', 'pending')");
                }
            } elseif ($kind === 'source') {
                $sType = ($input['source_type'] ?? '') === 'salary' ? 'salary' : 'other';
                $color = db_esc($conn, $input['color'] ?? '#134632');
                if ($uuid !== '') {
                    $conn->query("UPDATE income_sources SET name='{$en}', source_type='{$sType}', color='{$color}', updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO income_sources (uuid, name, source_type, default_amount, color, updated_at, sync_status) VALUES ('{$uuid}', '{$en}', '{$sType}', 0, '{$color}', '{$now}', 'pending')");
                }
            } else {
                $color  = db_esc($conn, $input['color'] ?? '#C62828');
                $budget = (float)($input['monthly_budget'] ?? 0);
                if ($uuid !== '') {
                    $conn->query("UPDATE expense_categories SET name='{$en}', color='{$color}', monthly_budget={$budget}, updated_at='{$now}', sync_status='pending' WHERE uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO expense_categories (uuid, name, icon, color, monthly_budget, updated_at, sync_status) VALUES ('{$uuid}', '{$en}', 'tag', '{$color}', {$budget}, '{$now}', 'pending')");
                }
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'save_settings':
            $allowedKeys = ['app_title', 'currency_symbol', 'language', 'pin_hash', 'cloud_sync_url', 'cloud_sync_token'];
            $now = utc_now();
            foreach ($allowedKeys as $k) {
                if (array_key_exists($k, $input)) {
                    $ek = db_esc($conn, $k);
                    $ev = db_esc($conn, $input[$k]);
                    $conn->query("DELETE FROM app_settings WHERE setting_key = '{$ek}'");
                    $conn->query("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('{$ek}', '{$ev}', '{$now}')");
                }
            }
            json_out(['ok' => true]);

        case 'sync_export_pending':
            $payload = [];
            foreach ($SYNC_TABLES as $tbl => $cols) {
                $payload[$tbl] = fetch_all_assoc($conn->query("SELECT " . implode(', ', $cols) . " FROM {$tbl} WHERE sync_status = 'pending'"));
            }
            json_out(['ok' => true, 'tables' => $payload]);

        case 'sync_mark_synced':
            $uuidsByTable = $input['uuids'] ?? [];
            foreach ($SYNC_TABLES as $tbl => $_cols) {
                if (!empty($uuidsByTable[$tbl]) && is_array($uuidsByTable[$tbl])) {
                    $escaped = array_map(fn($u) => "'" . db_esc($conn, $u) . "'", $uuidsByTable[$tbl]);
                    $conn->query("UPDATE {$tbl} SET sync_status = 'synced' WHERE uuid IN (" . implode(',', $escaped) . ")");
                }
            }
            $now = utc_now();
            $conn->query("DELETE FROM app_settings WHERE setting_key = 'last_synced_at'");
            $conn->query("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('last_synced_at', '{$now}', '{$now}')");
            json_out(['ok' => true, 'last_synced_at' => $now]);

        case 'sync_push':
            require_cloud_token();
            $tables = $input['tables'] ?? [];
            $accepted = [];
            $conn->begin_transaction();
            try {
                foreach ($SYNC_TABLES as $tbl => $cols) {
                    $accepted[$tbl] = [];
                    foreach (($tables[$tbl] ?? []) as $row) {
                        if (!empty($row['uuid'])) {
                            upsert_sync_row($conn, $tbl, $cols, $row, 'synced');
                            $accepted[$tbl][] = $row['uuid'];
                        }
                    }
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true, 'accepted' => $accepted, 'server_time' => utc_now()]);

        case 'sync_pull':
            require_cloud_token();
            $since = db_esc($conn, $_GET['since'] ?? ($input['since'] ?? '1970-01-01 00:00:00'));
            $tables = [];
            foreach ($SYNC_TABLES as $tbl => $cols) {
                $tables[$tbl] = fetch_all_assoc($conn->query("SELECT " . implode(', ', $cols) . " FROM {$tbl} WHERE updated_at > '{$since}'"));
            }
            json_out(['ok' => true, 'tables' => $tables, 'server_time' => utc_now()]);

        case 'sync_apply_pull':
            $tables = $input['tables'] ?? [];
            $conn->begin_transaction();
            try {
                foreach ($SYNC_TABLES as $tbl => $cols) {
                    foreach (($tables[$tbl] ?? []) as $row) {
                        upsert_sync_row($conn, $tbl, $cols, $row, 'synced', true);
                    }
                }
                $now = utc_now();
                $conn->query("DELETE FROM app_settings WHERE setting_key = 'last_synced_at'");
                $conn->query("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('last_synced_at', '{$now}', '{$now}')");
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true]);

        case 'export_json':
            $dump = ['exported_at' => utc_now(), 'settings' => get_settings_map($conn)];
            foreach ($SYNC_TABLES as $tbl => $cols) {
                $dump[$tbl] = fetch_all_assoc($conn->query("SELECT " . implode(', ', $cols) . " FROM {$tbl}"));
            }
            json_out(['ok' => true, 'backup' => $dump]);

        default:
            json_out(['ok' => false, 'error' => 'Unknown action: ' . $action], 400);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 500);
}
