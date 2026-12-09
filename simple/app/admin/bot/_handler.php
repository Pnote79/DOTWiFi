<?php
/**
 * ==========================================================================
 * _handler.php — Shared Telegram Bot Engine (SQLite + Dual-Mode)
 * Path    : simple/app/admin/bot/_handler.php
 * Dipakai oleh:
 *   1. webhook.php  (Mode Webhook HTTPS — direkomendasikan produksi)
 *   2. botpoll.php  (Mode Long-Polling CLI — untuk lokal / cadangan)
 * ==========================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../db/db.php';
require_once __DIR__ . '/../../../../db/agenda.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';

function botEsc(string|int|float|null $val): string
{
    return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function botSettingGet(PDO $pdo, string $key, string $default = ''): string
{
    try {
        $st = $pdo->prepare('SELECT "value" FROM app_settings WHERE "key" = :k LIMIT 1');
        $st->execute([':k' => $key]);
        $val = $st->fetchColumn();
        if ($val !== false && trim((string) $val) !== '') {
            return trim((string) $val);
        }
    } catch (Throwable $e) {
        error_log('[bot] botSettingGet error: ' . $e->getMessage());
    }
    return $default;
}

function botSettingSet(PDO $pdo, string $key, string $value): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL DEFAULT \'\', updated_at DATETIME DEFAULT (datetime(\'now\', \'+7 hours\')))');
    $st = $pdo->prepare(
        'INSERT INTO app_settings ("key", "value", updated_at)
         VALUES (:k, :v, datetime(\'now\', \'+7 hours\'))
         ON CONFLICT("key") DO UPDATE SET "value" = excluded."value", updated_at = datetime(\'now\', \'+7 hours\')'
    );
    $st->execute([':k' => $key, ':v' => $value]);
}

function botEnsureWebhookSecret(PDO $pdo): string
{
    $secret = botSettingGet($pdo, 'telegram_webhook_secret', '');
    if ($secret === '' || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $secret)) {
        $secret = bin2hex(random_bytes(24));
        botSettingSet($pdo, 'telegram_webhook_secret', $secret);
    }
    return $secret;
}

/**
 * Muat seluruh konfigurasi Bot Telegram + MikroTik aktif langsung dari SQLite.
 */
function botLoadConfig(PDO $pdo): array
{
    $token = botSettingGet($pdo, 'telegram_token', '')
        ?: botSettingGet($pdo, 'telegram_bot_token', '')
        ?: botSettingGet($pdo, 'tg_bot_token', '');
    $token = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);

    $adminChatId = botSettingGet($pdo, 'telegram_chat_id', '')
        ?: botSettingGet($pdo, 'tg_chat_id', '')
        ?: botSettingGet($pdo, 'chat_id', '');

    $apiUrl = rtrim(botSettingGet($pdo, 'telegram_api_url', 'https://api.telegram.org'), '/');
    if (!preg_match('#^https?://#i', $apiUrl)) {
        $apiUrl = 'https://api.telegram.org';
    }

    $mt = [];
    try {
        $row = $pdo->query('SELECT * FROM mikrotik_devices WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $mt = $row;
        }
    } catch (Throwable $e) {
        error_log('[bot] load mikrotik_devices error: ' . $e->getMessage());
    }

    $rawBrand = trim((string) ($mt['hotspot_dns'] ?? '')) ?: 'KWHotspot';
    $brand    = preg_replace('/[\s@]+/', '', $rawBrand) ?: 'KWHotspot';
    $mtDnsRaw = trim((string) ($mt['mt_dns'] ?? ''));
    $mtDns    = rtrim((string) (preg_replace('#^https?://#i', '', $mtDnsRaw) ?? $mtDnsRaw), '/');
    if ($mtDns === '') {
        $mtDns = 'hotspot.local';
    }

    $acsUrl = trim((string) ($mt['acs_url'] ?? ''));
    if ($acsUrl === '') {
        $acsUrl = botSettingGet($pdo, 'acs_url', '');
    }

    return [
        'token'          => $token,
        'admin_chat_id'  => $adminChatId,
        'api_url'        => $apiUrl,
        'webhook_secret' => botEnsureWebhookSecret($pdo),
        'bot_mode'       => botSettingGet($pdo, 'telegram_bot_mode', 'webhook'),
        'starlink_url'   => botSettingGet($pdo, 'starlink_url', 'http://172.17.0.2:8081'),
        'isolation_list' => botSettingGet($pdo, 'isolation_list', 'isolir'),
        'brand'          => $brand,
        'mt_dns'         => $mtDns,
        'mt_host'        => trim((string) ($mt['host'] ?? '')),
        'mt_port'        => (int) (($mt['port'] ?? 8728) ?: 8728),
        'mt_user'        => (string) ($mt['username'] ?? ''),
        'mt_pass'        => (string) ($mt['password'] ?? ''),
        'acs_url'        => $acsUrl,
        'queue_parent'   => trim((string) ($mt['queue_parent'] ?? '')),
    ];
}

/**
 * Kirim request ke Telegram Bot API.
 */
function botRequest(string $method, array $params, array $cfg, int $timeout = 18): array
{
    $token = (string) ($cfg['token'] ?? '');
    if ($token === '') {
        return ['ok' => false, 'description' => 'Bot Token kosong'];
    }

    $baseUrl = rtrim((string) ($cfg['api_url'] ?? 'https://api.telegram.org'), '/');
    $url     = $baseUrl . '/bot' . $token . '/' . ltrim($method, '/');

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ];
        if (defined('CURL_IPRESOLVE_V4')) {
            $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($res === false) {
            error_log("[bot] cURL {$method} error: {$err}");
            return ['ok' => false, 'description' => $err ?: 'cURL error'];
        }
        $decoded = json_decode((string) $res, true);
        return is_array($decoded) ? $decoded : ['ok' => false, 'description' => 'Invalid JSON'];
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content'       => http_build_query($params),
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $res     = @file_get_contents($url, false, $ctx);
    $decoded = is_string($res) ? json_decode($res, true) : null;
    return is_array($decoded) ? $decoded : ['ok' => false, 'description' => 'HTTP request gagal'];
}

function botConnectMikrotik(array $cfg): ?RouterosAPI
{
    $host = (string) ($cfg['mt_host'] ?? '');
    $user = (string) ($cfg['mt_user'] ?? '');
    $pass = (string) ($cfg['mt_pass'] ?? '');
    $port = (int) (($cfg['mt_port'] ?? 8728) ?: 8728);

    if ($host === '' || $user === '' || $pass === '') {
        return null;
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $port;
    $api->timeout  = 5;
    $api->attempts = 1;

    if (!$api->connect($host, $user, $pass)) {
        return null;
    }
    return $api;
}

/* ==========================================================================
 * SQLITE USER, PAKET & TRANSAKSI HELPERS
 * ========================================================================== */

function botGetUserByChatId(PDO $pdo, string $chatId): ?array
{
    if ($chatId === '') {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, username, role, phone, telegram, chat_id, balance, is_active
         FROM users
         WHERE chat_id = :cid AND is_active = 1
         LIMIT 1'
    );
    $st->execute([':cid' => $chatId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function botIsAdmin(?array $user, string $chatId, array $cfg): bool
{
    if ($user !== null && strtolower((string) ($user['role'] ?? '')) === 'admin') {
        return true;
    }
    $adminCid = trim((string) ($cfg['admin_chat_id'] ?? ''));
    return $adminCid !== '' && $chatId === $adminCid;
}

function botGetHotspotPackages(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT id, legacy_id, name, profile, validity, amount, margin, length, limit_bytes, comment_prefix
         FROM profiles
         WHERE type = 'hotspot'
         ORDER BY amount ASC, name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $amount = (int) ($r['amount'] ?? 0);
        $margin = (int) ($r['margin'] ?? 0);
        $cost   = ($margin > 0 && $margin < $amount) ? ($amount - $margin) : $amount;
        $out[]  = [
            'id'             => (int) ($r['id'] ?? 0),
            'legacy_id'      => (int) ($r['legacy_id'] ?? 0),
            'name'           => (string) ($r['name'] ?? ''),
            'profile'        => (string) ($r['profile'] ?? ''),
            'validity'       => (string) ($r['validity'] ?? ''),
            'amount'         => $amount,
            'margin'         => $margin,
            'cost'           => $cost,
            'length'         => max(4, min(12, (int) (($r['length'] ?? 6) ?: 6))),
            'limit_bytes'    => (string) ($r['limit_bytes'] ?? ''),
            'comment_prefix' => (string) ($r['comment_prefix'] ?? ''),
        ];
    }
    return $out;
}

function botRandomCode(int $length, string $prefix = ''): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max      = strlen($alphabet) - 1;
    $code     = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    $cleanPrefix = preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?? '';
    if (strlen($cleanPrefix) > 3) {
        $cleanPrefix = '';
    }
    return strtoupper($cleanPrefix . $code);
}

function botLimitBytesToRouterOs(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '0') {
        return '0';
    }
    if (preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?B?$/i', $raw, $m)) {
        $num  = (float) $m[1];
        $unit = strtoupper($m[2] ?? '');
        if ($unit === 'G') {
            return (string) (int) round($num * 1073741824);
        }
        if ($unit === 'M') {
            return (string) (int) round($num * 1048576);
        }
        if ($unit === 'K') {
            return (string) (int) round($num * 1024);
        }
        // Angka kecil (<= 500) biasanya dalam satuan GB (sesuai format lama rate.json)
        if ($num > 0 && $num <= 500) {
            return (string) (int) round($num * 1073741824);
        }
        return (string) (int) round($num);
    }
    return '0';
}

/* ==========================================================================
 * STARLINK & UI MENU
 * ========================================================================== */

function botGetStarlinkStatus(array $cfg): string
{
    $url = (string) ($cfg['starlink_url'] ?? 'http://172.17.0.2:8081');
    if (!function_exists('curl_init')) {
        return '❌ <b>cURL tidak tersedia di PHP.</b>';
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);
    $res = curl_exec($ch);
    $err = curl_errno($ch);
    curl_close($ch);

    if ($err || !is_string($res)) {
        return "❌ <b>Starlink Bridge Offline</b>\nPastikan gRPC server aktif di <code>" . botEsc($url) . '</code>.';
    }

    $raw = json_decode($res, true);
    if (!is_array($raw) || !isset($raw['dishGetStatus'])) {
        return '❌ <b>Data Starlink Tidak Ditemukan</b>';
    }

    $d      = $raw['dishGetStatus'];
    $down   = round(((float) ($d['downlinkThroughputBps'] ?? 0)) / 1000000, 1);
    $up     = round(((float) ($d['uplinkThroughputBps'] ?? 0)) / 1000000, 1);
    $ping   = round((float) ($d['popPingLatencyMs'] ?? 0));
    $snr    = !empty($d['isSnrAboveNoiseFloor']) ? '🟢 STABLE' : '🔴 WEAK';
    $sec    = (int) ($d['deviceState']['uptimeS'] ?? 0);
    $uptime = floor($sec / 3600) . 'j ' . floor(($sec % 3600) / 60) . 'm';

    return "🛰 <b>STARLINK TELEMETRY</b>\n"
        . "━━━━━━━━━━━━━━━\n"
        . "📥 Download: <b>{$down} Mbps</b>\n"
        . "📤 Upload: <b>{$up} Mbps</b>\n"
        . "⏱ Latency: <b>{$ping} ms</b>\n"
        . "📡 Signal: <b>{$snr}</b>\n"
        . "⏰ Uptime: <code>{$uptime}</code>\n"
        . "━━━━━━━━━━━━━━━\n"
        . '🕒 Update: ' . date('H:i:s');
}

function botGetMainMenu(PDO $pdo, string $chatId, array $cfg): array
{
    $user  = botGetUserByChatId($pdo, $chatId);
    $brand = botEsc($cfg['brand'] ?? 'KWHotspot');

    if (!$user) {
        return [
            "👋 <b>Selamat Datang di {$brand}!</b>\n\n"
            . "ID Telegram Anda: <code>" . botEsc($chatId) . "</code>\n"
            . "Status: <b>Belum Terdaftar</b>\n\n"
            . 'Silakan klik tombol di bawah untuk menautkan akun Web Anda ke Telegram.',
            [[
                ['text' => '📝 Daftar / Link Akun', 'callback_data' => 'reg_user'],
            ]],
        ];
    }

    $role    = strtoupper((string) ($user['role'] ?? 'SELLER'));
    $uname   = botEsc((string) ($user['username'] ?? ''));
    $balance = number_format((int) ($user['balance'] ?? 0), 0, ',', '.');

    $text = "─── <b>DASHBOARD {$role} ({$brand})</b> ───\n\n"
        . "👤 User: <b>{$uname}</b>\n"
        . "💳 Saldo: <b>Rp {$balance}</b>\n"
        . '────────────────────';

    $kb = [
        [
            ['text' => '🎟 Beli Voucher', 'callback_data' => 'menu_vch'],
            ['text' => '💰 Isi Saldo', 'callback_data' => 'menu_tp'],
        ],
    ];

    if (botIsAdmin($user, $chatId, $cfg)) {
        $kb[] = [
            ['text' => '🌐 PPPoE', 'callback_data' => 'pop_pppoe'],
            ['text' => '📍 Static', 'callback_data' => 'pop_static'],
            ['text' => '🚫 Isolir', 'callback_data' => 'pop_isolir'],
        ];
        $kb[] = [
            ['text' => '📡 ACS Devices', 'callback_data' => 'acs_all'],
            ['text' => '🛰 STARLINK', 'callback_data' => 'pop_starlink'],
        ];
        $kb[] = [
            ['text' => '🔥 HSP', 'callback_data' => 'pop_hsp'],
            ['text' => '📊 RES', 'callback_data' => 'pop_res'],
        ];
        $kb[] = [
            ['text' => '🏠 Voucher Rumahan', 'callback_data' => 'menu_member'],
        ];
    }

    return [$text, $kb];
}

/* ==========================================================================
 * PROSES 1 UPDATE TELEGRAM (DIPANGGIL OLEH WEBHOOK DAN LONG-POLLING)
 * ========================================================================== */

function botProcessUpdate(array $upd, PDO $pdo, array $cfg): void
{
    $brand = (string) ($cfg['brand'] ?? 'KWHotspot');

    /* -------------------- 1. MESSAGE -------------------- */
    if (isset($upd['message']) && is_array($upd['message'])) {
        $msg      = $upd['message'];
        $chatId   = (string) ($msg['chat']['id'] ?? '');
        $text     = trim((string) ($msg['text'] ?? ''));
        $fromUser = (string) ($msg['from']['username'] ?? $msg['from']['first_name'] ?? '');

        if ($chatId === '') {
            return;
        }

        $user = botGetUserByChatId($pdo, $chatId);

        if ($text === '/id') {
            botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "🆔 Chat ID Anda: <code>" . botEsc($chatId) . '</code>',
                'parse_mode' => 'HTML',
            ], $cfg);
            return;
        }

        if ($text === '/start' || $text === '/menu' || $text === '/help') {
            [$textMsg, $kb] = botGetMainMenu($pdo, $chatId, $cfg);
            botRequest('sendMessage', [
                'chat_id'      => $chatId,
                'text'         => $textMsg,
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            return;
        }

        // Link akun otomatis bila user belum tertaut dan mengirim username web
        if (!$user && $text !== '' && !str_starts_with($text, '/')) {
            $st = $pdo->prepare('SELECT id, username, chat_id FROM users WHERE LOWER(username) = LOWER(:u) AND is_active = 1 LIMIT 1');
            $st->execute([':u' => $text]);
            $found = $st->fetch(PDO::FETCH_ASSOC);

            if (!$found) {
                botRequest('sendMessage', [
                    'chat_id'    => $chatId,
                    'text'       => '❌ Akun <b>' . botEsc($text) . '</b> tidak ditemukan di database Web.',
                    'parse_mode' => 'HTML',
                ], $cfg);
                return;
            }

            if (trim((string) ($found['chat_id'] ?? '')) !== '') {
                botRequest('sendMessage', [
                    'chat_id'    => $chatId,
                    'text'       => '⚠️ Akun <b>' . botEsc((string) $found['username']) . '</b> sudah tertaut dengan Telegram lain.',
                    'parse_mode' => 'HTML',
                ], $cfg);
                return;
            }

            $tgHandle = $fromUser !== '' ? ('@' . ltrim($fromUser, '@')) : '';
            $updSt    = $pdo->prepare('UPDATE users SET chat_id = :cid, telegram = :tg WHERE id = :id');
            $updSt->execute([
                ':cid' => $chatId,
                ':tg'  => $tgHandle,
                ':id'  => (int) $found['id'],
            ]);

            botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "✅ <b>Link Akun Berhasil!</b>\nSelamat datang <b>" . botEsc((string) $found['username']) . '</b>.',
                'parse_mode' => 'HTML',
            ], $cfg);

            [$textMsg, $kb] = botGetMainMenu($pdo, $chatId, $cfg);
            botRequest('sendMessage', [
                'chat_id'      => $chatId,
                'text'         => $textMsg,
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
            ], $cfg);
        }
        return;
    }

    /* -------------------- 2. CALLBACK QUERY -------------------- */
    if (!isset($upd['callback_query']) || !is_array($upd['callback_query'])) {
        return;
    }

    $cb      = $upd['callback_query'];
    $data    = (string) ($cb['data'] ?? '');
    $chatId  = (string) ($cb['message']['chat']['id'] ?? $cb['from']['id'] ?? '');
    $msgId   = (int) ($cb['message']['message_id'] ?? 0);
    $cbId    = (string) ($cb['id'] ?? '');
    $user    = botGetUserByChatId($pdo, $chatId);
    $isAdmin = botIsAdmin($user, $chatId, $cfg);

    // 1. REGISTRASI
    if ($data === 'reg_user') {
        botRequest('editMessageText', [
            'chat_id'    => $chatId,
            'message_id' => $msgId,
            'text'       => "🔍 <b>" . botEsc($brand) . "</b>\n\nSilakan ketikkan <b>USERNAME</b> akun Web Anda:",
            'parse_mode' => 'HTML',
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 2. KEMBALI KE MENU UTAMA
    if ($data === 'back_main') {
        [$text, $kb] = botGetMainMenu($pdo, $chatId, $cfg);
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $text,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 3. STARLINK TELEMETRY (ADMIN)
    if ($data === 'pop_starlink' && $isAdmin) {
        $res = botGetStarlinkStatus($cfg);
        $kb  = [[
            ['text' => '🔄 Refresh', 'callback_data' => 'pop_starlink'],
            ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
        ]];
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $res,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 4. ACC / TOLAK TOPUP (ADMIN, SQLITE ATOMIC)
    if ((str_starts_with($data, 'acc_tp_') || str_starts_with($data, 'acc_web_')) && $isAdmin) {
        $isWeb    = str_starts_with($data, 'acc_web_');
        $rest     = substr($data, $isWeb ? 8 : 7); // "{target}_{amount}"
        $lastPos  = strrpos($rest, '_');
        $targetId = $lastPos !== false ? substr($rest, 0, $lastPos) : '';
        $amount   = $lastPos !== false ? (int) substr($rest, $lastPos + 1) : 0;

        if ($targetId === '' || $amount <= 0) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Format topup tidak valid.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            $pdo->beginTransaction();
            if ($isWeb) {
                $st = $pdo->prepare('SELECT id, username, chat_id, balance FROM users WHERE LOWER(username) = LOWER(:t) LIMIT 1');
            } else {
                $st = $pdo->prepare('SELECT id, username, chat_id, balance FROM users WHERE chat_id = :t LIMIT 1');
            }
            $st->execute([':t' => $targetId]);
            $targetUser = $st->fetch(PDO::FETCH_ASSOC);

            if (!$targetUser) {
                $pdo->rollBack();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Akun seller tidak ditemukan di database.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $uid        = (int) $targetUser['id'];
            $realName   = (string) $targetUser['username'];
            $saldoAkhir = (int) ($targetUser['balance'] ?? 0) + $amount;

            $updBal = $pdo->prepare('UPDATE users SET balance = :b WHERE id = :id');
            $updBal->execute([':b' => $saldoAkhir, ':id' => $uid]);

            $insLog = $pdo->prepare(
                'INSERT INTO topup_logs (user_id, seller_name, amount, balance_after, message, is_read, created_at)
                 VALUES (:uid, :sn, :amt, :after, :msg, 0, :dt)'
            );
            $insLog->execute([
                ':uid'   => $uid,
                ':sn'    => $realName,
                ':amt'   => $amount,
                ':after' => $saldoAkhir,
                ':msg'   => 'Topup ACC via Telegram Bot',
                ':dt'    => date('Y-m-d H:i:s'),
            ]);
            $pdo->commit();

            if (function_exists('agendaSyncDepositBySeller')) {
                agendaSyncDepositBySeller($realName, $amount, 'selesai', 'Telegram Bot');
            }

            $targetChatId = trim((string) ($targetUser['chat_id'] ?? ''));
            if ($targetChatId !== '') {
                botRequest('sendMessage', [
                    'chat_id'    => $targetChatId,
                    'text'       => "💰 <b>TOPUP BERHASIL!</b>\n"
                        . 'Saldo ditambahkan: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                        . 'Saldo sekarang: <b>Rp ' . number_format($saldoAkhir, 0, ',', '.') . '</b>',
                    'parse_mode' => 'HTML',
                ], $cfg);
            }

            botRequest('editMessageText', [
                'chat_id'    => $chatId,
                'message_id' => $msgId,
                'text'       => '✅ Topup <b>' . botEsc($realName) . '</b> sebesar <b>Rp ' . number_format($amount, 0, ',', '.') . "</b> berhasil!\nSaldo akhir: Rp " . number_format($saldoAkhir, 0, ',', '.'),
                'parse_mode' => 'HTML',
            ], $cfg);
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Topup disetujui.'], $cfg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[bot] acc topup error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Gagal memproses topup di database.',
                'show_alert'        => true,
            ], $cfg);
        }
        return;
    }

    if ((str_starts_with($data, 'rej_tp_') || str_starts_with($data, 'rej_web_')) && $isAdmin) {
        $isWeb    = str_starts_with($data, 'rej_web_');
        $targetId = substr($data, $isWeb ? 8 : 7);

        if ($isWeb) {
            $st = $pdo->prepare('SELECT username, chat_id FROM users WHERE LOWER(username) = LOWER(:t) LIMIT 1');
        } else {
            $st = $pdo->prepare('SELECT username, chat_id FROM users WHERE chat_id = :t LIMIT 1');
        }
        $st->execute([':t' => $targetId]);
        $tUser = $st->fetch(PDO::FETCH_ASSOC);

        if (function_exists('agendaSyncDepositBySeller')) {
            agendaSyncDepositBySeller((string) ($tUser['username'] ?? $targetId), 0, 'batal', 'Telegram Bot');
        }

        if ($tUser && !empty($tUser['chat_id'])) {
            botRequest('sendMessage', [
                'chat_id'    => (string) $tUser['chat_id'],
                'text'       => '❌ <b>Permintaan topup Anda ditolak oleh admin.</b> Silakan hubungi admin jika ada kesalahan.',
                'parse_mode' => 'HTML',
            ], $cfg);
        }
        botRequest('editMessageText', [
            'chat_id'    => $chatId,
            'message_id' => $msgId,
            'text'       => '❌ Permintaan topup <b>' . botEsc((string) ($tUser['username'] ?? $targetId)) . '</b> telah ditolak.',
            'parse_mode' => 'HTML',
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Permintaan ditolak.'], $cfg);
        return;
    }

    // 5. MONITORING MIKROTIK (ADMIN)
    if (str_starts_with($data, 'pop_') && $isAdmin) {
        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $res = 'Nihil.';
        try {
            if ($data === 'pop_pppoe') {
                $all     = $API->comm('/ppp/secret/print') ?: [];
                $active  = $API->comm('/ppp/active/print') ?: [];
                $act     = array_column($active, 'name');
                $off     = 0;
                $listOff = '';
                foreach ($all as $s) {
                    $sName = (string) ($s['name'] ?? '');
                    if ($sName !== '' && !in_array($sName, $act, true)) {
                        $off++;
                        if ($off <= 8) {
                            $listOff .= '• ' . $sName . "\n";
                        }
                    }
                }
                $res = "PPPoE Status\nON: " . count($act) . " | OFF: {$off}\n\nOFFLINE:\n" . ($listOff ?: '-');
            } elseif ($data === 'pop_static') {
                $nw  = $API->comm('/tool/netwatch/print', ['?status' => 'down']) ?: [];
                $res = empty($nw) ? '✅ Semua Static UP' : "❌ Down:\n";
                foreach (array_slice($nw, 0, 10) as $n) {
                    $res .= '• ' . ($n['comment'] ?? $n['host'] ?? '-') . "\n";
                }
            } elseif ($data === 'pop_isolir') {
                $sc      = $API->comm('/ppp/secret/print') ?: [];
                $isoList = [];
                foreach ($sc as $s) {
                    $comment = (string) ($s['comment'] ?? '');
                    if (str_contains($comment, '!')) {
                        $stLabel   = stripos($comment, 'isolir') !== false ? 'isolir' : 'blocked';
                        $isoList[] = '• ' . ($s['name'] ?? '-') . " ({$stLabel})";
                    }
                }
                $fw = $API->comm('/ip/firewall/address-list/print', ['?list' => $cfg['isolation_list']]) ?: [];
                foreach ($fw as $f) {
                    $label     = trim((string) ($f['comment'] ?? '')) ?: (string) ($f['address'] ?? '-');
                    $isoList[] = '• ' . $label . ' (FW)';
                }
                $res = empty($isoList)
                    ? '✅ Tidak ada user terisolir.'
                    : "🚫 ISOLIR LIST (" . count($isoList) . "):\n" . implode("\n", array_slice($isoList, 0, 10));
            } elseif ($data === 'pop_res') {
                $resource = $API->comm('/system/resource/print') ?: [];
                $r        = $resource[0] ?? [];
                $res      = "📊 SYSTEM RESOURCE\n"
                    . 'CPU: ' . ($r['cpu-load'] ?? '-') . '% | Up: ' . ($r['uptime'] ?? '-') . "\n"
                    . 'Model: ' . ($r['board-name'] ?? '-');
            } elseif ($data === 'pop_hsp') {
                $active = $API->comm('/ip/hotspot/active/print') ?: [];
                $res    = '🔥 Hotspot Aktif: ' . count($active) . ' User';
            }
        } finally {
            $API->disconnect();
        }

        // Telegram answerCallbackQuery alert max 200 karakter
        if (mb_strlen($res) > 195) {
            $res = mb_substr($res, 0, 192) . '...';
        }
        botRequest('answerCallbackQuery', [
            'callback_query_id' => $cbId,
            'text'              => strip_tags($res),
            'show_alert'        => true,
        ], $cfg);
        return;
    }

    // 6. ACS MONITORING (ADMIN)
    if ($data === 'acs_all' && $isAdmin) {
        $acsUrl = trim((string) ($cfg['acs_url'] ?? ''));
        if ($acsUrl === '') {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ URL ACS belum dikonfigurasi di Settings.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $endpoint = rtrim($acsUrl, '/');
        if (!str_ends_with($endpoint, '/devices')) {
            $endpoint .= '/devices/';
        }
        $proj = '_productClass,VirtualParameters.get_active_ip,VirtualParameters.rx_power,InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID,_lastInform';

        $ch = curl_init($endpoint . '?projection=' . urlencode($proj));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ]);
        $acsResponse = curl_exec($ch);
        curl_close($ch);

        $resACS = is_string($acsResponse) ? json_decode($acsResponse, true) : null;
        if (!is_array($resACS) || empty($resACS)) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Data ACS tidak ditemukan / server ACS offline.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $m   = "📡 <b>DATA PERANGKAT ACS (" . count($resACS) . ")</b>\n\n";
        $now = time();
        foreach ($resACS as $d) {
            $ssid   = $d['InternetGatewayDevice']['LANDevice'][1]['WLANConfiguration'][1]['SSID']['_value'] ?? '-';
            $lastIn = isset($d['_lastInform']) ? strtotime((string) $d['_lastInform']) : 0;
            $status = ($now - $lastIn < 300) ? '🟢 Online' : '🔴 Offline';

            $deviceId = botEsc((string) ($d['_id'] ?? '-'));
            $ip       = botEsc((string) ($d['VirtualParameters']['get_active_ip']['_value'] ?? '-'));
            $ssidEsc  = botEsc((string) $ssid);
            $rx       = botEsc((string) ($d['VirtualParameters']['rx_power']['_value'] ?? '-'));

            $m .= "<b>SN:</b> <code>{$deviceId}</code>\n"
                . "<b>IP:</b> {$ip}\n"
                . "<b>SSID:</b> {$ssidEsc} | <b>RX:</b> {$rx}\n"
                . "<b>Status:</b> {$status}\n---\n";
            if (strlen($m) > 3600) {
                $m .= '<i>...dan perangkat lainnya</i>';
                break;
            }
        }

        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $m,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [[
                    ['text' => '🔄 Refresh', 'callback_data' => 'acs_all'],
                    ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 7. MENU BELI VOUCHER (DARI SQLITE profiles WHERE type='hotspot')
    if ($data === 'menu_vch') {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut. Kirim /start terlebih dahulu.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $rates = botGetHotspotPackages($pdo);
        $kb    = [];
        $row   = [];

        foreach ($rates as $r) {
            $priceLbl = number_format($r['cost'], 0, ',', '.');
            $row[]    = [
                'text'          => '🎟 ' . $r['name'],
                'callback_data' => 'vchbuat_' . $r['id'],
            ];
            if (count($row) === 2) {
                $kb[] = $row;
                $row  = [];
            }
        }
        if (!empty($row)) {
            $kb[] = $row;
        }
        $kb[] = [['text' => '🔙 Kembali', 'callback_data' => 'back_main']];

        $balFmt = number_format((int) ($user['balance'] ?? 0), 0, ',', '.');
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => "📋 <b>PILIH PAKET VOUCHER</b>\n💳 Saldo Anda: <b>Rp {$balFmt}</b>",
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 8. BUAT VOUCHER HOTSPOT (SQLITE profiles + ATOMIC BALANCE DEDUCTION)
    if (str_starts_with($data, 'vchbuat_')) {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun tidak terdaftar.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $pkgId = (int) substr($data, 8);
        $sel   = null;
        foreach (botGetHotspotPackages($pdo) as $r) {
            if ($r['id'] === $pkgId || $r['legacy_id'] === $pkgId) {
                $sel = $r;
                break;
            }
        }

        if ($sel === null) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Paket voucher tidak ditemukan di database.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $cost   = (int) $sel['cost'];
        $curBal = (int) ($user['balance'] ?? 0);
        if ($curBal < $cost) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Saldo tidak cukup! Saldo: Rp ' . number_format($curBal, 0, ',', '.') . ', Harga: Rp ' . number_format($cost, 0, ',', '.'),
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            $vc        = botRandomCode((int) $sel['length']);
            $limitByte = botLimitBytesToRouterOs((string) $sel['limit_bytes']);
            $payload   = [
                'name'     => $vc,
                'password' => $vc,
                'profile'  => $sel['profile'],
                'comment'  => 'vc-bot|' . $user['username'] . '|' . $sel['amount'] . '|' . date('Y-m-d H:i'),
            ];
            if ($limitByte !== '0') {
                $payload['limit-bytes-total'] = $limitByte;
            }

            $API->comm('/ip/hotspot/user/add', $payload);
            $API->disconnect();

            // Potong saldo atomik di SQLite
            $pdo->beginTransaction();
            $stDed = $pdo->prepare('UPDATE users SET balance = balance - :c WHERE id = :id AND balance >= :c2');
            $stDed->execute([':c' => $cost, ':id' => (int) $user['id'], ':c2' => $cost]);
            $pdo->commit();

            $sisaBal = max(0, $curBal - $cost);
            $mtDns   = (string) ($cfg['mt_dns'] ?? 'hotspot.local');
            $waText  = "*{$brand}*\nKode: {$vc}\nPaket: {$sel['name']}\nLogin: http://{$mtDns}";
            $dataLbl = $sel['limit_bytes'] !== '' ? ($sel['limit_bytes'] . (ctype_digit($sel['limit_bytes']) ? ' GB' : '')) : 'Unlimited';

            botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "─── <b>VOUCHER " . botEsc($brand) . "</b> ───\n\n"
                    . "=========================\n"
                    . "🎫 Kode : <code>{$vc}</code>\n"
                    . '📦 Paket: <b>' . botEsc($sel['name']) . "</b>\n"
                    . '📊 Data : <b>' . botEsc($dataLbl) . "</b>\n"
                    . '💰 Harga: <b>Rp ' . number_format($sel['amount'], 0, ',', '.') . "</b>\n"
                    . '🌐 Login: <code>http://' . botEsc($mtDns) . "</code>\n"
                    . '💳 Sisa Saldo: <b>Rp ' . number_format($sisaBal, 0, ',', '.') . "</b>\n\n"
                    . "=========================\n"
                    . '<i>Internet Untuk Kebaikan.</i>',
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [[
                        ['text' => '📤 Share WhatsApp', 'url' => 'https://wa.me/?text=' . urlencode($waText)],
                    ]],
                ], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Voucher berhasil dibuat!'], $cfg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $API->disconnect();
            error_log('[bot] vchbuat error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Gagal membuat voucher.',
                'show_alert'        => true,
            ], $cfg);
        }
        return;
    }

    // 9. MENU TOPUP SALDO
    if ($data === 'menu_tp') {
        $btn = [
            [
                ['text' => '💰 Rp 50.000', 'callback_data' => 'req_50000'],
                ['text' => '💰 Rp 100.000', 'callback_data' => 'req_100000'],
            ],
            [
                ['text' => '💰 Rp 200.000', 'callback_data' => 'req_200000'],
                ['text' => '💰 Rp 500.000', 'callback_data' => 'req_500000'],
            ],
            [
                ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
            ],
        ];
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => '💳 <b>Pilih Nominal Topup Saldo:</b>',
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $btn], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    if (str_starts_with($data, 'req_')) {
        $nom      = (int) substr($data, 4);
        $adminCid = trim((string) ($cfg['admin_chat_id'] ?? ''));
        if ($nom <= 0 || $adminCid === '') {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Chat ID Admin belum diatur di Settings.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $sellerLabel = $user ? (string) $user['username'] : ('ID:' . $chatId);
        $ticketNo    = '';
        if ($user && function_exists('agendaCreateTicket')) {
            try {
                $dep = agendaCreateTicket([
                    'type'           => 'deposit',
                    'customer_name'  => (string) $user['username'],
                    'phone'          => (string) ($user['phone'] ?? ''),
                    'address'        => 'Telegram Chat ID: ' . $chatId,
                    'package_name'   => 'Deposit Saldo Seller',
                    'package_amount' => $nom,
                    'description'    => 'Permintaan deposit via Telegram Bot',
                    'schedule_date'  => date('Y-m-d'),
                    'source'         => 'telegram_bot',
                ]);
                $ticketNo = (string) ($dep['ticket_no'] ?? '');
            } catch (Throwable $e) {
                error_log('[bot] req deposit agenda error: ' . $e->getMessage());
            }
        }
        botRequest('sendMessage', [
            'chat_id'    => $adminCid,
            'text'       => "💰 <b>REQ TOPUP (TELEGRAM)</b>\n"
                . ($ticketNo !== '' ? '🎫 Tiket: <code>' . botEsc($ticketNo) . "</code>\n" : '')
                . '👤 Seller: <b>' . botEsc($sellerLabel) . "</b> (<code>" . botEsc($chatId) . "</code>)\n"
                . '💵 Nominal: <b>Rp ' . number_format($nom, 0, ',', '.') . "</b>\n"
                . '🕒 Waktu: <code>' . date('Y-m-d H:i:s') . '</code>',
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [[
                    ['text' => '✅ Terima', 'callback_data' => "acc_tp_{$chatId}_{$nom}"],
                    ['text' => '❌ Tolak', 'callback_data' => "rej_tp_{$chatId}"],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', [
            'callback_query_id' => $cbId,
            'text'              => '✅ Permintaan topup Rp ' . number_format($nom, 0, ',', '.') . ' terkirim ke admin!',
            'show_alert'        => true,
        ], $cfg);
        return;
    }

    // 10. VOUCHER RUMAHAN / MEMBER (KHUSUS ADMIN)
    if ($data === 'menu_member') {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Menu ini khusus admin.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            $allProfiles   = $API->comm('/ip/hotspot/user/profile/print');
            $memberProfile = null;
            if (is_array($allProfiles)) {
                foreach ($allProfiles as $profileRow) {
                    $pName = $profileRow['name'] ?? '';
                    if (is_string($pName) && strcasecmp(trim($pName), 'MEMBER') === 0) {
                        $memberProfile = $pName;
                        break;
                    }
                }
            }

            if ($memberProfile === null) {
                $API->disconnect();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Profile "MEMBER" tidak ditemukan di MikroTik.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $vc      = botRandomCode(6);
            $comment = 'mb-bot|' . ($user['username'] ?? 'admin') . '|' . date('Y-m-d H:i');

            $API->comm('/ip/hotspot/user/add', [
                'name'     => $vc,
                'password' => $vc,
                'profile'  => $memberProfile,
                'comment'  => $comment,
            ]);

            $check         = $API->comm('/ip/hotspot/user/print', ['?name' => $vc]);
            $voucherExists = false;
            if (is_array($check)) {
                foreach ($check as $row) {
                    if (is_array($row) && (string) ($row['name'] ?? '') === $vc) {
                        $voucherExists = true;
                        break;
                    }
                }
            }
            $API->disconnect();

            if (!$voucherExists) {
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Voucher tidak ditemukan di MikroTik setelah dibuat.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $mtDns  = (string) ($cfg['mt_dns'] ?? 'hotspot.local');
            $waText = "*{$brand}*\nKode: {$vc}\nPaket: Member\nLogin: http://{$mtDns}";
            $tgRes  = botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "─── <b>KODE MEMBER</b> ───\n\n"
                    . "=========================\n"
                    . "🎫 Kode : <code>{$vc}</code>\n"
                    . "📦 Paket: <b>Member</b>\n"
                    . '🌐 Login: <code>http://' . botEsc($mtDns) . "</code>\n"
                    . "<b>Dapat digunakan di semua jaringan " . botEsc($brand) . ".</b>\n\n"
                    . "=========================\n"
                    . '<i>Internet Untuk Kebaikan.</i>',
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [[
                        ['text' => '📤 Share WhatsApp', 'url' => 'https://wa.me/?text=' . urlencode($waText)],
                    ]],
                ], JSON_UNESCAPED_UNICODE),
            ], $cfg);

            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => !empty($tgRes['ok']) ? '✅ Voucher Member berhasil dibuat.' : "✅ Voucher dibuat: {$vc}.",
                'show_alert'        => empty($tgRes['ok']),
            ], $cfg);
        } catch (Throwable $e) {
            $API->disconnect();
            error_log('[bot] menu_member error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Terjadi kesalahan saat membuat voucher.',
                'show_alert'        => true,
            ], $cfg);
        }
    }
}
