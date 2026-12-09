<?php
/**
 * ==========================================================================
 * install.php — Wizard Instalasi Database DOiTWiFi + QRIS Traktir Coffee
 * Path        : install.php (Root)
 *
 * Alur saat baru git clone / install (storage/app.sqlite & order.sqlite belum ada):
 *   1. Tampilkan QRIS Traktir Coffee (nominal acak Rp 20.000 - Rp 50.000)
 *   2. Verifikasi pembayaran otomatis via PayHook webhook -> Ucapan Terima Kasih
 *   3. Wizard Buat Database (storage/app.sqlite & storage/order.sqlite) + Akun Admin
 *   4. Selesai -> Redirect ke /simple/login
 *
 * Untuk meninjau UI saat database lokal sudah ada: buka install.php?demo=1
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/db/install_guard.php';
require_once __DIR__ . '/shop/qris_helper.php';

$needsInstall = doitNeedsInstall();
$isDemo       = !$needsInstall && isset($_GET['demo']) && (string) $_GET['demo'] === '1';

// Jika database sudah terpasang & bukan mode preview (?demo=1), arahkan ke login
if (!$needsInstall && !$isDemo) {
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');
    if ($base === '.') {
        $base = '';
    }
    header('Location: ' . $base . '/simple/login', true, 302);
    exit;
}

$coffeeCfg = is_file(__DIR__ . '/config/installer-coffee.php')
    ? (require __DIR__ . '/config/installer-coffee.php')
    : [];

$merchantName = (string) ($coffeeCfg['merchant_name'] ?? 'Toko KWHotspot');
$qrisStatic   = trim((string) ($coffeeCfg['qris_static'] ?? ''));
$verifyUrl    = trim((string) ($coffeeCfg['verify_url'] ?? ''));
$minAmount    = max(1000, (int) ($coffeeCfg['min_amount'] ?? 20000));
$maxAmount    = max($minAmount, (int) ($coffeeCfg['max_amount'] ?? 50000));
$ttlSeconds   = max(300, (int) ($coffeeCfg['ttl_seconds'] ?? 1800));

if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['install_csrf'];

function instEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function instJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Buat nominal acak baru (Rp 20.000 - Rp 50.000) & string QRIS dinamisnya.
 */
function instInitCoffeeSession(
    string $qrisStatic,
    int $minAmount,
    int $maxAmount,
    int $ttlSeconds,
    bool $forceNew = false
): array {
    $cur = $_SESSION['install_coffee'] ?? null;
    if (
        !$forceNew
        && is_array($cur)
        && !empty($cur['amount'])
        && !empty($cur['qr_string'])
        && (
            !empty($cur['paid'])
            || (int) ($cur['expires_at'] ?? 0) > time()
        )
    ) {
        return $cur;
    }

    $amount = random_int($minAmount, $maxAmount);
    // Hindari angka kelipatan 1000 pas agar unik untuk pencocokan mutasi otomatis
    if ($amount % 1000 === 0) {
        $amount = min($maxAmount, $amount + random_int(17, 489));
    }

    $qrString = $qrisStatic !== '' ? makeDynamicQris($qrisStatic, $amount) : '';

    $data = [
        'amount'     => $amount,
        'qr_string'  => $qrString,
        'started_at' => time(),
        'expires_at' => time() + $ttlSeconds,
        'paid'       => false,
        'paid_at'    => '',
    ];
    $_SESSION['install_coffee'] = $data;
    return $data;
}

/**
 * Periksa status pembayaran QRIS Traktir Coffee dari server verifikasi PayHook (info.kwhotspot.online).
 */
function instCheckCoffeePaid(int $amount, int $sinceTs, string $verifyUrl): array
{
    $errMsg = '';

    if ($verifyUrl !== '' && preg_match('#^https?://#i', $verifyUrl)) {
        $sep = str_contains($verifyUrl, '?') ? '&' : '?';
        $url = $verifyUrl . $sep . http_build_query([
            'amount' => $amount,
            'since'  => $sinceTs,
        ]);

        $resp     = false;
        $httpCode = 0;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT        => 8,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                ];
                if (defined('CURL_IPRESOLVE_V4')) {
                    $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                }
                curl_setopt_array($ch, $opts);
                $resp     = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($resp === false) {
                    $errMsg = 'cURL error: ' . curl_error($ch);
                }
                curl_close($ch);
            }
        }
        if ($resp === false) {
            $ctx = stream_context_create([
                'http' => ['timeout' => 8, 'ignore_errors' => true],
                'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
                $httpCode = (int) $m[1];
            }
        }

        if (is_string($resp) && $resp !== '') {
            $json = json_decode($resp, true);
            if (is_array($json)) {
                if (!empty($json['paid'])) {
                    return [
                        'paid'    => true,
                        'amount'  => (int) ($json['amount'] ?? $amount),
                        'paid_at' => (string) ($json['paid_at'] ?? date('Y-m-d H:i:s')),
                        'error'   => '',
                    ];
                }
                if (isset($json['ok']) && $json['ok'] === false && !empty($json['message'])) {
                    $errMsg = (string) $json['message'];
                }
            } else {
                $errMsg = $httpCode > 0
                    ? "Server verifikasi HTTP {$httpCode}"
                    : 'Respons server verifikasi bukan JSON';
            }
        } elseif ($errMsg === '') {
            $errMsg = 'Tidak dapat terhubung ke server verifikasi';
        }
    }

    return ['paid' => false, 'amount' => $amount, 'paid_at' => '', 'error' => $errMsg];
}

/**
 * Bangun database storage/app.sqlite dan storage/order.sqlite dari nol.
 */
function instBuildDatabases(array $form): array
{
    $storageDir = __DIR__ . '/storage';
    if (!is_dir($storageDir) && !mkdir($storageDir, 0775, true)) {
        throw new RuntimeException('Gagal membuat folder storage/. Periksa permission direktori.');
    }
    if (!is_writable($storageDir)) {
        throw new RuntimeException('Folder storage/ tidak dapat ditulisi (permission denied).');
    }

    $appDbPath   = $storageDir . '/app.sqlite';
    $orderDbPath = $storageDir . '/order.sqlite';

    // -------------------- 1. BUAT storage/app.sqlite --------------------
    $appPdo = new PDO('sqlite:' . $appDbPath);
    $appPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $appPdo->exec('PRAGMA journal_mode = WAL');
    $appPdo->exec('PRAGMA foreign_keys = ON');

    $appPdo->beginTransaction();
    try {
        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                \"key\"      TEXT PRIMARY KEY,
                \"value\"    TEXT NOT NULL DEFAULT '',
                updated_at   DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_app_settings_key ON app_settings("key")');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS mikrotik_devices (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                name            TEXT NOT NULL DEFAULT '',
                host            TEXT NOT NULL,
                port            INTEGER NOT NULL DEFAULT 8728,
                username        TEXT NOT NULL,
                password        TEXT NOT NULL,
                hotspot_dns     TEXT NOT NULL DEFAULT '',
                mt_dns          TEXT NOT NULL DEFAULT '',
                acs_url         TEXT NOT NULL DEFAULT '',
                queue_parent    TEXT NOT NULL DEFAULT '',
                hotspot_profile TEXT NOT NULL DEFAULT '',
                is_active       INTEGER NOT NULL DEFAULT 1,
                created_at      DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS queue_parents (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT NOT NULL UNIQUE,
                target     TEXT NOT NULL DEFAULT '0.0.0.0/0',
                max_limit  TEXT NOT NULL DEFAULT '0/0',
                comment    TEXT NOT NULL DEFAULT '',
                is_default INTEGER NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                username      TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role          TEXT NOT NULL DEFAULT 'seller' CHECK (role IN ('admin','seller','teknisi')),
                phone         TEXT NOT NULL DEFAULT '',
                telegram      TEXT NOT NULL DEFAULT '',
                chat_id       TEXT NOT NULL DEFAULT '',
                balance       INTEGER NOT NULL DEFAULT 0,
                is_active     INTEGER NOT NULL DEFAULT 1,
                created_at    DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_users_role ON users(role)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS netmap_nodes (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                code        TEXT NOT NULL DEFAULT '',
                name        TEXT NOT NULL,
                type        TEXT NOT NULL CHECK (type IN ('server','odc','odp','tiang','ap','pelanggan')),
                parent_id   INTEGER DEFAULT NULL,
                lat         REAL NOT NULL,
                lng         REAL NOT NULL,
                capacity    INTEGER NOT NULL DEFAULT 0,
                port_no     INTEGER NOT NULL DEFAULT 0,
                splitter    TEXT NOT NULL DEFAULT '',
                status      TEXT NOT NULL DEFAULT 'aktif' CHECK (status IN ('aktif','gangguan','maintenance','nonaktif')),
                address     TEXT NOT NULL DEFAULT '',
                phone       TEXT NOT NULL DEFAULT '',
                ip_address  TEXT NOT NULL DEFAULT '',
                pppoe_user  TEXT NOT NULL DEFAULT '',
                optical_rx  TEXT NOT NULL DEFAULT '',
                notes       TEXT NOT NULL DEFAULT '',
                updated_by  TEXT NOT NULL DEFAULT '',
                created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_nodes_type ON netmap_nodes(type, status)');
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_nodes_parent ON netmap_nodes(parent_id)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS netmap_links (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                name         TEXT NOT NULL DEFAULT '',
                link_type    TEXT NOT NULL DEFAULT 'distribusi' CHECK (link_type IN ('backbone','distribusi','dropcore','wireless')),
                from_node_id INTEGER DEFAULT NULL,
                to_node_id   INTEGER DEFAULT NULL,
                points_json  TEXT NOT NULL DEFAULT '[]',
                length_m     REAL NOT NULL DEFAULT 0,
                core_info    TEXT NOT NULL DEFAULT '',
                color        TEXT NOT NULL DEFAULT '',
                status       TEXT NOT NULL DEFAULT 'aktif' CHECK (status IN ('aktif','gangguan','maintenance')),
                notes        TEXT NOT NULL DEFAULT '',
                updated_by   TEXT NOT NULL DEFAULT '',
                created_at   DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at   DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_links_type ON netmap_links(link_type, status)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS profiles (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                legacy_id      INTEGER,
                type           TEXT NOT NULL CHECK (type IN ('hotspot','member')),
                name           TEXT NOT NULL,
                profile        TEXT NOT NULL,
                validity       TEXT NOT NULL DEFAULT '',
                amount         INTEGER NOT NULL DEFAULT 0,
                margin         INTEGER NOT NULL DEFAULT 0,
                quantity       INTEGER NOT NULL DEFAULT 1,
                length         INTEGER NOT NULL DEFAULT 4,
                limit_bytes    TEXT NOT NULL DEFAULT '',
                comment_prefix TEXT NOT NULL DEFAULT '',
                p_simple       TEXT NOT NULL DEFAULT '',
                UNIQUE(type, legacy_id)
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_profiles_type ON profiles(type)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS topup_logs (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id       INTEGER REFERENCES users(id) ON DELETE SET NULL,
                seller_name   TEXT NOT NULL,
                amount        INTEGER NOT NULL,
                balance_after INTEGER NOT NULL,
                message       TEXT NOT NULL DEFAULT '',
                is_read       INTEGER NOT NULL DEFAULT 0,
                created_at    DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_topup_user ON topup_logs(user_id)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS seller_voucher_logs (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id        INTEGER NOT NULL,
                seller_name    TEXT NOT NULL,
                profile_id     INTEGER NOT NULL DEFAULT 0,
                profile_name   TEXT NOT NULL DEFAULT '',
                profile_code   TEXT NOT NULL DEFAULT '',
                voucher_code   TEXT NOT NULL,
                sell_price     INTEGER NOT NULL DEFAULT 0,
                cost_price     INTEGER NOT NULL DEFAULT 0,
                profit         INTEGER NOT NULL DEFAULT 0,
                balance_before INTEGER NOT NULL DEFAULT 0,
                balance_after  INTEGER NOT NULL DEFAULT 0,
                limit_bytes    INTEGER NOT NULL DEFAULT 0,
                validity       TEXT NOT NULL DEFAULT '',
                created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_svl_user_created ON seller_voucher_logs(user_id, created_at DESC)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS notifications (
                id          TEXT PRIMARY KEY,
                user_id     INTEGER REFERENCES users(id) ON DELETE SET NULL,
                seller_name TEXT NOT NULL DEFAULT '',
                message     TEXT NOT NULL DEFAULT '',
                is_read     INTEGER NOT NULL DEFAULT 0,
                created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS seller_billing_logs (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                receipt_no     TEXT NOT NULL UNIQUE,
                user_id        INTEGER NOT NULL,
                seller_name    TEXT NOT NULL,
                queue_id       TEXT NOT NULL DEFAULT '',
                customer_name  TEXT NOT NULL,
                customer_id    TEXT NOT NULL DEFAULT '',
                target_ip      TEXT NOT NULL DEFAULT '',
                phone          TEXT NOT NULL DEFAULT '',
                amount         INTEGER NOT NULL DEFAULT 0,
                due_date_old   TEXT NOT NULL DEFAULT '',
                due_date_new   TEXT NOT NULL DEFAULT '',
                balance_before INTEGER NOT NULL DEFAULT 0,
                balance_after  INTEGER NOT NULL DEFAULT 0,
                invoice_url    TEXT NOT NULL DEFAULT '',
                invoice_pdf    TEXT NOT NULL DEFAULT '',
                created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_sbl_user_created ON seller_billing_logs(user_id, created_at DESC)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS agenda_tickets (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_no      TEXT NOT NULL UNIQUE,
                type           TEXT NOT NULL CHECK (type IN ('psb','trouble','deposit')),
                customer_name  TEXT NOT NULL,
                phone          TEXT NOT NULL DEFAULT '',
                address        TEXT NOT NULL DEFAULT '',
                package_name   TEXT NOT NULL DEFAULT '',
                package_amount INTEGER NOT NULL DEFAULT 0,
                description    TEXT NOT NULL DEFAULT '',
                status         TEXT NOT NULL DEFAULT 'baru' CHECK (status IN ('baru','proses','selesai','batal')),
                schedule_date  TEXT NOT NULL DEFAULT '',
                technician     TEXT NOT NULL DEFAULT '',
                source         TEXT NOT NULL DEFAULT 'portal',
                created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_agenda_type_status ON agenda_tickets(type, status, created_at DESC)');

        // 1a. Akun Admin utama
        $adminUser = trim((string) ($form['admin_user'] ?? 'root')) ?: 'root';
        $adminPass = (string) ($form['admin_pass'] ?? '');
        $adminWa   = trim((string) ($form['admin_phone'] ?? ''));

        $stAdmin = $appPdo->prepare(
            "INSERT INTO users (username, password_hash, role, phone, balance, is_active)
             VALUES (:u, :ph, 'admin', :phone, 0, 1)
             ON CONFLICT(username) DO UPDATE SET
                 password_hash = excluded.password_hash,
                 role          = 'admin',
                 phone         = excluded.phone,
                 is_active     = 1"
        );
        $stAdmin->execute([
            ':u'     => $adminUser,
            ':ph'    => password_hash($adminPass, PASSWORD_BCRYPT),
            ':phone' => $adminWa,
        ]);

        // 1b. Router MikroTik utama (bila diisi)
        $mtHost   = trim((string) ($form['mt_host'] ?? ''));
        $mtPort   = max(1, min(65535, (int) ($form['mt_port'] ?? 8728)));
        $mtUser   = trim((string) ($form['mt_user'] ?? 'admin'));
        $mtPass   = (string) ($form['mt_pass'] ?? '');
        $brandDns = trim((string) ($form['hotspot_dns'] ?? 'DOiT@WiFi')) ?: 'DOiT@WiFi';
        $mtDns    = trim((string) ($form['mt_dns'] ?? 'hotspot.local')) ?: 'hotspot.local';
        $qParent  = trim((string) ($form['queue_parent'] ?? '3.PPPOE-STATIC'));

        if ($mtHost !== '') {
            $appPdo->prepare(
                'INSERT INTO mikrotik_devices (name, host, port, username, password, hotspot_dns, mt_dns, queue_parent, is_active)
                 VALUES (:name, :host, :port, :u, :p, :hdns, :mdns, :qp, 1)'
            )->execute([
                ':name' => 'Router ' . $mtHost,
                ':host' => $mtHost,
                ':port' => $mtPort,
                ':u'    => $mtUser,
                ':p'    => $mtPass,
                ':hdns' => $brandDns,
                ':mdns' => $mtDns,
                ':qp'   => $qParent,
            ]);
        }

        if ($qParent !== '') {
            $appPdo->prepare(
                "INSERT OR IGNORE INTO queue_parents (name, target, max_limit, comment, is_default)
                 VALUES (:n, '0.0.0.0/0', '0/0', 'Default Queue Parent', 1)"
            )->execute([':n' => $qParent]);
        }

        // 1c. Pengaturan default app_settings
        $defaultSettings = [
            'due_day'           => '5',
            'pay_gateway'       => 'qris_static',
            'qris_auto_enabled' => '1',
            'pay_qr_ttl'        => '900',
            'telegram_enabled'  => '0',
            'installed_at'      => date('Y-m-d H:i:s'),
        ];
        $stSet = $appPdo->prepare(
            'INSERT INTO app_settings ("key", "value", updated_at)
             VALUES (:k, :v, datetime(\'now\', \'+7 hours\'))
             ON CONFLICT("key") DO UPDATE SET "value" = excluded."value", updated_at = datetime(\'now\', \'+7 hours\')'
        );
        foreach ($defaultSettings as $k => $v) {
            $stSet->execute([':k' => $k, ':v' => $v]);
        }

        // 1d. Seed paket hotspot contoh jika dicentang
        $seededProfiles = 0;
        if (!empty($form['seed_profiles'])) {
            $samples = [
                [1, 'hotspot', '1 HARI',  '1-HARI',   '1d',  2000,  1500,  4, '15',  'vc-', '3M/5M'],
                [2, 'hotspot', '6 HARI',  '1-MINGGU', '6d',  7000,  6000,  4, '50',  'vc-', '3M/5M'],
                [3, 'hotspot', '13 HARI', '2-MINGGU', '13d', 13000, 11000, 4, '100', 'vc-', '3M/5M'],
                [4, 'hotspot', '1 BULAN', '1-BULAN',  '30d', 30000, 27000, 4, '500', 'vc-', '3M/5M'],
            ];
            $stProf = $appPdo->prepare(
                'INSERT OR IGNORE INTO profiles
                    (legacy_id, type, name, profile, validity, amount, margin, quantity, length, limit_bytes, comment_prefix, p_simple)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)'
            );
            foreach ($samples as $row) {
                $stProf->execute($row);
                $seededProfiles++;
            }
        }

        $appPdo->commit();
    } catch (Throwable $e) {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
        throw $e;
    }

    $appCheck = (string) $appPdo->query('PRAGMA integrity_check')->fetchColumn();

    // -------------------- 2. BUAT storage/order.sqlite --------------------
    $orderPdo = new PDO('sqlite:' . $orderDbPath);
    $orderPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $orderPdo->exec('PRAGMA journal_mode = WAL');

    $orderPdo->exec("
        CREATE TABLE IF NOT EXISTS orders (
            order_id        TEXT PRIMARY KEY,
            kind            TEXT NOT NULL DEFAULT 'invoice',
            queue_id        TEXT NOT NULL DEFAULT '',
            target          TEXT NOT NULL DEFAULT '',
            client_id       TEXT NOT NULL DEFAULT '',
            client_name     TEXT NOT NULL DEFAULT '',
            nowa            TEXT NOT NULL DEFAULT '',
            price           TEXT NOT NULL DEFAULT '',
            paket_id        TEXT NOT NULL DEFAULT '',
            jenis           TEXT NOT NULL DEFAULT '',
            total           INTEGER NOT NULL DEFAULT 0,
            paid_amount     INTEGER NOT NULL DEFAULT 0,
            due_date        TEXT NOT NULL DEFAULT '',
            status          TEXT NOT NULL DEFAULT 'pending',
            gateway         TEXT NOT NULL DEFAULT '',
            qr_string       TEXT NOT NULL DEFAULT '',
            qr_image        TEXT NOT NULL DEFAULT '',
            voucher         TEXT NOT NULL DEFAULT '',
            expires_at      TEXT NOT NULL DEFAULT '',
            created_at      DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            updated_at      DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            paid_at         DATETIME,
            settle_source   TEXT NOT NULL DEFAULT '',
            error           TEXT NOT NULL DEFAULT '',
            tg_pending_msgs TEXT NOT NULL DEFAULT ''
        )
    ");
    $orderPdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_status_total_expires ON orders(status, total, expires_at)');
    $orderPdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_voucher_status ON orders(voucher, status)');

    $orderCheck = (string) $orderPdo->query('PRAGMA integrity_check')->fetchColumn();

    return [
        'app_db'          => 'storage/app.sqlite (' . $appCheck . ')',
        'order_db'        => 'storage/order.sqlite (' . $orderCheck . ')',
        'admin_user'      => $adminUser,
        'mt_host'         => $mtHost !== '' ? "{$mtHost}:{$mtPort}" : 'Belum diisi (bisa diatur di Settings)',
        'seeded_profiles' => $seededProfiles,
    ];
}

/* ============================================================================
 * AJAX ENDPOINTS (check_coffee, refresh_coffee, demo_simulate_paid)
 * ============================================================================ */
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));

if ($action === 'refresh_coffee') {
    $coffee = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, true);
    instJson([
        'ok'         => true,
        'amount'     => $coffee['amount'],
        'qr_string'  => $coffee['qr_string'],
        'expires_at' => $coffee['expires_at'],
        'paid'       => false,
    ]);
}

if ($action === 'check_coffee') {
    $coffee = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, false);
    if (!empty($coffee['paid'])) {
        instJson([
            'ok'      => true,
            'paid'    => true,
            'amount'  => (int) $coffee['amount'],
            'paid_at' => (string) ($coffee['paid_at'] ?? ''),
        ]);
    }

    $chk = instCheckCoffeePaid((int) $coffee['amount'], (int) $coffee['started_at'], $verifyUrl);
    if (!empty($chk['paid'])) {
        $_SESSION['install_coffee']['paid']    = true;
        $_SESSION['install_coffee']['paid_at'] = (string) $chk['paid_at'];
        instJson([
            'ok'      => true,
            'paid'    => true,
            'amount'  => (int) $coffee['amount'],
            'paid_at' => (string) $chk['paid_at'],
        ]);
    }

    instJson([
        'ok'        => true,
        'paid'      => false,
        'amount'    => (int) $coffee['amount'],
        'remaining' => max(0, (int) $coffee['expires_at'] - time()),
        'error'     => (string) ($chk['error'] ?? ''),
    ]);
}

if ($action === 'demo_simulate_paid' && $isDemo) {
    $coffee = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, false);
    $_SESSION['install_coffee']['paid']    = true;
    $_SESSION['install_coffee']['paid_at'] = date('Y-m-d H:i:s');
    instJson([
        'ok'      => true,
        'paid'    => true,
        'amount'  => (int) $coffee['amount'],
        'paid_at' => $_SESSION['install_coffee']['paid_at'],
    ]);
}

/* ============================================================================
 * POST: JALANKAN WIZARD BUAT DATABASE
 * ============================================================================ */
$coffee      = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, false);
$installErr  = '';
$installDone = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'run_install') {
    try {
        $postedCsrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $postedCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman.');
        }

        if ($isDemo) {
            throw new RuntimeException('Mode Preview (?demo=1): database lokal Anda tetap aman dan tidak ditimpa.');
        }

        // Pastikan Traktir Coffee sudah benar-benar terbayar
        if (empty($coffee['paid'])) {
            $recheck = instCheckCoffeePaid((int) $coffee['amount'], (int) $coffee['started_at'], $verifyUrl);
            if (!empty($recheck['paid'])) {
                $_SESSION['install_coffee']['paid']    = true;
                $_SESSION['install_coffee']['paid_at'] = (string) $recheck['paid_at'];
                $coffee = $_SESSION['install_coffee'];
            } else {
                throw new RuntimeException('Pembayaran QRIS Traktir Coffee belum terdeteksi. Silakan selesaikan pembayaran terlebih dahulu.');
            }
        }

        $adminUser = trim((string) ($_POST['admin_user'] ?? ''));
        $adminPass = (string) ($_POST['admin_pass'] ?? '');
        if ($adminUser === '' || !preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $adminUser)) {
            throw new RuntimeException('Username admin harus 3–32 karakter (huruf, angka, titik, garis bawah, atau strip).');
        }
        if (strlen($adminPass) < 6) {
            throw new RuntimeException('Password admin minimal 6 karakter.');
        }

        $installDone = instBuildDatabases($_POST);
        unset($_SESSION['install_coffee']);
    } catch (Throwable $e) {
        $installErr = $e->getMessage();
    }
}

$envChecks = [
    'php'     => [
        'label' => 'Versi PHP (' . PHP_VERSION . ')',
        'ok'    => version_compare(PHP_VERSION, '8.0.0', '>='),
    ],
    'sqlite'  => [
        'label' => 'Ekstensi PDO SQLite',
        'ok'    => extension_loaded('pdo_sqlite'),
    ],
    'storage' => [
        'label' => 'Folder storage/ dapat ditulis',
        'ok'    => is_dir(__DIR__ . '/storage') ? is_writable(__DIR__ . '/storage') : is_writable(__DIR__),
    ],
];

$baseUrl = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');
if ($baseUrl === '.') {
    $baseUrl = '';
}
$loginUrl   = $baseUrl . '/simple/login';
$isPaid     = !empty($coffee['paid']);
$coffeeAmt  = (int) ($coffee['amount'] ?? 25000);
$coffeeQr   = (string) ($coffee['qr_string'] ?? '');
$coffeeRem  = max(0, (int) ($coffee['expires_at'] ?? time()) - time());
$demoQuery  = $isDemo ? '&demo=1' : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title>Setup Wizard — DOiTWiFi Installer</title>
<style>
*, *::before, *::after { box-sizing: border-box; }
:root {
    --bg: #0b1120;
    --card: #111827;
    --soft: #1e293b;
    --ink: #f8fafc;
    --ink2: #cbd5e1;
    --muted: #94a3b8;
    --line: rgba(148, 163, 184, .18);
    --blue: #3b82f6;
    --cyan: #0ea5e9;
    --green: #22c55e;
    --amber: #f59e0b;
    --red: #f43f5e;
}
html, body {
    margin: 0;
    padding: 0;
    min-height: 100vh;
    font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
    background: radial-gradient(circle at 18% 12%, rgba(37, 99, 235, .22), transparent 40%),
                radial-gradient(circle at 82% 88%, rgba(16, 185, 129, .16), transparent 42%),
                var(--bg);
    color: var(--ink);
}
.inst-wrap {
    max-width: 680px;
    margin: 0 auto;
    padding: 24px 14px 48px;
}
.brand-head {
    text-align: center;
    margin-bottom: 18px;
}
.brand-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 14px;
    border-radius: 999px;
    background: rgba(59, 130, 246, .16);
    border: 1px solid rgba(59, 130, 246, .35);
    color: #93c5fd;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 10px;
}
.brand-head h1 {
    margin: 0;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -.4px;
}
.brand-head h1 span { color: #38bdf8; }
.brand-head p {
    margin: 6px 0 0;
    font-size: 13px;
    color: var(--muted);
}

/* STEPPER */
.stepper {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 16px;
}
.step-pill {
    padding: 9px 10px;
    border-radius: 12px;
    background: var(--card);
    border: 1px solid var(--line);
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    color: var(--muted);
}
.step-pill .s-num {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--soft);
    display: grid;
    place-items: center;
    font-size: 11px;
    font-weight: 800;
    flex-shrink: 0;
}
.step-pill.active {
    border-color: var(--blue);
    color: #ffffff;
    background: rgba(59, 130, 246, .14);
}
.step-pill.active .s-num { background: var(--blue); color: #fff; }
.step-pill.done {
    border-color: rgba(34, 197, 94, .45);
    color: #86efac;
    background: rgba(34, 197, 94, .1);
}
.step-pill.done .s-num { background: var(--green); color: #052e16; }

/* CARDS */
.card {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 20px;
    padding: 22px 20px;
    box-shadow: 0 20px 50px rgba(0, 0, 0, .42);
}
.alert {
    padding: 11px 14px;
    border-radius: 12px;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 14px;
}
.alert.demo  { background: rgba(245, 158, 11, .14); border: 1px solid rgba(245, 158, 11, .4); color: #fcd34d; }
.alert.error { background: rgba(244, 63, 94, .14); border: 1px solid rgba(244, 63, 94, .4); color: #fda4af; }
.alert.ok    { background: rgba(34, 197, 94, .14); border: 1px solid rgba(34, 197, 94, .4); color: #86efac; }

/* COFFEE QRIS PANEL */
.coffee-head {
    text-align: center;
    margin-bottom: 16px;
}
.coffee-icon {
    font-size: 40px;
    line-height: 1;
    margin-bottom: 6px;
}
.coffee-head h2 {
    margin: 0 0 6px;
    font-size: 20px;
    font-weight: 800;
}
.coffee-head p {
    margin: 0;
    font-size: 13px;
    color: var(--ink2);
    line-height: 1.5;
}
.amount-box {
    margin: 14px auto;
    padding: 13px 16px;
    border-radius: 14px;
    background: linear-gradient(135deg, rgba(245, 158, 11, .16), rgba(234, 88, 12, .14));
    border: 1px solid rgba(245, 158, 11, .4);
    text-align: center;
}
.amount-lbl {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #fde68a;
}
.amount-val {
    font-size: 30px;
    font-weight: 900;
    color: #ffffff;
    margin: 3px 0;
    letter-spacing: -.5px;
    font-variant-numeric: tabular-nums;
}
.amount-note {
    font-size: 11.5px;
    color: #fef3c7;
}
.qr-stage {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    margin: 16px 0;
}
.qr-frame {
    padding: 14px;
    background: #ffffff;
    border-radius: 16px;
    box-shadow: 0 12px 30px rgba(0, 0, 0, .35);
    display: inline-flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
}
.qr-merchant {
    font-size: 12px;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: .3px;
}
.poll-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 7px 14px;
    border-radius: 999px;
    background: var(--soft);
    border: 1px solid var(--line);
    font-size: 12px;
    font-weight: 700;
    color: var(--ink2);
}
.dot-pulse {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--amber);
    animation: pulse 1.2s infinite;
}
@keyframes pulse {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: .4; transform: scale(.75); }
}

/* THANK YOU SCREEN */
.thanks-box {
    text-align: center;
    padding: 18px 10px 8px;
}
.thanks-emoji {
    font-size: 56px;
    line-height: 1;
    margin-bottom: 10px;
}
.thanks-box h2 {
    margin: 0 0 8px;
    font-size: 24px;
    font-weight: 900;
    color: #86efac;
}
.thanks-box p {
    margin: 0 auto 18px;
    max-width: 480px;
    font-size: 13.5px;
    line-height: 1.6;
    color: var(--ink2);
}
.thanks-chip {
    display: inline-block;
    padding: 8px 16px;
    border-radius: 999px;
    background: rgba(34, 197, 94, .16);
    border: 1px solid rgba(34, 197, 94, .45);
    color: #86efac;
    font-size: 13px;
    font-weight: 800;
    margin-bottom: 18px;
}

/* FORM & ENV CHECKS */
.env-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 16px;
}
@media (max-width: 560px) {
    .env-grid, .form-grid { grid-template-columns: 1fr !important; }
    .stepper { gap: 5px; }
    .step-pill { font-size: 10.5px; padding: 7px 6px; }
}
.env-item {
    padding: 9px 10px;
    border-radius: 10px;
    background: var(--soft);
    border: 1px solid var(--line);
    font-size: 11.5px;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 6px;
}
.env-item.ok  { border-color: rgba(34, 197, 94, .35); color: #86efac; }
.env-item.bad { border-color: rgba(244, 63, 94, .45); color: #fda4af; }

.sec-title {
    font-size: 13px;
    font-weight: 800;
    color: #93c5fd;
    text-transform: uppercase;
    letter-spacing: .5px;
    margin: 14px 0 10px;
    padding-bottom: 6px;
    border-bottom: 1px solid var(--line);
}
.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
.field {
    display: flex;
    flex-direction: column;
    gap: 5px;
    margin-bottom: 6px;
}
.field.full { grid-column: 1 / -1; }
.field label {
    font-size: 12px;
    font-weight: 700;
    color: var(--ink2);
}
.field input {
    width: 100%;
    padding: 10px 12px;
    border-radius: 10px;
    border: 1px solid var(--line);
    background: var(--soft);
    color: #ffffff;
    font-size: 13px;
    outline: none;
}
.field input:focus { border-color: var(--blue); }

.check-row {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 12px 0 16px;
    font-size: 12.5px;
    color: var(--ink2);
    cursor: pointer;
}
.check-row input { width: 16px; height: 16px; accent-color: var(--blue); }

/* BUTTONS */
.btn-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: center;
}
.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 11px 16px;
    border-radius: 12px;
    border: 1px solid transparent;
    font-size: 13.5px;
    font-weight: 800;
    cursor: pointer;
    text-decoration: none;
    transition: transform .15s, filter .15s;
}
.btn:hover { transform: translateY(-1px); filter: brightness(1.06); }
.btn:disabled { opacity: .5; cursor: not-allowed; transform: none; }
.btn.primary { background: linear-gradient(135deg, #2563eb, #0ea5e9); color: #fff; width: 100%; }
.btn.success { background: linear-gradient(135deg, #16a34a, #22c55e); color: #fff; width: 100%; }
.btn.ghost   { background: var(--soft); border-color: var(--line); color: var(--ink2); font-size: 12.5px; padding: 9px 13px; }
.btn.amber   { background: linear-gradient(135deg, #d97706, #f59e0b); color: #fff; font-size: 12.5px; padding: 9px 13px; }

.summary-list {
    display: grid;
    gap: 8px;
    margin: 16px 0 20px;
    text-align: left;
}
.summary-item {
    padding: 10px 12px;
    border-radius: 10px;
    background: var(--soft);
    border: 1px solid var(--line);
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: 12.5px;
}
.summary-item span { color: var(--muted); }
.summary-item strong { color: #ffffff; }
</style>
</head>
<body>

<div class="inst-wrap">
    <div class="brand-head">
        <div class="brand-badge">🚀 DOiTWiFi · First-Time Setup Wizard</div>
        <h1>Instalasi <span>DOiTWiFi</span></h1>
        <p>Database <code>app.sqlite</code> &amp; <code>order.sqlite</code> belum tersedia — selesaikan langkah di bawah untuk memulai.</p>
    </div>

    <!-- STEPPER -->
    <div class="stepper">
        <div class="step-pill <?= $installDone ? 'done' : ($isPaid ? 'done' : 'active') ?>" id="st-1">
            <span class="s-num"><?= ($isPaid || $installDone) ? '✓' : '1' ?></span>
            <span>Traktir Coffee</span>
        </div>
        <div class="step-pill <?= $installDone ? 'done' : ($isPaid ? 'active' : '') ?>" id="st-2">
            <span class="s-num"><?= $installDone ? '✓' : '2' ?></span>
            <span>Buat Database</span>
        </div>
        <div class="step-pill <?= $installDone ? 'active done' : '' ?>" id="st-3">
            <span class="s-num">3</span>
            <span>Selesai</span>
        </div>
    </div>

    <div class="card">
        <?php if ($isDemo): ?>
            <div class="alert demo">
                🧪 <b>Mode Preview (?demo=1):</b> Database lokal Anda sudah aktif dan aman — mode ini hanya untuk meninjau tampilan QRIS Traktir Coffee &amp; Wizard Instalasi.
            </div>
        <?php endif; ?>

        <?php if ($installErr !== ''): ?>
            <div class="alert error">⚠️ <?= instEsc($installErr) ?></div>
        <?php endif; ?>

        <?php if ($installDone !== null): ?>
            <!-- ==================== STEP 3: SELESAI ==================== -->
            <div class="thanks-box">
                <div class="thanks-emoji">🎉</div>
                <h2>Instalasi Database Berhasil!</h2>
                <p>Terima kasih telah mendukung pengembangan DOiTWiFi. Database  telah dibuat dan siap digunakan.</p>

                <div class="summary-list">
                    <div class="summary-item"><span>Database Utama</span><strong><?= instEsc($installDone['app_db']) ?></strong></div>
                    <div class="summary-item"><span>Database Order</span><strong><?= instEsc($installDone['order_db']) ?></strong></div>
                    <div class="summary-item"><span>Username Admin</span><strong><?= instEsc($installDone['admin_user']) ?></strong></div>
                    <div class="summary-item"><span>Router MikroTik</span><strong><?= instEsc($installDone['mt_host']) ?></strong></div>
                    <div class="summary-item"><span>Paket Contoh</span><strong><?= (int) $installDone['seeded_profiles'] ?> profil hotspot</strong></div>
                </div>

                <a href="<?= instEsc($loginUrl) ?>" class="btn success">🔐 Masuk ke Panel Login →</a>
            </div>

        <?php else: ?>
            <!-- ==================== STEP 1A: QRIS TRAKTIR COFFEE ==================== -->
            <div id="panel-coffee" <?= $isPaid ? 'hidden' : '' ?>>
                <div class="coffee-head">
                    <div class="coffee-icon">☕</div>
                    <h2>Traktir Coffee Developer</h2>
                    <p>Sebelum menjalankan Wizard Pembuatan Database, yuk traktir kopi developer terlebih dahulu agar proyek <b>DOiTWiFi</b> terus berkembang!</p>
                </div>

                <div class="amount-box">
                    <div class="amount-lbl"></div>
                    <div class="amount-val" id="coffee-amount-text">Rp <?= number_format($coffeeAmt, 0, ',', '.') ?></div>
                    <div class="amount-note">Scan <b>QRIS   bayar</b>  terverifikasi otomatis</div>
                </div>

                <div class="qr-stage">
                    <div class="qr-frame">
                        <div class="qr-merchant">QRIS · <?= instEsc($merchantName) ?></div>
                        <div id="coffee-qr-box"></div>
                    </div>

                    <div class="poll-pill" id="coffee-poll-status">
                        <span class="dot-pulse"></span>
                        <span id="coffee-status-text">Menunggu pembayaran · Sisa <b id="coffee-timer">--:--</b></span>
                    </div>
                </div>

                <div class="btn-row">
                    <button type="button" class="btn ghost" id="btn-copy-amt">📋 Salin Nominal</button>
                    <button type="button" class="btn ghost" id="btn-check-now">🔍 Cek Pembayaran</button>
                    <button type="button" class="btn ghost" id="btn-new-amt">🔄 Nominal Baru</button>
                    <?php if ($isDemo): ?>
                        <button type="button" class="btn amber" id="btn-demo-paid"></button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ==================== STEP 1B: UCAPAN TERIMA KASIH ==================== -->
            <div id="panel-thanks" hidden>
                <div class="thanks-box">
                    <div class="thanks-emoji">☕🎉</div>
                    <h2>Terima Kasih Banyak!</h2>
                    <div class="thanks-chip" id="thanks-paid-chip">
                        ✅ Terbayar · Rp <?= number_format($coffeeAmt, 0, ',', '.') ?>
                    </div>
                    <p>
                        Terima kasih atas traktiran kopinya! Pembayaran Anda sudah terverifikasi otomatis.
                        Semoga <b>DOiTWiFi</b> membawa berkah dan kelancaran usaha Wi-Fi Anda.
                    </p>
                    <button type="button" class="btn success" id="btn-goto-wizard">
                        🚀 Lanjut ke Wizard Buat Database →
                    </button>
                </div>
            </div>

            <!-- ==================== STEP 2: WIZARD BUAT DATABASE ==================== -->
            <div id="panel-wizard" <?= $isPaid ? '' : 'hidden' ?>>
                <div class="alert ok">
                    ☕ <b>Terima kasih atas traktiran kopinya!</b> Pembayaran Rp <span id="wiz-paid-amt"><?= number_format($coffeeAmt, 0, ',', '.') ?></span> terverifikasi. Silakan lengkapi data awal untuk membuat database.
                </div>

                <div class="env-grid">
                    <?php foreach ($envChecks as $chk): ?>
                        <div class="env-item <?= $chk['ok'] ? 'ok' : 'bad' ?>">
                            <span><?= $chk['ok'] ? '✅' : '❌' ?></span>
                            <span><?= instEsc($chk['label']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <form method="post" action="install.php<?= $isDemo ? '?demo=1' : '' ?>" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= instEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="run_install">

                    <div class="sec-title">1. Akun Admin Utama</div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="admin_user">Username Admin</label>
                            <input id="admin_user" name="admin_user" type="text" value="<?= instEsc($_POST['admin_user'] ?? 'root') ?>" required>
                        </div>
                        <div class="field">
                            <label for="admin_pass">Password Admin (min. 6 karakter)</label>
                            <input id="admin_pass" name="admin_pass" type="password" placeholder="Masukkan password kuat" minlength="6" required>
                        </div>
                        <div class="field full">
                            <label for="admin_phone">No. WhatsApp Admin (Opsional)</label>
                            <input id="admin_phone" name="admin_phone" type="tel" value="<?= instEsc($_POST['admin_phone'] ?? '') ?>" placeholder="08xxxxxxxxxx">
                        </div>
                    </div>

                    <div class="sec-title">2. Koneksi Router MikroTik (Opsional — Bisa Diatur Nanti)</div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="mt_host">IP / Host MikroTik</label>
                            <input id="mt_host" name="mt_host" type="text" value="<?= instEsc($_POST['mt_host'] ?? '') ?>" placeholder="Contoh: 192.168.88.1">
                        </div>
                        <div class="field">
                            <label for="mt_port">Port API</label>
                            <input id="mt_port" name="mt_port" type="number" value="<?= instEsc($_POST['mt_port'] ?? '8728') ?>">
                        </div>
                        <div class="field">
                            <label for="mt_user">Username MikroTik</label>
                            <input id="mt_user" name="mt_user" type="text" value="<?= instEsc($_POST['mt_user'] ?? 'admin') ?>">
                        </div>
                        <div class="field">
                            <label for="mt_pass">Password MikroTik</label>
                            <input id="mt_pass" name="mt_pass" type="password" value="<?= instEsc($_POST['mt_pass'] ?? '') ?>" placeholder="Password API MikroTik">
                        </div>
                        <div class="field">
                            <label for="hotspot_dns">Nama Brand Hotspot</label>
                            <input id="hotspot_dns" name="hotspot_dns" type="text" value="<?= instEsc($_POST['hotspot_dns'] ?? 'DOiT@WiFi') ?>">
                        </div>
                        <div class="field">
                            <label for="mt_dns">DNS Login Hotspot</label>
                            <input id="mt_dns" name="mt_dns" type="text" value="<?= instEsc($_POST['mt_dns'] ?? 'hotspot.local') ?>">
                        </div>
                        <div class="field full">
                            <label for="queue_parent">Queue Parent Default</label>
                            <input id="queue_parent" name="queue_parent" type="text" value="<?= instEsc($_POST['queue_parent'] ?? '3.PPPOE-STATIC') ?>">
                        </div>
                    </div>

                    <label class="check-row">
                        <input type="checkbox" name="seed_profiles" value="1" checked>
                        <span>Buat 4 paket contoh hotspot awal (1 HARI, 6 HARI, 13 HARI, 1 BULAN) di <code>profiles</code></span>
                    </label>

                    <button type="submit" class="btn primary">
                        🗄️ Buat Database  Sekarang
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
(function () {
    'use strict';

    const CFG = {
        amount:    <?= $coffeeAmt ?>,
        qrString:  <?= json_encode($coffeeQr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        remaining: <?= $coffeeRem ?>,
        isPaid:    <?= $isPaid ? 'true' : 'false' ?>,
        isDone:    <?= $installDone !== null ? 'true' : 'false' ?>,
        demoQuery: <?= json_encode($demoQuery) ?>
    };

    if (CFG.isDone) return;

    const $ = (id) => document.getElementById(id);
    let pollTimer = null;
    let cdTimer   = null;

    function rp(n) {
        return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
    }

    function renderQr(str) {
        const box = $('coffee-qr-box');
        if (!box || !str) return;
        box.innerHTML = '';
        if (typeof window.QRCode === 'function') {
            new window.QRCode(box, {
                text: str,
                width: 230,
                height: 230,
                colorDark: '#000000',
                colorLight: '#ffffff',
                correctLevel: window.QRCode.CorrectLevel.M
            });
        } else {
            const img = document.createElement('img');
            img.src = 'https://api.qrserver.com/v1/create-qr-code/?size=230x230&data=' + encodeURIComponent(str);
            img.width = 230;
            img.height = 230;
            box.appendChild(img);
        }
    }

    function updateTimer() {
        const el = $('coffee-timer');
        if (!el) return;
        if (CFG.remaining <= 0) {
            el.textContent = 'Kedaluwarsa';
            return;
        }
        const m = String(Math.floor(CFG.remaining / 60)).padStart(2, '0');
        const s = String(CFG.remaining % 60).padStart(2, '0');
        el.textContent = `${m}:${s}`;
        CFG.remaining--;
    }

    function showThanksScreen(amount) {
        clearInterval(pollTimer);
        clearInterval(cdTimer);
        CFG.isPaid = true;

        $('panel-coffee').hidden = true;
        $('panel-thanks').hidden = false;
        $('thanks-paid-chip').textContent = `✅ Terbayar · ${rp(amount)}`;
        if ($('wiz-paid-amt')) $('wiz-paid-amt').textContent = Math.round(Number(amount) || 0).toLocaleString('id-ID');

        const s1 = $('st-1');
        const s2 = $('st-2');
        if (s1) { s1.classList.remove('active'); s1.classList.add('done'); s1.querySelector('.s-num').textContent = '✓'; }
        if (s2) { s2.classList.add('active'); }
    }

    async function checkPayment(manual = false) {
        if (CFG.isPaid) return;
        const stText = $('coffee-status-text');
        if (manual && stText) stText.textContent = 'Memeriksa mutasi QRIS...';
        try {
            const res  = await fetch(`install.php?action=check_coffee${CFG.demoQuery}`, { cache: 'no-store' });
            const data = await res.json();
            if (data && data.paid) {
                showThanksScreen(data.amount || CFG.amount);
                return;
            }
            if (manual && stText) {
                const msg = (data && data.error) ? data.error : 'Belum terdeteksi';
                stText.textContent = '';
                stText.append(document.createTextNode(`${msg} · Sisa `));
                const b = document.createElement('b');
                b.id = 'coffee-timer';
                b.textContent = '--:--';
                stText.append(b);
                updateTimer();
            }
        } catch {
            if (manual && stText) {
                stText.innerHTML = 'Gagal cek koneksi · Sisa <b id="coffee-timer">--:--</b>';
            }
        }
    }

    $('btn-goto-wizard')?.addEventListener('click', () => {
        $('panel-thanks').hidden = true;
        $('panel-wizard').hidden = false;
        $('admin_pass')?.focus();
    });

    $('btn-copy-amt')?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(String(CFG.amount));
            $('btn-copy-amt').textContent = '✅ Nominal Disalin';
            setTimeout(() => { $('btn-copy-amt').textContent = '📋 Salin Nominal'; }, 1800);
        } catch { /* ignore */ }
    });

    $('btn-check-now')?.addEventListener('click', () => checkPayment(true));

    $('btn-new-amt')?.addEventListener('click', async () => {
        try {
            const res  = await fetch(`install.php?action=refresh_coffee${CFG.demoQuery}`, { cache: 'no-store' });
            const data = await res.json();
            if (data && data.ok) {
                CFG.amount    = data.amount;
                CFG.qrString  = data.qr_string;
                CFG.remaining = Math.max(60, (data.expires_at || 0) - Math.floor(Date.now() / 1000));
                $('coffee-amount-text').textContent = rp(CFG.amount);
                renderQr(CFG.qrString);
                updateTimer();
            }
        } catch { /* ignore */ }
    });

    $('btn-demo-paid')?.addEventListener('click', async () => {
        const res  = await fetch(`install.php?action=demo_simulate_paid${CFG.demoQuery}`, { cache: 'no-store' });
        const data = await res.json();
        if (data && data.paid) {
            showThanksScreen(data.amount || CFG.amount);
        }
    });

    if (!CFG.isPaid) {
        renderQr(CFG.qrString);
        updateTimer();
        cdTimer   = setInterval(updateTimer, 1000);
        pollTimer = setInterval(() => checkPayment(false), 4000);
    }
})();
</script>
</body>
</html>
