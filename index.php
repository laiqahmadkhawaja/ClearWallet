<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="theme-color" content="#134632">
    <title>ClearWallet</title>
    <link rel="stylesheet" href="assets/vendor/fonts/fonts.css">
    <link rel="stylesheet" href="assets/css/app.css">
    <link rel="stylesheet" href="assets/css/rtl.css">
</head>
<body>

<!-- 1. Splash Loader -->
<div id="splash-loader">
    <div class="splash-logo">
        <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="#F5B82E" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/>
            <path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>
        </svg>
    </div>
    <div class="splash-title">ClearWallet</div>
    <div class="splash-subtitle">Income, Receivables &amp; Expense Ledger</div>
    <div class="splash-bar"><div class="splash-bar-fill"></div></div>
</div>

<!-- 2. Optional PIN Lock Screen -->
<div id="pin-lock-screen" class="hidden">
    <div class="pin-box">
        <div class="pin-logo">CW</div>
        <div class="pin-title" data-i18n="enter_pin">Enter PIN</div>
        <div class="pin-dots" id="pin-dots">
            <span class="pin-dot"></span>
            <span class="pin-dot"></span>
            <span class="pin-dot"></span>
            <span class="pin-dot"></span>
        </div>
        <div class="pin-pad">
            <button type="button" onclick="pinKey('1')">1</button>
            <button type="button" onclick="pinKey('2')">2</button>
            <button type="button" onclick="pinKey('3')">3</button>
            <button type="button" onclick="pinKey('4')">4</button>
            <button type="button" onclick="pinKey('5')">5</button>
            <button type="button" onclick="pinKey('6')">6</button>
            <button type="button" onclick="pinKey('7')">7</button>
            <button type="button" onclick="pinKey('8')">8</button>
            <button type="button" onclick="pinKey('9')">9</button>
            <button type="button" class="pin-fn" onclick="pinClear()">CLR</button>
            <button type="button" onclick="pinKey('0')">0</button>
            <button type="button" class="pin-fn" onclick="pinBack()">&#9003;</button>
        </div>
        <button type="button" id="pin-bio-btn" class="btn btn-gold hidden" style="margin-top:14px;width:100%;" onclick="triggerBiometricUnlock()">
            &#128275; Fingerprint Unlock
        </button>
    </div>
</div>

<!-- 3. Main Mobile App Shell -->
<div class="app-shell">
    <header id="top-bar">
        <div class="top-left">
            <button type="button" id="top-back-btn" class="icon-btn hidden" onclick="goBack()" aria-label="Back">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/></svg>
            </button>
            <div id="top-home-badge" class="home-badge">CW</div>
            <div id="top-title" class="top-title">ClearWallet</div>
        </div>
        <div class="top-actions">
            <button type="button" id="top-sync-btn" class="sync-pill" onclick="syncWithCloud()" title="Cloud Sync">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                <span id="sync-badge-text">Sync</span>
            </button>
            <button type="button" id="top-lock-btn" class="icon-btn hidden" onclick="lockAppNow()" aria-label="Lock App" title="Lock App">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            </button>
            <button type="button" id="top-settings-btn" class="icon-btn" onclick="setRoute('settings')" aria-label="Settings">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
            </button>
        </div>
    </header>
    <div id="top-progress-bar" class="hidden"><div class="tpb-fill"></div></div>
    <div id="ptr-indicator" aria-hidden="true">
        <span class="ptr-spinner">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14"/><path d="M19 12l-7 7-7-7"/></svg>
        </span>
        <span id="ptr-text">Pull to refresh</span>
    </div>

    <main id="app-view"></main>

    <nav id="bottom-nav">
        <button type="button" class="nav-item active" data-tab="home" onclick="setRoute('home')">
            <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
            <span data-i18n="nav_home">Home</span>
        </button>
        <button type="button" class="nav-item" data-tab="ledger" onclick="setRoute('ledger')">
            <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
            <span data-i18n="nav_ledger">Ledger</span>
        </button>
        <button type="button" class="nav-item nav-center" onclick="openQuickAddModal('expense')">
            <span class="nav-wallet-pill">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            </span>
            <span data-i18n="nav_add">Add</span>
        </button>
        <button type="button" class="nav-item" data-tab="receivables" onclick="setRoute('receivables')">
            <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            <span data-i18n="nav_receivables">Udhar</span>
        </button>
        <button type="button" class="nav-item" data-tab="reports" onclick="setRoute('reports')">
            <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
            <span data-i18n="nav_reports">Reports</span>
        </button>
    </nav>
</div>

<!-- 4. Bottom Sheet Modal -->
<div id="modal-overlay" class="hidden" onclick="if(event.target===this) closeModal()">
    <div id="modal-sheet" class="modal-sheet">
        <div class="modal-head">
            <h3 id="modal-title">Modal</h3>
            <button type="button" class="modal-close" onclick="closeModal()">&times;</button>
        </div>
        <div id="modal-body" class="modal-body"></div>
    </div>
</div>

<!-- 5. Toast & Print Area -->
<div id="toast" class="toast hidden"></div>
<div id="print-area"></div>

<script src="assets/js/app.js"></script>
</body>
</html>
