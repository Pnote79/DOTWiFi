(function () {
    'use strict';

    const BOOT = window.SELLER_BOOT || {};

    let state = {
        balance:         Number(BOOT.balance) || 0,
        packages:        Array.isArray(BOOT.packages) ? BOOT.packages : [],
        stats:           BOOT.stats || {},
        vouchers:        Array.isArray(BOOT.vouchers) ? BOOT.vouchers : [],
        mtVouchers:      null,
        mtCounts:        { all: 0, belum_terpakai: 0, aktif: 0, tidak_aktif: 0 },
        mtLoaded:        false,
        statusFilter:    'all',
        showAllVouchers: false,
        showAllTopups:   false,
        topups:          Array.isArray(BOOT.topups) ? BOOT.topups : [],
        unread:          Number(BOOT.unread) || 0,
        selectedPkgId:   null,
        qty:             1,
        lastGenerated:   null,
        activeDetail:    null
    };

    let sellerChart = null;
    let toastTimer  = null;

    const $ = (id) => document.getElementById(id);

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }

    function rp(n) {
        return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
    }

    function showToast(msg, type = 'info') {
        const el = $('toast');
        if (!el) return;
        clearTimeout(toastTimer);
        el.textContent = msg;
        el.className = `toast ${type} show`;
        toastTimer = setTimeout(() => el.classList.remove('show'), 3800);
    }

    window.openModal = (id) => $(id)?.classList.add('show');
    window.closeModal = (id) => $(id)?.classList.remove('show');

    /* ---------- TEMA ---------- */
    function applyTheme(mode) {
        const dark = mode === 'dark';
        document.body.classList.toggle('dark', dark);
        if ($('btn-theme')) $('btn-theme').textContent = dark ? '☀️' : '🌙';
        if (sellerChart) renderChart();
    }

    window.toggleTheme = function () {
        const next = document.body.classList.contains('dark') ? 'light' : 'dark';
        localStorage.setItem('seller_theme', next);
        applyTheme(next);
    };
    applyTheme(localStorage.getItem('seller_theme') === 'dark' ? 'dark' : 'light');

    /* ---------- TABS ---------- */
    window.switchTab = function switchTab(tabName) {
        document.querySelectorAll('.tab-btn, .b-tab').forEach(b =>
            b.classList.toggle('active', b.dataset.tab === tabName)
        );
        document.querySelectorAll('.panel-section').forEach(s =>
            s.classList.toggle('active', s.id === 'sec-' + tabName)
        );
        if (tabName === 'stats') renderChart();
        if (tabName === 'vouchers' && !state.mtLoaded) window.loadMikrotikVouchers(false);
    };

    document.querySelectorAll('.tab-btn, .b-tab').forEach(b =>
        b.addEventListener('click', () => {
            window.switchTab(b.dataset.tab);
            if (b.classList.contains('b-tab')) {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        })
    );

    /* ---------- RENDER BALANCE & KPI ---------- */
    function renderHeaderStats() {
        $('balance-display').textContent  = rp(state.balance);
        $('kpi-today-count').textContent  = `${state.stats.today_count || 0} pcs`;
        $('kpi-today-omset').textContent  = `Omset: ${rp(state.stats.today_omset)}`;
        $('kpi-today-profit').textContent = rp(state.stats.today_profit);
        $('kpi-month-omset').textContent  = rp(state.stats.month_omset);
        $('kpi-month-count').textContent  = `${state.stats.month_count || 0} voucher terjual`;
        $('kpi-month-profit').textContent = rp(state.stats.month_profit);

        const badge = $('notif-badge');
        if (badge) {
            if (state.unread > 0) {
                badge.textContent = String(state.unread);
                badge.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
            }
        }
    }

    /* ---------- PALET WARNA ACAK UNTUK BADGE VOUCHER ---------- */
    const VOUCHER_GRADIENTS = [
        'linear-gradient(135deg, #f97316 0%, #dc2626 100%)', // Sunset Orange-Red
        'linear-gradient(135deg, #2563eb 0%, #0ea5e9 100%)', // Electric Ocean Blue
        'linear-gradient(135deg, #10b981 0%, #047857 100%)', // Emerald Green
        'linear-gradient(135deg, #8b5cf6 0%, #6d28d9 100%)', // Royal Violet
        'linear-gradient(135deg, #ec4899 0%, #be123c 100%)', // Vibrant Rose
        'linear-gradient(135deg, #14b8a6 0%, #0284c7 100%)', // Cyber Teal
        'linear-gradient(135deg, #f59e0b 0%, #d97706 100%)', // Warm Amber Gold
        'linear-gradient(135deg, #6366f1 0%, #4338ca 100%)'  // Deep Indigo
    ];

    // Acak urutan warna sekali per sesi halaman agar setiap kartu punya warna unik & menarik
    const SHUFFLED_GRADIENTS = VOUCHER_GRADIENTS
        .map(v => ({ v, sort: Math.random() }))
        .sort((a, b) => a.sort - b.sort)
        .map(x => x.v);

    function getSelectedPkg() {
        return state.packages.find(p => Number(p.id) === Number(state.selectedPkgId)) || null;
    }

    function renderPackages() {
        const grid = $('pkg-grid');
        if (!grid) return;

        if (!state.packages.length) {
            grid.innerHTML = '<p style="color:var(--muted);font-size:13px;margin:0;">Belum ada paket hotspot di tabel profiles.</p>';
            updateCalculator();
            return;
        }

        if (!getSelectedPkg()) {
            state.selectedPkgId = state.packages[0].id;
        }

        grid.innerHTML = state.packages.map((p, idx) => {
            const selected = Number(p.id) === Number(state.selectedPkgId);
            const enough   = state.balance >= Number(p.cost);
            const bgGrad   = SHUFFLED_GRADIENTS[idx % SHUFFLED_GRADIENTS.length];
            const metaParts = [];
            if (p.validity) metaParts.push(p.validity);
            if (p.limit_bytes > 0) metaParts.push(`${p.limit_bytes} GB`);
            const meta = metaParts.join(' · ') || p.profile;

            return `
            <button type="button" class="pkg-card${selected ? ' selected' : ''}${enough ? '' : ' insufficient'}" style="--vc-bg:${bgGrad};" data-pkg-id="${esc(p.id)}">
                <div class="pkg-top">
                    <div>
                        <span class="pkg-tag">🎟️ VOUCHER</span>
                        <div class="pkg-name">${esc(p.name)}</div>
                        <div class="pkg-meta">${esc(meta)}</div>
                    </div>
                    ${enough
                        ? (p.profit > 0 ? `<span class="profit-pill">+${rp(p.profit)}</span>` : '')
                        : `<span class="warn-pill">Saldo Kurang</span>`}
                </div>
                <div class="pkg-prices">
                    <div>
                        <span class="pkg-cost-label">Potong Saldo</span>
                        <span class="pkg-cost">${rp(p.cost)}</span>
                    </div>
                    <div class="pkg-sell">
                        <span class="pkg-cost-label">Jual</span>
                        ${rp(p.amount)}
                    </div>
                </div>
            </button>`;
        }).join('');

        grid.querySelectorAll('[data-pkg-id]').forEach(btn => {
            btn.addEventListener('click', () => {
                state.selectedPkgId = Number(btn.dataset.pkgId);
                state.qty = 1;
                if ($('qty-input')) $('qty-input').value = '1';
                renderPackages();
                updateCalculator();
                window.openModal('generate-modal');
            });
        });

        updateCalculator();
    }

    function updateCalculator() {
        const pkg = getSelectedPkg();
        const btn = $('btn-generate');
        const warn = $('saldo-warn');

        if (!pkg) {
            $('sel-pkg-sub').textContent    = 'Belum ada paket dipilih';
            $('calc-pkg').textContent       = '-';
            $('calc-sell').textContent      = 'Rp 0';
            $('calc-profit').textContent    = '+Rp 0';
            $('calc-cost').textContent      = 'Rp 0';
            $('calc-remaining').textContent = rp(state.balance);
            btn.disabled = true;
            warn.classList.remove('show');
            return;
        }

        const qty       = Math.max(1, Math.min(20, Number(state.qty) || 1));
        const totalSell = Number(pkg.amount) * qty;
        const totalCost = Number(pkg.cost) * qty;
        const profit    = Number(pkg.profit) * qty;
        const remaining = state.balance - totalCost;
        const enough    = remaining >= 0;

        $('sel-pkg-sub').textContent    = `Profile: ${pkg.profile}${pkg.limit_bytes > 0 ? ` · Kuota ${pkg.limit_bytes} GB` : ''}`;
        $('calc-pkg').textContent       = `${pkg.name} × ${qty}`;
        $('calc-sell').textContent      = rp(totalSell);
        $('calc-profit').textContent    = `+${rp(profit)}`;
        $('calc-cost').textContent      = rp(totalCost);
        $('calc-remaining').textContent = enough ? rp(remaining) : `Kurang ${rp(Math.abs(remaining))}`;
        $('calc-rem-row').classList.toggle('danger', !enough);

        btn.disabled = !enough;
        btn.textContent = enough
            ? `⚡ Generate ${qty} Voucher (${rp(totalCost)})`
            : '⚠️ Saldo Tidak Mencukupi';
        warn.classList.toggle('show', !enough);

        document.querySelectorAll('.qty-chip').forEach(c =>
            c.classList.toggle('active', Number(c.dataset.qty) === qty)
        );
    }

    function setQty(n) {
        state.qty = Math.max(1, Math.min(20, Number(n) || 1));
        $('qty-input').value = String(state.qty);
        updateCalculator();
    }

    $('qty-dec').addEventListener('click', () => setQty(state.qty - 1));
    $('qty-inc').addEventListener('click', () => setQty(state.qty + 1));
    $('qty-input').addEventListener('input', (e) => setQty(e.target.value));
    document.querySelectorAll('.qty-chip').forEach(c =>
        c.addEventListener('click', () => setQty(c.dataset.qty))
    );

    /* ---------- GENERATE LANGSUNG VIA AJAX ---------- */
    $('btn-generate').addEventListener('click', async () => {
        const pkg = getSelectedPkg();
        if (!pkg) return;

        const btn = $('btn-generate');
        const totalCost = Number(pkg.cost) * state.qty;
        if (state.balance < totalCost) {
            showToast('Saldo tidak cukup untuk generate paket ini.', 'error');
            return;
        }

        btn.disabled = true;
        btn.textContent = '⏳ Menghubungi MikroTik & Membuat Voucher...';

        try {
            const res = await fetch(`${BOOT.api_url}?action=generate`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': BOOT.csrf
                },
                body: JSON.stringify({
                    action: 'generate',
                    csrf: BOOT.csrf,
                    profile_id: pkg.id,
                    quantity: state.qty
                })
            });

            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                if (typeof data.balance === 'number') {
                    state.balance = data.balance;
                    renderHeaderStats();
                    renderPackages();
                }
                throw new Error(data.message || 'Gagal generate voucher.');
            }

            // Update state lokal secara instan
            state.balance       = Number(data.balance_after);
            state.stats         = data.stats || state.stats;
            state.vouchers      = Array.isArray(data.vouchers) ? data.vouchers : state.vouchers;
            state.lastGenerated = data;

            renderHeaderStats();
            renderPackages();
            renderVoucherTables();
            window.loadMikrotikVouchers(false);
            window.closeModal('generate-modal');
            showGeneratedModal(data);
            showToast(data.message || 'Voucher berhasil dibuat!', 'success');
        } catch (err) {
            showToast(err.message || 'Terjadi kesalahan.', 'error');
            updateCalculator();
        }
    });

    function buildWaUrl(code, pkgName, sellPrice, limitBytes) {
        const lines = [
            `*VOUCHER KWHotspot*`,
            `Kode: *${code}*`,
            `Paket: *${pkgName}*`,
            limitBytes > 0 ? `Kuota: *${limitBytes} GB*` : null,
            `Harga: *${rp(sellPrice)}*`,
            `Login: http://${BOOT.dns}`
        ].filter(Boolean).join('\n');
        return `https://wa.me/?text=${encodeURIComponent(lines)}`;
    }

    function showGeneratedModal(data) {
        const pkg = data.package || {};
        $('res-summary').innerHTML =
            `Berhasil membuat <b>${data.count} voucher ${esc(pkg.name)}</b> · ` +
            `Potong saldo <b>${rp(data.total_cost)}</b> · ` +
            `Sisa saldo <b style="color:var(--green);">${rp(data.balance_after)}</b>`;

        const list = $('res-tickets');
        list.innerHTML = (data.codes || []).map(code => {
            const waUrl = buildWaUrl(code, pkg.name, pkg.amount, pkg.limit_bytes);
            return `
            <div class="ticket">
                <div class="ticket-price">${rp(pkg.amount)}</div>
                <div class="ticket-body">
                    <div class="ticket-brand">KWHotspot · ${esc(BOOT.dns)}</div>
                    <div class="ticket-code">${esc(code)}</div>
                    <div class="ticket-info">
                        Paket: <b>${esc(pkg.name)}</b>
                        ${pkg.limit_bytes > 0 ? ` · Kuota: <b>${pkg.limit_bytes} GB</b>` : ''}
                        ${pkg.validity ? ` · Aktif: <b>${esc(pkg.validity)}</b>` : ''}
                    </div>
                    <div class="ticket-actions no-print">
                        <button type="button" class="btn-copy" onclick="copyText('${esc(code)}')">📋 Salin Kode</button>
                        <a class="btn-wa" href="${waUrl}" target="_blank" rel="noopener noreferrer">💬 Kirim WA</a>
                    </div>
                </div>
            </div>`;
        }).join('');

        window.openModal('result-modal');
    }

    window.copyText = async function (text) {
        try {
            await navigator.clipboard.writeText(text);
            showToast(`Disalin: ${text}`, 'success');
        } catch {
            showToast('Gagal menyalin otomatis. Salin manual.', 'error');
        }
    };

    window.copyAllGenerated = async function () {
        if (!state.lastGenerated || !state.lastGenerated.codes) return;
        const pkg = state.lastGenerated.package || {};
        const txt = state.lastGenerated.codes.map((c, i) =>
            `${i + 1}. ${c} (${pkg.name} - ${rp(pkg.amount)})`
        ).join('\n');
        await window.copyText(txt);
    };

    /* ---------- TABEL RIWAYAT VOUCHER (LIVE MIKROTIK + DETAIL POPUP) ---------- */
    function getActiveVoucherList() {
        if (Array.isArray(state.mtVouchers)) {
            return state.mtVouchers;
        }
        return state.vouchers.map(v => ({
            voucher_code:   v.voucher_code || '-',
            profile_code:   v.profile_code || v.profile_name || '-',
            profile_name:   v.profile_name || v.profile_code || '-',
            seller_name:    BOOT.username || '-',
            status:         'belum_terpakai',
            status_group:   'belum_terpakai',
            status_label:   'Tersimpan',
            sell_price:     Number(v.sell_price) || 0,
            cost_price:     Number(v.cost_price) || 0,
            profit:         Number(v.profit) || 0,
            limit_bytes:    Number(v.limit_bytes) || 0,
            validity:       v.validity || '',
            uptime:         '-',
            generate_date:  v.created_at || '-',
            exp_date:       'Memuat dari MikroTik...',
            first_login:    '-',
            first_login_at: '-',
            ip_address:     '-',
            mac_address:    '-',
            device:         '-',
            quota:          Number(v.limit_bytes) > 0 ? `${v.limit_bytes} GB` : 'Unlimited',
            location:       '-',
            created_at:     v.created_at || '-'
        }));
    }

    function buildDetailWaText(v) {
        const isUnused = v.status === 'belum_terpakai';
        if (isUnused) {
            return [
                `*VOUCHER KWHotspot*`,
                `Kode: *${v.voucher_code}*`,
                `Status: *${v.status_label}*`,
                `Profil: *${v.profile_code}*`,
                v.quota && v.quota !== '-' ? `Kuota: *${v.quota}*` : null,
                v.sell_price > 0 ? `Harga: *${rp(v.sell_price)}*` : null,
                `Generate: ${v.generate_date || '-'}`,
                `Seller: ${v.seller_name || BOOT.username || '-'}`,
                `Login: http://${BOOT.dns || 'kw.hotspot.net'}`
            ].filter(Boolean).join('\n');
        }
        return [
            `*DETAIL VOUCHER KWHotspot*`,
            `Kode: *${v.voucher_code}*`,
            `Status: *${v.status_label}*`,
            `Profil: *${v.profile_code}*`,
            `Seller: *${v.seller_name || BOOT.username || '-'}*`,
            `Uptime: ${v.uptime || '-'}`,
            `Generate: ${v.generate_date || '-'}`,
            `Masa Aktif / Exp: ${v.exp_date || '-'}`,
            `Login Pertama: ${v.first_login || '-'}${v.first_login_at && v.first_login_at !== '-' ? ' (' + v.first_login_at + ')' : ''}`,
            `MAC Address: ${v.mac_address || '-'}`,
            `Perangkat: ${v.device || '-'}`,
            `Kuota: ${v.quota || '-'}`,
            `Lokasi: ${v.location || '-'}`
        ].join('\n');
    }

    window.openVoucherDetailByCode = function (code) {
        const list = getActiveVoucherList();
        const v = list.find(item => String(item.voucher_code) === String(code));
        if (!v) return;
        state.activeDetail = v;

        $('vd-code').textContent        = v.voucher_code || '-';
        const stEl = $('vd-status-badge');
        stEl.textContent = v.status_label || '-';
        stEl.className   = `vc-status-badge ${v.status || 'belum_terpakai'}`;

        $('vd-profile').textContent        = v.profile_code || v.profile_name || '-';
        $('vd-seller').textContent         = v.seller_name || BOOT.username || '-';
        $('vd-uptime').textContent         = v.uptime || '-';
        $('vd-generate').textContent       = v.generate_date || '-';
        $('vd-exp').textContent            = v.exp_date || '-';
        $('vd-first-login').textContent    = v.first_login || '-';
        $('vd-first-login-at').textContent = (v.first_login_at && v.first_login_at !== '-') ? v.first_login_at : '';
        $('vd-mac').textContent            = v.mac_address || '-';
        $('vd-device').textContent         = v.device || '-';
        $('vd-quota').textContent          = v.quota || '-';
        $('vd-location').textContent       = v.location || '-';

        const waText = buildDetailWaText(v);
        $('vd-btn-wa').href = `https://wa.me/?text=${encodeURIComponent(waText)}`;
        $('vd-btn-copy-code').onclick   = () => window.copyText(v.voucher_code || '');
        $('vd-btn-copy-detail').onclick = () => window.copyText(waText);

        window.openModal('voucher-detail-modal');
    };

    function updateStatusCounts() {
        const list = getActiveVoucherList();
        const c = { all: list.length, belum_terpakai: 0, aktif: 0, tidak_aktif: 0 };
        list.forEach(v => {
            if (v.status_group === 'belum_terpakai') c.belum_terpakai++;
            else if (v.status_group === 'aktif') c.aktif++;
            else if (v.status_group === 'tidak_aktif') c.tidak_aktif++;
        });
        state.mtCounts = c;
        if ($('cnt-all'))      $('cnt-all').textContent      = String(c.all);
        if ($('cnt-belum'))    $('cnt-belum').textContent    = String(c.belum_terpakai);
        if ($('cnt-aktif'))    $('cnt-aktif').textContent    = String(c.aktif);
        if ($('cnt-nonaktif')) $('cnt-nonaktif').textContent = String(c.tidak_aktif);
    }

    document.querySelectorAll('#vc-filter-bar [data-vst]').forEach(btn => {
        btn.addEventListener('click', () => {
            state.statusFilter = btn.dataset.vst || 'all';
            state.showAllVouchers = false;
            document.querySelectorAll('#vc-filter-bar [data-vst]').forEach(b =>
                b.classList.toggle('active', b.dataset.vst === state.statusFilter)
            );
            window.renderVoucherTables();
        });
    });

    window.toggleShowAllVouchers = function () {
        state.showAllVouchers = !state.showAllVouchers;
        window.renderVoucherTables();
    };

    window.toggleShowAllTopups = function () {
        state.showAllTopups = !state.showAllTopups;
        renderTopupTable();
    };

    window.loadMikrotikVouchers = async function loadMikrotikVouchers(manual = false) {
        const btn  = $('btn-sync-mt');
        const note = $('vc-source-note');
        if (btn) {
            btn.disabled = true;
            btn.textContent = '⏳ Memuat...';
        }
        try {
            const res  = await fetch(`${BOOT.api_url}?action=mt_vouchers`, { cache: 'no-store' });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                throw new Error(data.message || 'Gagal membaca data MikroTik.');
            }
            state.mtVouchers = Array.isArray(data.vouchers) ? data.vouchers : [];
            state.mtLoaded   = true;
            if (note) {
                note.innerHTML = `Sumber live MikroTik (<b>${esc(data.seller || BOOT.username)}</b>): ` +
                    `<b>${state.mtVouchers.length}</b> voucher · Klik baris untuk detail &amp; kirim WA`;
            }
            window.renderVoucherTables();
            if (manual) showToast(`Riwayat MikroTik diperbarui (${state.mtVouchers.length} voucher).`, 'success');
        } catch (err) {
            if (note) {
                note.textContent = `⚠️ MikroTik offline (${err.message || 'tidak terjangkau'}) — menampilkan data lokal.`;
            }
            if (manual) showToast(err.message || 'Gagal memuat riwayat MikroTik.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = '🔄 Sinkron MikroTik';
            }
        }
    };

    window.renderVoucherTables = function renderVoucherTables() {
        updateStatusCounts();

        const list = getActiveVoucherList();
        const q    = ($('voucher-search')?.value || '').trim().toLowerCase();
        const stF  = state.statusFilter || 'all';

        const filtered = list.filter(v => {
            if (stF !== 'all' && v.status_group !== stF) return false;
            if (!q) return true;
            return String(v.voucher_code || '').toLowerCase().includes(q)
                || String(v.profile_code || '').toLowerCase().includes(q)
                || String(v.profile_name || '').toLowerCase().includes(q)
                || String(v.mac_address || '').toLowerCase().includes(q)
                || String(v.device || '').toLowerCase().includes(q)
                || String(v.location || '').toLowerCase().includes(q)
                || String(v.first_login || '').toLowerCase().includes(q)
                || String(v.generate_date || '').toLowerCase().includes(q);
        });

        const recentEl = $('recent-tbody');
        const allEl    = $('all-vouchers-tbody');

        const makeActions = (v) => {
            const waUrl = `https://wa.me/?text=${encodeURIComponent(buildDetailWaText(v))}`;
            return `<div style="display:flex;gap:5px;flex-wrap:nowrap;" onclick="event.stopPropagation();">
                <button type="button" class="btn-copy" title="Detail Voucher" onclick="openVoucherDetailByCode('${esc(v.voucher_code)}')">👁</button>
                <button type="button" class="btn-copy" title="Salin Kode" onclick="copyText('${esc(v.voucher_code)}')">📋</button>
                <a class="btn-wa" href="${waUrl}" target="_blank" rel="noopener noreferrer">WA</a>
            </div>`;
        };

        if (recentEl) {
            const top5 = list.slice(0, 5);
            recentEl.innerHTML = top5.length
                ? top5.map(v => `
                    <tr class="vc-row" onclick="openVoucherDetailByCode('${esc(v.voucher_code)}')">
                        <td><span class="code-pill">${esc(v.voucher_code)}</span></td>
                        <td><span class="vc-status-badge ${esc(v.status)}">${esc(v.status_label)}</span></td>
                        <td><b>${esc(v.profile_code)}</b></td>
                        <td style="white-space:nowrap;">${v.sell_price > 0 ? rp(v.sell_price) : '-'}</td>
                        <td style="color:var(--muted);white-space:nowrap;">${esc(v.created_at)}</td>
                        <td>${makeActions(v)}</td>
                    </tr>`).join('')
                : '<tr><td colspan="6" style="text-align:center;color:var(--muted);padding:16px;">Belum ada data voucher ditemukan.</td></tr>';
        }

        if (allEl) {
            const limitRows = (q !== '' || state.showAllVouchers) ? filtered : filtered.slice(0, 5);
            allEl.innerHTML = limitRows.length
                ? limitRows.map(v => `
                    <tr class="vc-row" onclick="openVoucherDetailByCode('${esc(v.voucher_code)}')">
                        <td><span class="code-pill">${esc(v.voucher_code)}</span></td>
                        <td><span class="vc-status-badge ${esc(v.status)}">${esc(v.status_label)}</span></td>
                        <td><b>${esc(v.profile_code)}</b></td>
                        <td style="color:var(--muted);white-space:nowrap;">${esc(v.generate_date)}</td>
                        <td style="white-space:nowrap;">
                            <div>${esc(v.exp_date)}</div>
                            ${v.first_login && v.first_login !== '-' ? `<div style="color:var(--muted);font-size:10px;">${esc(v.first_login)}</div>` : ''}
                        </td>
                        <td>
                            <div>${esc(v.device)}</div>
                            ${v.location && v.location !== '-' ? `<div style="color:var(--muted);font-size:10px;">📍 ${esc(v.location)}</div>` : ''}
                        </td>
                        <td style="white-space:nowrap;">${esc(v.quota)}</td>
                        <td>${makeActions(v)}</td>
                    </tr>`).join('')
                : '<tr><td colspan="8" style="text-align:center;color:var(--muted);padding:16px;">Tidak ada data voucher ditemukan.</td></tr>';

            const moreBar = $('all-vouchers-more');
            if (moreBar) {
                if (q === '' && filtered.length > 5) {
                    moreBar.hidden = false;
                    moreBar.innerHTML = `<button type="button" class="btn-more-toggle" onclick="toggleShowAllVouchers()">${
                        state.showAllVouchers
                            ? '▲ Ringkas (5 Terbaru)'
                            : `▼ Tampilkan Semua (${filtered.length} voucher)`
                    }</button>`;
                } else {
                    moreBar.hidden = true;
                    moreBar.innerHTML = '';
                }
            }
        }
    };

    function renderTopupTable() {
        const el = $('topup-tbody');
        if (!el) return;
        const rows = state.showAllTopups ? state.topups : state.topups.slice(0, 5);
        el.innerHTML = rows.length
            ? rows.map(t => `
                <tr>
                    <td style="color:var(--green);font-weight:800;white-space:nowrap;">+${rp(t.amount)}</td>
                    <td style="white-space:nowrap;"><b>${rp(t.balance_after)}</b></td>
                    <td>${esc(t.message || 'Top Up Saldo')}</td>
                    <td style="color:var(--muted);white-space:nowrap;">${esc(t.created_at)}</td>
                </tr>`).join('')
            : '<tr><td colspan="4" style="text-align:center;color:var(--muted);padding:16px;">Belum ada riwayat top up saldo.</td></tr>';

        const moreBar = $('topup-more');
        if (moreBar) {
            if (state.topups.length > 5) {
                moreBar.hidden = false;
                moreBar.innerHTML = `<button type="button" class="btn-more-toggle" onclick="toggleShowAllTopups()">${
                    state.showAllTopups
                        ? '▲ Ringkas (5 Terbaru)'
                        : `▼ Tampilkan Semua (${state.topups.length} top up)`
                }</button>`;
            } else {
                moreBar.hidden = true;
                moreBar.innerHTML = '';
            }
        }
    }

    /* ---------- CHART 7 HARI ---------- */
    function renderChart() {
        const canvas = $('sellerChart');
        if (!canvas || typeof Chart === 'undefined') return;
        if (sellerChart) sellerChart.destroy();

        const dark = document.body.classList.contains('dark');
        const grid = dark ? '#1f2937' : '#e2e8f0';
        const tick = dark ? '#94a3b8' : '#64748b';

        sellerChart = new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: state.stats.chart_labels || [],
                datasets: [
                    { label: 'Omset',  data: state.stats.chart_omset  || [], backgroundColor: 'rgba(37, 99, 235, 0.72)', borderRadius: 6 },
                    { label: 'Profit', data: state.stats.chart_profit || [], backgroundColor: 'rgba(22, 163, 74, 0.85)', borderRadius: 6 }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, grid: { color: grid }, ticks: { color: tick, callback: v => rp(v) } },
                    x: { grid: { display: false }, ticks: { color: tick } }
                },
                plugins: {
                    legend: {
                        labels: {
                            color: tick,
                            boxWidth: 10,
                            padding: 10,
                            font: { size: 11, weight: '600' }
                        }
                    }
                }
            }
        });
    }

    /* ---------- SYNC REAL-TIME SALDO ---------- */
    window.syncState = async function syncState(manual = false) {
        try {
            const res  = await fetch(`${BOOT.api_url}?action=state`, { cache: 'no-store' });
            const data = await res.json();
            if (!res.ok || !data.ok) return;

            const oldBal = state.balance;
            state.balance  = Number(data.balance);
            state.stats    = data.stats || state.stats;
            state.vouchers = Array.isArray(data.vouchers) ? data.vouchers : state.vouchers;
            state.topups   = Array.isArray(data.topups) ? data.topups : state.topups;
            state.unread   = Number(data.unread) || 0;

            renderHeaderStats();
            renderPackages();
            renderVoucherTables();
            renderTopupTable();

            if (state.balance > oldBal) {
                showToast(`💰 Saldo masuk! +${rp(state.balance - oldBal)}`, 'success');
            } else if (manual) {
                showToast('Saldo & data berhasil diperbarui.', 'info');
            }
        } catch {
            if (manual) showToast('Gagal menyegarkan data.', 'error');
        }
    };

    /* ---------- TOP UP, DEPOSIT & NOTIFIKASI ---------- */
    window.openTopUpModal   = () => window.openModal('topup-modal');
    window.openDepositModal = () => {
        const errBox = $('dep-error');
        if (errBox) { errBox.textContent = ''; errBox.classList.remove('show'); }
        if ($('btn-dep-wa')) $('btn-dep-wa').style.display = 'none';
        window.openModal('deposit-modal');
    };

    window.sendDepositWA = function () {
        const amt = $('dep-amount').value;
        const msg = ($('dep-msg').value || '').trim();
        const text = `Halo Admin, saya ingin Request Deposit Saldo Seller.\nUsername: ${BOOT.username}\nNominal: ${rp(amt)}\nCatatan: ${msg || '-'}`;
        window.open(`https://wa.me/6281328969125?text=${encodeURIComponent(text)}`, '_blank', 'noopener');
        window.closeModal('deposit-modal');
    };

    window.sendTopUpWA = function () {
        const amt = $('tu-amount').value;
        const met = $('tu-method').value;
        const msg = `Halo Admin, saya ingin konfirmasi Top Up Saldo Seller.\nUsername: ${BOOT.username}\nNominal: ${rp(amt)}\nTujuan: ${met}`;
        window.open(`https://wa.me/6281328969125?text=${encodeURIComponent(msg)}`, '_blank', 'noopener');
        window.closeModal('topup-modal');
    };

    $('deposit-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn    = $('btn-send-dep');
        const errBox = $('dep-error');
        if (errBox) { errBox.textContent = ''; errBox.classList.remove('show'); }
        btn.disabled = true;
        btn.textContent = 'Mengirim...';
        try {
            const res = await fetch(`${BOOT.api_url}?action=deposit`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': BOOT.csrf },
                body: JSON.stringify({
                    action: 'deposit',
                    csrf: BOOT.csrf,
                    amount: $('dep-amount').value,
                    message: $('dep-msg').value.trim()
                })
            });
            const rawText = await res.text();
            let data = {};
            try { data = JSON.parse(rawText); } catch { /* non-JSON */ }
            if (!res.ok || !data.ok) {
                console.error('Deposit Telegram error:', res.status, data, rawText);
                throw new Error(data.message || `Gagal mengirim deposit (HTTP ${res.status}).`);
            }
            showToast(data.message, 'success');
            $('dep-msg').value = '';
            window.closeModal('deposit-modal');
        } catch (err) {
            if (errBox) {
                errBox.textContent = '⚠️ ' + err.message;
                errBox.classList.add('show');
            }
            if ($('btn-dep-wa')) $('btn-dep-wa').style.display = 'inline-flex';
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = '📤 Kirim Permintaan Deposit';
        }
    });

    window.openNotifModal = async function () {
        const list = $('notif-list');
        list.innerHTML = state.topups.length
            ? state.topups.slice(0, 10).map(t => `
                <div style="padding:12px;border-radius:12px;background:var(--surface-soft);border:1px solid var(--line);">
                    <div style="font-weight:800;color:var(--green);">+${rp(t.amount)} · Saldo: ${rp(t.balance_after)}</div>
                    <div style="font-size:12.5px;margin-top:3px;">${esc(t.message || 'Top Up Saldo Seller')}</div>
                    <div style="font-size:11px;color:var(--muted);margin-top:4px;">${esc(t.created_at)}</div>
                </div>`).join('')
            : '<p style="color:var(--muted);font-size:13px;text-align:center;">Belum ada notifikasi saldo masuk.</p>';

        window.openModal('notif-modal');

        if (state.unread > 0) {
            state.unread = 0;
            renderHeaderStats();
            fetch(`${BOOT.api_url}?action=mark_read`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': BOOT.csrf },
                body: JSON.stringify({ action: 'mark_read', csrf: BOOT.csrf })
            }).catch(() => {});
        }
    };

    /* ---------- PROFIL & LOGOUT ---------- */
    $('profile-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = $('btn-save-profile');
        btn.disabled = true;
        btn.textContent = 'Menyimpan...';
        try {
            const res = await fetch(`${BOOT.api_url}?action=update_profile`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': BOOT.csrf },
                body: JSON.stringify({
                    action: 'update_profile',
                    csrf: BOOT.csrf,
                    phone: $('prof-phone').value.trim(),
                    password: $('prof-pass').value
                })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.message || 'Gagal menyimpan profil.');
            $('prof-pass').value = '';
            showToast(data.message, 'success');
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = '💾 Simpan Perubahan';
        }
    });

    window.doLogout = function () {
        if (confirm('Yakin ingin keluar dari Seller Dashboard?')) {
            window.location.href = BOOT.logout_url;
        }
    };

    document.querySelectorAll('.modal-overlay').forEach(ov =>
        ov.addEventListener('click', (e) => { if (e.target === ov) ov.classList.remove('show'); })
    );
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') document.querySelectorAll('.modal-overlay.show').forEach(m => m.classList.remove('show'));
    });

    /* ---------- START ---------- */
    renderHeaderStats();
    renderPackages();
    renderVoucherTables();
    renderTopupTable();
    window.switchTab(BOOT.initialTab || 'generate');
    window.loadMikrotikVouchers(false);

    setInterval(() => window.syncState(false), 15000);
})();
