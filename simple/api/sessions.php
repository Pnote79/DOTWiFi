<?php
/**
 * Nama File : api/sessions.php
 * Deskripsi : Endpoint JSON untuk sesi aktif, log, resource, traffic, dan quick-stats
 * Pemakaian :
 *   /api/sessions.php?type=hotspot|pppoe|logs|resource|traffic|quick|all
 *   &iface=ether1  (untuk type=traffic)
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';
require_once __DIR__ . '/../includes/routeros_api.class.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');

/* ---------- GUARD ---------- */
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Simpan fallback session lalu lepas lock session segera agar polling paralel tidak antre/timeout
$sessHost = trim((string) ($_SESSION['router_ip'] ?? ''));
$sessPort = (int) ($_SESSION['router_port'] ?? 8728);
$sessUser = (string) ($_SESSION['router_user'] ?? '');
$sessPass = (string) ($_SESSION['router_pass'] ?? '');
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$type  = $_GET['type'] ?? 'all';
$iface = $_GET['iface'] ?? 'ether1';

/* ---------- KONEKSI ROUTER (sekali per request) ---------- */
$API = null;

function getRouter(): RouterosAPI
{
    global $API, $sessHost, $sessPort, $sessUser, $sessPass;
    if ($API instanceof RouterosAPI) {
        return $API;
    }

    $API = new RouterosAPI();
    $API->debug    = false;
    $API->timeout  = 5;
    $API->attempts = 1;
    $API->port     = (int) ((defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? ROUTER_PORT : ($sessPort > 0 ? $sessPort : 8728));

    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : $sessHost;
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : $sessUser;
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : $sessPass;

    if ($host === '' || $user === '' || $pass === '') {
        throw new RuntimeException('Konfigurasi router MikroTik belum lengkap. Atur di menu Settings.');
    }

    if (!$API->connect($host, $user, $pass)) {
        $detail = $API->error_str ? (' — ' . $API->error_str) : '';
        throw new RuntimeException('Gagal terhubung ke MikroTik (' . $host . ':' . $API->port . ')' . $detail);
    }
    return $API;
}

function fetchRouter(string $path): array
{
    $rows = getRouter()->comm($path);
    return is_array($rows) ? $rows : [];
}

/* ---------- DATA ---------- */
function getHotspotActive(): array
{
    return array_map(fn($r) => [
        'user'     => $r['user'] ?? '-',
        'address'  => $r['address'] ?? '-',
        'mac'      => $r['mac-address'] ?? '-',
        'uptime'   => $r['uptime'] ?? '-',
        'bytesIn'  => (int) ($r['bytes-in'] ?? 0),
        'bytesOut' => (int) ($r['bytes-out'] ?? 0),
        'server'   => $r['server'] ?? '-',
    ], fetchRouter('/ip/hotspot/active/print'));
}

function getPppoeActive(): array
{
    return array_map(fn($r) => [
        'name'     => $r['name'] ?? '-',
        'address'  => $r['address'] ?? '-',
        'callerId' => $r['caller-id'] ?? '-',
        'service'  => $r['service'] ?? '-',
        'uptime'   => $r['uptime'] ?? '-',
    ], fetchRouter('/ppp/active/print'));
}

function getLogs(int $limit = 50): array
{
    $rows = array_slice(array_reverse(fetchRouter('/log/print')), 0, $limit);
    return array_map(fn($r) => [
        'time'    => $r['time'] ?? '-',
        'topics'  => $r['topics'] ?? '-',
        'message' => $r['message'] ?? '-',
    ], $rows);
}

function getResource(): array
{
    $r = fetchRouter('/system/resource/print')[0] ?? [];
    $identity = fetchRouter('/system/identity/print')[0]['name'] ?? 'MikroTik';
    $board    = fetchRouter('/system/routerboard/print')[0]['board-name'] ?? ($r['board-name'] ?? '-');

    return [
        'identity'  => $identity,
        'uptime'    => $r['uptime'] ?? '-',
        'version'   => $r['version'] ?? '-',
        'board'     => $board,
        'cpu_load'  => (int) ($r['cpu-load'] ?? 0),
        'ram_total' => (int) ($r['total-memory'] ?? 0),
        'ram_free'  => (int) ($r['free-memory'] ?? 0),
    ];
}

function getTraffic(string $iface): array
{
    // Mengambil rx/tx bps real-time untuk satu interface
    $rows = getRouter()->comm('/interface/monitor-traffic', [
        'interface' => $iface,
        'once'      => '',
    ]);
    $r = $rows[0] ?? [];
    return [
        'rx' => (int) ($r['rx-bits-per-second'] ?? 0),
        'tx' => (int) ($r['tx-bits-per-second'] ?? 0),
    ];
}

function getAllInterfaces(): array
{
    return array_map(fn($r) => [
        'name'    => $r['name'] ?? '-',
        'type'    => $r['type'] ?? '-',
        'running' => ($r['running'] ?? 'false') === 'true',
    ], fetchRouter('/interface/print'));
}

function getIncomeSummary(): array
{
    $sumMonth = 0;
    $sumDaily = 0;

    $orderDbPath = __DIR__ . '/../../storage/order.sqlite';
    if (is_file($orderDbPath) && filesize($orderDbPath) > 0) {
        try {
            $pdo = new PDO('sqlite:' . $orderDbPath, null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $monthPrefix = date('Y-m') . '%';
            $dayPrefix   = date('Y-m-d') . '%';

            $stMonth = $pdo->prepare(
                "SELECT COALESCE(SUM(CASE WHEN paid_amount > 0 THEN paid_amount ELSE total END), 0)
                 FROM orders
                 WHERE status = 'paid' AND COALESCE(paid_at, created_at) LIKE :m"
            );
            $stMonth->execute([':m' => $monthPrefix]);
            $sumMonth = (int) $stMonth->fetchColumn();

            $stDay = $pdo->prepare(
                "SELECT COALESCE(SUM(CASE WHEN paid_amount > 0 THEN paid_amount ELSE total END), 0)
                 FROM orders
                 WHERE status = 'paid' AND COALESCE(paid_at, created_at) LIKE :d"
            );
            $stDay->execute([':d' => $dayPrefix]);
            $sumDaily = (int) $stDay->fetchColumn();
        } catch (Throwable $e) {
            error_log('sessions income sqlite: ' . $e->getMessage());
        }
    }

    return ['sumMonth' => $sumMonth, 'sumDaily' => $sumDaily];
}

function getQuickStats(): array
{
    $active = count(fetchRouter('/ip/hotspot/active/print'));
    $pppoe  = count(fetchRouter('/ppp/active/print'));
    $users  = count(fetchRouter('/ip/hotspot/user/print'));
    $netwatchUp = count(array_filter(
        fetchRouter('/tool/netwatch/print'),
        fn($n) => ($n['status'] ?? '') === 'up'
    ));
    $income = getIncomeSummary();

    return [
        'userActive'  => $active,
        'userCount'   => $users,
        'ppoeActive'  => $pppoe,
        'netwatchUp'  => $netwatchUp,
        'sumMonth'    => $income['sumMonth'],
        'sumDaily'    => $income['sumDaily'],
    ];
}

/* ---------- ROUTING ---------- */
try {
    $result = match ($type) {
        'hotspot'  => getHotspotActive(),
        'pppoe'    => getPppoeActive(),
        'logs'     => getLogs(),
        'resource' => getResource(),
        'traffic'  => getTraffic($iface),
        'ifaces'   => getAllInterfaces(),
        'quick'    => getQuickStats(),
        default    => [
            'hotspot'  => getHotspotActive(),
            'pppoe'    => getPppoeActive(),
            'logs'     => getLogs(),
            'resource' => getResource(),
            'ifaces'   => getAllInterfaces(),
        ],
    };
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} finally {
    if ($API instanceof RouterosAPI) {
        $API->disconnect();
    }
}