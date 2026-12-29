<?php
// admin.php - Multi-Tenant Sync Token Manager for ClearWallet Cloud Server
require_once __DIR__ . '/config/db.php';

session_start();
$conn = app_db();

$adminSecret = defined('CLOUD_ADMIN_TOKEN') && CLOUD_ADMIN_TOKEN !== ''
    ? CLOUD_ADMIN_TOKEN
    : (defined('CLOUD_API_TOKEN') && CLOUD_API_TOKEN !== '' ? CLOUD_API_TOKEN : '');

if (isset($_POST['admin_logout'])) {
    unset($_SESSION['cw_admin_ok']);
    header('Location: admin.php');
    exit;
}

$authError = '';
if (isset($_POST['admin_token'])) {
    $entered = trim((string)$_POST['admin_token']);
    if ($adminSecret === '' || hash_equals($adminSecret, $entered)) {
        $_SESSION['cw_admin_ok'] = true;
        header('Location: admin.php');
        exit;
    }
    $authError = 'Invalid Admin Token';
}

$isAuthed = ($adminSecret === '') || !empty($_SESSION['cw_admin_ok']);
$flash = '';

if ($isAuthed && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op'])) {
    $op = $_POST['op'];
    $now = utc_now();
    if ($op === 'create') {
        $label = trim((string)($_POST['label'] ?? ''));
        if ($label !== '') {
            $uuid = generate_uuid();
            $token = 'cw_' . bin2hex(random_bytes(16));
            $el = db_esc($conn, $label);
            $conn->query("INSERT INTO sync_users (uuid, label, sync_token, is_active, created_at) VALUES ('{$uuid}', '{$el}', '{$token}', 1, '{$now}')");
            $flash = "Token created for {$label}: {$token}";
        }
    } elseif ($op === 'toggle' && !empty($_POST['uuid'])) {
        $eu = db_esc($conn, $_POST['uuid']);
        $conn->query("UPDATE sync_users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE uuid = '{$eu}'");
        $flash = 'User status updated.';
    } elseif ($op === 'regen' && !empty($_POST['uuid'])) {
        $eu = db_esc($conn, $_POST['uuid']);
        $token = 'cw_' . bin2hex(random_bytes(16));
        $conn->query("UPDATE sync_users SET sync_token = '{$token}' WHERE uuid = '{$eu}'");
        $flash = "New token generated: {$token}";
    } elseif ($op === 'delete' && !empty($_POST['uuid'])) {
        $eu = db_esc($conn, $_POST['uuid']);
        $conn->query("DELETE FROM sync_users WHERE uuid = '{$eu}'");
        $flash = 'Sync user deleted.';
    }
}

$users = [];
if ($isAuthed) {
    $res = $conn->query("
        SELECT u.*,
               (SELECT COUNT(*) FROM transactions t WHERE t.tenant_uuid = u.uuid AND t.deleted_at IS NULL) AS tx_count
        FROM sync_users u
        ORDER BY u.id DESC
    ");
    while ($res && ($r = $res->fetch_assoc())) {
        $users[] = $r;
    }
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ClearWallet — Cloud Token Admin</title>
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
<div class="app-shell">
    <header id="top-bar">
        <div class="top-left">
            <div class="home-badge">CW</div>
            <div class="top-title">Cloud Token Admin</div>
        </div>
        <?php if ($isAuthed && $adminSecret !== ''): ?>
            <form method="post" style="margin:0;">
                <button type="submit" name="admin_logout" value="1" class="sync-pill">Logout</button>
            </form>
        <?php endif; ?>
    </header>
    <main id="app-view">
        <?php if (!$isAuthed): ?>
            <div class="list-card" style="flex-direction:column;align-items:stretch;">
                <h3 style="margin:0 0 10px;">Admin Sign In</h3>
                <?php if ($authError): ?><div class="amt-red" style="margin-bottom:8px;"><?= htmlspecialchars($authError) ?></div><?php endif; ?>
                <form method="post">
                    <div class="form-group">
                        <label class="form-label">CLOUD_ADMIN_TOKEN</label>
                        <input type="password" name="admin_token" class="form-control ltr-input" required autofocus>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg">Unlock Admin</button>
                </form>
            </div>
        <?php else: ?>
            <?php if ($flash): ?>
                <div class="list-card" style="background:var(--green-soft);border-color:var(--green-primary);margin-bottom:12px;">
                    <div class="lc-title" style="color:var(--green-dark);word-break:break-all;"><?= htmlspecialchars($flash) ?></div>
                </div>
            <?php endif; ?>

            <div class="list-card" style="flex-direction:column;align-items:stretch;margin-bottom:12px;">
                <h3 style="margin:0 0 8px;">Server Sync URL (Same for All Users)</h3>
                <div class="lc-sub" style="word-break:break-all;"><?= htmlspecialchars($baseUrl) ?></div>
            </div>

            <div class="list-card" style="flex-direction:column;align-items:stretch;margin-bottom:14px;">
                <h3 style="margin:0 0 10px;">Generate New User / Business Token</h3>
                <form method="post">
                    <input type="hidden" name="op" value="create">
                    <div class="form-group">
                        <label class="form-label">Business / User Name</label>
                        <input name="label" class="form-control" placeholder="e.g. Ali Store / Branch 2" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg">+ Generate New Token</button>
                </form>
            </div>

            <div class="section-head"><h3>Registered Users (<?= count($users) ?>)</h3></div>
            <div class="list-stack">
                <?php if (!$users): ?>
                    <div class="list-card"><div class="lc-sub">No multi-tenant tokens generated yet.</div></div>
                <?php endif; ?>
                <?php foreach ($users as $u): ?>
                    <div class="list-card" style="flex-direction:column;align-items:stretch;">
                        <div style="display:flex;justify-content:space-between;align-items:center;">
                            <div class="lc-title"><?= htmlspecialchars($u['label']) ?></div>
                            <span class="badge <?= $u['is_active'] ? 'badge-settled' : 'badge-pending' ?>"><?= $u['is_active'] ? 'ACTIVE' : 'DISABLED' ?></span>
                        </div>
                        <div class="lc-sub">Tx: <?= (int)$u['tx_count'] ?> · Last sync: <?= htmlspecialchars($u['last_sync_at'] ?: 'Never') ?></div>
                        <div class="lc-sub" style="font-family:monospace;word-break:break-all;background:var(--bg);padding:6px 8px;border-radius:8px;margin:6px 0;"><?= htmlspecialchars($u['sync_token']) ?></div>
                        <div class="btn-row-2" style="margin-top:4px;">
                            <button type="button" class="btn btn-soft" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($u['sync_token']) ?>');this.textContent='Copied!';">Copy Token</button>
                            <a class="btn btn-outline" style="text-align:center;text-decoration:none;" href="<?= htmlspecialchars($baseUrl) ?>/?token=<?= urlencode($u['sync_token']) ?>" target="_blank">Open Web</a>
                        </div>
                        <div class="btn-row-2" style="margin-top:6px;">
                            <form method="post" style="margin:0;">
                                <input type="hidden" name="op" value="toggle">
                                <input type="hidden" name="uuid" value="<?= htmlspecialchars($u['uuid']) ?>">
                                <button type="submit" class="btn btn-outline" style="width:100%;"><?= $u['is_active'] ? 'Disable' : 'Enable' ?></button>
                            </form>
                            <form method="post" style="margin:0;" onsubmit="return confirm('Regenerate token? Old token will stop working.');">
                                <input type="hidden" name="op" value="regen">
                                <input type="hidden" name="uuid" value="<?= htmlspecialchars($u['uuid']) ?>">
                                <button type="submit" class="btn btn-gold" style="width:100%;">New Token</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>
