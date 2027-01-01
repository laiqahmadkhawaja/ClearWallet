// assets/js/app.js - Personal Finance Mobile-First SPA

const state = {
    route: 'home',
    history: [],
    navDir: 'enter',
    pendingRequests: 0,
    data: null,
    ledgerFilter: { type: 'all', source_type: 'all', wallet_uuid: '', from_date: '', to_date: '', q: '' },
    recFilter: 'open',
    dueMode: 'in',
    activePartyUuid: null,
    activePartyLedger: null,
    reportRange: {
        from: new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10),
        to: new Date().toISOString().slice(0, 10)
    },
    pinEntry: '',
    unlocked: sessionStorage.getItem('cw_unlocked') === '1',
    initialSynced: false,
    liveTimer: null,
};

const I18N = {
    en: {
        nav_home: 'Home', nav_ledger: 'Ledger', nav_add: 'Add', nav_receivables: 'Udhar', nav_reports: 'Reports',
        net_balance: 'Net Balance', month_income: 'Month Income', month_expense: 'Month Expense',
        salary: 'Salary', other: 'Other', pending_in: 'Due In (Receivables)', pending_out: 'Due Out (Udhar)',
        quick_expense: 'Expense', quick_income: 'Income', quick_due: 'Due In', quick_due_out: 'Due Out',
        recent_activity: 'Recent Activity', view_all: 'View All', receive: 'Receive', pay: 'Pay',
        enter_pin: 'Enter PIN', settings: 'Settings & Sync',
        monthly_auto: 'Monthly Auto', parties_khata: 'Parties / Khata',
    },
    ur: {
        nav_home: 'ہوم', nav_ledger: 'کھاتہ', nav_add: 'اندراج', nav_receivables: 'ادھار', nav_reports: 'رپورٹس',
        net_balance: 'موجودہ بیلنس', month_income: 'ماہانہ آمدنی', month_expense: 'ماہانہ اخراجات',
        salary: 'تنخواہ', other: 'دیگر', pending_in: 'آنے والے پیسے', pending_out: 'دینے والے (ادھار)',
        quick_expense: 'خرچ', quick_income: 'آمدنی', quick_due: 'آنے والے', quick_due_out: 'دینے والے',
        recent_activity: 'حالیہ لین دین', view_all: 'سب دیکھیں', receive: 'وصول کریں', pay: 'ادا کریں',
        enter_pin: 'پن کوڈ درج کریں', settings: 'سیٹنگز اور کلاؤڈ',
        monthly_auto: 'ماہانہ آٹو', parties_khata: 'پارٹی کھاتہ',
    }
};

function t(key) {
    const lang = state.data?.settings?.language || 'en';
    return (I18N[lang] && I18N[lang][key]) || I18N.en[key] || key;
}

function applyLanguage() {
    const lang = state.data?.settings?.language || 'en';
    document.body.dir = lang === 'ur' ? 'rtl' : 'ltr';
    document.querySelectorAll('[data-i18n]').forEach(el => {
        el.textContent = t(el.dataset.i18n);
    });
}

function fmtMoney(n) {
    const sym = state.data?.settings?.currency_symbol || 'Rs.';
    const num = Number(n || 0);
    return `${sym} ${num.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 })}`;
}

function esc(str) {
    return String(str ?? '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
}

function showToast(msg) {
    const el = document.getElementById('toast');
    el.textContent = msg;
    el.classList.remove('hidden');
    clearTimeout(el._timer);
    el._timer = setTimeout(() => el.classList.add('hidden'), 2600);
}

function setLoading(isLoading) {
    state.pendingRequests = Math.max(0, state.pendingRequests + (isLoading ? 1 : -1));
    const bar = document.getElementById('top-progress-bar');
    if (bar) bar.classList.toggle('hidden', state.pendingRequests === 0);
}

function skeletonListHtml(count = 3) {
    return Array.from({ length: count }, () => `
        <div class="skeleton-card">
            <div class="skeleton-line w-60"></div>
            <div class="skeleton-line w-40"></div>
        </div>
    `).join('');
}

function getWebToken() {
    const urlTok = new URLSearchParams(window.location.search).get('token');
    if (urlTok) {
        localStorage.setItem('cw_web_token', urlTok.trim());
    }
    return localStorage.getItem('cw_web_token') || '';
}

async function api(action, payload = null, params = {}) {
    const qs = new URLSearchParams({ action, ...params }).toString();
    const headers = {};
    const webTok = getWebToken();
    if (webTok) headers['X-Sync-Token'] = webTok;
    if (payload) headers['Content-Type'] = 'application/json';
    const opts = payload
        ? { method: 'POST', headers, body: JSON.stringify(payload) }
        : { method: 'GET', headers };
    setLoading(true);
    try {
        const res = await fetch(`api.php?${qs}`, opts);
        const json = await res.json();
        if (res.status === 401) {
            const err = new Error(json.error || 'Sync token required');
            err.isAuth = true;
            throw err;
        }
        if (!json.ok) throw new Error(json.error || 'Request failed');
        return json;
    } finally {
        setLoading(false);
    }
}

function promptWebTokenModal() {
    openModal('Cloud Account Token', `
        <div class="lc-sub" style="margin-bottom:10px;">Enter your personal Sync Token to open your ClearWallet cloud account.</div>
        <div class="form-group"><label class="form-label">Sync Token</label>
            <input id="web-tok-input" class="form-control ltr-input" value="${esc(getWebToken())}" placeholder="cw_..." autofocus>
        </div>
        <button class="btn btn-primary btn-lg" onclick="saveWebToken()">Connect</button>
    `);
}

async function saveWebToken() {
    const tok = (document.getElementById('web-tok-input')?.value || '').trim();
    localStorage.setItem('cw_web_token', tok);
    closeModal();
    await bootstrap();
}

async function bootstrap() {
    try {
        state.data = await api('bootstrap');
        const isCloudWeb = state.data.driver === 'mysql';
        if (!isCloudWeb && !state.initialSynced && (state.data?.settings?.cloud_sync_url || '').trim() !== '' && navigator.onLine !== false) {
            state.initialSynced = true;
            await syncWithCloud(true);
            return;
        }
        if (isCloudWeb && !state.liveTimer) {
            state.liveTimer = setInterval(() => {
                const modalOpen = !document.getElementById('modal-overlay').classList.contains('hidden');
                if (!document.hidden && !modalOpen && state.unlocked && state.route !== 'settings') {
                    bootstrap();
                }
            }, 15000);
        }
        document.getElementById('top-title').textContent = state.data.settings.app_title || 'ClearWallet';
        applyLanguage();
        updateSyncBadge();
        if (state.data.generated_recurring_count > 0) {
            showToast(`Auto-created ${state.data.generated_recurring_count} monthly entry(s)`);
        }

        const pinHash = state.data.settings.pin_hash || '';
        document.getElementById('top-lock-btn').classList.toggle('hidden', !pinHash);
        if (pinHash && !state.unlocked) {
            showPinLockScreen(true);
        } else {
            state.unlocked = true;
        }
        render();
    } catch (e) {
        if (e.isAuth) {
            promptWebTokenModal();
        } else {
            showToast('Error: ' + e.message);
        }
    } finally {
        const splash = document.getElementById('splash-loader');
        splash.classList.add('fade-out');
        setTimeout(() => splash.classList.add('hidden'), 320);
    }
}

function updateSyncBadge() {
    const pending = state.data?.summary?.pending_sync || 0;
    const pill = document.getElementById('top-sync-btn');
    const txt = document.getElementById('sync-badge-text');
    if (pending > 0) {
        pill.classList.add('has-pending');
        txt.textContent = `Sync (${pending})`;
    } else {
        pill.classList.remove('has-pending');
        txt.textContent = 'Sync';
    }
}

/* PIN Lock */
function pinKey(k) {
    if (state.pinEntry.length >= 4) return;
    state.pinEntry += k;
    updatePinDots();
    if (state.pinEntry.length === 4) {
        const expected = state.data?.settings?.pin_hash || '';
        if (state.pinEntry === expected) {
            state.unlocked = true;
            sessionStorage.setItem('cw_unlocked', '1');
            document.getElementById('pin-lock-screen').classList.add('hidden');
            state.pinEntry = '';
            try { window.PersonalFinanceAndroid?.resetBiometricFailCount?.(); } catch (_) {}
        } else {
            showToast('Incorrect PIN');
            state.pinEntry = '';
            const dots = document.getElementById('pin-dots');
            dots.classList.remove('shake');
            void dots.offsetWidth;
            dots.classList.add('shake');
        }
        updatePinDots();
    }
}
function canUseBiometric() {
    try {
        return Boolean(
            window.PersonalFinanceAndroid &&
            typeof window.PersonalFinanceAndroid.canUseBiometric === 'function' &&
            window.PersonalFinanceAndroid.canUseBiometric()
        );
    } catch (_) {
        return false;
    }
}

function getBioFailCount() {
    try {
        if (window.PersonalFinanceAndroid && typeof window.PersonalFinanceAndroid.getBiometricFailCount === 'function') {
            return Number(window.PersonalFinanceAndroid.getBiometricFailCount() || 0);
        }
    } catch (_) {}
    return 0;
}

function isBioEnabled() {
    const val = state.data?.settings?.biometric_enabled;
    return (val === undefined || val === '' || val === '1') && canUseBiometric() && getBioFailCount() < 5;
}

function showPinLockScreen(autoPromptBio = false) {
    document.getElementById('pin-lock-screen').classList.remove('hidden');
    const bioEnabled = isBioEnabled();
    const bioBtn = document.getElementById('pin-bio-btn');
    if (bioBtn) bioBtn.classList.toggle('hidden', !bioEnabled);
    if (autoPromptBio && bioEnabled) {
        triggerBiometricUnlock();
    } else if (getBioFailCount() >= 5 && canUseBiometric()) {
        showToast('Fingerprint disabled after 5 failed tries. Use PIN.');
    }
}

function triggerBiometricUnlock() {
    if (getBioFailCount() >= 5) {
        const bioBtn = document.getElementById('pin-bio-btn');
        if (bioBtn) bioBtn.classList.add('hidden');
        showToast('Fingerprint disabled after 5 failed tries. Use PIN.');
        return;
    }
    if (window.PersonalFinanceAndroid && typeof window.PersonalFinanceAndroid.promptBiometricUnlock === 'function') {
        window.PersonalFinanceAndroid.promptBiometricUnlock();
    }
}

window.onAndroidBiometricResult = function (ok, msg) {
    if (ok) {
        state.unlocked = true;
        state.pinEntry = '';
        sessionStorage.setItem('cw_unlocked', '1');
        updatePinDots();
        document.getElementById('pin-lock-screen').classList.add('hidden');
    } else {
        if (getBioFailCount() >= 5 || /5 failed|lockout|too many/i.test(msg || '')) {
            const bioBtn = document.getElementById('pin-bio-btn');
            if (bioBtn) bioBtn.classList.add('hidden');
            showToast('Fingerprint disabled after 5 failed tries. Use PIN.');
        } else if (msg && !/use pin|cancel/i.test(msg)) {
            showToast(msg);
        }
    }
};

function lockAppNow() {
    state.unlocked = false;
    state.pinEntry = '';
    sessionStorage.removeItem('cw_unlocked');
    updatePinDots();
    showPinLockScreen(false);
}

function pinClear() { state.pinEntry = ''; updatePinDots(); }
function pinBack() { state.pinEntry = state.pinEntry.slice(0, -1); updatePinDots(); }
function updatePinDots() {
    document.querySelectorAll('#pin-dots .pin-dot').forEach((d, i) => {
        d.classList.toggle('filled', i < state.pinEntry.length);
    });
}

const TAB_ORDER = { home: 0, ledger: 1, receivables: 2, reports: 3 };

/* Routing */
function setRoute(tab, pushHistory = true, dir = null) {
    const prev = state.route;
    if (pushHistory && prev !== tab) state.history.push(prev);
    if (dir) {
        state.navDir = dir;
    } else if (prev === tab) {
        state.navDir = 'enter';
    } else if (TAB_ORDER[prev] !== undefined && TAB_ORDER[tab] !== undefined) {
        state.navDir = TAB_ORDER[tab] > TAB_ORDER[prev] ? 'next' : 'prev';
    } else {
        state.navDir = 'next';
    }
    state.route = tab;

    const subTitles = {
        settings: t('settings'),
        recurring: t('monthly_auto'),
        parties: t('parties_khata'),
        party_ledger: state.activePartyLedger?.party?.name || 'Party Ledger',
    };
    const isSub = Boolean(subTitles[tab]);
    document.getElementById('top-back-btn').classList.toggle('hidden', !isSub);
    document.getElementById('top-home-badge').classList.toggle('hidden', isSub);
    document.getElementById('top-title').textContent = isSub
        ? subTitles[tab]
        : (state.data?.settings?.app_title || 'ClearWallet');

    document.querySelectorAll('#bottom-nav .nav-item[data-tab]').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.tab === tab);
    });
    render();
}

function goBack() {
    const prev = state.history.pop() || 'home';
    setRoute(prev, false, 'prev');
}

window.handleAndroidBack = function () {
    const modal = document.getElementById('modal-overlay');
    if (modal && !modal.classList.contains('hidden')) {
        closeModal();
        return true;
    }
    if (state.route !== 'home') {
        goBack();
        return true;
    }
    return false;
};

function render() {
    if (!state.data) return;
    const view = document.getElementById('app-view');
    const cls = state.navDir === 'next' ? 'view-slide-next' : (state.navDir === 'prev' ? 'view-slide-prev' : 'view-enter');
    state.navDir = 'enter';
    view.classList.remove('view-enter', 'view-slide-next', 'view-slide-prev');
    void view.offsetWidth;
    view.classList.add(cls);
    if (state.route === 'home') renderHome();
    else if (state.route === 'ledger') renderLedger();
    else if (state.route === 'receivables') renderReceivables();
    else if (state.route === 'reports') renderReports();
    else if (state.route === 'settings') renderSettings();
    else if (state.route === 'recurring') renderRecurring();
    else if (state.route === 'parties') renderParties();
    else if (state.route === 'party_ledger') renderPartyLedger();
}

/* 1. HOME */
function renderHome() {
    const s = state.data.summary;
    const wallets = state.data.wallets || [];
    const pendingRecs = (state.data.receivables || []).filter(r => r.status !== 'settled').slice(0, 3);
    const pendingPays = (state.data.payables || []).filter(p => p.status !== 'settled').slice(0, 3);
    const recent = (state.data.recent_transactions || []).slice(0, 8);

    const view = document.getElementById('app-view');
    view.innerHTML = `
        <div class="hero-card">
            <div class="hero-label">${t('net_balance')}</div>
            <div class="hero-amount value-pop">${fmtMoney(s.net_balance)}</div>
            <div class="hero-chips">
                <div class="hero-chip">
                    <span>${t('month_income')}</span>
                    <strong>${fmtMoney(s.month_income)}</strong>
                    <span style="font-size:10px;opacity:.85;margin-top:2px;">${t('salary')}: ${fmtMoney(s.month_salary)} · ${t('other')}: ${fmtMoney(s.month_other_income)}</span>
                </div>
                <div class="hero-chip">
                    <span>${t('month_expense')}</span>
                    <strong>${fmtMoney(s.month_expense)}</strong>
                    <span style="font-size:10px;opacity:.85;margin-top:2px;">${t('pending_in')}: ${fmtMoney(s.pending_receivables)}</span>
                </div>
            </div>
        </div>

        <div class="section-head" style="margin-top:12px;">
            <h3>Accounts / Wallets</h3>
            <div>
                <button class="link-btn" onclick="openTransferModal()" style="margin-right:10px;">Transfer</button>
                <button class="link-btn" onclick="openMasterModal('wallet')">+ Add</button>
            </div>
        </div>
        <div class="wallet-strip" style="padding-top:0;">
            ${wallets.map(w => `
                <div class="wallet-card" onclick="openWalletDetail('${w.uuid}')">
                    <div class="w-name">${esc(w.name)}</div>
                    <div class="w-bal">${fmtMoney(w.balance)}</div>
                </div>
            `).join('')}
        </div>

        <div class="quick-actions" style="grid-template-columns: repeat(4, 1fr);">
            <div class="qa-tile" onclick="openQuickAddModal('expense')">
                <div class="qa-icon" style="background:var(--maroon-soft);color:var(--red);">−</div>
                ${t('quick_expense')}
            </div>
            <div class="qa-tile" onclick="openQuickAddModal('income')">
                <div class="qa-icon" style="background:var(--green-soft);color:var(--green-primary);">+</div>
                ${t('quick_income')}
            </div>
            <div class="qa-tile" onclick="openQuickAddModal('receivable')">
                <div class="qa-icon" style="background:var(--gold-soft);color:#92400E;">↓</div>
                ${t('quick_due')}
            </div>
            <div class="qa-tile" onclick="openQuickAddModal('payable')">
                <div class="qa-icon" style="background:var(--maroon-soft);color:var(--maroon);">↑</div>
                ${t('quick_due_out')}
            </div>
        </div>

        <div class="btn-row-2" style="margin-bottom:14px;">
            <button class="btn btn-soft" style="display:flex;justify-content:space-between;align-items:center;" onclick="setRoute('recurring')">
                <span>&#128260; ${t('monthly_auto')}</span>
                <span class="badge badge-salary">${(state.data.recurring_rules || []).filter(r => Number(r.is_active) === 1).length}</span>
            </button>
            <button class="btn btn-soft" style="display:flex;justify-content:space-between;align-items:center;" onclick="setRoute('parties')">
                <span>&#128214; ${t('parties_khata')}</span>
                <span class="badge badge-salary">${(state.data.parties || []).length}</span>
            </button>
        </div>

        ${pendingRecs.length ? `
            <div class="section-head">
                <h3>${t('pending_in')} (${fmtMoney(s.pending_receivables)})</h3>
                <button class="link-btn" onclick="state.dueMode='in';setRoute('receivables')">${t('view_all')}</button>
            </div>
            <div class="list-stack">
                ${pendingRecs.map(r => `
                    <div class="list-card" onclick="openReceivePaymentModal('${r.uuid}')">
                        <div class="lc-main">
                            <div class="lc-title">${esc(r.payer_name)}</div>
                            <div class="lc-sub">${r.due_date ? 'Due: ' + esc(r.due_date) : 'No due date'} · Paid ${fmtMoney(r.received_amount)} / ${fmtMoney(r.expected_amount)}</div>
                        </div>
                        <div class="lc-right">
                            <div class="amt-green">${fmtMoney(r.remaining_amount)}</div>
                            <span class="badge badge-${r.status}">${t('receive')}</span>
                        </div>
                    </div>
                `).join('')}
            </div>
        ` : ''}

        ${pendingPays.length ? `
            <div class="section-head">
                <h3>${t('pending_out')} (${fmtMoney(s.pending_payables || 0)})</h3>
                <button class="link-btn" onclick="state.dueMode='out';setRoute('receivables')">${t('view_all')}</button>
            </div>
            <div class="list-stack">
                ${pendingPays.map(p => `
                    <div class="list-card" onclick="openPayPayableModal('${p.uuid}')">
                        <div class="lc-main">
                            <div class="lc-title">${esc(p.payee_name)}</div>
                            <div class="lc-sub">${p.due_date ? 'Due: ' + esc(p.due_date) : 'No due date'} · Paid ${fmtMoney(p.paid_amount)} / ${fmtMoney(p.expected_amount)}</div>
                        </div>
                        <div class="lc-right">
                            <div class="amt-red">${fmtMoney(p.remaining_amount)}</div>
                            <span class="badge badge-${p.status}">${t('pay')}</span>
                        </div>
                    </div>
                `).join('')}
            </div>
        ` : ''}

        <div class="section-head">
            <h3>${t('recent_activity')}</h3>
            <button class="link-btn" onclick="setRoute('ledger')">${t('view_all')}</button>
        </div>
        <div class="list-stack">
            ${recent.length ? recent.map(renderTxRow).join('') : '<div class="list-card"><div class="lc-sub">No transactions yet. Tap + to add your first entry.</div></div>'}
        </div>
    `;
}

function renderTxRow(tx) {
    const isInc = tx.tx_type === 'income';
    const label = isInc ? (tx.source_name || 'Income') : (tx.category_name || 'Expense');
    const subParts = [tx.tx_date, tx.wallet_name, tx.party_name, tx.notes].filter(Boolean);
    return `
        <div class="list-card" onclick='openEditTxModal(${JSON.stringify(tx).replace(/'/g, "&#39;")})'>
            <div class="lc-main">
                <div class="lc-title">${esc(label)} ${isInc && tx.source_type === 'salary' ? '<span class="badge badge-salary">Salary</span>' : ''}</div>
                <div class="lc-sub">${esc(subParts.join(' · '))}</div>
            </div>
            <div class="lc-right">
                <div class="${isInc ? 'amt-green' : 'amt-red'}">${isInc ? '+' : '−'} ${fmtMoney(tx.amount)}</div>
            </div>
        </div>
    `;
}

/* 2. LEDGER */
async function renderLedger() {
    const f = state.ledgerFilter;
    const view = document.getElementById('app-view');
    view.innerHTML = `
        <div class="pill-row">
            <button class="cat-pill ${f.type === 'all' && f.source_type === 'all' ? 'active' : ''}" onclick="setLedgerFilter('all','all')">All</button>
            <button class="cat-pill ${f.type === 'income' && f.source_type === 'all' ? 'active' : ''}" onclick="setLedgerFilter('income','all')">Income</button>
            <button class="cat-pill ${f.type === 'expense' ? 'active' : ''}" onclick="setLedgerFilter('expense','all')">Expense</button>
            <button class="cat-pill ${f.source_type === 'salary' ? 'active' : ''}" onclick="setLedgerFilter('income','salary')">Salary</button>
            <button class="cat-pill ${f.source_type === 'other' ? 'active' : ''}" onclick="setLedgerFilter('income','other')">Other Income</button>
        </div>
        <div class="btn-row-2" style="margin-bottom:10px;">
            <input type="date" class="form-control" value="${esc(f.from_date)}" onchange="state.ledgerFilter.from_date=this.value;renderLedger()">
            <input type="date" class="form-control" value="${esc(f.to_date)}" onchange="state.ledgerFilter.to_date=this.value;renderLedger()">
        </div>
        <div class="btn-row-2" style="margin-bottom:10px;">
            <select class="form-control" onchange="state.ledgerFilter.wallet_uuid=this.value;renderLedger()">
                <option value="">All Accounts</option>
                ${(state.data.wallets || []).map(w => `<option value="${w.uuid}" ${f.wallet_uuid === w.uuid ? 'selected' : ''}>${esc(w.name)}</option>`).join('')}
            </select>
            <input type="search" class="form-control" placeholder="Search notes..." value="${esc(f.q)}" onkeydown="if(event.key==='Enter'){state.ledgerFilter.q=this.value;renderLedger()}" onblur="if(this.value!==state.ledgerFilter.q){state.ledgerFilter.q=this.value;renderLedger()}">
        </div>
        <div id="ledger-list" class="list-stack">${skeletonListHtml(4)}</div>
    `;

    try {
        const res = await api('list_ledger', null, f);
        const rows = res.transactions || [];
        let totIn = 0, totOut = 0;
        rows.forEach(r => { if (r.tx_type === 'income') totIn += Number(r.amount); else totOut += Number(r.amount); });
        const summaryHtml = `
            <div class="list-card" style="background:var(--green-soft);border-color:transparent;">
                <div class="lc-sub" style="color:var(--green-dark);font-weight:700;">${rows.length} entries</div>
                <div style="font-size:13px;font-weight:800;color:var(--green-dark);">+${fmtMoney(totIn)} &nbsp;|&nbsp; −${fmtMoney(totOut)}</div>
            </div>
        `;
        document.getElementById('ledger-list').innerHTML = summaryHtml + (rows.length ? rows.map(renderTxRow).join('') : '<div class="list-card"><div class="lc-sub">No matching entries.</div></div>');
    } catch (e) {
        showToast(e.message);
    }
}

function setLedgerFilter(type, sourceType) {
    state.ledgerFilter.type = type;
    state.ledgerFilter.source_type = sourceType;
    renderLedger();
}

/* 3. RECEIVABLES & PAYABLES (UDHAR) */
function renderReceivables() {
    const isOut = state.dueMode === 'out';
    const all = isOut ? (state.data.payables || []) : (state.data.receivables || []);
    const filtered = all.filter(r => {
        if (state.recFilter === 'open') return r.status !== 'settled';
        if (state.recFilter === 'settled') return r.status === 'settled';
        return true;
    });

    document.getElementById('app-view').innerHTML = `
        <div class="seg-tabs" style="grid-template-columns: 1fr 1fr 1fr; margin-bottom: 10px;">
            <button type="button" class="seg-tab ${!isOut ? 'active' : ''}" onclick="state.dueMode='in';renderReceivables()">Due In</button>
            <button type="button" class="seg-tab ${isOut ? 'active' : ''}" onclick="state.dueMode='out';renderReceivables()">Due Out</button>
            <button type="button" class="seg-tab" onclick="setRoute('parties')">Khata (${(state.data.parties || []).length})</button>
        </div>
        <div class="pill-row">
            <button class="cat-pill ${state.recFilter === 'open' ? 'active' : ''}" onclick="state.recFilter='open';renderReceivables()">Pending / Partial</button>
            <button class="cat-pill ${state.recFilter === 'settled' ? 'active' : ''}" onclick="state.recFilter='settled';renderReceivables()">Settled</button>
            <button class="cat-pill ${state.recFilter === 'all' ? 'active' : ''}" onclick="state.recFilter='all';renderReceivables()">All</button>
        </div>
        <button class="btn ${isOut ? 'btn-maroon' : 'btn-primary'} btn-lg" style="margin-bottom:12px;" onclick="openQuickAddModal('${isOut ? 'payable' : 'receivable'}')">
            ${isOut ? '+ Add Due Out (Udhar Taken)' : '+ Add Due In (Expected Income)'}
        </button>
        <div class="list-stack">
            ${filtered.length ? filtered.map(r => {
                const paidAmt = isOut ? r.paid_amount : r.received_amount;
                const pct = r.expected_amount > 0 ? Math.min(100, Math.round((paidAmt / r.expected_amount) * 100)) : 0;
                const name = isOut ? r.payee_name : r.payer_name;
                const subLabel = isOut ? (r.category_name || 'Udhar') : (r.source_name || 'Income');
                return `
                    <div class="list-card" style="flex-direction:column;align-items:stretch;" onclick="${isOut ? `openPayableDetail('${r.uuid}')` : `openReceivableDetail('${r.uuid}')`}">
                        <div style="display:flex;justify-content:space-between;align-items:center;">
                            <div>
                                <div class="lc-title">${esc(name)}</div>
                                <div class="lc-sub">${esc(subLabel)} ${r.due_date ? '· Due ' + esc(r.due_date) : ''}</div>
                            </div>
                            <span class="badge badge-${r.status}">${esc(r.status.toUpperCase())}</span>
                        </div>
                        <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-top:6px;">
                            <span>${isOut ? 'Paid' : 'Received'}: <strong>${fmtMoney(paidAmt)}</strong> / ${fmtMoney(r.expected_amount)}</span>
                            <span style="color:${isOut ? 'var(--red)' : 'var(--green-primary)'};font-weight:800;">Remaining: ${fmtMoney(r.remaining_amount)}</span>
                        </div>
                        <div class="prog-track"><div class="prog-fill" style="width:${pct}%;${isOut ? 'background:var(--maroon);' : ''}"></div></div>
                    </div>
                `;
            }).join('') : `<div class="list-card"><div class="lc-sub">No ${isOut ? 'payables (Due Out)' : 'receivables (Due In)'} in this view.</div></div>`}
        </div>
    `;
}

/* 4. REPORTS */
function setReportPreset(preset) {
    const now = new Date();
    const y = now.getFullYear();
    const m = now.getMonth();
    const iso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    if (preset === 'this_month') {
        state.reportRange = { from: iso(new Date(y, m, 1)), to: iso(new Date(y, m + 1, 0)) };
    } else if (preset === 'last_month') {
        state.reportRange = { from: iso(new Date(y, m - 1, 1)), to: iso(new Date(y, m, 0)) };
    } else if (preset === '3_months') {
        state.reportRange = { from: iso(new Date(y, m - 2, 1)), to: iso(new Date(y, m + 1, 0)) };
    } else if (preset === 'this_year') {
        state.reportRange = { from: `${y}-01-01`, to: `${y}-12-31` };
    } else if (preset === 'all') {
        state.reportRange = { from: '2020-01-01', to: iso(new Date(y + 1, 11, 31)) };
    }
    state.reportPreset = preset;
    renderReports();
}

async function renderReports() {
    const r = state.reportRange;
    const p = state.reportPreset || 'this_month';
    const view = document.getElementById('app-view');
    view.innerHTML = `
        <div class="pill-row">
            <button class="cat-pill ${p === 'this_month' ? 'active' : ''}" onclick="setReportPreset('this_month')">This Month</button>
            <button class="cat-pill ${p === 'last_month' ? 'active' : ''}" onclick="setReportPreset('last_month')">Last Month</button>
            <button class="cat-pill ${p === '3_months' ? 'active' : ''}" onclick="setReportPreset('3_months')">3 Months</button>
            <button class="cat-pill ${p === 'this_year' ? 'active' : ''}" onclick="setReportPreset('this_year')">This Year</button>
            <button class="cat-pill ${p === 'all' ? 'active' : ''}" onclick="setReportPreset('all')">All Time</button>
        </div>
        <div class="btn-row-2" style="margin-bottom:10px;">
            <input type="date" class="form-control" value="${esc(r.from)}" onchange="state.reportPreset='custom';state.reportRange.from=this.value;renderReports()">
            <input type="date" class="form-control" value="${esc(r.to)}" onchange="state.reportPreset='custom';state.reportRange.to=this.value;renderReports()">
        </div>
        <div id="reports-content" class="list-stack">${skeletonListHtml(3)}</div>
    `;

    try {
        const rep = await api('get_reports', null, { from_date: r.from, to_date: r.to });
        const incTotal = rep.income_by_source.reduce((a, b) => a + Number(b.total), 0);
        const expTotal = rep.expense_by_category.reduce((a, b) => a + Number(b.total), 0);
        const salaryTotal = rep.income_by_source.filter(x => x.source_type === 'salary').reduce((a, b) => a + Number(b.total), 0);
        const otherTotal = incTotal - salaryTotal;
        const netTotal = incTotal - expTotal;
        const savingsRate = incTotal > 0 ? Math.round((netTotal / incTotal) * 100) : 0;
        const dayDiff = Math.max(1, Math.round((new Date(rep.to_date) - new Date(rep.from_date)) / 86400000) + 1);
        const avgDailyExp = expTotal / dayDiff;
        const trend = rep.monthly_trend || [];
        const maxTrend = Math.max(1, ...trend.map(t => Math.max(Number(t.total_in), Number(t.total_out))));
        const wallets = rep.wallet_summary || [];
        const parties = rep.party_summary || [];
        const topExp = rep.top_expenses || [];

        document.getElementById('reports-content').innerHTML = `
            <div class="hero-card" style="margin-bottom:14px;">
                <div class="hero-label">Net Cashflow (${esc(rep.from_date)} to ${esc(rep.to_date)})</div>
                <div class="hero-amount">${fmtMoney(netTotal)}</div>
                <div class="hero-chips">
                    <div class="hero-chip">
                        <span>Total Income</span>
                        <strong>${fmtMoney(incTotal)}</strong>
                        <span style="font-size:10px;opacity:.85;margin-top:2px;">Savings Rate: ${savingsRate}%</span>
                    </div>
                    <div class="hero-chip">
                        <span>Total Expense</span>
                        <strong>${fmtMoney(expTotal)}</strong>
                        <span style="font-size:10px;opacity:.85;margin-top:2px;">Avg/day: ${fmtMoney(avgDailyExp)}</span>
                    </div>
                </div>
            </div>

            ${trend.length ? `
                <div class="section-head"><h3>6-Month Cashflow Trend</h3></div>
                <div class="list-stack">
                    ${trend.map(m => {
                        const inW = Math.round((Number(m.total_in) / maxTrend) * 100);
                        const outW = Math.round((Number(m.total_out) / maxTrend) * 100);
                        const mNet = Number(m.total_in) - Number(m.total_out);
                        return `
                            <div class="list-card" style="flex-direction:column;align-items:stretch;">
                                <div style="display:flex;justify-content:space-between;font-size:13px;">
                                    <strong>${esc(m.ym)}</strong>
                                    <span class="${mNet >= 0 ? 'amt-green' : 'amt-red'}">${mNet >= 0 ? '+' : ''}${fmtMoney(mNet)}</span>
                                </div>
                                <div style="display:flex;justify-content:space-between;font-size:11.5px;color:var(--text-muted);margin-top:3px;">
                                    <span>In: ${fmtMoney(m.total_in)}</span>
                                    <span>Out: ${fmtMoney(m.total_out)}</span>
                                </div>
                                <div class="prog-track" style="height:5px;margin-top:5px;"><div class="prog-fill" style="width:${inW}%;background:var(--green-primary);"></div></div>
                                <div class="prog-track" style="height:5px;margin-top:3px;"><div class="prog-fill" style="width:${outW}%;background:var(--red);"></div></div>
                            </div>
                        `;
                    }).join('')}
                </div>
            ` : ''}

            <div class="section-head"><h3>Income by Source (Salary vs Other)</h3></div>
            <div class="list-card" style="margin-bottom:8px;">
                <div class="lc-main"><div class="lc-title">Salary: ${fmtMoney(salaryTotal)}</div></div>
                <div class="lc-right"><div class="lc-title">Other: ${fmtMoney(otherTotal)}</div></div>
            </div>
            <div class="list-stack">
                ${rep.income_by_source.map(s => {
                    const pct = incTotal > 0 ? Math.round((Number(s.total) / incTotal) * 100) : 0;
                    return `
                        <div class="list-card" style="flex-direction:column;align-items:stretch;">
                            <div style="display:flex;justify-content:space-between;">
                                <strong>${esc(s.name)} <span class="badge badge-${s.source_type}">${esc(s.source_type)}</span></strong>
                                <span class="amt-green">${fmtMoney(s.total)} (${pct}%)</span>
                            </div>
                            <div class="prog-track"><div class="prog-fill" style="width:${pct}%;background:${esc(s.color)}"></div></div>
                        </div>
                    `;
                }).join('') || '<div class="list-card"><div class="lc-sub">No income in this period.</div></div>'}
            </div>

            <div class="section-head"><h3>Expenses by Category</h3></div>
            <div class="list-stack">
                ${rep.expense_by_category.map(c => {
                    const pct = expTotal > 0 ? Math.round((Number(c.total) / expTotal) * 100) : 0;
                    const budget = Number(c.monthly_budget || 0);
                    const overBudget = budget > 0 && Number(c.total) > budget;
                    return `
                        <div class="list-card" style="flex-direction:column;align-items:stretch;">
                            <div style="display:flex;justify-content:space-between;">
                                <strong>${esc(c.name)} (${c.tx_count})</strong>
                                <span class="amt-red">${fmtMoney(c.total)} (${pct}%)</span>
                            </div>
                            ${budget > 0 ? `<div class="lc-sub" style="color:${overBudget ? 'var(--red)' : 'var(--text-muted)'};">${overBudget ? 'Over budget!' : 'Budget'}: ${fmtMoney(c.total)} / ${fmtMoney(budget)}</div>` : ''}
                            <div class="prog-track"><div class="prog-fill" style="width:${pct}%;background:${esc(c.color)}"></div></div>
                        </div>
                    `;
                }).join('') || '<div class="list-card"><div class="lc-sub">No expenses in this period.</div></div>'}
            </div>

            ${wallets.length ? `
                <div class="section-head"><h3>Account / Wallet Flow</h3></div>
                <div class="list-stack">
                    ${wallets.map(w => {
                        const wNet = Number(w.total_in) - Number(w.total_out);
                        return `
                            <div class="list-card">
                                <div class="lc-main">
                                    <div class="lc-title">${esc(w.name)}</div>
                                    <div class="lc-sub">In: ${fmtMoney(w.total_in)} · Out: ${fmtMoney(w.total_out)}</div>
                                </div>
                                <div class="lc-right"><div class="${wNet >= 0 ? 'amt-green' : 'amt-red'}">${wNet >= 0 ? '+' : ''}${fmtMoney(wNet)}</div></div>
                            </div>
                        `;
                    }).join('')}
                </div>
            ` : ''}

            ${topExp.length ? `
                <div class="section-head"><h3>Top 5 Expenses</h3></div>
                <div class="list-stack">
                    ${topExp.map(e => `
                        <div class="list-card">
                            <div class="lc-main">
                                <div class="lc-title">${esc(e.category_name)}</div>
                                <div class="lc-sub">${esc(e.tx_date)}${e.wallet_name ? ' · ' + esc(e.wallet_name) : ''}${e.notes ? ' · ' + esc(e.notes) : ''}</div>
                            </div>
                            <div class="lc-right"><div class="amt-red">${fmtMoney(e.amount)}</div></div>
                        </div>
                    `).join('')}
                </div>
            ` : ''}

            ${parties.length ? `
                <div class="section-head"><h3>Top People / Parties</h3></div>
                <div class="list-stack">
                    ${parties.map(pt => `
                        <div class="list-card">
                            <div class="lc-main">
                                <div class="lc-title">${esc(pt.name)} <span class="badge badge-other">${esc(pt.party_type)}</span></div>
                                <div class="lc-sub">${pt.tx_count} entries · In: ${fmtMoney(pt.total_in)} · Out: ${fmtMoney(pt.total_out)}</div>
                            </div>
                            <div class="lc-right"><div class="${Number(pt.total_in) >= Number(pt.total_out) ? 'amt-green' : 'amt-red'}">${fmtMoney(Number(pt.total_in) - Number(pt.total_out))}</div></div>
                        </div>
                    `).join('')}
                </div>
            ` : ''}

            <div class="section-head"><h3>Due In &amp; Due Out (Udhar)</h3></div>
            <div class="list-card" style="margin-bottom:8px;">
                <div class="lc-main">
                    <div class="lc-title">Due In (Receivables): ${fmtMoney(rep.receivables_summary.expected)}</div>
                    <div class="lc-sub">Received: ${fmtMoney(rep.receivables_summary.received)}</div>
                </div>
                <div class="lc-right"><div class="amt-green">Due: ${fmtMoney(rep.receivables_summary.remaining)}</div></div>
            </div>
            <div class="list-card">
                <div class="lc-main">
                    <div class="lc-title">Due Out (Payables): ${fmtMoney(rep.payables_summary?.expected || 0)}</div>
                    <div class="lc-sub">Paid: ${fmtMoney(rep.payables_summary?.paid || 0)}</div>
                </div>
                <div class="lc-right"><div class="amt-red">Owed: ${fmtMoney(rep.payables_summary?.remaining || 0)}</div></div>
            </div>

            <div class="btn-row-2" style="margin-top:16px;">
                <button class="btn btn-primary" onclick='printReport(${JSON.stringify(rep).replace(/'/g, "&#39;")})'>Print Report</button>
                <button class="btn btn-soft" onclick="exportCsv()">Export CSV</button>
            </div>
        `;
    } catch (e) {
        showToast(e.message);
    }
}

/* 5. SETTINGS & CLOUD SYNC */
function renderSettings() {
    const st = state.data.settings;
    document.getElementById('app-view').innerHTML = `
        <div class="list-card" style="flex-direction:column;align-items:stretch;margin-bottom:12px;">
            <h3 style="margin:0 0 8px;">Cloud Sync (Local + Cloud)</h3>
            <div class="lc-sub" style="margin-bottom:10px;">Last synced: ${esc(st.last_synced_at || 'Never')} · Pending: ${state.data.summary.pending_sync}</div>
            <div class="form-group">
                <label class="form-label">Cloud Server Base URL (e.g. https://yourdomain.com/finance)</label>
                <input id="set-sync-url" class="form-control ltr-input" value="${esc(st.cloud_sync_url || '')}" placeholder="https://example.com/finance">
            </div>
            <div class="form-group">
                <label class="form-label">Cloud Sync Token</label>
                <input id="set-sync-token" type="password" class="form-control ltr-input" value="${esc(st.cloud_sync_token || '')}">
            </div>
            <div class="btn-row-2">
                <button class="btn btn-primary" onclick="saveCloudSettings()">Save Sync</button>
                <button class="btn btn-gold" onclick="syncWithCloud()">Sync Now</button>
            </div>
        </div>

        <div class="list-card" style="flex-direction:column;align-items:stretch;margin-bottom:12px;">
            <h3 style="margin:0 0 10px;">Preferences &amp; Security</h3>
            <div class="form-group">
                <label class="form-label">App Title</label>
                <input id="set-title" class="form-control" value="${esc(st.app_title || 'ClearWallet')}">
            </div>
            <div class="btn-row-2">
                <div class="form-group">
                    <label class="form-label">Currency</label>
                    <input id="set-currency" class="form-control" value="${esc(st.currency_symbol || 'Rs.')}">
                </div>
                <div class="form-group">
                    <label class="form-label">Language</label>
                    <select id="set-lang" class="form-control">
                        <option value="en" ${st.language === 'en' ? 'selected' : ''}>English</option>
                        <option value="ur" ${st.language === 'ur' ? 'selected' : ''}>اردو (Urdu)</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">4-Digit PIN Lock (leave blank to disable)</label>
                <input id="set-pin" type="password" maxlength="4" inputmode="numeric" class="form-control ltr-input" value="${esc(st.pin_hash || '')}">
            </div>
            ${canUseBiometric() ? `
                <div class="form-group">
                    <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:700;">
                        <input type="checkbox" id="set-bio" ${(st.biometric_enabled === undefined || st.biometric_enabled === '' || st.biometric_enabled === '1') ? 'checked' : ''}> Enable Fingerprint / Biometric Unlock
                    </label>
                </div>
            ` : ''}
            <button class="btn btn-primary btn-lg" onclick="saveGeneralSettings()">Save Preferences</button>
            ${st.pin_hash ? `<button class="btn btn-outline btn-lg" style="margin-top:8px;" onclick="lockAppNow()">Lock App Now</button>` : ''}
        </div>

        <div class="list-card" style="flex-direction:column;align-items:stretch;margin-bottom:12px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <h3 style="margin:0;">Accounts / Wallets</h3>
                <div>
                    <button class="link-btn" onclick="openTransferModal()" style="margin-right:10px;">Transfer</button>
                    <button class="link-btn" onclick="openMasterModal('wallet')">+ Add</button>
                </div>
            </div>
            <div class="list-stack">
                ${(state.data.wallets || []).map(w => `
                    <div class="list-card" onclick="openWalletDetail('${w.uuid}')">
                        <div class="lc-main">
                            <div class="lc-title">${esc(w.name)}</div>
                            <div class="lc-sub">${esc(w.wallet_type)} · Opening: ${fmtMoney(w.opening_balance)}</div>
                        </div>
                        <div class="lc-right"><div class="amt-green">${fmtMoney(w.balance)}</div></div>
                    </div>
                `).join('')}
            </div>
        </div>

        <div class="list-card" style="flex-direction:column;align-items:stretch;margin-bottom:12px;">
            <h3 style="margin:0 0 10px;">Manage Lists &amp; Backup</h3>
            <div class="btn-row-2" style="margin-bottom:8px;">
                <button class="btn btn-soft" onclick="openMasterModal('source')">+ Income Source</button>
                <button class="btn btn-soft" onclick="openMasterModal('category')">+ Expense Category</button>
            </div>
            <div class="btn-row-2" style="margin-bottom:8px;">
                <button class="btn btn-soft" onclick="setRoute('recurring')">Monthly Auto Rules</button>
                <button class="btn btn-soft" onclick="setRoute('parties')">Parties / Khata</button>
            </div>
            <div class="btn-row-2">
                <button class="btn btn-outline" onclick="openMasterModal('wallet')">+ Account / Wallet</button>
                <button class="btn btn-outline" onclick="downloadJsonBackup()">JSON Backup</button>
            </div>
        </div>
    `;
}

/* MODALS */
function openModal(title, html) {
    const ov = document.getElementById('modal-overlay');
    ov.classList.remove('closing', 'hidden');
    document.getElementById('modal-title').textContent = title;
    document.getElementById('modal-body').innerHTML = html;
    attachAmountCalculators();
}
function closeModal() {
    const ov = document.getElementById('modal-overlay');
    if (ov.classList.contains('hidden') || ov.classList.contains('closing')) return;
    ov.classList.add('closing');
    setTimeout(() => {
        ov.classList.add('hidden');
        ov.classList.remove('closing');
    }, 175);
}

/* BUILT-IN CALCULATOR (DIGIKHATA STYLE) */
function evalCalcExpr(raw) {
    if (raw === null || raw === undefined) return NaN;
    let s = String(raw).trim()
        .replace(/×/g, '*').replace(/÷/g, '/').replace(/−/g, '-')
        .replace(/,/g, '').replace(/\s+/g, '');
    if (!s) return NaN;
    if (/^[0-9]+(\.[0-9]+)?$/.test(s)) return parseFloat(s);

    // Support pocket-calculator % like 1000+10% -> 1000+(1000*10/100)
    s = s.replace(/([0-9]+(?:\.[0-9]+)?)([+-])([0-9]+(?:\.[0-9]+)?)%/g, (_, a, op, b) => `${a}${op}(${a}*${b}/100)`);
    s = s.replace(/([0-9]+(?:\.[0-9]+)?)%/g, '($1/100)');

    if (!/^[0-9+\-*/().]+$/.test(s)) return NaN;

    const tokens = [];
    let i = 0;
    while (i < s.length) {
        const ch = s[i];
        if (/[0-9.]/.test(ch)) {
            let num = '';
            while (i < s.length && /[0-9.]/.test(s[i])) num += s[i++];
            if (isNaN(Number(num))) return NaN;
            tokens.push(Number(num));
        } else if ('+-*/()'.includes(ch)) {
            if (ch === '-' && (tokens.length === 0 || '+-*/('.includes(tokens[tokens.length - 1]))) {
                // Unary minus
                i++;
                let num = '-';
                while (i < s.length && /[0-9.]/.test(s[i])) num += s[i++];
                if (num === '-' || isNaN(Number(num))) return NaN;
                tokens.push(Number(num));
            } else {
                tokens.push(ch);
                i++;
            }
        } else {
            return NaN;
        }
    }

    let pos = 0;
    function parseExpr() {
        let val = parseTerm();
        while (pos < tokens.length && (tokens[pos] === '+' || tokens[pos] === '-')) {
            const op = tokens[pos++];
            const rhs = parseTerm();
            val = op === '+' ? val + rhs : val - rhs;
        }
        return val;
    }
    function parseTerm() {
        let val = parseFactor();
        while (pos < tokens.length && (tokens[pos] === '*' || tokens[pos] === '/')) {
            const op = tokens[pos++];
            const rhs = parseFactor();
            if (op === '/' && rhs === 0) return NaN;
            val = op === '*' ? val * rhs : val / rhs;
        }
        return val;
    }
    function parseFactor() {
        if (tokens[pos] === '(') {
            pos++;
            const val = parseExpr();
            if (tokens[pos] !== ')') return NaN;
            pos++;
            return val;
        }
        const t = tokens[pos++];
        return typeof t === 'number' ? t : NaN;
    }
    const res = parseExpr();
    if (pos !== tokens.length || !isFinite(res)) return NaN;
    return Math.round(res * 100) / 100;
}

function getAmountVal(id) {
    const el = document.getElementById(id);
    if (!el) return NaN;
    const val = evalCalcExpr(el.value);
    if (isFinite(val)) el.value = val;
    return val;
}

function attachAmountCalculators() {
    document.querySelectorAll('#modal-body input.amount-big').forEach(inp => {
        if (inp.dataset.calcAttached) return;
        inp.dataset.calcAttached = '1';
        inp.type = 'text';
        inp.inputMode = 'decimal';
        inp.autocomplete = 'off';

        const wrap = document.createElement('div');
        wrap.className = 'calc-wrap';
        inp.parentNode.insertBefore(wrap, inp);
        wrap.appendChild(inp);

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'calc-toggle-btn';
        btn.title = 'Calculator';
        btn.innerHTML = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2"/><line x1="8" y1="6" x2="16" y2="6"/><line x1="8" y1="10" x2="8.01" y2="10"/><line x1="12" y1="10" x2="12.01" y2="10"/><line x1="16" y1="10" x2="16.01" y2="10"/><line x1="8" y1="14" x2="8.01" y2="14"/><line x1="12" y1="14" x2="12.01" y2="14"/><line x1="16" y1="14" x2="16.01" y2="14"/><line x1="8" y1="18" x2="8.01" y2="18"/><line x1="12" y1="18" x2="12.01" y2="18"/><line x1="16" y1="18" x2="16.01" y2="18"/></svg>`;
        wrap.appendChild(btn);

        const preview = document.createElement('div');
        preview.className = 'calc-preview hidden';
        wrap.insertAdjacentElement('afterend', preview);

        const pad = document.createElement('div');
        pad.className = 'calc-pad hidden';
        const keys = [
            { l: 'C', cls: 'calc-fn', v: 'C' },
            { l: '⌫', cls: 'calc-fn', v: 'BACK' },
            { l: '%', cls: 'calc-op', v: '%' },
            { l: '÷', cls: 'calc-op', v: '÷' },
            { l: '7', v: '7' }, { l: '8', v: '8' }, { l: '9', v: '9' }, { l: '×', cls: 'calc-op', v: '×' },
            { l: '4', v: '4' }, { l: '5', v: '5' }, { l: '6', v: '6' }, { l: '−', cls: 'calc-op', v: '−' },
            { l: '1', v: '1' }, { l: '2', v: '2' }, { l: '3', v: '3' }, { l: '+', cls: 'calc-op', v: '+' },
            { l: '0', v: '0' }, { l: '00', v: '00' }, { l: '.', v: '.' }, { l: '=', cls: 'calc-eq', v: '=' },
        ];
        pad.innerHTML = keys.map(k => `<button type="button" class="calc-key ${k.cls || ''}" data-v="${k.v}">${k.l}</button>`).join('');
        preview.insertAdjacentElement('afterend', pad);

        const updatePreview = () => {
            const raw = inp.value.trim();
            const hasOp = /[+\-*/×÷%]/.test(raw.replace(/^-/, ''));
            if (!hasOp) {
                preview.classList.add('hidden');
                preview.textContent = '';
                return;
            }
            const res = evalCalcExpr(raw);
            if (isFinite(res)) {
                preview.classList.remove('hidden');
                preview.textContent = `= ${fmtMoney(res)}`;
            } else {
                preview.classList.add('hidden');
            }
        };

        const togglePad = (force) => {
            const show = force !== undefined ? force : pad.classList.contains('hidden');
            pad.classList.toggle('hidden', !show);
            btn.classList.toggle('active', show);
            inp.readOnly = show;
            inp.classList.toggle('calc-focused', show);
            inp.focus();
            if (!show) {
                const len = inp.value.length;
                try { inp.setSelectionRange(len, len); } catch (_) {}
            }
        };

        btn.addEventListener('click', () => togglePad());
        inp.addEventListener('click', () => {
            if (!pad.classList.contains('hidden')) togglePad(false);
        });
        inp.addEventListener('input', updatePreview);
        inp.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                const res = evalCalcExpr(inp.value);
                if (isFinite(res)) {
                    inp.value = res;
                    updatePreview();
                }
            }
        });

        pad.addEventListener('click', (e) => {
            const kBtn = e.target.closest('.calc-key');
            if (!kBtn) return;
            const v = kBtn.dataset.v;
            if (v === 'C') {
                inp.value = '';
            } else if (v === 'BACK') {
                inp.value = inp.value.slice(0, -1);
            } else if (v === '=') {
                const res = evalCalcExpr(inp.value);
                if (isFinite(res)) {
                    inp.value = res;
                    togglePad(false);
                } else {
                    showToast('Invalid calculation');
                }
            } else {
                const cur = inp.value;
                const isOp = '+-×÷%'.includes(v);
                if (isOp && cur === '' && v !== '−') return;
                if (isOp && cur.length > 0 && '+-−×÷'.includes(cur.slice(-1)) && v !== '%') {
                    inp.value = cur.slice(0, -1) + v;
                } else {
                    inp.value = cur + v;
                }
            }
            updatePreview();
        });
    });
}

function partyOptionsHtml(selectedUuid = '') {
    const parties = state.data?.parties || [];
    return `<option value="">-- None / General --</option>` +
        parties.map(p => `<option value="${p.uuid}" ${p.uuid === selectedUuid ? 'selected' : ''}>${esc(p.name)} (${esc(p.party_type)})</option>`).join('');
}

function openQuickAddModal(mode = 'expense', preselectPartyUuid = '') {
    const wallets = state.data.wallets || [];
    const sources = state.data.income_sources || [];
    const cats = state.data.expense_categories || [];
    const today = new Date().toISOString().slice(0, 10);
    const partyObj = preselectPartyUuid ? (state.data.parties || []).find(p => p.uuid === preselectPartyUuid) : null;
    const preName = partyObj ? partyObj.name : '';

    const tabsHtml = `
        <div class="seg-tabs seg-tabs-4">
            <button type="button" class="seg-tab ${mode === 'expense' ? 'active' : ''}" onclick="openQuickAddModal('expense', '${esc(preselectPartyUuid)}')">Expense</button>
            <button type="button" class="seg-tab ${mode === 'income' ? 'active' : ''}" onclick="openQuickAddModal('income', '${esc(preselectPartyUuid)}')">Income</button>
            <button type="button" class="seg-tab ${mode === 'receivable' ? 'active' : ''}" onclick="openQuickAddModal('receivable', '${esc(preselectPartyUuid)}')">Due In</button>
            <button type="button" class="seg-tab ${mode === 'payable' ? 'active' : ''}" onclick="openQuickAddModal('payable', '${esc(preselectPartyUuid)}')">Due Out</button>
        </div>
    `;

    if (mode === 'payable') {
        openModal('Add Due Out (Udhar / Owed)', `
            ${tabsHtml}
            <div class="form-group"><label class="form-label">Person / Party (Khata)</label>
                <select id="qp-party" class="form-control" onchange="if(this.value && !document.getElementById('qp-payee').value){document.getElementById('qp-payee').value=this.options[this.selectedIndex].text.split(' (')[0];}">${partyOptionsHtml(preselectPartyUuid)}</select>
            </div>
            <div class="form-group"><label class="form-label">To Whom (Person / Shop)</label><input id="qp-payee" class="form-control" value="${esc(preName)}" placeholder="e.g. Ali / Shopkeeper"></div>
            <div class="form-group"><label class="form-label">Amount Owed</label><input id="qp-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" placeholder="0" autofocus></div>
            <div class="form-group"><label class="form-label">Category</label>
                <select id="qp-cat" class="form-control">${cats.map(c => `<option value="${c.uuid}">${esc(c.name)}</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">Due Date</label><input id="qp-date" type="date" class="form-control" value="${today}"></div>
            <div class="form-group"><label class="form-label">Notes</label><input id="qp-notes" class="form-control" placeholder="Optional note"></div>
            <button class="btn btn-maroon btn-lg" onclick="submitQuickPayable()">Save Due Out (Udhar)</button>
        `);
        return;
    }

    if (mode === 'receivable') {
        openModal('Add Expected Money (Due In)', `
            ${tabsHtml}
            <div class="form-group"><label class="form-label">Person / Party (Khata)</label>
                <select id="qa-party" class="form-control" onchange="if(this.value && !document.getElementById('qa-payer').value){document.getElementById('qa-payer').value=this.options[this.selectedIndex].text.split(' (')[0];}">${partyOptionsHtml(preselectPartyUuid)}</select>
            </div>
            <div class="form-group"><label class="form-label">From Whom / Client / Source Name</label><input id="qa-payer" class="form-control" value="${esc(preName)}" placeholder="e.g. Client Ali / March Bonus"></div>
            <div class="form-group"><label class="form-label">Expected Amount</label><input id="qa-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" placeholder="0" autofocus></div>
            <div class="form-group"><label class="form-label">Income Source</label>
                <select id="qa-source" class="form-control">${sources.map(s => `<option value="${s.uuid}">${esc(s.name)} (${s.source_type})</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">Expected Date</label><input id="qa-date" type="date" class="form-control" value="${today}"></div>
            <div class="form-group"><label class="form-label">Notes</label><input id="qa-notes" class="form-control" placeholder="Optional note"></div>
            <button class="btn btn-primary btn-lg" onclick="submitQuickReceivable()">Save Expected Income</button>
        `);
        return;
    }

    const isInc = mode === 'income';
    openModal(isInc ? 'Add Income' : 'Add Expense', `
        ${tabsHtml}
        <div class="form-group"><label class="form-label">Amount</label><input id="qa-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" placeholder="0" autofocus></div>
        <div class="form-group"><label class="form-label">${isInc ? 'Income Source' : 'Expense Category'}</label>
            <select id="qa-ref" class="form-control">
                ${(isInc ? sources : cats).map(x => `<option value="${x.uuid}">${esc(x.name)}</option>`).join('')}
            </select>
        </div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Wallet</label>
                <select id="qa-wallet" class="form-control">${wallets.map(w => `<option value="${w.uuid}">${esc(w.name)}</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">Date</label><input id="qa-date" type="date" class="form-control" value="${today}"></div>
        </div>
        <div class="form-group"><label class="form-label">Person / Party (Khata, optional)</label>
            <select id="qa-party" class="form-control">${partyOptionsHtml(preselectPartyUuid)}</select>
        </div>
        <div class="form-group"><label class="form-label">Notes</label><input id="qa-notes" class="form-control" placeholder="Optional note"></div>
        <button class="btn ${isInc ? 'btn-primary' : 'btn-maroon'} btn-lg" onclick="submitQuickTx('${mode}')">Save ${isInc ? 'Income' : 'Expense'}</button>
    `);
}

async function submitQuickTx(mode) {
    try {
        const amount = getAmountVal('qa-amount');
        const ref = document.getElementById('qa-ref').value;
        await api('save_transaction', {
            tx_type: mode,
            amount,
            wallet_uuid: document.getElementById('qa-wallet').value,
            source_uuid: mode === 'income' ? ref : null,
            category_uuid: mode === 'expense' ? ref : null,
            party_uuid: document.getElementById('qa-party').value || null,
            tx_date: document.getElementById('qa-date').value,
            notes: document.getElementById('qa-notes').value,
        });
        closeModal();
        showToast('Saved!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function submitQuickReceivable() {
    try {
        await api('save_receivable', {
            payer_name: document.getElementById('qa-payer').value,
            expected_amount: getAmountVal('qa-amount'),
            source_uuid: document.getElementById('qa-source').value,
            party_uuid: document.getElementById('qa-party').value || null,
            due_date: document.getElementById('qa-date').value,
            notes: document.getElementById('qa-notes').value,
        });
        closeModal();
        showToast('Receivable added!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openEditTxModal(tx) {
    const wallets = state.data.wallets || [];
    const sources = state.data.income_sources || [];
    const cats = state.data.expense_categories || [];
    const isInc = tx.tx_type === 'income';
    openModal('Edit Entry', `
        <div class="form-group"><label class="form-label">Amount</label><input id="ed-amount" type="number" step="0.01" class="form-control amount-big" value="${tx.amount}"></div>
        <div class="form-group"><label class="form-label">${isInc ? 'Source' : 'Category'}</label>
            <select id="ed-ref" class="form-control">
                ${(isInc ? sources : cats).map(x => `<option value="${x.uuid}" ${(isInc ? tx.source_uuid : tx.category_uuid) === x.uuid ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}
            </select>
        </div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Wallet</label>
                <select id="ed-wallet" class="form-control">${wallets.map(w => `<option value="${w.uuid}" ${tx.wallet_uuid === w.uuid ? 'selected' : ''}>${esc(w.name)}</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">Date</label><input id="ed-date" type="date" class="form-control" value="${esc(tx.tx_date)}"></div>
        </div>
        <div class="form-group"><label class="form-label">Person / Party (Khata)</label>
            <select id="ed-party" class="form-control">${partyOptionsHtml(tx.party_uuid || '')}</select>
        </div>
        <div class="form-group"><label class="form-label">Notes</label><input id="ed-notes" class="form-control" value="${esc(tx.notes || '')}"></div>
        <div class="btn-row-2">
            <button class="btn btn-primary" onclick="updateTx('${tx.uuid}','${tx.tx_type}')">Update</button>
            <button class="btn btn-maroon" onclick="deleteTx('${tx.uuid}')">Delete</button>
        </div>
    `);
}

async function updateTx(uuid, txType) {
    try {
        const ref = document.getElementById('ed-ref').value;
        await api('save_transaction', {
            uuid, tx_type: txType,
            amount: getAmountVal('ed-amount'),
            wallet_uuid: document.getElementById('ed-wallet').value,
            source_uuid: txType === 'income' ? ref : null,
            category_uuid: txType === 'expense' ? ref : null,
            party_uuid: document.getElementById('ed-party').value || null,
            tx_date: document.getElementById('ed-date').value,
            notes: document.getElementById('ed-notes').value,
        });
        closeModal();
        showToast('Updated!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function deleteTx(uuid) {
    if (!confirm('Delete this entry?')) return;
    try {
        await api('delete_transaction', { uuid });
        closeModal();
        showToast('Deleted');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openReceivableDetail(uuid) {
    const r = (state.data.receivables || []).find(x => x.uuid === uuid);
    if (!r) return;
    openModal(r.payer_name, `
        <div class="list-card" style="margin-bottom:12px;">
            <div class="lc-main">
                <div class="lc-title">Expected: ${fmtMoney(r.expected_amount)}</div>
                <div class="lc-sub">Received: ${fmtMoney(r.received_amount)} · Due: ${esc(r.due_date || 'N/A')}</div>
            </div>
            <div class="lc-right"><div class="amt-green">${fmtMoney(r.remaining_amount)}</div><div class="lc-sub">Remaining</div></div>
        </div>
        ${r.notes ? `<p style="font-size:13px;color:var(--text-muted);">${esc(r.notes)}</p>` : ''}
        <div class="btn-row-2" style="margin-bottom:8px;">
            ${r.status !== 'settled' ? `<button class="btn btn-primary" onclick="openReceivePaymentModal('${r.uuid}')">Receive Payment</button>` : '<div></div>'}
            <button class="btn btn-soft" onclick="openEditReceivableModal('${r.uuid}')">Edit</button>
        </div>
        <button class="btn btn-maroon btn-lg" onclick="deleteReceivable('${r.uuid}')">Delete</button>
    `);
}

function openEditReceivableModal(uuid) {
    const r = (state.data.receivables || []).find(x => x.uuid === uuid);
    if (!r) return;
    const sources = state.data.income_sources || [];
    openModal('Edit Expected Income', `
        <div class="form-group"><label class="form-label">From Whom / Source Name</label><input id="er-payer" class="form-control" value="${esc(r.payer_name)}"></div>
        <div class="form-group"><label class="form-label">Expected Amount</label><input id="er-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" value="${r.expected_amount}"></div>
        <div class="form-group"><label class="form-label">Income Source</label>
            <select id="er-source" class="form-control">${sources.map(s => `<option value="${s.uuid}" ${r.source_uuid === s.uuid ? 'selected' : ''}>${esc(s.name)} (${s.source_type})</option>`).join('')}</select>
        </div>
        <div class="form-group"><label class="form-label">Expected Date</label><input id="er-date" type="date" class="form-control" value="${esc(r.due_date || '')}"></div>
        <div class="form-group"><label class="form-label">Person / Party (Khata)</label>
            <select id="er-party" class="form-control">${partyOptionsHtml(r.party_uuid || '')}</select>
        </div>
        <div class="form-group"><label class="form-label">Notes</label><input id="er-notes" class="form-control" value="${esc(r.notes || '')}"></div>
        <button class="btn btn-primary btn-lg" onclick="submitEditReceivable('${r.uuid}')">Update Expected Income</button>
    `);
}

async function submitEditReceivable(uuid) {
    try {
        await api('save_receivable', {
            uuid,
            payer_name: document.getElementById('er-payer').value,
            expected_amount: getAmountVal('er-amount'),
            source_uuid: document.getElementById('er-source').value,
            party_uuid: document.getElementById('er-party').value || null,
            due_date: document.getElementById('er-date').value,
            notes: document.getElementById('er-notes').value,
        });
        closeModal();
        showToast('Updated!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openReceivePaymentModal(uuid) {
    const r = (state.data.receivables || []).find(x => x.uuid === uuid);
    if (!r) return;
    const wallets = state.data.wallets || [];
    const today = new Date().toISOString().slice(0, 10);
    openModal(`Receive from ${r.payer_name}`, `
        <div class="lc-sub" style="margin-bottom:10px;">Remaining due: <strong>${fmtMoney(r.remaining_amount)}</strong></div>
        <div class="form-group"><label class="form-label">Amount Received</label><input id="rp-amount" type="number" step="0.01" class="form-control amount-big" value="${r.remaining_amount}"></div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Deposit to Wallet</label>
                <select id="rp-wallet" class="form-control">${wallets.map(w => `<option value="${w.uuid}">${esc(w.name)}</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">Date</label><input id="rp-date" type="date" class="form-control" value="${today}"></div>
        </div>
        <div class="form-group"><label class="form-label">Note</label><input id="rp-notes" class="form-control" placeholder="Partial / full payment"></div>
        <button class="btn btn-primary btn-lg" onclick="submitReceivePayment('${r.uuid}')">Confirm &amp; Add to Ledger</button>
    `);
}

async function submitReceivePayment(recUuid) {
    try {
        await api('receive_payment', {
            receivable_uuid: recUuid,
            amount: getAmountVal('rp-amount'),
            wallet_uuid: document.getElementById('rp-wallet').value,
            tx_date: document.getElementById('rp-date').value,
            notes: document.getElementById('rp-notes').value,
        });
        closeModal();
        showToast('Payment recorded in ledger!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function deleteReceivable(uuid) {
    if (!confirm('Delete this receivable?')) return;
    try {
        await api('delete_receivable', { uuid });
        closeModal();
        showToast('Deleted');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function submitQuickPayable() {
    try {
        await api('save_payable', {
            payee_name: document.getElementById('qp-payee').value,
            expected_amount: getAmountVal('qp-amount'),
            category_uuid: document.getElementById('qp-cat').value,
            party_uuid: document.getElementById('qp-party').value || null,
            due_date: document.getElementById('qp-date').value,
            notes: document.getElementById('qp-notes').value,
        });
        closeModal();
        showToast('Due Out saved!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openPayableDetail(uuid) {
    const p = (state.data.payables || []).find(x => x.uuid === uuid);
    if (!p) return;
    openModal(p.payee_name, `
        <div class="list-card" style="margin-bottom:12px;">
            <div class="lc-main">
                <div class="lc-title">Total Owed: ${fmtMoney(p.expected_amount)}</div>
                <div class="lc-sub">Paid: ${fmtMoney(p.paid_amount)} · Due: ${esc(p.due_date || 'N/A')}</div>
            </div>
            <div class="lc-right"><div class="amt-red">${fmtMoney(p.remaining_amount)}</div><div class="lc-sub">Remaining</div></div>
        </div>
        ${p.notes ? `<p style="font-size:13px;color:var(--text-muted);">${esc(p.notes)}</p>` : ''}
        <div class="btn-row-2" style="margin-bottom:8px;">
            ${p.status !== 'settled' ? `<button class="btn btn-primary" onclick="openPayPayableModal('${p.uuid}')">Pay Udhar</button>` : '<div></div>'}
            <button class="btn btn-soft" onclick="openEditPayableModal('${p.uuid}')">Edit</button>
        </div>
        <button class="btn btn-maroon btn-lg" onclick="deletePayable('${p.uuid}')">Delete</button>
    `);
}

function openPayPayableModal(uuid) {
    const p = (state.data.payables || []).find(x => x.uuid === uuid);
    if (!p) return;
    const wallets = state.data.wallets || [];
    const today = new Date().toISOString().slice(0, 10);
    openModal(`Pay ${p.payee_name}`, `
        <div class="lc-sub" style="margin-bottom:10px;">Remaining owed: <strong>${fmtMoney(p.remaining_amount)}</strong></div>
        <div class="form-group"><label class="form-label">Amount to Pay</label><input id="pp-amount" type="number" step="0.01" class="form-control amount-big" value="${p.remaining_amount}"></div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Pay from Account</label>
                <select id="pp-wallet" class="form-control">${wallets.map(w => `<option value="${w.uuid}">${esc(w.name)} (${fmtMoney(w.balance)})</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">Date</label><input id="pp-date" type="date" class="form-control" value="${today}"></div>
        </div>
        <div class="form-group"><label class="form-label">Note</label><input id="pp-notes" class="form-control" placeholder="Partial / full payment"></div>
        <button class="btn btn-maroon btn-lg" onclick="submitPayPayable('${p.uuid}')">Confirm Payment &amp; Deduct</button>
    `);
}

async function submitPayPayable(payUuid) {
    try {
        await api('pay_payable', {
            payable_uuid: payUuid,
            amount: getAmountVal('pp-amount'),
            wallet_uuid: document.getElementById('pp-wallet').value,
            tx_date: document.getElementById('pp-date').value,
            notes: document.getElementById('pp-notes').value,
        });
        closeModal();
        showToast('Payment recorded in ledger!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openEditPayableModal(uuid) {
    const p = (state.data.payables || []).find(x => x.uuid === uuid);
    if (!p) return;
    const cats = state.data.expense_categories || [];
    openModal('Edit Due Out (Udhar)', `
        <div class="form-group"><label class="form-label">To Whom (Person / Shop)</label><input id="ep-payee" class="form-control" value="${esc(p.payee_name)}"></div>
        <div class="form-group"><label class="form-label">Amount Owed</label><input id="ep-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" value="${p.expected_amount}"></div>
        <div class="form-group"><label class="form-label">Category</label>
            <select id="ep-cat" class="form-control">${cats.map(c => `<option value="${c.uuid}" ${p.category_uuid === c.uuid ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>
        </div>
        <div class="form-group"><label class="form-label">Due Date</label><input id="ep-date" type="date" class="form-control" value="${esc(p.due_date || '')}"></div>
        <div class="form-group"><label class="form-label">Person / Party (Khata)</label>
            <select id="ep-party" class="form-control">${partyOptionsHtml(p.party_uuid || '')}</select>
        </div>
        <div class="form-group"><label class="form-label">Notes</label><input id="ep-notes" class="form-control" value="${esc(p.notes || '')}"></div>
        <button class="btn btn-primary btn-lg" onclick="submitEditPayable('${p.uuid}')">Update Due Out</button>
    `);
}

async function submitEditPayable(uuid) {
    try {
        await api('save_payable', {
            uuid,
            payee_name: document.getElementById('ep-payee').value,
            expected_amount: getAmountVal('ep-amount'),
            category_uuid: document.getElementById('ep-cat').value,
            party_uuid: document.getElementById('ep-party').value || null,
            due_date: document.getElementById('ep-date').value,
            notes: document.getElementById('ep-notes').value,
        });
        closeModal();
        showToast('Updated!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function deletePayable(uuid) {
    if (!confirm('Delete this Due Out entry?')) return;
    try {
        await api('delete_payable', { uuid });
        closeModal();
        showToast('Deleted');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openWalletDetail(uuid) {
    const w = (state.data.wallets || []).find(x => x.uuid === uuid);
    if (!w) return;
    openModal(w.name, `
        <div class="list-card" style="margin-bottom:12px;">
            <div class="lc-main">
                <div class="lc-title">Current Balance</div>
                <div class="lc-sub">Type: ${esc(w.wallet_type)} · Opening: ${fmtMoney(w.opening_balance)}</div>
            </div>
            <div class="lc-right"><div class="amt-green">${fmtMoney(w.balance)}</div></div>
        </div>
        <div class="btn-row-2" style="margin-bottom:10px;">
            <button class="btn btn-primary" onclick="state.ledgerFilter.wallet_uuid='${w.uuid}';closeModal();setRoute('ledger')">View Statement</button>
            <button class="btn btn-gold" onclick="openTransferModal('${w.uuid}')">Transfer</button>
        </div>
        <div class="btn-row-2">
            <button class="btn btn-soft" onclick="openEditWalletModal('${w.uuid}')">Edit Account</button>
            ${!Number(w.is_default) ? `<button class="btn btn-maroon" onclick="deleteWallet('${w.uuid}')">Delete</button>` : '<div></div>'}
        </div>
    `);
}

function openEditWalletModal(uuid) {
    const w = (state.data.wallets || []).find(x => x.uuid === uuid);
    if (!w) return;
    openModal(`Edit ${w.name}`, `
        <div class="form-group"><label class="form-label">Account Name</label><input id="ew-name" class="form-control" value="${esc(w.name)}"></div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Type</label>
                <select id="ew-type" class="form-control">
                    <option value="cash" ${w.wallet_type === 'cash' ? 'selected' : ''}>Cash</option>
                    <option value="bank" ${w.wallet_type === 'bank' ? 'selected' : ''}>Bank</option>
                    <option value="mobile" ${w.wallet_type === 'mobile' ? 'selected' : ''}>Mobile Wallet</option>
                </select>
            </div>
            <div class="form-group"><label class="form-label">Opening Balance</label><input id="ew-open" type="number" step="0.01" class="form-control" value="${w.opening_balance}"></div>
        </div>
        <button class="btn btn-primary btn-lg" onclick="submitEditWallet('${w.uuid}')">Update Account</button>
    `);
}

async function submitEditWallet(uuid) {
    try {
        await api('save_master', {
            kind: 'wallet', op: 'save', uuid,
            name: document.getElementById('ew-name').value,
            wallet_type: document.getElementById('ew-type').value,
            opening_balance: parseFloat(document.getElementById('ew-open').value || 0),
        });
        closeModal();
        showToast('Account updated');
        await bootstrap();
    } catch (e) { showToast(e.message); }
}

async function deleteWallet(uuid) {
    if (!confirm('Delete this account?')) return;
    try {
        await api('save_master', { kind: 'wallet', op: 'delete', uuid });
        closeModal();
        showToast('Account deleted');
        await bootstrap();
    } catch (e) { showToast(e.message); }
}

function openTransferModal(fromUuid = '') {
    const wallets = state.data.wallets || [];
    if (wallets.length < 2) { showToast('Add at least 2 accounts to transfer'); return; }
    const today = new Date().toISOString().slice(0, 10);
    openModal('Transfer Between Accounts', `
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">From Account</label>
                <select id="tr-from" class="form-control">${wallets.map(w => `<option value="${w.uuid}" ${w.uuid === fromUuid ? 'selected' : ''}>${esc(w.name)} (${fmtMoney(w.balance)})</option>`).join('')}</select>
            </div>
            <div class="form-group"><label class="form-label">To Account</label>
                <select id="tr-to" class="form-control">${wallets.map((w, i) => `<option value="${w.uuid}" ${(!fromUuid && i === 1) || (fromUuid && w.uuid !== fromUuid && i === 0) ? 'selected' : ''}>${esc(w.name)}</option>`).join('')}</select>
            </div>
        </div>
        <div class="form-group"><label class="form-label">Amount</label><input id="tr-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" placeholder="0" autofocus></div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Date</label><input id="tr-date" type="date" class="form-control" value="${today}"></div>
            <div class="form-group"><label class="form-label">Person / Party (optional)</label><select id="tr-party" class="form-control">${partyOptionsHtml()}</select></div>
        </div>
        <div class="form-group"><label class="form-label">Note</label><input id="tr-notes" class="form-control" placeholder="e.g. Ghar Salary / Allowance"></div>
        <button class="btn btn-primary btn-lg" onclick="submitTransfer()">Confirm Transfer</button>
    `);
}

async function submitTransfer() {
    try {
        await api('transfer_wallet', {
            from_wallet_uuid: document.getElementById('tr-from').value,
            to_wallet_uuid: document.getElementById('tr-to').value,
            amount: getAmountVal('tr-amount'),
            party_uuid: document.getElementById('tr-party').value || null,
            tx_date: document.getElementById('tr-date').value,
            notes: document.getElementById('tr-notes').value,
        });
        closeModal();
        showToast('Transfer complete!');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function openMasterModal(kind) {
    const label = kind === 'source' ? 'Income Source' : (kind === 'category' ? 'Expense Category' : 'Wallet');
    openModal(`Add ${label}`, `
        <div class="form-group"><label class="form-label">Name</label><input id="ms-name" class="form-control" placeholder="Enter name"></div>
        ${kind === 'source' ? `
            <div class="form-group"><label class="form-label">Type</label>
                <select id="ms-stype" class="form-control"><option value="salary">Salary</option><option value="other">Other</option></select>
            </div>
        ` : ''}
        ${kind === 'wallet' ? `
            <div class="form-group"><label class="form-label">Opening Balance</label><input id="ms-open" type="number" step="0.01" class="form-control" value="0"></div>
        ` : ''}
        <button class="btn btn-primary btn-lg" onclick="submitMaster('${kind}')">Save ${label}</button>
    `);
}

async function submitMaster(kind) {
    try {
        const payload = { kind, op: 'save', name: document.getElementById('ms-name').value };
        if (kind === 'source') payload.source_type = document.getElementById('ms-stype').value;
        if (kind === 'wallet') payload.opening_balance = parseFloat(document.getElementById('ms-open').value || 0);
        await api('save_master', payload);
        closeModal();
        showToast('Added!');
        await bootstrap();
    } catch (e) { showToast(e.message); }
}

/* SETTINGS & SYNC */
async function saveCloudSettings() {
    try {
        const newUrl = document.getElementById('set-sync-url').value.trim().replace(/\/+$/, '');
        const newTok = document.getElementById('set-sync-token').value.trim();
        const oldTok = (state.data?.settings?.cloud_sync_token || '').trim();
        const tokenChanged = newTok !== oldTok && oldTok !== '';

        if (tokenChanged && state.data?.driver !== 'mysql') {
            if (!confirm('Switch Cloud Account? Local data will be cleared and synced from the new token.')) {
                return;
            }
            await api('reset_local_for_switch', {});
        }

        await api('save_settings', {
            cloud_sync_url: newUrl,
            cloud_sync_token: newTok,
        });
        showToast('Cloud settings saved');
        await bootstrap();
        if (tokenChanged && newUrl && newTok && state.data?.driver !== 'mysql') {
            await syncWithCloud(false);
        }
    } catch (e) { showToast(e.message); }
}

async function saveGeneralSettings() {
    try {
        const bioEl = document.getElementById('set-bio');
        await api('save_settings', {
            app_title: document.getElementById('set-title').value.trim(),
            currency_symbol: document.getElementById('set-currency').value.trim() || 'Rs.',
            language: document.getElementById('set-lang').value,
            pin_hash: document.getElementById('set-pin').value.trim(),
            biometric_enabled: bioEl ? (bioEl.checked ? '1' : '0') : (state.data?.settings?.biometric_enabled || '0'),
        });
        showToast('Preferences saved');
        await bootstrap();
    } catch (e) { showToast(e.message); }
}

function backgroundSync() {
    if (state.data?.driver === 'mysql') return;
    if ((state.data?.settings?.cloud_sync_url || '').trim() !== '' && navigator.onLine !== false) {
        syncWithCloud(true);
    }
}

async function syncWithCloud(silent = false) {
    const baseUrl = (state.data?.settings?.cloud_sync_url || '').trim().replace(/\/+$/, '');
    const token = state.data?.settings?.cloud_sync_token || '';
    if (!baseUrl) {
        if (!silent) showToast('Set Cloud Server URL in Settings first');
        return;
    }
    const syncBtn = document.getElementById('top-sync-btn');
    syncBtn.classList.add('syncing');
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), silent ? 4000 : 15000);
    try {
        if (!silent) showToast('Syncing with cloud...');
        const pending = await api('sync_export_pending');
        const pushRes = await fetch(`${baseUrl}/api.php?action=sync_push`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Sync-Token': token },
            body: JSON.stringify({ tables: pending.tables }),
            signal: ctrl.signal,
        });
        const pushJson = await pushRes.json();
        if (!pushJson.ok) throw new Error(pushJson.error || 'Cloud push failed');

        await api('sync_mark_synced', { uuids: pushJson.accepted });

        const since = '1970-01-01 00:00:00';
        const pullRes = await fetch(`${baseUrl}/api.php?action=sync_pull&since=${encodeURIComponent(since)}`, {
            headers: { 'X-Sync-Token': token },
            signal: ctrl.signal,
        });
        const pullJson = await pullRes.json();
        if (!pullJson.ok) throw new Error(pullJson.error || 'Cloud pull failed');

        await api('sync_apply_pull', { tables: pullJson.tables });
        if (!silent) showToast('Cloud sync complete!');
        await bootstrap();
    } catch (e) {
        if (!silent) {
            showToast('Sync failed: ' + e.message);
        } else {
            await bootstrap();
        }
    } finally {
        clearTimeout(timer);
        syncBtn.classList.remove('syncing');
    }
}

/* PRINT & BACKUP */
function triggerPrintHtml(html, title = 'Report') {
    document.getElementById('print-area').innerHTML = html;
    if (window.PersonalFinanceAndroid) {
        if (typeof window.PersonalFinanceAndroid.printPage === 'function') {
            window.PersonalFinanceAndroid.printPage();
        } else {
            openModal(title + ' Preview', `
                <div style="margin-bottom:10px;">${html}</div>
                <button class="btn btn-primary btn-lg" onclick="copyPrintText()">Copy Report Text</button>
                <div class="lc-sub" style="margin-top:8px;text-align:center;">Install the latest APK update for direct Print / Save PDF.</div>
            `);
        }
    } else {
        window.print();
    }
}

async function copyPrintText() {
    const el = document.getElementById('print-area');
    const txt = (el?.innerText || '').trim();
    try {
        await navigator.clipboard.writeText(txt);
        showToast('Report copied!');
    } catch (_) {
        showToast('Select and copy the report text above');
    }
}

function printReport(rep) {
    const title = state.data?.settings?.app_title || 'ClearWallet';
    const rowsHtml = (arr) => arr.map(x => `<div class="tp-row"><span>${esc(x.name)}</span><span>${fmtMoney(x.total)}</span></div>`).join('');
    const html = `
        <div class="thermal-paper">
            <div class="tp-center"><strong>${esc(title)}</strong><br>${esc(rep.from_date)} to ${esc(rep.to_date)}</div>
            <div class="tp-sep"></div>
            <strong>INCOME</strong>
            ${rowsHtml(rep.income_by_source) || '<div class="tp-row"><span>None</span><span>0</span></div>'}
            <div class="tp-sep"></div>
            <strong>EXPENSES</strong>
            ${rowsHtml(rep.expense_by_category) || '<div class="tp-row"><span>None</span><span>0</span></div>'}
            <div class="tp-sep"></div>
            <div class="tp-row"><strong>Due In (Receivables)</strong><strong>${fmtMoney(rep.receivables_summary.remaining)}</strong></div>
            <div class="tp-row"><strong>Due Out (Payables)</strong><strong>${fmtMoney(rep.payables_summary?.remaining || 0)}</strong></div>
        </div>
    `;
    triggerPrintHtml(html, 'Report');
}

function triggerDownloadUrl(url) {
    const webTok = getWebToken();
    const fullUrl = webTok ? `${url}&token=${encodeURIComponent(webTok)}` : url;
    const a = document.createElement('a');
    a.href = fullUrl;
    a.download = '';
    document.body.appendChild(a);
    a.click();
    a.remove();
}

async function exportCsv() {
    const r = state.reportRange || {};
    const qs = new URLSearchParams({ action: 'download_export', format: 'csv' });
    if (state.route === 'reports' && r.from) qs.set('from_date', r.from);
    if (state.route === 'reports' && r.to) qs.set('to_date', r.to);
    triggerDownloadUrl(`api.php?${qs.toString()}`);
}

async function downloadJsonBackup() {
    triggerDownloadUrl('api.php?action=download_export&format=json');
}

/* 6. PARTIES / KHATA */
function renderParties() {
    const parties = state.data.parties || [];
    document.getElementById('app-view').innerHTML = `
        <button class="btn btn-primary btn-lg" style="margin-bottom:12px;" onclick="openPartyModal()">+ Add Person / Party (Khata)</button>
        <div class="list-stack">
            ${parties.length ? parties.map(p => {
                const net = Number(p.net_udhar || 0);
                const netTxt = net > 0
                    ? `<div class="amt-green">Due In: ${fmtMoney(net)}</div>`
                    : (net < 0 ? `<div class="amt-red">Due Out: ${fmtMoney(Math.abs(net))}</div>` : `<div class="lc-sub">Settled</div>`);
                return `
                    <div class="list-card" onclick="openPartyLedger('${p.uuid}')">
                        <div class="lc-main">
                            <div class="lc-title">${esc(p.name)} <span class="badge badge-salary">${esc(p.party_type)}</span></div>
                            <div class="lc-sub">${p.phone ? esc(p.phone) + ' · ' : ''}${p.tx_count} tx · In: ${fmtMoney(p.due_in)} · Out: ${fmtMoney(p.due_out)}</div>
                        </div>
                        <div class="lc-right">${netTxt}</div>
                    </div>
                `;
            }).join('') : '<div class="list-card"><div class="lc-sub">No parties added yet. Add a person, family member, employer, or shop to track their full Khata.</div></div>'}
        </div>
    `;
}

async function openPartyLedger(uuid) {
    state.activePartyUuid = uuid;
    setRoute('party_ledger');
}

async function renderPartyLedger() {
    const uuid = state.activePartyUuid;
    if (!uuid) { setRoute('parties', false); return; }
    const view = document.getElementById('app-view');
    view.innerHTML = `<div class="list-stack">${skeletonListHtml(3)}</div>`;
    try {
        const res = await api('get_party_ledger', null, { party_uuid: uuid });
        state.activePartyLedger = res;
        const p = res.party;
        const s = res.summary;
        document.getElementById('top-title').textContent = p.name;
        const net = Number(s.net_udhar || 0);
        const netLabel = net > 0 ? 'They Owe You' : (net < 0 ? 'You Owe Them' : 'Udhar Settled');

        view.innerHTML = `
            <div class="hero-card" style="margin-bottom:12px;">
                <div class="hero-label">${esc(p.name)} (${esc(p.party_type)})${p.phone ? ' · ' + esc(p.phone) : ''}</div>
                <div class="hero-amount">${fmtMoney(Math.abs(net))}</div>
                <div style="font-size:12px;opacity:.9;margin-bottom:8px;">${netLabel}</div>
                <div class="hero-chips">
                    <div class="hero-chip"><span>Cash Received</span><strong>${fmtMoney(s.total_cash_in)}</strong></div>
                    <div class="hero-chip"><span>Cash Given / Paid</span><strong>${fmtMoney(s.total_cash_out)}</strong></div>
                </div>
            </div>

            <div class="btn-row-2" style="margin-bottom:8px;">
                <button class="btn btn-primary" onclick="openQuickAddModal('receivable', '${p.uuid}')">+ Due In</button>
                <button class="btn btn-maroon" onclick="openQuickAddModal('payable', '${p.uuid}')">+ Due Out</button>
            </div>
            <div class="btn-row-2" style="margin-bottom:12px;">
                <button class="btn btn-soft" onclick="openQuickAddModal('expense', '${p.uuid}')">+ Cash Entry</button>
                <button class="btn btn-outline" onclick="printPartyLedger()">Print Khata</button>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <h3 style="margin:0;font-size:15px;">Khata Entries (${res.entries.length})</h3>
                <button class="link-btn" onclick="openPartyModal('${p.uuid}')">Edit Party</button>
            </div>
            <div class="list-stack">
                ${res.entries.length ? res.entries.map(e => {
                    const isGreen = e.kind === 'due_in' || e.kind === 'tx_in';
                    return `
                        <div class="list-card">
                            <div class="lc-main">
                                <div class="lc-title">${esc(e.label)}</div>
                                <div class="lc-sub">${esc(e.entry_date)}${e.sub ? ' · ' + esc(e.sub) : ''}</div>
                            </div>
                            <div class="lc-right">
                                <div class="${isGreen ? 'amt-green' : 'amt-red'}">${fmtMoney(e.amount)}</div>
                                <div class="lc-sub">Bal: ${fmtMoney(e.running_udhar)}</div>
                            </div>
                        </div>
                    `;
                }).join('') : '<div class="list-card"><div class="lc-sub">No entries for this party yet.</div></div>'}
            </div>
        `;
    } catch (e) {
        showToast(e.message);
    }
}

function openPartyModal(uuid = null) {
    const p = uuid ? (state.data.parties || []).find(x => x.uuid === uuid) : null;
    openModal(p ? 'Edit Party (Khata)' : 'Add Person / Party', `
        <div class="form-group"><label class="form-label">Name</label><input id="pt-name" class="form-control" value="${esc(p?.name || '')}" placeholder="e.g. Ali / Ghar / Landlord"></div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Type</label>
                <select id="pt-type" class="form-control">
                    <option value="person" ${p?.party_type === 'person' ? 'selected' : ''}>Person</option>
                    <option value="family" ${p?.party_type === 'family' ? 'selected' : ''}>Family / Ghar</option>
                    <option value="vendor" ${p?.party_type === 'vendor' ? 'selected' : ''}>Shop / Vendor</option>
                    <option value="employer" ${p?.party_type === 'employer' ? 'selected' : ''}>Employer / Client</option>
                    <option value="other" ${p?.party_type === 'other' ? 'selected' : ''}>Other</option>
                </select>
            </div>
            <div class="form-group"><label class="form-label">Phone (optional)</label><input id="pt-phone" class="form-control ltr-input" value="${esc(p?.phone || '')}" placeholder="03xx-xxxxxxx"></div>
        </div>
        <div class="form-group"><label class="form-label">Notes</label><input id="pt-notes" class="form-control" value="${esc(p?.notes || '')}" placeholder="Optional"></div>
        <div class="${p ? 'btn-row-2' : ''}">
            <button class="btn btn-primary btn-lg" onclick="submitParty('${p?.uuid || ''}')">${p ? 'Update Party' : 'Save Party'}</button>
            ${p ? `<button class="btn btn-maroon btn-lg" onclick="deleteParty('${p.uuid}')">Delete</button>` : ''}
        </div>
    `);
}

async function submitParty(uuid = '') {
    try {
        await api('save_party', {
            uuid,
            name: document.getElementById('pt-name').value,
            party_type: document.getElementById('pt-type').value,
            phone: document.getElementById('pt-phone').value,
            notes: document.getElementById('pt-notes').value,
        });
        closeModal();
        showToast(uuid ? 'Party updated' : 'Party added');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function deleteParty(uuid) {
    if (!confirm('Delete this party? Linked transactions will remain in Ledger.')) return;
    try {
        await api('delete_party', { uuid });
        closeModal();
        showToast('Party deleted');
        if (state.route === 'party_ledger') state.route = 'parties';
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

function printPartyLedger() {
    const data = state.activePartyLedger;
    if (!data) return;
    const p = data.party;
    const s = data.summary;
    const rowsHtml = data.entries.map(e =>
        `<div class="tp-row"><span>${esc(e.entry_date)} ${esc(e.label)}</span><span>${fmtMoney(e.amount)}</span></div>`
    ).join('');
    const html = `
        <div class="thermal-paper">
            <div class="tp-center"><strong>${esc(p.name)} — Khata</strong><br>Net Udhar: ${fmtMoney(s.net_udhar)}</div>
            <div class="tp-sep"></div>
            <div class="tp-row"><span>Cash In</span><span>${fmtMoney(s.total_cash_in)}</span></div>
            <div class="tp-row"><span>Cash Out</span><span>${fmtMoney(s.total_cash_out)}</span></div>
            <div class="tp-sep"></div>
            ${rowsHtml || '<div class="tp-row"><span>No entries</span><span>0</span></div>'}
        </div>
    `;
    triggerPrintHtml(html, `${p.name} Khata`);
}

/* 7. MONTHLY RECURRING RULES */
function renderRecurring() {
    const rules = state.data.recurring_rules || [];
    document.getElementById('app-view').innerHTML = `
        <div class="btn-row-2" style="margin-bottom:12px;">
            <button class="btn btn-primary" onclick="openRecurringModal()">+ Add Monthly Rule</button>
            <button class="btn btn-gold" onclick="runRecurringNow()">Run Due Rules Now</button>
        </div>
        <div class="list-stack">
            ${rules.length ? rules.map(r => {
                const isInc = r.rule_type === 'income';
                const isTr = r.rule_type === 'transfer';
                const modeTxt = isTr
                    ? `${esc(r.wallet_name || '')} → ${esc(r.to_wallet_name || '')}`
                    : `${r.post_mode === 'auto' ? 'Auto-Post' : 'Pending Due'} · ${esc(r.wallet_name || '')}`;
                const statusTxt = r.last_generated_ym ? `Last: ${esc(r.last_generated_ym)} (${esc(r.last_status || 'ok')})` : 'Not run yet';
                return `
                    <div class="list-card" onclick="openRecurringModal('${r.uuid}')">
                        <div class="lc-main">
                            <div class="lc-title">${esc(r.title)} <span class="badge ${Number(r.is_active) === 1 ? 'badge-salary' : 'badge-settled'}">${Number(r.is_active) === 1 ? 'Day ' + r.day_of_month : 'Paused'}</span></div>
                            <div class="lc-sub">${esc(r.rule_type.toUpperCase())} · ${modeTxt}${r.party_name ? ' · ' + esc(r.party_name) : ''}</div>
                            <div class="lc-sub">${statusTxt}</div>
                        </div>
                        <div class="lc-right">
                            <div class="${isInc ? 'amt-green' : (isTr ? '' : 'amt-red')}" style="font-weight:800;">${fmtMoney(r.amount)}</div>
                        </div>
                    </div>
                `;
            }).join('') : '<div class="list-card"><div class="lc-sub">No monthly rules yet. Add recurring salary, monthly bills/payments, or auto-transfers (like Ghar Salary).</div></div>'}
        </div>
    `;
}

function openRecurringModal(uuid = null) {
    const r = uuid ? (state.data.recurring_rules || []).find(x => x.uuid === uuid) : null;
    const wallets = state.data.wallets || [];
    const sources = state.data.income_sources || [];
    const cats = state.data.expense_categories || [];
    const ym = new Date().toISOString().slice(0, 7);

    openModal(r ? 'Edit Monthly Rule' : 'Add Monthly Auto Rule', `
        <div class="form-group"><label class="form-label">Rule Type</label>
            <select id="rr-type" class="form-control" onchange="toggleRecurringFields()">
                <option value="income" ${r?.rule_type === 'income' ? 'selected' : ''}>Monthly Income (Aane Wale)</option>
                <option value="expense" ${(!r || r.rule_type === 'expense') ? 'selected' : ''}>Monthly Payment (Dene Wale)</option>
                <option value="transfer" ${r?.rule_type === 'transfer' ? 'selected' : ''}>Monthly Auto-Transfer (e.g. Ghar Salary)</option>
            </select>
        </div>
        <div class="form-group"><label class="form-label">Title</label><input id="rr-title" class="form-control" value="${esc(r?.title || '')}" placeholder="e.g. Office Salary / House Rent / Ghar Allowance"></div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label">Amount</label><input id="rr-amount" type="number" step="0.01" inputmode="decimal" class="form-control amount-big" value="${r?.amount || ''}" placeholder="0"></div>
            <div class="form-group"><label class="form-label">Day of Month (1-28)</label><input id="rr-day" type="number" min="1" max="28" class="form-control" value="${r?.day_of_month || 1}"></div>
        </div>
        <div class="form-group" id="rr-postmode-wrap"><label class="form-label">At Start of Month</label>
            <select id="rr-postmode" class="form-control">
                <option value="pending" ${(!r || r.post_mode === 'pending') ? 'selected' : ''}>Create Due In / Due Out (Pending)</option>
                <option value="auto" ${r?.post_mode === 'auto' ? 'selected' : ''}>Auto-Post Directly to Wallet</option>
            </select>
        </div>
        <div class="btn-row-2">
            <div class="form-group"><label class="form-label" id="rr-wallet-lbl">Wallet</label>
                <select id="rr-wallet" class="form-control">${wallets.map(w => `<option value="${w.uuid}" ${r?.wallet_uuid === w.uuid ? 'selected' : ''}>${esc(w.name)}</option>`).join('')}</select>
            </div>
            <div class="form-group hidden" id="rr-towallet-wrap"><label class="form-label">To Account (e.g. Ghar)</label>
                <select id="rr-towallet" class="form-control">${wallets.map((w, i) => `<option value="${w.uuid}" ${(r?.to_wallet_uuid === w.uuid || (!r && i === 1)) ? 'selected' : ''}>${esc(w.name)}</option>`).join('')}</select>
            </div>
        </div>
        <div class="form-group hidden" id="rr-source-wrap"><label class="form-label">Income Source</label>
            <select id="rr-source" class="form-control">${sources.map(s => `<option value="${s.uuid}" ${r?.source_uuid === s.uuid ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>
        </div>
        <div class="form-group" id="rr-cat-wrap"><label class="form-label">Expense Category</label>
            <select id="rr-cat" class="form-control">${cats.map(c => `<option value="${c.uuid}" ${r?.category_uuid === c.uuid ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>
        </div>
        <div class="form-group"><label class="form-label">Person / Party (Khata, optional)</label>
            <select id="rr-party" class="form-control">${partyOptionsHtml(r?.party_uuid || '')}</select>
        </div>
        <div class="form-group"><label class="form-label">Notes</label><input id="rr-notes" class="form-control" value="${esc(r?.notes || '')}" placeholder="Optional"></div>
        ${r ? `
            <div class="form-group"><label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:700;">
                <input type="checkbox" id="rr-active" ${Number(r.is_active) === 1 ? 'checked' : ''}> Rule Active
            </label></div>
            <div class="btn-row-2">
                <button class="btn btn-primary btn-lg" onclick="submitRecurringRule('${r.uuid}')">Update Rule</button>
                <button class="btn btn-maroon btn-lg" onclick="deleteRecurringRule('${r.uuid}')">Delete</button>
            </div>
        ` : `
            <div class="form-group"><label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:700;">
                <input type="checkbox" id="rr-apply-now"> Also generate for this month (${ym}) right now
            </label></div>
            <button class="btn btn-primary btn-lg" onclick="submitRecurringRule('')">Save Monthly Rule</button>
        `}
    `);
    toggleRecurringFields();
}

function toggleRecurringFields() {
    const type = document.getElementById('rr-type')?.value;
    const isTr = type === 'transfer';
    const isInc = type === 'income';
    document.getElementById('rr-postmode-wrap').classList.toggle('hidden', isTr);
    document.getElementById('rr-towallet-wrap').classList.toggle('hidden', !isTr);
    document.getElementById('rr-source-wrap').classList.toggle('hidden', !isInc);
    document.getElementById('rr-cat-wrap').classList.toggle('hidden', isInc || isTr);
    document.getElementById('rr-wallet-lbl').textContent = isTr ? 'From Account' : 'Wallet';
}

async function submitRecurringRule(uuid = '') {
    try {
        const type = document.getElementById('rr-type').value;
        await api('save_recurring_rule', {
            uuid,
            title: document.getElementById('rr-title').value,
            rule_type: type,
            post_mode: document.getElementById('rr-postmode').value,
            amount: getAmountVal('rr-amount'),
            day_of_month: parseInt(document.getElementById('rr-day').value, 10) || 1,
            wallet_uuid: document.getElementById('rr-wallet').value,
            to_wallet_uuid: type === 'transfer' ? document.getElementById('rr-towallet').value : null,
            source_uuid: type === 'income' ? document.getElementById('rr-source').value : null,
            category_uuid: type === 'expense' ? document.getElementById('rr-cat').value : null,
            party_uuid: document.getElementById('rr-party').value || null,
            notes: document.getElementById('rr-notes').value,
            is_active: uuid ? (document.getElementById('rr-active').checked ? 1 : 0) : 1,
            apply_current_month: !uuid && Boolean(document.getElementById('rr-apply-now')?.checked),
        });
        closeModal();
        showToast(uuid ? 'Rule updated' : 'Monthly rule saved');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function deleteRecurringRule(uuid) {
    if (!confirm('Delete this monthly rule?')) return;
    try {
        await api('delete_recurring_rule', { uuid });
        closeModal();
        showToast('Rule deleted');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

async function runRecurringNow() {
    try {
        const res = await api('run_recurring_now', {});
        showToast(res.generated_count > 0 ? `Generated ${res.generated_count} entry(s)` : 'No due rules remaining for this month');
        await bootstrap();
        backgroundSync();
    } catch (e) { showToast(e.message); }
}

/* PULL TO REFRESH (SWIPE DOWN TO RELOAD) */
async function refreshCurrentPage() {
    await bootstrap();
    if (state.data?.driver !== 'mysql') {
        backgroundSync();
    }
}

function initPullToRefresh() {
    const shell = document.querySelector('.app-shell');
    const ptr = document.getElementById('ptr-indicator');
    const ptrText = document.getElementById('ptr-text');
    if (!shell || !ptr) return;

    let startY = 0;
    let pulling = false;
    let dist = 0;
    const THRESHOLD = 66;

    shell.addEventListener('touchstart', (e) => {
        if (window.scrollY > 2) return;
        const modalOpen = !document.getElementById('modal-overlay').classList.contains('hidden');
        const pinOpen = !document.getElementById('pin-lock-screen').classList.contains('hidden');
        if (modalOpen || pinOpen || ptr.classList.contains('ptr-refreshing')) return;
        startY = e.touches[0].clientY;
        pulling = true;
        dist = 0;
    }, { passive: true });

    shell.addEventListener('touchmove', (e) => {
        if (!pulling) return;
        const dy = e.touches[0].clientY - startY;
        if (dy <= 0 || window.scrollY > 2) {
            if (dist > 0) {
                dist = 0;
                ptr.style.height = '0px';
                ptr.style.opacity = '0';
                ptr.classList.remove('ptr-pulling', 'ptr-ready');
            }
            return;
        }
        dist = Math.min(92, dy * 0.48);
        ptr.classList.add('ptr-pulling');
        ptr.style.height = `${dist}px`;
        ptr.style.opacity = String(Math.min(1, dist / 45));
        if (dist >= THRESHOLD) {
            ptr.classList.add('ptr-ready');
            ptrText.textContent = 'Release to refresh';
        } else {
            ptr.classList.remove('ptr-ready');
            ptrText.textContent = 'Pull to refresh';
        }
    }, { passive: true });

    shell.addEventListener('touchend', async () => {
        if (!pulling) return;
        pulling = false;
        ptr.classList.remove('ptr-pulling');
        if (dist >= THRESHOLD) {
            ptr.classList.remove('ptr-ready');
            ptr.classList.add('ptr-refreshing');
            ptr.style.height = '44px';
            ptr.style.opacity = '1';
            ptrText.textContent = 'Refreshing...';
            try {
                await refreshCurrentPage();
            } finally {
                ptr.classList.remove('ptr-refreshing');
                ptr.style.height = '0px';
                ptr.style.opacity = '0';
                ptrText.textContent = 'Pull to refresh';
            }
        } else {
            ptr.classList.remove('ptr-ready');
            ptr.style.height = '0px';
            ptr.style.opacity = '0';
        }
    }, { passive: true });
}

document.addEventListener('DOMContentLoaded', () => {
    initPullToRefresh();
    bootstrap();
});
