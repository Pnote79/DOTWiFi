<?php
/**
 * =========================================================
 * Nama File    : home.php (Dashboard Monitoring Pro)
 * Project      : KWHotspot - DOiTWiFi
 * Deskripsi    : Dashboard monitoring MikroTik responsif
 *                Terintegrasi rapi dengan partials/layout.php
 *                dan api/sessions.php (resources, traffic, logs, stats).
 * =========================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';

session_ensure();

/* ---------- GUARD LOGIN ---------- */
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$baseUrl   = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
$username  = htmlspecialchars((string) ($_SESSION['username'] ?? 'admin'), ENT_QUOTES, 'UTF-8');
$pageTitle = 'Dashboard Monitoring';
$bodyClass = 'light';

/* ---------- CSS KHUSUS HALAMAN (disuntikkan ke <style> di layout.php) ---------- */
$pageCss = 'css/admin-home.css';

include __DIR__ . '/../../../partials/layout.php';
?>

<!-- TOPBAR -->
<header class="dash-topbar">
    <div class="dash-topbar-left">
        <h2>Dashboard Monitoring</h2>
    </div>
    <div class="right">
        <span class="status-pill" id="conn-status">
            <span class="status-dot" id="conn-dot"></span>
            <span id="conn-text">Menghubungkan...</span>
        </span>
        <span class="status-pill">🕒 <span id="clock">--:--:--</span></span>
        <button type="button" onclick="refreshAll()" class="btn-dash" id="btn-refresh" title="Muat ulang data">🔄 Refresh</button>
        <button type="button" onclick="toggleTheme()" class="btn-dash" id="btn-theme">🌗 Mode</button>
    </div>
</header>

<div class="dash-content">

    <!-- PERINGATAN KONEKSI ROUTER -->
    <div class="conn-alert" id="conn-alert">
        <span id="conn-alert-msg">Gagal terhubung ke router MikroTik. Periksa konfigurasi router di menu Settings.</span>
        <a href="<?= htmlspecialchars(URL_SETTINGS) ?>" class="btn btn-sm btn-danger">⚙️ Buka Settings</a>
    </div>

    <!-- KPI CARDS -->
    <section class="kpi-grid">
        <a href="<?= htmlspecialchars(URL_HOTSPOT_ACTIVE) ?>" class="kpi kpi-red">
            <div class="icon">📶</div>
            <div class="label">Hotspot Active</div>
            <div class="value" id="h-active">0</div>
            <div class="sub" id="h-total">0 Vouchers</div>
        </a>
        <a href="<?= htmlspecialchars(URL_PPPOE) ?>" class="kpi kpi-blue">
            <div class="icon">🌐</div>
            <div class="label">PPPoE Active</div>
            <div class="value" id="p-active">0</div>
            <div class="sub" id="n-up">0 AP Online</div>
        </a>
        <a href="<?= htmlspecialchars(URL_INCOME_DASHBOARD) ?>" class="kpi kpi-green">
            <div class="icon">💰</div>
            <div class="label">Income Bulan Ini</div>
            <div class="value" id="i-month">Rp 0</div>
            <div class="sub" id="i-today">Hari ini: Rp 0</div>
        </a>
        <div class="kpi kpi-yellow">
            <div class="icon">⏱️</div>
            <div class="label">Uptime Router</div>
            <div class="value" id="kpi-uptime">-</div>
            <div class="sub" id="kpi-identity">MikroTik</div>
        </div>
    </section>

    <!-- MAIN GRID: RESOURCES + TRAFFIC -->
    <section class="grid-main">

        <!-- RESOURCES -->
        <div class="panel">
            <div class="panel-head">
                <span>🖥️ Resources</span>
                <span class="badge" id="router-identity" style="background:var(--accent);color:#ffffff;">...</span>
            </div>
            <div class="panel-body">
                <div class="gauges">
                    <div class="gauge">
                        <div class="gauge-ring" id="cpu-ring" style="background: conic-gradient(var(--red) 0%, var(--border) 0%);">
                            <span id="cpu-text">0%</span>
                        </div>
                        <div class="gl">CPU Load</div>
                        <div class="gsub" id="cpu-sub">Beban prosesor</div>
                    </div>
                    <div class="gauge">
                        <div class="gauge-ring" id="mem-ring" style="background: conic-gradient(var(--blue) 0%, var(--border) 0%);">
                            <span id="mem-text">0%</span>
                        </div>
                        <div class="gl">RAM Usage</div>
                        <div class="gsub" id="mem-sub">- / - MB</div>
                    </div>
                </div>

                <div class="info-grid">
                    <div class="info-cell"><div class="k">Uptime</div><div class="v" id="uptime">-</div></div>
                    <div class="info-cell"><div class="k">Board</div><div class="v" id="board">-</div></div>
                    <div class="info-cell"><div class="k">Version</div><div class="v" id="version">-</div></div>
                </div>
            </div>
        </div>

        <!-- TRAFFIC -->
        <div class="panel">
            <div class="panel-head">
                <span>📈 Traffic Monitor</span>
                <div class="d-flex align-items-center flex-wrap" style="gap:10px;">
                    <div class="traffic-legend">
                        <span class="rx">RX (Down)</span>
                        <span class="tx">TX (Up)</span>
                    </div>
                    <select id="interfaceSelect" class="iface-selector" onchange="changeInterface()">
                        <option value="ether1">ether1</option>
                    </select>
                </div>
            </div>
            <div class="panel-body">
                <div class="chart-wrap">
                    <canvas id="trafficChart"></canvas>
                </div>
                <div class="traffic-stats">
                    <span>RX Saat Ini: <b class="text-danger" id="cur-rx">0 bps</b></span>
                    <span>TX Saat Ini: <b class="text-walet-ok" id="cur-tx">0 bps</b></span>
                    <span>Rata-rata RX: <b class="text-accent" id="avg-rx">0 bps</b></span>
                    <span>Rata-rata TX: <b class="text-walet-ok" id="avg-tx">0 bps</b></span>
                    <span>Puncak: <b class="text-accent" id="peak">0 bps</b></span>
                </div>
            </div>
        </div>
    </section>

    <!-- LOGS -->
    <section class="panel" style="flex:1; min-height: 240px;">
        <div class="panel-head">
            <span>📜 Router &amp; Hotspot Logs</span>
            <small id="log-count" class="muted">0 entri</small>
        </div>
        <div class="log-toolbar">
            <input type="text" id="logSearch" placeholder="Cari log user, IP, atau pesan..." oninput="renderLogs()">
            <select id="logFilter" onchange="renderLogs()">
                <option value="all">Semua Log</option>
                <option value="in">Login</option>
                <option value="out">Logout</option>
                <option value="err">Error / Gagal</option>
            </select>
        </div>
        <div class="log-box log-table-wrap">
            <table class="table table-sm table-hover table-log">
                <tbody id="logTableBody">
                    <tr><td colspan="3" class="text-center muted py-3">Memuat log...</td></tr>
                </tbody>
            </table>
        </div>
    </section>

</div>

</div><!-- /#main-content dari partials/layout.php -->

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
window.ADMIN_HOME_CFG = <?= json_encode([
    'apiUrl'      => $baseUrl . '/api',
    'sessionsUrl' => URL_API_SESSIONS,
], JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= htmlspecialchars(backend_asset('js/admin-home.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
