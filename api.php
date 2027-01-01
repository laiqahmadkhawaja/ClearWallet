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

function resolve_cloud_tenant($conn, array $input = [], bool $touchSync = false): string {
    if (app_db_driver() !== 'mysql') {
        return 'default';
    }
    $tok = trim((string)($_SERVER['HTTP_X_SYNC_TOKEN'] ?? ($_GET['token'] ?? ($input['token'] ?? ''))));
    if ($tok !== '') {
        $etok = db_esc($conn, $tok);
        $res = $conn->query("SELECT uuid, is_active FROM sync_users WHERE sync_token = '{$etok}' LIMIT 1");
        if ($res && ($row = $res->fetch_assoc())) {
            if (!(int)$row['is_active']) {
                json_out(['ok' => false, 'error' => 'Sync token is disabled'], 401);
            }
            if ($touchSync) {
                $now = utc_now();
                $eu = db_esc($conn, $row['uuid']);
                $conn->query("UPDATE sync_users SET last_sync_at = '{$now}' WHERE uuid = '{$eu}'");
            }
            return $row['uuid'];
        }
        if (defined('CLOUD_API_TOKEN') && CLOUD_API_TOKEN !== '' && hash_equals(CLOUD_API_TOKEN, $tok)) {
            return 'default';
        }
        json_out(['ok' => false, 'error' => 'Unauthorized sync token'], 401);
    }

    $hasUsers = false;
    $uRes = $conn->query("SELECT COUNT(*) AS cnt FROM sync_users");
    if ($uRes && ($ur = $uRes->fetch_assoc())) {
        $hasUsers = (int)$ur['cnt'] > 0;
    }
    if ($hasUsers || (defined('CLOUD_API_TOKEN') && CLOUD_API_TOKEN !== '')) {
        json_out(['ok' => false, 'error' => 'Sync token required'], 401);
    }
    return 'default';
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

function recalc_receivable($conn, string $recUuid, string $tenant = 'default'): void {
    $eu = db_esc($conn, $recUuid);
    $et = db_esc($conn, $tenant);
    $sumRes = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM transactions WHERE tenant_uuid = '{$et}' AND receivable_uuid = '{$eu}' AND tx_type = 'income' AND deleted_at IS NULL");
    $paid = 0.0;
    if ($sumRes && ($r = $sumRes->fetch_assoc())) {
        $paid = (float)$r['total_paid'];
    }
    $recRes = $conn->query("SELECT expected_amount FROM receivables WHERE tenant_uuid = '{$et}' AND uuid = '{$eu}' LIMIT 1");
    if ($recRes && ($rec = $recRes->fetch_assoc())) {
        $expected = (float)$rec['expected_amount'];
        $status = 'pending';
        if ($paid >= $expected && $expected > 0) {
            $status = 'settled';
        } elseif ($paid > 0) {
            $status = 'partial';
        }
        $now = utc_now();
        $conn->query("UPDATE receivables SET received_amount = {$paid}, status = '{$status}', updated_at = '{$now}', sync_status = 'pending' WHERE tenant_uuid = '{$et}' AND uuid = '{$eu}'");
    }
}

function recalc_payable($conn, string $payUuid, string $tenant = 'default'): void {
    $eu = db_esc($conn, $payUuid);
    $et = db_esc($conn, $tenant);
    $sumRes = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM transactions WHERE tenant_uuid = '{$et}' AND payable_uuid = '{$eu}' AND tx_type = 'expense' AND deleted_at IS NULL");
    $paid = 0.0;
    if ($sumRes && ($r = $sumRes->fetch_assoc())) {
        $paid = (float)$r['total_paid'];
    }
    $payRes = $conn->query("SELECT expected_amount FROM payables WHERE tenant_uuid = '{$et}' AND uuid = '{$eu}' LIMIT 1");
    if ($payRes && ($pay = $payRes->fetch_assoc())) {
        $expected = (float)$pay['expected_amount'];
        $status = 'pending';
        if ($paid >= $expected && $expected > 0) {
            $status = 'settled';
        } elseif ($paid > 0) {
            $status = 'partial';
        }
        $now = utc_now();
        $conn->query("UPDATE payables SET paid_amount = {$paid}, status = '{$status}', updated_at = '{$now}', sync_status = 'pending' WHERE tenant_uuid = '{$et}' AND uuid = '{$eu}'");
    }
}

function compute_wallets_with_balance($conn, string $tenant = 'default'): array {
    $et = db_esc($conn, $tenant);
    $wallets = fetch_all_assoc($conn->query("SELECT * FROM wallets WHERE tenant_uuid = '{$et}' AND deleted_at IS NULL ORDER BY is_default DESC, id ASC"));
    $balRes = $conn->query("SELECT wallet_uuid,
        COALESCE(SUM(CASE WHEN tx_type = 'income' THEN amount ELSE 0 END), 0) AS total_in,
        COALESCE(SUM(CASE WHEN tx_type = 'expense' THEN amount ELSE 0 END), 0) AS total_out
        FROM transactions WHERE tenant_uuid = '{$et}' AND deleted_at IS NULL GROUP BY wallet_uuid");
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
    'parties' => ['uuid', 'name', 'phone', 'party_type', 'notes', 'created_at', 'updated_at', 'deleted_at'],
    'receivables' => ['uuid', 'payer_name', 'source_uuid', 'party_uuid', 'expected_amount', 'received_amount', 'due_date', 'status', 'notes', 'created_at', 'updated_at', 'deleted_at'],
    'payables' => ['uuid', 'payee_name', 'category_uuid', 'party_uuid', 'expected_amount', 'paid_amount', 'due_date', 'status', 'notes', 'created_at', 'updated_at', 'deleted_at'],
    'transactions' => ['uuid', 'tx_type', 'amount', 'wallet_uuid', 'source_uuid', 'category_uuid', 'receivable_uuid', 'payable_uuid', 'party_uuid', 'tx_date', 'notes', 'created_at', 'updated_at', 'deleted_at'],
    'recurring_rules' => ['uuid', 'title', 'rule_type', 'post_mode', 'amount', 'wallet_uuid', 'to_wallet_uuid', 'source_uuid', 'category_uuid', 'party_uuid', 'day_of_month', 'is_active', 'last_generated_ym', 'last_status', 'notes', 'created_at', 'updated_at', 'deleted_at'],
];

function get_wallet_balance_info($conn, string $walletUuid, string $excludeTxUuid = '', string $tenant = 'default'): ?array {
    $ew = db_esc($conn, $walletUuid);
    $et = db_esc($conn, $tenant);
    $wRes = $conn->query("SELECT name, opening_balance FROM wallets WHERE tenant_uuid='{$et}' AND uuid='{$ew}' AND deleted_at IS NULL LIMIT 1");
    $wRow = $wRes ? $wRes->fetch_assoc() : null;
    if (!$wRow) return null;
    $excludeClause = $excludeTxUuid !== '' ? " AND uuid != '" . db_esc($conn, $excludeTxUuid) . "'" : '';
    $balSql = "SELECT
        COALESCE(SUM(CASE WHEN tx_type='income' THEN amount ELSE 0 END), 0) -
        COALESCE(SUM(CASE WHEN tx_type='expense' THEN amount ELSE 0 END), 0) AS net
        FROM transactions WHERE tenant_uuid='{$et}' AND wallet_uuid='{$ew}' AND deleted_at IS NULL{$excludeClause}";
    $balRow = $conn->query($balSql)->fetch_assoc();
    $avail = round((float)$wRow['opening_balance'] + (float)($balRow['net'] ?? 0), 2);
    return ['name' => $wRow['name'], 'available' => $avail];
}

function process_recurring_rules($conn, bool $forceAllActive = false, ?string $onlyRuleUuid = null, string $tenant = 'default'): int {
    $ym = date('Y-m');
    $todayDay = (int)date('j');
    $et = db_esc($conn, $tenant);
    $where = ["tenant_uuid = '{$et}'", "deleted_at IS NULL", "is_active = 1", "(last_generated_ym IS NULL OR last_generated_ym = '' OR last_generated_ym < '{$ym}')"];
    if (!$forceAllActive) {
        $where[] = "(day_of_month <= {$todayDay} OR (post_mode = 'pending' AND rule_type IN ('income', 'expense')))";
    }
    if ($onlyRuleUuid !== null && $onlyRuleUuid !== '') {
        $where[] = "uuid = '" . db_esc($conn, $onlyRuleUuid) . "'";
    }
    $rules = fetch_all_assoc($conn->query("SELECT * FROM recurring_rules WHERE " . implode(' AND ', $where) . " ORDER BY day_of_month ASC, id ASC"));
    if (!$rules) return 0;

    $generated = 0;
    $now = utc_now();

    foreach ($rules as $rule) {
        $rUuid = db_esc($conn, $rule['uuid']);
        $amount = round((float)$rule['amount'], 2);
        if ($amount <= 0) continue;

        $day = min(28, max(1, (int)$rule['day_of_month']));
        $txDate = sprintf('%s-%02d', $ym, $day);
        $ruleType = $rule['rule_type'];
        $postMode = $rule['post_mode'] ?: 'pending';
        $walletUuid = db_esc($conn, $rule['wallet_uuid']);
        $toWalletUuid = !empty($rule['to_wallet_uuid']) ? db_esc($conn, $rule['to_wallet_uuid']) : '';
        $sourceUuid = !empty($rule['source_uuid']) ? "'" . db_esc($conn, $rule['source_uuid']) . "'" : 'NULL';
        $catUuid = !empty($rule['category_uuid']) ? "'" . db_esc($conn, $rule['category_uuid']) . "'" : 'NULL';
        $partyUuidSql = !empty($rule['party_uuid']) ? "'" . db_esc($conn, $rule['party_uuid']) . "'" : 'NULL';

        $partyName = '';
        if (!empty($rule['party_uuid'])) {
            $epu = db_esc($conn, $rule['party_uuid']);
            $pRes = $conn->query("SELECT name FROM parties WHERE tenant_uuid='{$et}' AND uuid='{$epu}' AND deleted_at IS NULL LIMIT 1");
            if ($pRes && ($pr = $pRes->fetch_assoc())) {
                $partyName = $pr['name'];
            }
        }

        $title = trim((string)$rule['title']);
        $extraNotes = trim((string)($rule['notes'] ?? ''));
        $noteStr = $extraNotes !== '' ? "{$title} — {$extraNotes}" : "{$title} (Monthly Auto)";
        $eNote = db_esc($conn, $noteStr);
        $eLabel = db_esc($conn, $partyName !== '' ? "{$partyName} ({$title})" : $title);

        $conn->begin_transaction();
        try {
            if ($ruleType === 'transfer') {
                if ($toWalletUuid === '' || $toWalletUuid === $walletUuid) {
                    $conn->query("UPDATE recurring_rules SET last_status='Skipped: Invalid target wallet', updated_at='{$now}', sync_status='pending' WHERE uuid='{$rUuid}'");
                    $conn->commit();
                    continue;
                }
                $fromInfo = get_wallet_balance_info($conn, $walletUuid, '', $tenant);
                $toInfo = get_wallet_balance_info($conn, $toWalletUuid, '', $tenant);
                if (!$fromInfo || !$toInfo) {
                    $conn->query("UPDATE recurring_rules SET last_status='Skipped: Wallet not found', updated_at='{$now}', sync_status='pending' WHERE uuid='{$rUuid}'");
                    $conn->commit();
                    continue;
                }
                if ($fromInfo['available'] < $amount) {
                    $msg = db_esc($conn, "Skipped: Low balance in {$fromInfo['name']} ({$fromInfo['available']})");
                    $conn->query("UPDATE recurring_rules SET last_status='{$msg}', updated_at='{$now}', sync_status='pending' WHERE uuid='{$rUuid}'");
                    $conn->commit();
                    continue;
                }
                $outNote = db_esc($conn, "Auto Transfer to {$toInfo['name']}: {$title}");
                $inNote  = db_esc($conn, "Auto Transfer from {$fromInfo['name']}: {$title}");
                $u1 = generate_uuid();
                $u2 = generate_uuid();
                $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, payable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$u1}', '{$et}', 'expense', {$amount}, '{$walletUuid}', NULL, 'cat-misc', NULL, NULL, {$partyUuidSql}, '{$txDate}', '{$outNote}', '{$now}', '{$now}', 'pending')");
                $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, payable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$u2}', '{$et}', 'income', {$amount}, '{$toWalletUuid}', 'src-other', NULL, NULL, NULL, {$partyUuidSql}, '{$txDate}', '{$inNote}', '{$now}', '{$now}', 'pending')");
            } elseif ($ruleType === 'income') {
                if ($postMode === 'auto') {
                    $u = generate_uuid();
                    $src = $sourceUuid !== 'NULL' ? $sourceUuid : "'src-other'";
                    $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, payable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                                  VALUES ('{$u}', '{$et}', 'income', {$amount}, '{$walletUuid}', {$src}, NULL, NULL, NULL, {$partyUuidSql}, '{$txDate}', '{$eNote}', '{$now}', '{$now}', 'pending')");
                } else {
                    $u = generate_uuid();
                    $conn->query("INSERT INTO receivables (uuid, tenant_uuid, payer_name, source_uuid, party_uuid, expected_amount, received_amount, due_date, status, notes, created_at, updated_at, sync_status)
                                  VALUES ('{$u}', '{$et}', '{$eLabel}', {$sourceUuid}, {$partyUuidSql}, {$amount}, 0, '{$txDate}', 'pending', '{$eNote}', '{$now}', '{$now}', 'pending')");
                }
            } else { // expense
                if ($postMode === 'auto') {
                    $wInfo = get_wallet_balance_info($conn, $walletUuid, '', $tenant);
                    if (!$wInfo || $wInfo['available'] < $amount) {
                        $availTxt = $wInfo ? "{$wInfo['name']} ({$wInfo['available']})" : 'Wallet missing';
                        $msg = db_esc($conn, "Skipped: Low balance in {$availTxt}");
                        $conn->query("UPDATE recurring_rules SET last_status='{$msg}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$rUuid}'");
                        $conn->commit();
                        continue;
                    }
                    $u = generate_uuid();
                    $cat = $catUuid !== 'NULL' ? $catUuid : "'cat-misc'";
                    $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, payable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                                  VALUES ('{$u}', '{$et}', 'expense', {$amount}, '{$walletUuid}', NULL, {$cat}, NULL, NULL, {$partyUuidSql}, '{$txDate}', '{$eNote}', '{$now}', '{$now}', 'pending')");
                } else {
                    $u = generate_uuid();
                    $conn->query("INSERT INTO payables (uuid, tenant_uuid, payee_name, category_uuid, party_uuid, expected_amount, paid_amount, due_date, status, notes, created_at, updated_at, sync_status)
                                  VALUES ('{$u}', '{$et}', '{$eLabel}', {$catUuid}, {$partyUuidSql}, {$amount}, 0, '{$txDate}', 'pending', '{$eNote}', '{$now}', '{$now}', 'pending')");
                }
            }

            $conn->query("UPDATE recurring_rules SET last_generated_ym='{$ym}', last_status='ok', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$rUuid}'");
            $conn->commit();
            $generated++;
        } catch (Throwable $e) {
            $conn->rollback();
        }
    }

    return $generated;
}

function upsert_sync_row($conn, string $table, array $cols, array $row, string $targetSyncStatus, bool $preferIncomingIfSynced = false, string $tenant = 'default'): void {
    $uuid = db_esc($conn, $row['uuid'] ?? '');
    if ($uuid === '') return;
    $et = db_esc($conn, $tenant);

    $incomingUpdated = (string)($row['updated_at'] ?? utc_now());
    $existingRes = $conn->query("SELECT updated_at, sync_status FROM {$table} WHERE tenant_uuid = '{$et}' AND uuid = '{$uuid}' LIMIT 1");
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
        $conn->query("UPDATE {$table} SET " . implode(', ', $sets) . " WHERE tenant_uuid = '{$et}' AND uuid = '{$uuid}'");
    } else {
        $insertCols = array_merge($cols, ['tenant_uuid', 'sync_status']);
        $vals = [];
        foreach ($cols as $c) {
            $val = $row[$c] ?? null;
            $vals[] = $val === null ? "NULL" : "'" . db_esc($conn, $val) . "'";
        }
        $vals[] = "'{$et}'";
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
    $tenant = ($action === 'ping') ? 'default' : resolve_cloud_tenant($conn, $input, in_array($action, ['sync_push', 'sync_pull'], true));
    $et = db_esc($conn, $tenant);

    switch ($action) {
        case 'ping':
            json_out(['ok' => true, 'driver' => app_db_driver(), 'time' => utc_now()]);

        case 'bootstrap':
            $generatedRecurring = process_recurring_rules($conn, false, null, $tenant);
            $monthStart = date('Y-m-01');
            $monthEnd   = date('Y-m-t');
            $settings   = get_settings_map($conn);
            $wallets    = compute_wallets_with_balance($conn, $tenant);
            $sources    = fetch_all_assoc($conn->query("SELECT * FROM income_sources WHERE tenant_uuid='{$et}' AND deleted_at IS NULL ORDER BY id ASC"));
            $categories = fetch_all_assoc($conn->query("SELECT * FROM expense_categories WHERE tenant_uuid='{$et}' AND deleted_at IS NULL ORDER BY id ASC"));
            $receivables = fetch_all_assoc($conn->query("SELECT r.*, s.name AS source_name, pt.name AS party_name FROM receivables r LEFT JOIN income_sources s ON r.source_uuid = s.uuid AND s.tenant_uuid='{$et}' LEFT JOIN parties pt ON r.party_uuid = pt.uuid AND pt.tenant_uuid='{$et}' WHERE r.tenant_uuid='{$et}' AND r.deleted_at IS NULL ORDER BY CASE WHEN r.status = 'settled' THEN 1 ELSE 0 END, r.due_date ASC, r.id DESC"));
            foreach ($receivables as &$rec) {
                $rec['expected_amount'] = (float)$rec['expected_amount'];
                $rec['received_amount'] = (float)$rec['received_amount'];
                $rec['remaining_amount'] = max(0, round($rec['expected_amount'] - $rec['received_amount'], 2));
            }
            unset($rec);

            $payables = fetch_all_assoc($conn->query("SELECT p.*, c.name AS category_name, pt.name AS party_name FROM payables p LEFT JOIN expense_categories c ON p.category_uuid = c.uuid AND c.tenant_uuid='{$et}' LEFT JOIN parties pt ON p.party_uuid = pt.uuid AND pt.tenant_uuid='{$et}' WHERE p.tenant_uuid='{$et}' AND p.deleted_at IS NULL ORDER BY CASE WHEN p.status = 'settled' THEN 1 ELSE 0 END, p.due_date ASC, p.id DESC"));
            foreach ($payables as &$pay) {
                $pay['expected_amount'] = (float)$pay['expected_amount'];
                $pay['paid_amount'] = (float)$pay['paid_amount'];
                $pay['remaining_amount'] = max(0, round($pay['expected_amount'] - $pay['paid_amount'], 2));
            }
            unset($pay);

            $parties = fetch_all_assoc($conn->query("SELECT * FROM parties WHERE tenant_uuid='{$et}' AND deleted_at IS NULL ORDER BY name ASC, id ASC"));
            $recByParty = [];
            foreach ($receivables as $rec) {
                if (!empty($rec['party_uuid']) && $rec['status'] !== 'settled') {
                    $recByParty[$rec['party_uuid']] = ($recByParty[$rec['party_uuid']] ?? 0) + $rec['remaining_amount'];
                }
            }
            $payByParty = [];
            foreach ($payables as $pay) {
                if (!empty($pay['party_uuid']) && $pay['status'] !== 'settled') {
                    $payByParty[$pay['party_uuid']] = ($payByParty[$pay['party_uuid']] ?? 0) + $pay['remaining_amount'];
                }
            }
            $txCountByParty = [];
            $ptcRes = $conn->query("SELECT party_uuid, COUNT(*) AS cnt FROM transactions WHERE tenant_uuid='{$et}' AND deleted_at IS NULL AND party_uuid IS NOT NULL GROUP BY party_uuid");
            if ($ptcRes) {
                while ($r = $ptcRes->fetch_assoc()) {
                    $txCountByParty[$r['party_uuid']] = (int)$r['cnt'];
                }
            }
            foreach ($parties as &$pt) {
                $duIn = round($recByParty[$pt['uuid']] ?? 0, 2);
                $duOut = round($payByParty[$pt['uuid']] ?? 0, 2);
                $pt['due_in'] = $duIn;
                $pt['due_out'] = $duOut;
                $pt['net_udhar'] = round($duIn - $duOut, 2);
                $pt['tx_count'] = $txCountByParty[$pt['uuid']] ?? 0;
            }
            unset($pt);

            $recurringRules = fetch_all_assoc($conn->query("
                SELECT rr.*, w.name AS wallet_name, tw.name AS to_wallet_name,
                       s.name AS source_name, c.name AS category_name, pt.name AS party_name
                FROM recurring_rules rr
                LEFT JOIN wallets w ON rr.wallet_uuid = w.uuid AND w.tenant_uuid='{$et}'
                LEFT JOIN wallets tw ON rr.to_wallet_uuid = tw.uuid AND tw.tenant_uuid='{$et}'
                LEFT JOIN income_sources s ON rr.source_uuid = s.uuid AND s.tenant_uuid='{$et}'
                LEFT JOIN expense_categories c ON rr.category_uuid = c.uuid AND c.tenant_uuid='{$et}'
                LEFT JOIN parties pt ON rr.party_uuid = pt.uuid AND pt.tenant_uuid='{$et}'
                WHERE rr.tenant_uuid='{$et}' AND rr.deleted_at IS NULL
                ORDER BY rr.is_active DESC, rr.day_of_month ASC, rr.id DESC
            "));

            $recent = fetch_all_assoc($conn->query("
                SELECT t.*, w.name AS wallet_name, s.name AS source_name, s.source_type, c.name AS category_name, c.color AS category_color, pt.name AS party_name
                FROM transactions t
                LEFT JOIN wallets w ON t.wallet_uuid = w.uuid AND w.tenant_uuid='{$et}'
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid AND s.tenant_uuid='{$et}'
                LEFT JOIN expense_categories c ON t.category_uuid = c.uuid AND c.tenant_uuid='{$et}'
                LEFT JOIN parties pt ON t.party_uuid = pt.uuid AND pt.tenant_uuid='{$et}'
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL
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
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid AND s.tenant_uuid='{$et}'
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_date >= '{$monthStart}' AND t.tx_date <= '{$monthEnd}'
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
                'parties' => $parties,
                'recurring_rules' => $recurringRules,
                'generated_recurring_count' => $generatedRecurring,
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
            $partyUuid  = !empty($input['party_uuid']) ? "'" . db_esc($conn, $input['party_uuid']) . "'" : 'NULL';
            $txDate     = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $notes      = db_esc($conn, $input['notes'] ?? '');
            $now        = utc_now();
            $uuid       = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            $conn->begin_transaction();
            try {
                if ($txType === 'expense') {
                    $wInfo = get_wallet_balance_info($conn, $walletUuid, $uuid, $tenant);
                    if (!$wInfo) {
                        $conn->rollback();
                        json_out(['ok' => false, 'error' => 'Wallet not found'], 400);
                    }
                    if ($wInfo['available'] < $amount) {
                        $conn->rollback();
                        json_out(['ok' => false, 'error' => "Insufficient balance in {$wInfo['name']} (Available: {$wInfo['available']})"], 400);
                    }
                }

                if ($uuid !== '') {
                    $conn->query("UPDATE transactions SET tx_type='{$txType}', amount={$amount}, wallet_uuid='{$walletUuid}', source_uuid={$sourceUuid}, category_uuid={$catUuid}, party_uuid={$partyUuid}, tx_date='{$txDate}', notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                                  VALUES ('{$uuid}', '{$et}', '{$txType}', {$amount}, '{$walletUuid}', {$sourceUuid}, {$catUuid}, NULL, {$partyUuid}, '{$txDate}', '{$notes}', '{$now}', '{$now}', 'pending')");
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
            $rowRes = $conn->query("SELECT receivable_uuid, payable_uuid FROM transactions WHERE tenant_uuid='{$et}' AND uuid = '{$uuid}' LIMIT 1");
            $row = $rowRes ? $rowRes->fetch_assoc() : [];
            $recUuid = $row['receivable_uuid'] ?? '';
            $payUuid = $row['payable_uuid'] ?? '';
            $now = utc_now();
            $conn->query("UPDATE transactions SET deleted_at = '{$now}', updated_at = '{$now}', sync_status = 'pending' WHERE tenant_uuid='{$et}' AND uuid = '{$uuid}'");
            if ($recUuid !== '' && $recUuid !== null) {
                recalc_receivable($conn, $recUuid, $tenant);
            }
            if ($payUuid !== '' && $payUuid !== null) {
                recalc_payable($conn, $payUuid, $tenant);
            }
            json_out(['ok' => true]);

        case 'save_receivable':
            $payer = trim((string)($input['payer_name'] ?? ''));
            $expected = round((float)($input['expected_amount'] ?? 0), 2);
            if ($payer === '' || $expected <= 0) json_out(['ok' => false, 'error' => 'Payer and expected amount are required'], 400);

            $ep = db_esc($conn, $payer);
            $sourceUuid = !empty($input['source_uuid']) ? "'" . db_esc($conn, $input['source_uuid']) . "'" : 'NULL';
            $partyUuid  = !empty($input['party_uuid']) ? "'" . db_esc($conn, $input['party_uuid']) . "'" : 'NULL';
            $dueDate = !empty($input['due_date']) ? "'" . db_esc($conn, $input['due_date']) . "'" : 'NULL';
            $notes = db_esc($conn, $input['notes'] ?? '');
            $now = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            if ($uuid !== '') {
                $conn->query("UPDATE receivables SET payer_name='{$ep}', source_uuid={$sourceUuid}, party_uuid={$partyUuid}, expected_amount={$expected}, due_date={$dueDate}, notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                recalc_receivable($conn, $uuid, $tenant);
            } else {
                $uuid = generate_uuid();
                $conn->query("INSERT INTO receivables (uuid, tenant_uuid, payer_name, source_uuid, party_uuid, expected_amount, received_amount, due_date, status, notes, created_at, updated_at, sync_status)
                              VALUES ('{$uuid}', '{$et}', '{$ep}', {$sourceUuid}, {$partyUuid}, {$expected}, 0, {$dueDate}, 'pending', '{$notes}', '{$now}', '{$now}', 'pending')");
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'receive_payment':
            $recUuid = db_esc($conn, $input['receivable_uuid'] ?? '');
            $amount  = round((float)($input['amount'] ?? 0), 2);
            if ($recUuid === '' || $amount <= 0) json_out(['ok' => false, 'error' => 'Invalid receivable or amount'], 400);

            $recRes = $conn->query("SELECT * FROM receivables WHERE tenant_uuid='{$et}' AND uuid = '{$recUuid}' AND deleted_at IS NULL LIMIT 1");
            $rec = $recRes ? $recRes->fetch_assoc() : null;
            if (!$rec) json_out(['ok' => false, 'error' => 'Receivable not found'], 404);

            $walletUuid = db_esc($conn, $input['wallet_uuid'] ?? 'w-cash-default');
            $txDate     = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $noteText   = trim((string)($input['notes'] ?? ''));
            $finalNote  = db_esc($conn, $noteText !== '' ? $noteText : ('Received from ' . $rec['payer_name']));
            $sourceUuid = !empty($rec['source_uuid']) ? "'" . db_esc($conn, $rec['source_uuid']) . "'" : "'src-other'";
            $partyUuid  = !empty($rec['party_uuid']) ? "'" . db_esc($conn, $rec['party_uuid']) . "'" : 'NULL';
            $now        = utc_now();
            $txUuid     = generate_uuid();

            $conn->begin_transaction();
            try {
                $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$txUuid}', '{$et}', 'income', {$amount}, '{$walletUuid}', {$sourceUuid}, NULL, '{$recUuid}', {$partyUuid}, '{$txDate}', '{$finalNote}', '{$now}', '{$now}', 'pending')");
                recalc_receivable($conn, $recUuid, $tenant);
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
            $conn->query("UPDATE receivables SET deleted_at = '{$now}', updated_at = '{$now}', sync_status = 'pending' WHERE tenant_uuid='{$et}' AND uuid = '{$uuid}'");
            json_out(['ok' => true]);

        case 'save_payable':
            $payee = trim((string)($input['payee_name'] ?? ''));
            $expected = round((float)($input['expected_amount'] ?? 0), 2);
            if ($payee === '' || $expected <= 0) json_out(['ok' => false, 'error' => 'Payee and amount are required'], 400);

            $ep = db_esc($conn, $payee);
            $catUuid = !empty($input['category_uuid']) ? "'" . db_esc($conn, $input['category_uuid']) . "'" : 'NULL';
            $partyUuid = !empty($input['party_uuid']) ? "'" . db_esc($conn, $input['party_uuid']) . "'" : 'NULL';
            $dueDate = !empty($input['due_date']) ? "'" . db_esc($conn, $input['due_date']) . "'" : 'NULL';
            $notes = db_esc($conn, $input['notes'] ?? '');
            $now = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            if ($uuid !== '') {
                $conn->query("UPDATE payables SET payee_name='{$ep}', category_uuid={$catUuid}, party_uuid={$partyUuid}, expected_amount={$expected}, due_date={$dueDate}, notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                recalc_payable($conn, $uuid, $tenant);
            } else {
                $uuid = generate_uuid();
                $conn->query("INSERT INTO payables (uuid, tenant_uuid, payee_name, category_uuid, party_uuid, expected_amount, paid_amount, due_date, status, notes, created_at, updated_at, sync_status)
                              VALUES ('{$uuid}', '{$et}', '{$ep}', {$catUuid}, {$partyUuid}, {$expected}, 0, {$dueDate}, 'pending', '{$notes}', '{$now}', '{$now}', 'pending')");
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'pay_payable':
            $payUuid = db_esc($conn, $input['payable_uuid'] ?? '');
            $amount  = round((float)($input['amount'] ?? 0), 2);
            if ($payUuid === '' || $amount <= 0) json_out(['ok' => false, 'error' => 'Invalid payable or amount'], 400);

            $payRes = $conn->query("SELECT * FROM payables WHERE tenant_uuid='{$et}' AND uuid = '{$payUuid}' AND deleted_at IS NULL LIMIT 1");
            $pay = $payRes ? $payRes->fetch_assoc() : null;
            if (!$pay) json_out(['ok' => false, 'error' => 'Payable not found'], 404);

            $walletUuid = db_esc($conn, $input['wallet_uuid'] ?? 'w-cash-default');
            $txDate     = db_esc($conn, !empty($input['tx_date']) ? $input['tx_date'] : date('Y-m-d'));
            $noteText   = trim((string)($input['notes'] ?? ''));
            $finalNote  = db_esc($conn, $noteText !== '' ? $noteText : ('Paid to ' . $pay['payee_name']));
            $catUuid    = !empty($pay['category_uuid']) ? "'" . db_esc($conn, $pay['category_uuid']) . "'" : "'cat-misc'";
            $partyUuid  = !empty($pay['party_uuid']) ? "'" . db_esc($conn, $pay['party_uuid']) . "'" : 'NULL';
            $now        = utc_now();
            $txUuid     = generate_uuid();

            $conn->begin_transaction();
            try {
                $wInfo = get_wallet_balance_info($conn, $walletUuid, '', $tenant);
                if (!$wInfo) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => 'Wallet not found'], 400);
                }
                if ($wInfo['available'] < $amount) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => "Insufficient balance in {$wInfo['name']} (Available: {$wInfo['available']})"], 400);
                }

                $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, payable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$txUuid}', '{$et}', 'expense', {$amount}, '{$walletUuid}', NULL, {$catUuid}, NULL, '{$payUuid}', {$partyUuid}, '{$txDate}', '{$finalNote}', '{$now}', '{$now}', 'pending')");
                recalc_payable($conn, $payUuid, $tenant);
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
            $conn->query("UPDATE payables SET deleted_at = '{$now}', updated_at = '{$now}', sync_status = 'pending' WHERE tenant_uuid='{$et}' AND uuid = '{$uuid}'");
            json_out(['ok' => true]);

        case 'list_ledger':
            $where = ["t.tenant_uuid = '{$et}'", "t.deleted_at IS NULL"];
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
                $where[] = "(t.notes LIKE '%{$eq}%' OR s.name LIKE '%{$eq}%' OR c.name LIKE '%{$eq}%' OR w.name LIKE '%{$eq}%' OR pt.name LIKE '%{$eq}%')";
            }

            $sql = "SELECT t.*, w.name AS wallet_name, s.name AS source_name, s.source_type, c.name AS category_name, c.color AS category_color, pt.name AS party_name
                    FROM transactions t
                    LEFT JOIN wallets w ON t.wallet_uuid = w.uuid AND w.tenant_uuid='{$et}'
                    LEFT JOIN income_sources s ON t.source_uuid = s.uuid AND s.tenant_uuid='{$et}'
                    LEFT JOIN expense_categories c ON t.category_uuid = c.uuid AND c.tenant_uuid='{$et}'
                    LEFT JOIN parties pt ON t.party_uuid = pt.uuid AND pt.tenant_uuid='{$et}'
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY t.tx_date DESC, t.id DESC
                    LIMIT 300";
            $rows = fetch_all_assoc($conn->query($sql));
            json_out(['ok' => true, 'transactions' => $rows]);

        case 'get_reports':
            $from = $_GET['from_date'] ?? ($input['from_date'] ?? date('Y-m-01'));
            $to   = $_GET['to_date']   ?? ($input['to_date']   ?? date('Y-m-t'));
            $ef = db_esc($conn, $from);
            $eTo = db_esc($conn, $to);

            $incomeBySource = fetch_all_assoc($conn->query("
                SELECT COALESCE(s.name, 'Uncategorized') AS name, COALESCE(s.source_type, 'other') AS source_type,
                       COALESCE(s.color, '#134632') AS color, SUM(t.amount) AS total, COUNT(*) AS tx_count
                FROM transactions t
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid AND s.tenant_uuid='{$et}'
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_type = 'income' AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$eTo}'
                GROUP BY t.source_uuid, s.name, s.source_type, s.color
                ORDER BY total DESC
            "));

            $expenseByCategory = fetch_all_assoc($conn->query("
                SELECT COALESCE(c.name, 'Uncategorized') AS name, COALESCE(c.color, '#C62828') AS color,
                       COALESCE(c.monthly_budget, 0) AS monthly_budget, SUM(t.amount) AS total, COUNT(*) AS tx_count
                FROM transactions t
                LEFT JOIN expense_categories c ON t.category_uuid = c.uuid AND c.tenant_uuid='{$et}'
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_type = 'expense' AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$eTo}'
                GROUP BY t.category_uuid, c.name, c.color, c.monthly_budget
                ORDER BY total DESC
            "));

            $walletSummary = fetch_all_assoc($conn->query("
                SELECT w.name, w.wallet_type,
                       COALESCE(SUM(CASE WHEN t.tx_type='income' THEN t.amount ELSE 0 END), 0) AS total_in,
                       COALESCE(SUM(CASE WHEN t.tx_type='expense' THEN t.amount ELSE 0 END), 0) AS total_out
                FROM wallets w
                LEFT JOIN transactions t ON t.wallet_uuid = w.uuid AND t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$eTo}'
                WHERE w.tenant_uuid='{$et}' AND w.deleted_at IS NULL
                GROUP BY w.uuid, w.name, w.wallet_type
                ORDER BY w.is_default DESC, w.id ASC
            "));

            $partySummary = fetch_all_assoc($conn->query("
                SELECT p.name, p.party_type,
                       COALESCE(SUM(CASE WHEN t.tx_type='income' THEN t.amount ELSE 0 END), 0) AS total_in,
                       COALESCE(SUM(CASE WHEN t.tx_type='expense' THEN t.amount ELSE 0 END), 0) AS total_out,
                       COUNT(t.id) AS tx_count
                FROM transactions t
                INNER JOIN parties p ON t.party_uuid = p.uuid AND p.tenant_uuid='{$et}' AND p.deleted_at IS NULL
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$eTo}'
                GROUP BY p.uuid, p.name, p.party_type
                ORDER BY (total_in + total_out) DESC
                LIMIT 10
            "));

            $topExpenses = fetch_all_assoc($conn->query("
                SELECT t.amount, t.tx_date, t.notes, COALESCE(c.name, 'Uncategorized') AS category_name, COALESCE(w.name, '') AS wallet_name
                FROM transactions t
                LEFT JOIN expense_categories c ON t.category_uuid = c.uuid AND c.tenant_uuid='{$et}'
                LEFT JOIN wallets w ON t.wallet_uuid = w.uuid AND w.tenant_uuid='{$et}'
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_type = 'expense' AND t.tx_date >= '{$ef}' AND t.tx_date <= '{$eTo}'
                ORDER BY t.amount DESC
                LIMIT 5
            "));

            $sixMonthsAgo = date('Y-m-01', strtotime('-5 months'));
            $trendRows = fetch_all_assoc($conn->query("
                SELECT SUBSTR(t.tx_date, 1, 7) AS ym,
                       COALESCE(SUM(CASE WHEN t.tx_type='income' THEN t.amount ELSE 0 END), 0) AS total_in,
                       COALESCE(SUM(CASE WHEN t.tx_type='expense' THEN t.amount ELSE 0 END), 0) AS total_out
                FROM transactions t
                WHERE t.tenant_uuid='{$et}' AND t.deleted_at IS NULL AND t.tx_date >= '{$sixMonthsAgo}'
                GROUP BY SUBSTR(t.tx_date, 1, 7)
                ORDER BY ym ASC
            "));

            $recRow = $conn->query("
                SELECT COALESCE(SUM(expected_amount), 0) AS total_expected,
                       COALESCE(SUM(received_amount), 0) AS total_received
                FROM receivables WHERE tenant_uuid='{$et}' AND deleted_at IS NULL
            ")->fetch_assoc();

            $payRow = $conn->query("
                SELECT COALESCE(SUM(expected_amount), 0) AS total_expected,
                       COALESCE(SUM(paid_amount), 0) AS total_paid
                FROM payables WHERE tenant_uuid='{$et}' AND deleted_at IS NULL
            ")->fetch_assoc();

            json_out([
                'ok' => true,
                'from_date' => $from,
                'to_date' => $to,
                'income_by_source' => $incomeBySource,
                'expense_by_category' => $expenseByCategory,
                'wallet_summary' => $walletSummary,
                'party_summary' => $partySummary,
                'top_expenses' => $topExpenses,
                'monthly_trend' => $trendRows,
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
                $fRes = $conn->query("SELECT name, opening_balance FROM wallets WHERE tenant_uuid='{$et}' AND uuid='{$fromUuid}' AND deleted_at IS NULL LIMIT 1");
                $tRes = $conn->query("SELECT name FROM wallets WHERE tenant_uuid='{$et}' AND uuid='{$toUuid}' AND deleted_at IS NULL LIMIT 1");
                $fRow = $fRes ? $fRes->fetch_assoc() : null;
                $tRow = $tRes ? $tRes->fetch_assoc() : null;
                if (!$fRow || !$tRow) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => 'Account not found'], 404);
                }
                $balRow = $conn->query("SELECT COALESCE(SUM(CASE WHEN tx_type='income' THEN amount ELSE 0 END), 0) - COALESCE(SUM(CASE WHEN tx_type='expense' THEN amount ELSE 0 END), 0) AS net FROM transactions WHERE tenant_uuid='{$et}' AND wallet_uuid='{$fromUuid}' AND deleted_at IS NULL")->fetch_assoc();
                $avail = round((float)$fRow['opening_balance'] + (float)($balRow['net'] ?? 0), 2);
                if ($avail < $amount) {
                    $conn->rollback();
                    json_out(['ok' => false, 'error' => "Insufficient balance in {$fRow['name']} (Available: {$avail})"], 400);
                }
                $outNote = db_esc($conn, $notes !== '' ? "Transfer to {$tRow['name']}: {$notes}" : "Transfer to {$tRow['name']}");
                $inNote  = db_esc($conn, $notes !== '' ? "Transfer from {$fRow['name']}: {$notes}" : "Transfer from {$fRow['name']}");
                $partyUuid = !empty($input['party_uuid']) ? "'" . db_esc($conn, $input['party_uuid']) . "'" : 'NULL';
                $u1 = generate_uuid();
                $u2 = generate_uuid();
                $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$u1}', '{$et}', 'expense', {$amount}, '{$fromUuid}', NULL, 'cat-misc', NULL, {$partyUuid}, '{$txDate}', '{$outNote}', '{$now}', '{$now}', 'pending')");
                $conn->query("INSERT INTO transactions (uuid, tenant_uuid, tx_type, amount, wallet_uuid, source_uuid, category_uuid, receivable_uuid, party_uuid, tx_date, notes, created_at, updated_at, sync_status)
                              VALUES ('{$u2}', '{$et}', 'income', {$amount}, '{$toUuid}', 'src-other', NULL, NULL, {$partyUuid}, '{$txDate}', '{$inNote}', '{$now}', '{$now}', 'pending')");
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            json_out(['ok' => true, 'out_uuid' => $u1, 'in_uuid' => $u2]);

        case 'save_party':
            $name = trim((string)($input['name'] ?? ''));
            if ($name === '') json_out(['ok' => false, 'error' => 'Party name is required'], 400);
            $en = db_esc($conn, $name);
            $phone = db_esc($conn, trim((string)($input['phone'] ?? '')));
            $pType = db_esc($conn, trim((string)($input['party_type'] ?? 'person')));
            $notes = db_esc($conn, trim((string)($input['notes'] ?? '')));
            $now = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            if ($uuid !== '') {
                $conn->query("UPDATE parties SET name='{$en}', phone='{$phone}', party_type='{$pType}', notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
            } else {
                $uuid = generate_uuid();
                $conn->query("INSERT INTO parties (uuid, tenant_uuid, name, phone, party_type, notes, created_at, updated_at, sync_status)
                              VALUES ('{$uuid}', '{$et}', '{$en}', '{$phone}', '{$pType}', '{$notes}', '{$now}', '{$now}', 'pending')");
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'delete_party':
            $uuid = db_esc($conn, $input['uuid'] ?? '');
            if ($uuid === '') json_out(['ok' => false, 'error' => 'Missing uuid'], 400);
            $now = utc_now();
            $conn->query("UPDATE parties SET deleted_at='{$now}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
            json_out(['ok' => true]);

        case 'get_party_ledger':
            $pUuid = db_esc($conn, $_GET['party_uuid'] ?? ($input['party_uuid'] ?? ''));
            if ($pUuid === '') json_out(['ok' => false, 'error' => 'Missing party_uuid'], 400);
            $pRes = $conn->query("SELECT * FROM parties WHERE tenant_uuid='{$et}' AND uuid='{$pUuid}' AND deleted_at IS NULL LIMIT 1");
            $party = $pRes ? $pRes->fetch_assoc() : null;
            if (!$party) json_out(['ok' => false, 'error' => 'Party not found'], 404);

            $recs = fetch_all_assoc($conn->query("SELECT r.*, s.name AS source_name FROM receivables r LEFT JOIN income_sources s ON r.source_uuid = s.uuid AND s.tenant_uuid='{$et}' WHERE r.tenant_uuid='{$et}' AND r.party_uuid='{$pUuid}' AND r.deleted_at IS NULL ORDER BY r.due_date ASC, r.id ASC"));
            $pays = fetch_all_assoc($conn->query("SELECT p.*, c.name AS category_name FROM payables p LEFT JOIN expense_categories c ON p.category_uuid = c.uuid AND c.tenant_uuid='{$et}' WHERE p.tenant_uuid='{$et}' AND p.party_uuid='{$pUuid}' AND p.deleted_at IS NULL ORDER BY p.due_date ASC, p.id ASC"));
            $txs  = fetch_all_assoc($conn->query("SELECT t.*, w.name AS wallet_name, s.name AS source_name, c.name AS category_name FROM transactions t LEFT JOIN wallets w ON t.wallet_uuid = w.uuid AND w.tenant_uuid='{$et}' LEFT JOIN income_sources s ON t.source_uuid = s.uuid AND s.tenant_uuid='{$et}' LEFT JOIN expense_categories c ON t.category_uuid = c.uuid AND c.tenant_uuid='{$et}' WHERE t.tenant_uuid='{$et}' AND t.party_uuid='{$pUuid}' AND t.deleted_at IS NULL ORDER BY t.tx_date ASC, t.id ASC"));

            $entries = [];
            $dueInTotal = 0.0;
            $dueOutTotal = 0.0;
            $cashInTotal = 0.0;
            $cashOutTotal = 0.0;

            foreach ($recs as $r) {
                $exp = (float)$r['expected_amount'];
                $dueInTotal += max(0, $exp - (float)$r['received_amount']);
                $d = !empty($r['due_date']) ? $r['due_date'] : substr($r['created_at'], 0, 10);
                $entries[] = [
                    'entry_date' => $d,
                    'sort_key' => $d . '-1-' . str_pad((string)$r['id'], 8, '0', STR_PAD_LEFT),
                    'kind' => 'due_in',
                    'label' => 'Due In (Receivable)',
                    'sub' => $r['source_name'] ?: ($r['notes'] ?: $r['payer_name']),
                    'udhar_delta' => $exp,
                    'amount' => $exp,
                    'status' => $r['status'],
                    'ref_uuid' => $r['uuid'],
                ];
            }
            foreach ($pays as $p) {
                $exp = (float)$p['expected_amount'];
                $dueOutTotal += max(0, $exp - (float)$p['paid_amount']);
                $d = !empty($p['due_date']) ? $p['due_date'] : substr($p['created_at'], 0, 10);
                $entries[] = [
                    'entry_date' => $d,
                    'sort_key' => $d . '-2-' . str_pad((string)$p['id'], 8, '0', STR_PAD_LEFT),
                    'kind' => 'due_out',
                    'label' => 'Due Out (Payable)',
                    'sub' => $p['category_name'] ?: ($p['notes'] ?: $p['payee_name']),
                    'udhar_delta' => -$exp,
                    'amount' => $exp,
                    'status' => $p['status'],
                    'ref_uuid' => $p['uuid'],
                ];
            }
            foreach ($txs as $t) {
                $amt = (float)$t['amount'];
                $isInc = $t['tx_type'] === 'income';
                if ($isInc) $cashInTotal += $amt; else $cashOutTotal += $amt;

                $udharDelta = 0.0;
                $label = $isInc ? 'Received Cash' : 'Paid / Given';
                if (!empty($t['receivable_uuid']) && $isInc) {
                    $udharDelta = -$amt;
                    $label = 'Udhar Received';
                } elseif (!empty($t['payable_uuid']) && !$isInc) {
                    $udharDelta = $amt;
                    $label = 'Udhar Paid';
                }
                $d = $t['tx_date'];
                $entries[] = [
                    'entry_date' => $d,
                    'sort_key' => $d . '-3-' . str_pad((string)$t['id'], 8, '0', STR_PAD_LEFT),
                    'kind' => $isInc ? 'tx_in' : 'tx_out',
                    'label' => $label,
                    'sub' => trim(($t['wallet_name'] ?? '') . ($t['notes'] ? ' · ' . $t['notes'] : '')),
                    'udhar_delta' => $udharDelta,
                    'amount' => $amt,
                    'status' => 'posted',
                    'ref_uuid' => $t['uuid'],
                ];
            }

            usort($entries, fn($a, $b) => strcmp($a['sort_key'], $b['sort_key']));
            $running = 0.0;
            foreach ($entries as &$e) {
                $running = round($running + $e['udhar_delta'], 2);
                $e['running_udhar'] = $running;
            }
            unset($e);

            json_out([
                'ok' => true,
                'party' => $party,
                'summary' => [
                    'due_in_remaining' => round($dueInTotal, 2),
                    'due_out_remaining' => round($dueOutTotal, 2),
                    'net_udhar' => round($dueInTotal - $dueOutTotal, 2),
                    'total_cash_in' => round($cashInTotal, 2),
                    'total_cash_out' => round($cashOutTotal, 2),
                ],
                'entries' => array_reverse($entries),
            ]);

        case 'save_recurring_rule':
            $title = trim((string)($input['title'] ?? ''));
            $amount = round((float)($input['amount'] ?? 0), 2);
            if ($title === '' || $amount <= 0) json_out(['ok' => false, 'error' => 'Title and amount are required'], 400);

            $ruleType = in_array(($input['rule_type'] ?? ''), ['income', 'expense', 'transfer'], true) ? $input['rule_type'] : 'expense';
            $postMode = $ruleType === 'transfer' ? 'auto' : (($input['post_mode'] ?? '') === 'auto' ? 'auto' : 'pending');
            $walletUuid = db_esc($conn, $input['wallet_uuid'] ?? 'w-cash-default');
            $toWalletUuid = ($ruleType === 'transfer' && !empty($input['to_wallet_uuid'])) ? "'" . db_esc($conn, $input['to_wallet_uuid']) . "'" : 'NULL';
            if ($ruleType === 'transfer' && ($toWalletUuid === 'NULL' || trim($toWalletUuid, "'") === $walletUuid)) {
                json_out(['ok' => false, 'error' => 'Select a different destination wallet for transfer'], 400);
            }
            $sourceUuid = ($ruleType === 'income' && !empty($input['source_uuid'])) ? "'" . db_esc($conn, $input['source_uuid']) . "'" : 'NULL';
            $catUuid    = ($ruleType === 'expense' && !empty($input['category_uuid'])) ? "'" . db_esc($conn, $input['category_uuid']) . "'" : 'NULL';
            $partyUuid  = !empty($input['party_uuid']) ? "'" . db_esc($conn, $input['party_uuid']) . "'" : 'NULL';
            $dayOfMonth = min(28, max(1, (int)($input['day_of_month'] ?? 1)));
            $isActive   = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : 1;
            $notes      = db_esc($conn, trim((string)($input['notes'] ?? '')));
            $eTitle     = db_esc($conn, $title);
            $now        = utc_now();
            $uuid       = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            if ($uuid !== '') {
                $conn->query("UPDATE recurring_rules SET title='{$eTitle}', rule_type='{$ruleType}', post_mode='{$postMode}', amount={$amount}, wallet_uuid='{$walletUuid}', to_wallet_uuid={$toWalletUuid}, source_uuid={$sourceUuid}, category_uuid={$catUuid}, party_uuid={$partyUuid}, day_of_month={$dayOfMonth}, is_active={$isActive}, notes='{$notes}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
            } else {
                $uuid = generate_uuid();
                $applyNow = !empty($input['apply_current_month']);
                $lastYmSql = $applyNow ? 'NULL' : "'" . date('Y-m') . "'";
                $conn->query("INSERT INTO recurring_rules (uuid, tenant_uuid, title, rule_type, post_mode, amount, wallet_uuid, to_wallet_uuid, source_uuid, category_uuid, party_uuid, day_of_month, is_active, last_generated_ym, last_status, notes, created_at, updated_at, sync_status)
                              VALUES ('{$uuid}', '{$et}', '{$eTitle}', '{$ruleType}', '{$postMode}', {$amount}, '{$walletUuid}', {$toWalletUuid}, {$sourceUuid}, {$catUuid}, {$partyUuid}, {$dayOfMonth}, {$isActive}, {$lastYmSql}, NULL, '{$notes}', '{$now}', '{$now}', 'pending')");
                if ($applyNow && $isActive) {
                    process_recurring_rules($conn, true, $uuid, $tenant);
                }
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'delete_recurring_rule':
            $uuid = db_esc($conn, $input['uuid'] ?? '');
            if ($uuid === '') json_out(['ok' => false, 'error' => 'Missing uuid'], 400);
            $now = utc_now();
            $conn->query("UPDATE recurring_rules SET deleted_at='{$now}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
            json_out(['ok' => true]);

        case 'run_recurring_now':
            $ruleUuid = !empty($input['uuid']) ? (string)$input['uuid'] : null;
            $count = process_recurring_rules($conn, true, $ruleUuid, $tenant);
            json_out(['ok' => true, 'generated_count' => $count]);

        case 'save_master':
            $kind = $input['kind'] ?? '';
            $op   = $input['op'] ?? 'save';
            $now  = utc_now();
            $uuid = !empty($input['uuid']) ? db_esc($conn, $input['uuid']) : '';

            $allowed = ['wallet' => 'wallets', 'source' => 'income_sources', 'category' => 'expense_categories'];
            if (!isset($allowed[$kind])) json_out(['ok' => false, 'error' => 'Invalid master kind'], 400);
            $tbl = $allowed[$kind];

            if ($op === 'delete' && $uuid !== '') {
                $conn->query("UPDATE {$tbl} SET deleted_at='{$now}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                json_out(['ok' => true]);
            }

            $name = trim((string)($input['name'] ?? ''));
            if ($name === '') json_out(['ok' => false, 'error' => 'Name is required'], 400);
            $en = db_esc($conn, $name);

            if ($kind === 'wallet') {
                $wType = db_esc($conn, $input['wallet_type'] ?? 'cash');
                $open  = (float)($input['opening_balance'] ?? 0);
                if ($uuid !== '') {
                    $conn->query("UPDATE wallets SET name='{$en}', wallet_type='{$wType}', opening_balance={$open}, updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO wallets (uuid, tenant_uuid, name, wallet_type, opening_balance, is_default, updated_at, sync_status) VALUES ('{$uuid}', '{$et}', '{$en}', '{$wType}', {$open}, 0, '{$now}', 'pending')");
                }
            } elseif ($kind === 'source') {
                $sType = ($input['source_type'] ?? '') === 'salary' ? 'salary' : 'other';
                $color = db_esc($conn, $input['color'] ?? '#134632');
                if ($uuid !== '') {
                    $conn->query("UPDATE income_sources SET name='{$en}', source_type='{$sType}', color='{$color}', updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO income_sources (uuid, tenant_uuid, name, source_type, default_amount, color, updated_at, sync_status) VALUES ('{$uuid}', '{$et}', '{$en}', '{$sType}', 0, '{$color}', '{$now}', 'pending')");
                }
            } else {
                $color  = db_esc($conn, $input['color'] ?? '#C62828');
                $budget = (float)($input['monthly_budget'] ?? 0);
                if ($uuid !== '') {
                    $conn->query("UPDATE expense_categories SET name='{$en}', color='{$color}', monthly_budget={$budget}, updated_at='{$now}', sync_status='pending' WHERE tenant_uuid='{$et}' AND uuid='{$uuid}'");
                } else {
                    $uuid = generate_uuid();
                    $conn->query("INSERT INTO expense_categories (uuid, tenant_uuid, name, icon, color, monthly_budget, updated_at, sync_status) VALUES ('{$uuid}', '{$et}', '{$en}', 'tag', '{$color}', {$budget}, '{$now}', 'pending')");
                }
            }
            json_out(['ok' => true, 'uuid' => $uuid]);

        case 'save_settings':
            $allowedKeys = ['app_title', 'currency_symbol', 'language', 'pin_hash', 'biometric_enabled', 'cloud_sync_url', 'cloud_sync_token'];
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

        case 'reset_local_for_switch':
            if (app_db_driver() !== 'sqlite') {
                json_out(['ok' => false, 'error' => 'Only supported on offline mobile DB'], 400);
            }
            $conn->begin_transaction();
            try {
                foreach (array_keys($SYNC_TABLES) as $tbl) {
                    $conn->query("DELETE FROM {$tbl}");
                }
                $conn->query("DELETE FROM app_settings WHERE setting_key = 'last_synced_at'");
                $epoch = '1970-01-01 00:00:00';
                $wallets = [
                    ['uuid' => 'w-cash-default', 'name' => 'Cash in Hand', 'type' => 'cash', 'default' => 1],
                    ['uuid' => 'w-bank-default', 'name' => 'Bank Account', 'type' => 'bank', 'default' => 0],
                    ['uuid' => 'w-mobile-default', 'name' => 'Mobile Wallet', 'type' => 'mobile', 'default' => 0],
                ];
                foreach ($wallets as $w) {
                    $conn->query("INSERT INTO wallets (uuid, tenant_uuid, name, wallet_type, opening_balance, is_default, updated_at, sync_status)
                                  VALUES ('{$w['uuid']}', 'default', '{$w['name']}', '{$w['type']}', 0, {$w['default']}, '{$epoch}', 'synced')");
                }
                $sources = [
                    ['uuid' => 'src-salary',    'name' => 'Monthly Salary', 'type' => 'salary', 'color' => '#134632'],
                    ['uuid' => 'src-freelance', 'name' => 'Freelance / Project', 'type' => 'other', 'color' => '#1B5E43'],
                    ['uuid' => 'src-business',  'name' => 'Business / Profit', 'type' => 'other', 'color' => '#2E7D32'],
                    ['uuid' => 'src-other',     'name' => 'Other Income', 'type' => 'other', 'color' => '#558B2F'],
                ];
                foreach ($sources as $s) {
                    $conn->query("INSERT INTO income_sources (uuid, tenant_uuid, name, source_type, default_amount, color, updated_at, sync_status)
                                  VALUES ('{$s['uuid']}', 'default', '{$s['name']}', '{$s['type']}', 0, '{$s['color']}', '{$epoch}', 'synced')");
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
                    $conn->query("INSERT INTO expense_categories (uuid, tenant_uuid, name, icon, color, monthly_budget, updated_at, sync_status)
                                  VALUES ('{$c['uuid']}', 'default', '{$c['name']}', 'tag', '{$c['color']}', 0, '{$epoch}', 'synced')");
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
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
            $tables = $input['tables'] ?? [];
            $accepted = [];
            $conn->begin_transaction();
            try {
                foreach ($SYNC_TABLES as $tbl => $cols) {
                    $accepted[$tbl] = [];
                    foreach (($tables[$tbl] ?? []) as $row) {
                        if (!empty($row['uuid'])) {
                            upsert_sync_row($conn, $tbl, $cols, $row, 'synced', false, $tenant);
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
            $since = db_esc($conn, $_GET['since'] ?? ($input['since'] ?? '1970-01-01 00:00:00'));
            $tables = [];
            foreach ($SYNC_TABLES as $tbl => $cols) {
                $tables[$tbl] = fetch_all_assoc($conn->query("SELECT " . implode(', ', $cols) . " FROM {$tbl} WHERE tenant_uuid='{$et}' AND updated_at > '{$since}'"));
            }
            json_out(['ok' => true, 'tables' => $tables, 'server_time' => utc_now()]);

        case 'sync_apply_pull':
            $tables = $input['tables'] ?? [];
            $conn->begin_transaction();
            try {
                foreach ($SYNC_TABLES as $tbl => $cols) {
                    foreach (($tables[$tbl] ?? []) as $row) {
                        upsert_sync_row($conn, $tbl, $cols, $row, 'synced', true, $tenant);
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
                $dump[$tbl] = fetch_all_assoc($conn->query("SELECT " . implode(', ', $cols) . " FROM {$tbl} WHERE tenant_uuid='{$et}'"));
            }
            json_out(['ok' => true, 'backup' => $dump]);

        case 'download_export':
            $format = strtolower((string)($_GET['format'] ?? 'csv'));
            $today = date('Y-m-d');
            if ($format === 'json') {
                $dump = ['exported_at' => utc_now(), 'settings' => get_settings_map($conn)];
                foreach ($SYNC_TABLES as $tbl => $cols) {
                    $dump[$tbl] = fetch_all_assoc($conn->query("SELECT " . implode(', ', $cols) . " FROM {$tbl} WHERE tenant_uuid='{$et}'"));
                }
                header('Content-Type: application/json; charset=utf-8');
                header("Content-Disposition: attachment; filename=\"clearwallet_backup_{$today}.json\"");
                echo json_encode($dump, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                exit;
            }
            $where = ["t.tenant_uuid = '{$et}'", "t.deleted_at IS NULL"];
            $from = $_GET['from_date'] ?? '';
            $to   = $_GET['to_date'] ?? '';
            if ($from !== '') $where[] = "t.tx_date >= '" . db_esc($conn, $from) . "'";
            if ($to !== '')   $where[] = "t.tx_date <= '" . db_esc($conn, $to) . "'";
            $rows = fetch_all_assoc($conn->query("
                SELECT t.tx_date, t.tx_type, t.amount, w.name AS wallet_name, s.name AS source_name, c.name AS category_name, pt.name AS party_name, t.notes
                FROM transactions t
                LEFT JOIN wallets w ON t.wallet_uuid = w.uuid AND w.tenant_uuid='{$et}'
                LEFT JOIN income_sources s ON t.source_uuid = s.uuid AND s.tenant_uuid='{$et}'
                LEFT JOIN expense_categories c ON t.category_uuid = c.uuid AND c.tenant_uuid='{$et}'
                LEFT JOIN parties pt ON t.party_uuid = pt.uuid AND pt.tenant_uuid='{$et}'
                WHERE " . implode(' AND ', $where) . "
                ORDER BY t.tx_date DESC, t.id DESC
            "));
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"clearwallet_report_{$today}.csv\"");
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Type', 'Category/Source', 'Wallet', 'Party', 'Amount', 'Notes']);
            foreach ($rows as $r) {
                $label = $r['tx_type'] === 'income' ? ($r['source_name'] ?? '') : ($r['category_name'] ?? '');
                fputcsv($out, [$r['tx_date'], $r['tx_type'], $label, $r['wallet_name'] ?? '', $r['party_name'] ?? '', $r['amount'], $r['notes'] ?? '']);
            }
            fclose($out);
            exit;

        default:
            json_out(['ok' => false, 'error' => 'Unknown action: ' . $action], 400);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 500);
}
