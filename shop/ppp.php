<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/logic.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
function pppJson(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

/**
 * REMOTE_ADDR normalmente adalah IP klien yang terhubung ke hotspot.
 * Jangan percaya X-Forwarded-For kecuali header itu ditambahkan oleh
 * reverse proxy yang Anda kendalikan.
 */
function pppClientIp(): ?string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return ip4($remote);
}

/** Cari queue milik klien berdasarkan IP target dan QUEUE_PARENT. */
function pppFindClientQueue(string $clientIp): ?array
{
    if (!defined('QUEUE_PARENT')) {
        throw new RuntimeException('QUEUE_PARENT belum dikonfigurasi');
    }

    $queues = api('/queue/simple/print');

    foreach ($queues as $queue) {
        if ((string) ($queue['parent'] ?? '') !== (string) QUEUE_PARENT) {
            continue;
        }

        foreach (explode(',', (string) ($queue['target'] ?? '')) as $target) {
            if (ip4($target) === $clientIp) {
                return $queue;
            }
        }
    }

    return null;
}

/**
 * Membentuk respons yang dipakai error.html saat mengambil informasi tagihan.
 * Nilai price dan total dikirim dalam ribuan mengikuti format comment queue.
 */
function pppInvoiceResponse(string $clientIp, array $queue): array
{
    $parts = queueParts((string) ($queue['comment'] ?? ''));

    $name = (string) ($queue['name'] ?? '');
    $name = preg_replace(
        '/@?(?:kwhotspot(?:\.net)?|kwmedia(?:\.id)?)/i',
        '',
        $name
    ) ?? $name;
    $name = preg_replace('/[0-9.]+/', '', $name) ?? $name;

    $displayName = trim($name) !== '' ? trim($name) : '-';
    $paid        = isPaid($parts[3] ?? '');
    $priceRp     = invoiceRpRaw($parts[0] ?? '');
    $totalRp     = invoiceRpRaw($parts[1] ?? '');
    $invLinks    = function_exists('buildPortalInvoiceLinks') ? buildPortalInvoiceLinks([
        'name'      => $displayName,
        'ip'        => $clientIp,
        'nowa'      => $parts[5] ?? '',
        'due_date'  => $parts[2] ?? '',
        'amount_rp' => $paid ? ($priceRp > 0 ? $priceRp : $totalRp) : $totalRp,
        'paid'      => $paid,
        'status'    => $parts[3] ?? '',
    ]) : [];

    return array_merge([
        'found'       => true,
        'ip'          => getIpSuffix($clientIp),
        'ip_suffix'   => getIpSuffix($clientIp),
        'queue_id'    => (string) ($queue['.id'] ?? ''),
        'queue_name'  => $displayName,
        'price'       => $parts[0] ?? '',
        'total'       => $parts[1] ?? '',
        'due_date'    => $parts[2] ?? '',
        'status'      => $parts[3] ?? '',
        'voucher'     => $parts[4] ?? '',
        'wa'          => $parts[5] ?? '',
        'qris'        => qrisEnabled(),
    ], $invLinks);
}

try {
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST, OPTIONS');
        pppJson(['ok' => false, 'message' => 'Method tidak didukung.'], 405);
    }

    /*
     * POST dengan action=pay/status/search diteruskan ke logic.php.
     * action=pay memerlukan JSON:
     * {"queue_id":"...","id":"015"}
     */
    $action = trim((string) ($_GET['action'] ?? ''));

    if ($action !== '') {
        if (routeAjax()) {
            exit;
        }

        pppJson(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    }

    $clientIp = pppClientIp();

    if ($clientIp === null) {
        pppJson([
            'found'   => false,
            'error'   => 'invalid_client_ip',
            'message' => 'IP perangkat tidak valid.',
        ], 400);
    }

    $queue = withRouterLock(
        static fn() => pppFindClientQueue($clientIp)
    );

    if ($queue === null) {
        pppJson([
            'found'     => false,
            'error'     => 'queue_not_found',
            'message'   => 'Queue perangkat tidak ditemukan.',
            'ip'        => getIpSuffix($clientIp),
            'ip_suffix' => getIpSuffix($clientIp),
        ], 404);
    }

    if ($method === 'GET') {
        pppJson(pppInvoiceResponse($clientIp, $queue));
    }

    /*
     * POST tanpa action adalah pengunaan voucher, sesuai error.html saat ini.
     * Validasi dan penerapan voucher ditangani di endpoint ini.
     */
    $rawBody = file_get_contents('php://input') ?: '';
    $body = json_decode($rawBody, true);

    if ($rawBody !== '' && !is_array($body)) {
        pppJson(['ok' => false, 'message' => 'Format JSON tidak valid.'], 400);
    }

    $voucher = trim((string) (
        $body['voucher'] ?? $_POST['voucher'] ?? ''
    ));

    if ($voucher === '' || strlen($voucher) > 64) {
        pppJson([
            'ok'      => false,
            'message' => 'Masukkan kode voucher yang valid.',
        ], 400);
    }

    $users = api('/ip/hotspot/user/print', ['?name=' . $voucher]);
    $user = null;

    foreach ($users as $candidate) {
        if ((string) ($candidate['name'] ?? '') === $voucher) {
            $user = $candidate;
            break;
        }
    }

    if ($user === null) {
        pppJson([
            'ok'      => false,
            'error'   => 'voucher_not_found',
            'message' => 'Voucher tidak ditemukan.',
        ], 404);
    }

    $voucherComment = trim((string) ($user['comment'] ?? ''));

    // Menolak voucher yang komentarnya bukan kosong atau prefix yang diizinkan.
    if (
        $voucherComment !== ''
        && preg_match('/^(?:vc-|mb-|up-)/i', $voucherComment) !== 1
    ) {
        pppJson([
            'ok'      => false,
            'error'   => 'voucher_used',
            'message' => 'Voucher sudah digunakan.',
        ], 409);
    }

    $queueId = (string) ($queue['.id'] ?? '');
    $userId = (string) ($user['.id'] ?? '');

    if ($queueId === '' || $userId === '') {
        throw new RuntimeException('ID queue atau voucher tidak ditemukan.');
    }

    $parts = queueParts((string) ($queue['comment'] ?? ''));

    while (count($parts) < 6) {
        $parts[] = '';
    }

    // Format: price | total | due_date | status | voucher | nowa
    $parts[1] = $parts[0];
    $parts[3] = 'l';
    $parts[4] = $voucher;

    $newComment = implode(' | ', $parts);

    $expiry = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Jakarta')
    ))->modify('+30 days')->format('Y-m-d H:i:s');

    // Tandai voucher terpakai dan lunasi queue.
    api('/ip/hotspot/user/set', [
        '=.id=' . $userId,
        '=comment=' . $expiry,
    ]);

    api('/queue/simple/set', [
        '=.id=' . $queueId,
        '=comment=' . $newComment,
    ]);

    // Hapus IP dari address-list isolir jika dikonfigurasi.
    if (defined('ISOLATION_LIST') && ISOLATION_LIST !== '') {
        $entries = api('/ip/firewall/address-list/print', [
            '?list=' . ISOLATION_LIST,
            '?address=' . $clientIp,
        ]);

        foreach ($entries as $entry) {
            $entryId = (string) ($entry['.id'] ?? '');
            if ($entryId !== '') {
                api('/ip/firewall/address-list/remove', [
                    '=.id=' . $entryId,
                ]);
            }
        }
    }

    pppJson([
        'ok'         => true,
        'message'    => 'Voucher berhasil digunakan.',
        'expires_at' => $expiry,
        'ip'         => getIpSuffix($clientIp),
        'ip_suffix'  => getIpSuffix($clientIp),
    ]);
} catch (Throwable $e) {
    error_log('ppp.php: ' . $e->getMessage());

    $debug = defined('APP_DEBUG') && APP_DEBUG;

    pppJson([
        'ok'      => false,
        'error'   => 'server_error',
        'message' => $debug
            ? $e->getMessage()
            : 'Terjadi kesalahan saat menghubungi router.',
    ], 500);
}