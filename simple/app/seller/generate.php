<?php
/**
 * generate.php — Endpoint AJAX & handler generate voucher langsung
 * menggunakan saldo seller (SQLite users.balance + MikroTik RouterOS API).
 *
 * Actions (POST/GET):
 *   - POST action=generate (default) : generate 1..20 voucher & potong saldo seller
 *   - GET  action=state              : ambil saldo, stats, riwayat voucher & notifikasi terbaru
 *   - POST action=mark_read          : tandai notifikasi topup sudah dibaca
 *   - POST action=deposit            : kirim permintaan deposit ke Telegram admin (server-side)
 *   - POST action=update_profile     : ubah No. WA / password seller
 */

declare(strict_types=1);

// Tangkap semua fatal error & uncaught exception agar selalu mengembalikan JSON informatif
set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf('[seller/generate] %s @ %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'ok'      => false,
        'message' => 'Server Error: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log(sprintf('[seller/generate shutdown] %s @ %s:%d', $err['message'], $err['file'], $err['line']));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'      => false,
            'message' => 'Fatal Error: ' . $err['message'] . ' (' . basename((string) $err['file']) . ':' . $err['line'] . ')',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

require_once __DIR__ . '/_bootstrap.php';

$seller = sellerRequireAuth(true);
$pdo    = db();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));

$rawBody = file_get_contents('php://input') ?: '';
$jsonIn  = json_decode($rawBody, true);
$in      = is_array($jsonIn) ? array_merge($_POST, $jsonIn) : $_POST;

if ($action === '' && isset($in['action'])) {
    $action = trim((string) $in['action']);
}
if ($action === '') {
    $action = ($method === 'GET') ? 'state' : 'generate';
}

/* ============================================================================
 * 1. GET state — refresh saldo, stats, voucher terbaru, & notifikasi topup
 * ============================================================================ */
if ($action === 'state') {
    $uid    = (int) $seller['id'];
    $stats  = sellerGetStats($pdo, $uid);
    $logs   = sellerGetRecentVouchers($pdo, $uid, 40);
    $topups = sellerGetTopupLogs($pdo, $uid, 15);
    $unread = count(array_filter($topups, static fn($r) => (int) ($r['is_read'] ?? 1) === 0));

    sellerJsonOut([
        'ok'         => true,
        'balance'    => (int) $seller['balance'],
        'username'   => (string) $seller['username'],
        'phone'      => (string) ($seller['phone'] ?? ''),
        'stats'      => $stats,
        'vouchers'   => $logs,
        'topups'     => $topups,
        'unread'     => $unread,
        'dns'        => sellerHotspotDns(),
    ]);
}

/* ============================================================================
 * 1b. GET mt_vouchers — riwayat voucher live dari MikroTik (/ip/hotspot/user & /system/script)
 * ============================================================================ */
if ($action === 'mt_vouchers') {
    $mt = sellerFetchMikrotikVouchers($pdo, (string) $seller['username']);
    sellerJsonOut([
        'ok'       => $mt['ok'],
        'source'   => $mt['source'],
        'message'  => $mt['error'] ?? '',
        'seller'   => (string) $seller['username'],
        'counts'   => $mt['counts'],
        'vouchers' => $mt['vouchers'],
    ], $mt['ok'] ? 200 : 502);
}

if ($method !== 'POST') {
    sellerJsonOut(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

$csrf = (string) ($in['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!sellerVerifyCsrf($csrf)) {
    sellerJsonOut(['ok' => false, 'message' => 'Token keamanan kedaluwarsa. Muat ulang halaman.'], 403);
}

/* ============================================================================
 * 2. POST mark_read — tandai notifikasi topup dibaca
 * ============================================================================ */
if ($action === 'mark_read') {
    try {
        $st = $pdo->prepare('UPDATE topup_logs SET is_read = 1 WHERE user_id = :uid AND is_read = 0');
        $st->execute([':uid' => (int) $seller['id']]);
    } catch (Throwable $e) {
        // abaikan bila tabel belum punya data
    }
    sellerJsonOut(['ok' => true]);
}

/* ============================================================================
 * 3. POST update_profile — ubah No. WA & password seller
 * ============================================================================ */
if ($action === 'update_profile') {
    $phone   = trim((string) ($in['phone'] ?? ''));
    $newPass = (string) ($in['password'] ?? '');

    if ($newPass !== '' && strlen($newPass) < 6) {
        sellerJsonOut(['ok' => false, 'message' => 'Password baru minimal 6 karakter.'], 400);
    }

    try {
        if ($newPass !== '') {
            $st = $pdo->prepare('UPDATE users SET phone = :p, password_hash = :h WHERE id = :id');
            $st->execute([
                ':p'  => $phone,
                ':h'  => password_hash($newPass, PASSWORD_BCRYPT),
                ':id' => (int) $seller['id'],
            ]);
        } else {
            $st = $pdo->prepare('UPDATE users SET phone = :p WHERE id = :id');
            $st->execute([
                ':p'  => $phone,
                ':id' => (int) $seller['id'],
            ]);
        }
        sellerJsonOut(['ok' => true, 'message' => 'Profil berhasil diperbarui.', 'phone' => $phone]);
    } catch (Throwable $e) {
        error_log('seller update_profile: ' . $e->getMessage());
        sellerJsonOut(['ok' => false, 'message' => 'Gagal memperbarui profil.'], 500);
    }
}

/* ============================================================================
 * 4. POST deposit — kirim permintaan deposit ke Telegram Admin (server-side)
 * ============================================================================ */
if ($action === 'deposit') {
    $amount = (int) preg_replace('/\D+/', '', (string) ($in['amount'] ?? '0'));
    $note   = trim((string) ($in['message'] ?? ''));

    if ($amount < 10000) {
        sellerJsonOut(['ok' => false, 'message' => 'Minimal permintaan deposit adalah Rp 10.000.'], 400);
    }

    $tgConf = tg_load_config($pdo);
    $token  = $tgConf['token'];
    $chatId = $tgConf['chat_id'];

    if ($token === '' || $chatId === '') {
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Bot Token atau Chat ID Telegram belum diisi di Settings Admin (simple/app/admin/dashboard/index.php).',
        ], 503);
    }

    $uname = (string) $seller['username'];
    $text  = "📥 <b>REQ DEPOSIT SELLER (WEB)</b>\n\n"
           . "👤 Seller: <b>" . htmlspecialchars($uname, ENT_QUOTES, 'UTF-8') . "</b>\n"
           . "💰 Nominal: <b>Rp " . number_format($amount, 0, ',', '.') . "</b>\n"
           . "📝 Pesan: <i>" . htmlspecialchars($note !== '' ? $note : '-', ENT_QUOTES, 'UTF-8') . "</i>\n"
           . "🕒 Waktu: <code>" . date('Y-m-d H:i:s') . "</code>";

    $send = tg_send_message($token, $chatId, $text, [
        'reply_markup' => [
            'inline_keyboard' => [[
                ['text' => '✅ ACC', 'callback_data' => "acc_web_{$uname}_{$amount}"],
                ['text' => '❌ Tolak', 'callback_data' => "rej_web_{$uname}"],
            ]],
        ],
    ], $tgConf['api_url']);

    if (!$send['ok']) {
        error_log('seller deposit telegram error: ' . $send['msg']);
        sellerJsonOut([
            'ok'      => false,
            'message' => $send['msg'],
        ], 502);
    }

    sellerJsonOut([
        'ok'      => true,
        'message' => 'Permintaan deposit Rp ' . number_format($amount, 0, ',', '.') . ' telah dikirim ke admin.',
    ]);
}

/* ============================================================================
 * 5. POST generate — GENERATE VOUCHER LANGSUNG DENGAN SALDO SELLER
 * ============================================================================ */
if ($action !== 'generate') {
    sellerJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
}

$profileId = (int) ($in['profile_id'] ?? $in['paket_id'] ?? 0);
$qty       = (int) ($in['quantity'] ?? $in['qty'] ?? 1);
$qty       = max(1, min(20, $qty));

if ($profileId <= 0) {
    sellerJsonOut(['ok' => false, 'message' => 'Pilih paket voucher terlebih dahulu.'], 400);
}

$packages = sellerGetPackages($pdo);
$pkg      = null;
foreach ($packages as $p) {
    if ($p['id'] === $profileId) {
        $pkg = $p;
        break;
    }
}

if ($pkg === null) {
    sellerJsonOut(['ok' => false, 'message' => 'Paket voucher tidak ditemukan.'], 404);
}

$unitSell   = (int) $pkg['amount'];
$unitCost   = (int) $pkg['cost'];
$unitProfit = (int) $pkg['profit'];
$totalCost  = $unitCost * $qty;

if ($unitCost <= 0) {
    sellerJsonOut(['ok' => false, 'message' => 'Harga paket belum dikonfigurasi dengan benar.'], 400);
}

/* Cek saldo awal sebelum menghubungi router */
$userId   = (int) $seller['id'];
$stBal    = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
$stBal->execute([':id' => $userId]);
$curBal   = (int) $stBal->fetchColumn();

if ($curBal < $totalCost) {
    sellerJsonOut([
        'ok'      => false,
        'code'    => 'insufficient_balance',
        'message' => sprintf(
            'Saldo tidak cukup! Saldo Anda Rp %s, dibutuhkan Rp %s untuk %d voucher %s.',
            number_format($curBal, 0, ',', '.'),
            number_format($totalCost, 0, ',', '.'),
            $qty,
            $pkg['name']
        ),
        'balance' => $curBal,
        'needed'  => $totalCost,
    ], 400);
}

/** Generate kode voucher acak yang mudah dibaca (tanpa O/0/I/1). */
function sellerRandomCode(int $length, string $prefix = ''): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max      = strlen($alphabet) - 1;
    $code     = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return strtoupper($prefix . $code);
}

$generatedCodes = [];
$routerError    = null;
$sellerName     = (string) $seller['username'];
$dateTag        = date('Y-m-d H:i');
$limitBytesVal  = (int) $pkg['limit_bytes'];
$codeLen        = (int) $pkg['length'];
$codePrefix     = preg_replace('/[^A-Za-z0-9]/', '', (string) $pkg['comment_prefix']) ?? '';
if (strlen($codePrefix) > 3) {
    $codePrefix = '';
}

try {
    withRouterLock(function () use (
        $qty,
        $codeLen,
        $codePrefix,
        $pkg,
        $limitBytesVal,
        $sellerName,
        $unitSell,
        $dateTag,
        &$generatedCodes
    ): void {
        for ($i = 0; $i < $qty; $i++) {
            $vc = '';
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $cand = sellerRandomCode($codeLen, $codePrefix);
                if (in_array($cand, $generatedCodes, true)) {
                    continue;
                }
                $exists = api('/ip/hotspot/user/print', ['?name=' . $cand]);
                if (empty($exists)) {
                    $vc = $cand;
                    break;
                }
            }

            if ($vc === '') {
                throw new RuntimeException('Gagal menghasilkan kode voucher unik.');
            }

            $args = [
                '=name=' . $vc,
                '=password=' . $vc,
                '=profile=' . $pkg['profile'],
                '=comment=' . sprintf('vc-sel|%s|%d|%s', $sellerName, $unitSell, $dateTag),
            ];

            if ($limitBytesVal > 0) {
                $args[] = '=limit-bytes-total=' . (string) ($limitBytesVal * 1024 * 1024 * 1024);
            }

            api('/ip/hotspot/user/add', $args);
            $generatedCodes[] = $vc;
        }
    });
} catch (Throwable $e) {
    $routerError = $e->getMessage();
    error_log('seller generate router error: ' . $routerError);
}

$createdCount = count($generatedCodes);
if ($createdCount === 0) {
    sellerJsonOut([
        'ok'      => false,
        'message' => 'Gagal membuat voucher di MikroTik: ' . ($routerError ?: 'Router tidak merespons. Saldo tidak dipotong.'),
        'balance' => $curBal,
    ], 502);
}

/* Potong saldo secara atomik sesuai jumlah voucher yang benar-benar berhasil dibuat */
$actualCost   = $unitCost * $createdCount;
$actualOmset  = $unitSell * $createdCount;
$actualProfit = $unitProfit * $createdCount;

try {
    $pdo->exec('BEGIN IMMEDIATE');

    $stCheck = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
    $stCheck->execute([':id' => $userId]);
    $balBefore = (int) $stCheck->fetchColumn();

    if ($balBefore < $actualCost) {
        $pdo->exec('ROLLBACK');
        // Hapus voucher yang terlanjur dibuat agar konsisten
        try {
            withRouterLock(function () use ($generatedCodes): void {
                foreach ($generatedCodes as $vc) {
                    foreach (api('/ip/hotspot/user/print', ['?name=' . $vc]) as $row) {
                        if (!empty($row['.id'])) {
                            api('/ip/hotspot/user/remove', ['=.id=' . $row['.id']]);
                        }
                    }
                }
            });
        } catch (Throwable $e) {
            // catat saja
        }
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Saldo berubah dan tidak mencukupi. Transaksi dibatalkan.',
            'balance' => $balBefore,
        ], 409);
    }

    $balAfter = $balBefore - $actualCost;
    $stUpd    = $pdo->prepare('UPDATE users SET balance = :bal WHERE id = :id');
    $stUpd->execute([':bal' => $balAfter, ':id' => $userId]);

    $stLog = $pdo->prepare(
        "INSERT INTO seller_voucher_logs
            (user_id, seller_name, profile_id, profile_name, profile_code, voucher_code,
             sell_price, cost_price, profit, balance_before, balance_after, limit_bytes, validity, created_at)
         VALUES
            (:uid, :sname, :pid, :pname, :pcode, :vcode,
             :sell, :cost, :profit, :bbef, :baft, :lbytes, :val, :cat)"
    );

    $runningBal = $balBefore;
    $nowStr     = date('Y-m-d H:i:s');
    foreach ($generatedCodes as $vc) {
        $nextBal = $runningBal - $unitCost;
        $stLog->execute([
            ':uid'    => $userId,
            ':sname'  => $sellerName,
            ':pid'    => $pkg['id'],
            ':pname'  => $pkg['name'],
            ':pcode'  => $pkg['profile'],
            ':vcode'  => $vc,
            ':sell'   => $unitSell,
            ':cost'   => $unitCost,
            ':profit' => $unitProfit,
            ':bbef'   => $runningBal,
            ':baft'   => $nextBal,
            ':lbytes' => $limitBytesVal,
            ':val'    => $pkg['validity'],
            ':cat'    => $nowStr,
        ]);
        $runningBal = $nextBal;
    }

    $pdo->exec('COMMIT');

    sellerJsonOut([
        'ok'             => true,
        'message'        => sprintf('%d voucher %s berhasil dibuat!', $createdCount, $pkg['name']),
        'warning'        => $routerError !== null ? ('Sebagian voucher gagal: ' . $routerError) : null,
        'codes'          => $generatedCodes,
        'count'          => $createdCount,
        'package'        => $pkg,
        'total_sell'     => $actualOmset,
        'total_cost'     => $actualCost,
        'total_profit'   => $actualProfit,
        'balance_before' => $balBefore,
        'balance_after'  => $balAfter,
        'dns'            => sellerHotspotDns(),
        'created_at'     => $nowStr,
        'stats'          => sellerGetStats($pdo, $userId),
        'vouchers'       => sellerGetRecentVouchers($pdo, $userId, 40),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->exec('ROLLBACK');
    }
    error_log('seller generate db error: ' . $e->getMessage());
    sellerJsonOut([
        'ok'      => false,
        'message' => 'Terjadi kesalahan saat menyimpan transaksi saldo.',
    ], 500);
}
