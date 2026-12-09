<?php
declare(strict_types=1);

/**
 * ============================================================================
 *  ADMIN HELPER v3.0  —  PDO-first, drop-in untuk admin.php
 * ----------------------------------------------------------------------------
 *  Sumber kebenaran skema seller: TABEL `users` + filter role='seller'.
 *  (bukan tabel `seller` terpisah) — samakan dengan list_sellers()/get_seller().
 *
 *  Dipanggil dengan atau tanpa $pdo:
 *      db_find($pdo,$table,$idCol,$id) | db_find($table,$id)
 *      delete_row($pdo,$table,$id)     | update_row($pdo,$t,$idCol,$id,$data)
 *      setting_get($pdo,$k,$def)       | setting_get($k,$def)
 *      ensure_schema($pdo)             | ensure_schema()
 *
 *  Perubahan utama dari v2.1:
 *   - SELLER_* menunjuk users; list_sellers/get_seller/seller_* tersedia DI SINI
 *     sehingga admin.php & view tidak perlu file lain.
 *   - MIN_PASSWORD_LEN didefinisikan (v2.1 define lewat if() -> tetap aman,
 *     tapi nilainya 6 sementara form bilang 8; kini konsisten).
 *   - PROTECTED_COLS memuat 'role': form generik tak bisa escalate privilege.
 *   - csrf_* + session_ensure + flash + url + h : satu paket view/HTTP.
 *   - app_settings identifier SELALU dikutip ("key"/"value").
 *   - insert_row/update_row: pk autoincrement dideteksi, bukan hardcode 'id'.
 *   - telegram_settings_save: boolean bisa DIMATIKAN (hidden sentinel).
 *   - db_render_table: link hapus jadi POST+CSRF, pk null ditangani.
 *   - render(): $view divalidasi whitelist direktori, extract() dibatasi.
 *   - fetch_rows(): ORDER BY pk ASC|DESC eksplisit, LIMIT via bind.
 * ============================================================================
 */

if (defined('ADMIN_HELPER_LOADED')) {
    return;
}
define('ADMIN_HELPER_LOADED', true);
require_once __DIR__ . '/route_guard.php';
require_once __DIR__ . '/routes.php';
define('ADMIN_HELPER_VERSION', '3.0');

/* ================================================================ BOOTSTRAP = */

$GLOBALS['__AH_TRIED'] = [];

foreach ([
    __DIR__ . '/../../db/db.php',
    __DIR__ . '/../db/db.php',
    __DIR__ . '/db.php',
    dirname(__DIR__) . '/db/db.php',
] as $__boot) {
    $GLOBALS['__AH_TRIED'][] = $__boot;
    if (is_file($__boot)) {
        require_once $__boot;
        break;
    }
}
unset($__boot);

/** PDO global (lazy). Tidak mendeklarasikan ulang db() milik bootstrap. */
function ah_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (function_exists('db')) {
        try {
            $cand = db();
            if ($cand instanceof PDO) {
                return $pdo = $cand;
            }
        } catch (Throwable $e) {
            /* lanjut ke percobaan berikutnya */
        }
    }

    foreach (['pdo', 'db', 'conn', 'connection', 'DB', 'koneksi'] as $n) {
        if (isset($GLOBALS[$n]) && $GLOBALS[$n] instanceof PDO) {
            return $pdo = $GLOBALS[$n];
        }
    }

    if (defined('DB_PATH') && is_string(DB_PATH) && DB_PATH !== '') {
        return $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    throw new RuntimeException(
        'Koneksi DB tidak tersedia. Path dicoba: '
        . implode(' | ', (array) ($GLOBALS['__AH_TRIED'] ?? []))
        . '. Pastikan db.php mengisi $pdo global / fungsi db(), atau definisikan DB_PATH.'
    );
}

/** Buang SEMUA elemen bertipe PDO dari argumen, kembalikan PDO-nya. */
function ah_pdo(array &$args): PDO
{
    $pdo = null;
    foreach ($args as $i => $v) {
        if ($v instanceof PDO) {
            $pdo = $v;
            unset($args[$i]);
        }
    }
    $args = array_values($args);
    return $pdo ?? ah_db();
}

/* ============================================================== KONFIGURASI == */

/* --- Seller = baris users dengan role='seller'. Ubah 3 baris ini saja bila pindah tabel. --- */
if (!defined('SELLER_TABLE'))  define('SELLER_TABLE',  'users');
if (!defined('SELLER_ID_COL')) define('SELLER_ID_COL', 'id');
if (!defined('SELLER_VIEW'))   define('SELLER_VIEW',   'users');
if (!defined('SELLER_ROLE'))   define('SELLER_ROLE',   'seller');
if (!defined('SELLER_ROLE_COL')) define('SELLER_ROLE_COL', 'role');

/** Kolom seller yang dibaca/ditulis. Satu daftar untuk SQL, form, dan view. */
if (!defined('SELLER_FIELDS')) {
    define('SELLER_FIELDS', 'id,username,phone,telegram,chat_id,balance,is_active,created_at');
}

if (!defined('GENERIC_TABLES')) {
    define('GENERIC_TABLES', 'app_settings,mikrotik_devices,profiles');
}
if (!defined('PROTECTED_COLS')) {
    // 'role' WAJIB di sini: tanpa itu form generik bisa bikin admin baru.
    define('PROTECTED_COLS', 'id,created_at,updated_at,role');
}
if (!defined('PASSWORD_COLS')) {
    define('PASSWORD_COLS', 'password,new_password,pass,password_hash');
}
if (!defined('MIN_PASSWORD_LEN')) {
    define('MIN_PASSWORD_LEN', 8);          // samakan dengan minlength="8" di form
}
if (!defined('TELEGRAM_SETTING_PREFIX')) {
    define('TELEGRAM_SETTING_PREFIX', 'tg_');
}

const APP_SETTINGS_TABLE = 'app_settings';

if (!defined('SECRET_COLUMN_RE')) {
    define('SECRET_COLUMN_RE', '/token|password|secret|private_key|server_key|api_key/i');
}

/** Nama kolom seller sebagai array. */
function seller_fields(): array
{
    return ah_list('SELLER_FIELDS');
}

/**
 * Normalizer: konstanta boleh array (helper lama) ATAU string CSV (baru).
 * Menghindari "Array to string conversion" & TypeError in_array().
 */
function ah_list(string $name): array
{
    if (!defined($name)) {
        return [];
    }
    $raw = constant($name);
    if (is_array($raw)) {
        return array_values(array_filter(array_map('strval', $raw), fn($x) => $x !== ''));
    }
    return array_values(array_filter(
        array_map('trim', explode(',', (string) $raw)),
        fn($x) => $x !== ''
    ));
}

function ah_generic_tables(): array { return ah_list('GENERIC_TABLES'); }
function ah_protected_cols(): array { return ah_list('PROTECTED_COLS'); }
function ah_password_cols(): array  { return ah_list('PASSWORD_COLS'); }

/** Fallback hash bila seller_functions.php belum dimuat. */
if (!function_exists('hash_password')) {
    function hash_password(string $plain): string
    {
        return password_hash($plain, PASSWORD_BCRYPT);
    }
}

/** Cegah hashing ganda (form submit ulang membawa nilai hash). */
function maybe_hash_password(string $val): string
{
    if ($val === '') {
        return '';
    }
    $info = password_get_info($val);
    return (($info['algoName'] ?? '') !== '' && ($info['algoName'] ?? 'unknown') !== 'unknown')
        ? $val
        : hash_password($val);
}

/* ==================================================== VALIDASI NAMA TABEL ==== */

/**
 * Satu-satunya pintu nama tabel ke string SQL: regex + verifikasi sqlite_master.
 * SQL injection via ?t= mati di sini.
 */
function ah_ident(string $name): string
{
    static $ok = [];
    if (isset($ok[$name])) {
        return $ok[$name];
    }
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
        throw new InvalidArgumentException("Nama tabel tidak valid: {$name}");
    }
    $st = ah_db()->prepare(
        "SELECT name FROM sqlite_master WHERE type IN ('table','view') AND name = ? LIMIT 1"
    );
    $st->execute([$name]);
    $found = $st->fetchColumn();
    if (!is_string($found) || $found === '') {
        throw new InvalidArgumentException("Tabel tidak ditemukan: {$name}");
    }
    return $ok[$name] = $found;
}

/** Versi lunak (null, tidak melempar). safe_ident($pdo,$name) atau safe_ident($name). */
function safe_ident(...$args): ?string
{
    ah_pdo($args);
    $name = (string) ($args[0] ?? '');
    try {
        return ah_ident($name);
    } catch (Throwable $e) {
        return null;
    }
}

function is_generic_table(string $t): bool
{
    return in_array($t, ah_generic_tables(), true);
}

/** Guard konfigurasi: GENERIC harus subset tabel yang benar-benar ada. */
function assert_config_consistent(bool $strict = false): array
{
    $bad = [];
    foreach (ah_generic_tables() as $t) {
        if (safe_ident($t) === null) {
            $bad[] = $t;
        }
    }
    if ($bad) {
        $msg = 'GENERIC_TABLES memuat tabel yang tidak ada di DB: ' . implode(', ', $bad);
        if ($strict) {
            throw new RuntimeException($msg);
        }
        error_log('[admin_helper] ' . $msg);
    }
    return $bad;
}

/* ======================================================= METADATA TABEL ====== */

/** PRAGMA table_info ber-cache ? ['pk' => ?string, 'columns' => string[], 'auto_pk' => bool] */
function ah_table_info(string $table): array
{
    static $cache = [];
    $table = ah_ident($table);
    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $cols = ah_db()->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC);
    if (!$cols) {
        throw new RuntimeException("Tabel {$table} tidak punya kolom / bukan tabel nyata.");
    }

    $pk = null;
    $autoPk = false;
    $names = [];
    foreach ($cols as $c) {
        $name    = (string) $c['name'];
        $names[] = $name;
        $isPk    = (int) $c['pk'] > 0;
        if ($pk === null && $isPk) {
            $pk     = $name;
            $autoPk = stripos((string) $c['type'], 'INT') !== false;
        }
    }

    return $cache[$table] = ['pk' => $pk, 'columns' => $names, 'auto_pk' => $pk === 'id' ? true : $autoPk];
}

/** db_table_columns($pdo,'users') ATAU db_table_columns('users'). */
function db_table_columns(...$args): ?array
{
    ah_pdo($args);
    $table = (string) ($args[0] ?? '');
    if ($table === '') {
        return null;
    }
    try {
        return ah_table_info($table)['columns'];
    } catch (Throwable $e) {
        return null;
    }
}

/** db_column_type($pdo,$t,$c) ATAU db_column_type($t,$c). */
function db_column_type(...$args): string
{
    ah_pdo($args);
    $table = (string) ($args[0] ?? '');
    $col   = (string) ($args[1] ?? '');
    try {
        $st = ah_db()->prepare("SELECT type FROM pragma_table_info(?) WHERE name = ?");
        $st->execute([$table, $col]);
        return (string) ($st->fetchColumn() ?: 'TEXT');
    } catch (Throwable $e) {
        return 'TEXT';
    }
}

function db_user_tables(...$args): array
{
    ah_pdo($args);
    try {
        $st = ah_db()->query(
            "SELECT name FROM sqlite_master WHERE type='table'
             AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );
        return $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Hitung baris tanpa risiko fatal — dipakai loop dashboard admin.php. */
function table_count(...$args): int
{
    ah_pdo($args);
    $table = (string) ($args[0] ?? '');
    try {
        $t = ah_ident($table);
    } catch (Throwable $e) {
        return 0;
    }
    try {
        return (int) ah_db()->query("SELECT COUNT(*) FROM \"{$t}\"")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ========================================================== CRUD GENERIK ===== */

/** db_find($pdo,$table,$idCol,$id)  |  db_find($table,$id) */
function db_find(...$args): ?array
{
    ah_pdo($args);
    if (!$args) {
        return null;
    }
    $table = ah_ident((string) array_shift($args));

    if (count($args) >= 2) {                 // (idCol, id)
        $idCol = (string) array_shift($args);
        $id    = array_shift($args);
    } else {                                 // (id)
        $idCol = '';
        $id    = array_shift($args);
    }

    if ($id === null || (string) $id === '') {
        return null;
    }

    $info = ah_table_info($table);
    $col  = in_array($idCol, $info['columns'], true) ? $idCol : $info['pk'];
    if ($col === null) {
        throw new RuntimeException("Tabel {$table} tidak punya PRIMARY KEY.");
    }

    $st = ah_db()->prepare("SELECT * FROM \"{$table}\" WHERE \"{$col}\" = ? LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Cari baris lewat kolom tertentu (kolom divalidasi ke table_info). */
function db_find_by(...$args): ?array
{
    ah_pdo($args);
    if (count($args) < 2) {
        return null;
    }
    $table = ah_ident((string) array_shift($args));
    $col   = (string) array_shift($args);
    $value = array_shift($args);

    if ($value === null || !in_array($col, ah_table_info($table)['columns'], true)) {
        return null;
    }

    $st = ah_db()->prepare("SELECT * FROM \"{$table}\" WHERE \"{$col}\" = ? LIMIT 1");
    $st->execute([$value]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * build_payload($pdo,$table,$_POST) — hanya kolom yang ada, kolom terlindungi dibuang,
 * password otomatis di-hash sekali.
 */
function build_payload(...$args): array
{
    ah_pdo($args);
    $table = ah_ident((string) ($args[0] ?? ''));
    $post  = (array) ($args[1] ?? $_POST);

    $protected = array_map('strtolower', ah_protected_cols());
    $password  = array_map('strtolower', ah_password_cols());

    $payload = [];
    foreach (ah_table_info($table)['columns'] as $col) {
        $lc = strtolower($col);
        if (in_array($lc, $protected, true)) continue;
        if (!array_key_exists($col, $post))  continue;

        $val = is_array($post[$col]) ? '' : trim((string) $post[$col]);

        if (in_array($lc, $password, true)) {
            if ($val === '') {
                continue;                     // jangan timpa password lama dengan kosong
            }
            $val = maybe_hash_password($val);
        }
        $payload[$col] = $val;
    }
    return $payload;
}

/** insert_row($pdo,$table,$payload) ? int|string|null (id baru). */
function insert_row(...$args)
{
    ah_pdo($args);
    $table   = ah_ident((string) ($args[0] ?? ''));
    $payload = (array) ($args[1] ?? []);
    $info    = ah_table_info($table);

    $payload = array_intersect_key($payload, array_flip($info['columns']));

    // pk autoincrement: buang kalau kosong/0 (bukan hanya saat namanya 'id').
    if ($info['pk'] !== null && $info['auto_pk']) {
        $pkVal = (string) ($payload[$info['pk']] ?? '');
        if ($pkVal === '' || $pkVal === '0') {
            unset($payload[$info['pk']]);
        }
    }

    if (!$payload) {
        throw new InvalidArgumentException('Tidak ada kolom valid untuk disimpan.');
    }

    $cols  = '"' . implode('","', array_keys($payload)) . '"';
    $marks = implode(',', array_fill(0, count($payload), '?'));

    ah_db()->prepare("INSERT INTO \"{$table}\" ({$cols}) VALUES ({$marks})")
        ->execute(array_values($payload));

    $newId = ah_db()->lastInsertId();
    if ($newId !== '' && $newId !== '0') {
        return (int) $newId;
    }
    return $payload[$info['pk']] ?? null;
}

/**
 * update_row($pdo,$table,$idCol,$id,$payload)  <-- bentuk lama (5 arg)
 * update_row($pdo,$table,$id,$payload)         <-- bentuk ringkas (4 arg)
 */
function update_row(...$args): bool
{
    ah_pdo($args);
    if (count($args) < 3) {
        return false;
    }
    $table = ah_ident((string) array_shift($args));

    $data = (array) array_pop($args);          // payload SELALU di ujung

    if (count($args) >= 2) {                   // tersisa (idCol, id)
        $idCol = (string) array_shift($args);
        $id    = array_shift($args);
    } else {                                   // tersisa (id)
        $idCol = '';
        $id    = array_shift($args);
    }

    if (!$data || $id === null || (string) $id === '') {
        return false;
    }

    $info = ah_table_info($table);
    $col  = in_array($idCol, $info['columns'], true) ? $idCol : $info['pk'];
    if ($col === null) {
        return false;
    }

    $data = array_intersect_key($data, array_flip($info['columns']));
    if ($info['auto_pk'] && isset($data[$info['pk']])) {
        unset($data[$info['pk']]);             // jangan ubah PK
    }
    if (!$data) {
        return false;
    }

    $sets = '"' . implode('","', array_map(fn($k) => $k, array_keys($data))) . '" = ?';
    $sets = implode(',', array_map(fn($k) => "\"{$k}\" = ?", array_keys($data)));

    $st = ah_db()->prepare("UPDATE \"{$table}\" SET {$sets} WHERE \"{$col}\" = ?");
    return $st->execute([...array_values($data), $id]);
}

/**
 * delete_row($pdo,$table,$id)            <-- gaya admin.php
 * delete_row($pdo,$table,$idCol,$id)     <-- idCol diabaikan, PK dipakai
 */
function delete_row(...$args): bool
{
    ah_pdo($args);
    if (!$args) {
        return false;
    }
    $table = ah_ident((string) array_shift($args));
    $id    = array_pop($args);
    if ($id === null || (string) $id === '') {
        return false;
    }

    $pk = ah_table_info($table)['pk'];
    if ($pk === null) {
        throw new RuntimeException("Tabel {$table} tidak punya PRIMARY KEY.");
    }

    return ah_db()->prepare("DELETE FROM \"{$table}\" WHERE \"{$pk}\" = ?")->execute([$id]);
}

/**
 * fetch_rows($pdo,$table,[col=>label],$q,$limit,$order)
 * Tabel tanpa kolom `id` tetap jalan; kolom password tidak di-LIKE.
 */
function fetch_rows(...$args): array
{
    ah_pdo($args);
    if (!$args) {
        return [];
    }
    $table   = ah_ident((string) array_shift($args));
    $columns = (array) ($args[0] ?? []);
    $q       = isset($args[1]) && $args[1] !== null ? (string) $args[1] : null;
    $limit   = (int) ($args[2] ?? 300);
    $order   = strtoupper((string) ($args[3] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

    $info      = ah_table_info($table);
    $passwords = array_map('strtolower', ah_password_cols());

    $requested = array_values(array_filter(
        array_keys($columns),
        fn($c) => in_array($c, $info['columns'], true)
    ));
    $names = $requested ?: $info['columns'];
    if (!$names) {
        return [];
    }

    $sql    = 'SELECT "' . implode('","', $names) . "\" FROM \"{$table}\"";
    $params = [];

    if ($q !== null && $q !== '') {
        $likeable = array_values(array_filter(
            $names,
            fn($c) => !in_array(strtolower($c), $passwords, true)
        ));
        if ($likeable) {
            $sql .= ' WHERE ' . implode(' OR ', array_map(fn($c) => "\"{$c}\" LIKE ?", $likeable));
            $params = array_fill(0, count($likeable), '%' . $q . '%');
        }
    }

    $orderCol = in_array('id', $info['columns'], true) ? 'id' : $info['pk'];
    if ($orderCol !== null) {
        $sql .= " ORDER BY \"{$orderCol}\" {$order}";
    }

    $limit = max(1, min($limit, 5000));
    $sql  .= ' LIMIT ' . $limit;                    // sudah di-clamp integer, aman

    $st = ah_db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ============================================================ SELLER ======== */

/** Daftar seller (role='seller'), opsional pencarian username/phone/telegram. */
function list_sellers(?string $search = null, int $limit = 500): array
{
    $fields = implode(', ', array_map(
        fn($f) => '"' . $f . '"',
        seller_fields()
    ));

    $sql    = "SELECT {$fields} FROM \"" . ah_ident(SELLER_TABLE) . "\"
               WHERE \"" . SELLER_ROLE_COL . "\" = ?";
    $params = [SELLER_ROLE];

    if ($search !== null && $search !== '') {
        $sql .= ' AND ("username" LIKE :s OR "phone" LIKE :s OR "telegram" LIKE :s)';
        $params[':s'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY "username" ASC LIMIT ' . max(1, min($limit, 5000));

    try {
        $st = ah_db()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Skema lama tanpa telegram/chat_id ? fallback ke kolom yang benar-benar ada.
        return seller_rows_safe($search, $limit);
    }
}

/** Fallback: pakai hanya kolom yang tersedia di tabel. */
function seller_rows_safe(?string $search, int $limit): array
{
    $have = db_table_columns(SELLER_TABLE) ?? [];
    $use  = array_values(array_filter(seller_fields(), fn($f) => in_array($f, $have, true)));
    if (!$use) {
        return [];
    }

    $sql = 'SELECT "' . implode('","', $use) . '" FROM "' . ah_ident(SELLER_TABLE) . '"
            WHERE "' . SELLER_ROLE_COL . '" = ?';
    $params = [SELLER_ROLE];

    $likeCols = array_values(array_intersect(['username', 'phone', 'telegram'], $use));
    if ($search !== null && $search !== '' && $likeCols) {
        $sql .= ' WHERE_alt';                        // placeholder, diganti di bawah
        $sql  = preg_replace('/\sWHERE_alt\s/', ' AND (', $sql);
        $sql .= implode(' OR ', array_map(fn($c) => "\"{$c}\" LIKE :s", $likeCols)) . ')';
        $params[':s'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY "' . (in_array('username', $use, true) ? 'username' : $use[0]) . '"
              LIMIT ' . max(1, min($limit, 5000));

    try {
        $st = ah_db()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[admin_helper] seller_rows_safe: ' . $e->getMessage());
        return [];
    }
}

/** Satu seller by id. Null kalau tidak ada / bukan seller. */
function get_seller(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $fields = implode(', ', array_map(fn($f) => '"' . $f . '"', seller_fields()));
    try {
        $st = ah_db()->prepare(
            "SELECT {$fields} FROM \"" . ah_ident(SELLER_TABLE) . "\"
             WHERE \"" . SELLER_ID_COL . "\" = :id AND \"" . SELLER_ROLE_COL . "\" = :role LIMIT 1"
        );
        $st->execute([':id' => $id, ':role' => SELLER_ROLE]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Username unik? $ignoreId dipakai saat edit. */
function seller_username_taken(string $username, ?int $ignoreId = null): bool
{
    $username = trim($username);
    if ($username === '') {
        return false;
    }
    $sql = 'SELECT 1 FROM "' . ah_ident(SELLER_TABLE) . '"
            WHERE "username" = ? AND "' . SELLER_ROLE_COL . '" = ? LIMIT 1';
    $params = [$username, SELLER_ROLE];
    if ($ignoreId !== null) {
        $sql .= '';                                  // handled below via AND
    }
    try {
        if ($ignoreId !== null) {
            $sql = 'SELECT 1 FROM "' . ah_ident(SELLER_TABLE) . '"
                    WHERE "username" = ? AND "' . SELLER_ROLE_COL . '" = ?
                      AND "' . SELLER_ID_COL . '" <> ? LIMIT 1';
            $params[] = $ignoreId;
        }
        $st = ah_db()->prepare($sql);
        $st->execute($params);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** Saldo ? format Rupiah. Terima int|float|string. */
function format_balance(int|float|string $balance): string
{
    return 'Rp ' . number_format((float) $balance, 0, ',', '.');
}

/**
 * Tambah seller baru. $passwordHash WAJIB sudah bcrypt.
 * @throws InvalidArgumentException username kosong / duplikat / hash tidak valid.
 */
function seller_create(string $username, string $passwordHash, array $extra = []): int
{
    $username = trim($username);
    if ($username === '') {
        throw new InvalidArgumentException('Username tidak boleh kosong.');
    }
    if (strlen($username) > 64) {
        throw new InvalidArgumentException('Username maksimal 64 karakter.');
    }
    if (!preg_match('/^\$2[aby]\$[\w.\/]{50,}$/', $passwordHash)) {
        throw new InvalidArgumentException('Password harus berupa hash bcrypt.');
    }
    if (seller_username_taken($username)) {
        throw new InvalidArgumentException("Username \"{$username}\" sudah dipakai.");
    }

    $have = db_table_columns(SELLER_TABLE) ?? [];
    $data = [
        'username'  => $username,
        'role'      => SELLER_ROLE,
        'is_active' => 1,
        'balance'   => max(0, (int) ($extra['balance'] ?? 0)),
    ];
    foreach (['phone', 'telegram', 'chat_id'] as $k) {
        $data[$k] = trim((string) ($extra[$k] ?? ''));
    }
    // Nama kolom password mengikuti skema (password_hash pada users, password pada profiles).
    $pwCol = in_array('password_hash', $have, true) ? 'password_hash'
           : (in_array('password', $have, true) ? 'password' : null);
    if ($pwCol === null) {
        throw new RuntimeException('Tabel seller tidak punya kolom password.');
    }
    $data[$pwCol] = $passwordHash;

    $data = array_intersect_key($data, array_flip($have));

    $newId = insert_row(SELLER_TABLE, $data);
    if ($newId === null) {
        throw new RuntimeException('Gagal menyimpan seller baru.');
    }
    return (int) $newId;
}

/**
 * Update profil seller. Username & password sengaja TIDAK bisa lewat sini.
 * Reset password ? seller_reset_password().
 */
function seller_update(int $id, array $data): int
{
    $allowed = ['phone', 'telegram', 'chat_id', 'balance', 'is_active'];
    $clean   = [];

    foreach ($allowed as $k) {
        if (array_key_exists($k, $data)) {
            $clean[$k] = $data[$k];
        }
    }
    if (isset($clean['balance'])) {
        $clean['balance'] = max(0, (int) $clean['balance']);
    }
    if (isset($clean['is_active'])) {
        $clean['is_active'] = ((string) $clean['is_active'] === '1') ? 1 : 0;
    }
    if (!$clean) {
        return 0;
    }
    if (get_seller($id) === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }

    $have = db_table_columns(SELLER_TABLE) ?? [];
    $clean = array_intersect_key($clean, array_flip($have));
    if (!$clean) {
        return 0;
    }

    $sets = implode(',', array_map(fn($k) => "\"{$k}\" = ?", array_keys($clean)));
    $st   = ah_db()->prepare(
        "UPDATE \"" . ah_ident(SELLER_TABLE) . "\" SET {$sets}
         WHERE \"" . SELLER_ID_COL . "\" = ? AND \"" . SELLER_ROLE_COL . "\" = ?"
    );
    $st->execute([...array_values($clean), $id, SELLER_ROLE]);

    return $st->rowCount();
}

/** Reset password seller dengan bcrypt baru. */
function seller_reset_password(int $id, string $plain): void
{
    if (strlen($plain) < MIN_PASSWORD_LEN) {
        throw new InvalidArgumentException('Password minimal ' . MIN_PASSWORD_LEN . ' karakter.');
    }
    if (get_seller($id) === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }

    $have = db_table_columns(SELLER_TABLE) ?? [];
    $pwCol = in_array('password_hash', $have, true) ? 'password_hash'
           : (in_array('password', $have, true) ? 'password' : null);
    if ($pwCol === null) {
        throw new RuntimeException('Tabel seller tidak punya kolom password.');
    }

    ah_db()->prepare(
        "UPDATE \"" . ah_ident(SELLER_TABLE) . "\" SET \"{$pwCol}\" = ?
         WHERE \"" . SELLER_ID_COL . "\" = ? AND \"" . SELLER_ROLE_COL . "\" = ?"
    )->execute([password_hash($plain, PASSWORD_BCRYPT), $id, SELLER_ROLE]);
}

/** Toggle is_active seller. Mengembalikan status baru (1/0). */
function seller_toggle(int $id): int
{
    $cur = get_seller($id);
    if ($cur === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }

    $new = ((int) ($cur['is_active'] ?? 0) === 1) ? 0 : 1;

    ah_db()->prepare(
        "UPDATE \"" . ah_ident(SELLER_TABLE) . "\" SET \"is_active\" = ?
         WHERE \"" . SELLER_ID_COL . "\" = ? AND \"" . SELLER_ROLE_COL . "\" = ?"
    )->execute([$new, $id, SELLER_ROLE]);

    return $new;
}

/** Hapus seller permanen (role-only guard + minimal 1 seller tersisa). */
function seller_delete(int $id): void
{
    if (get_seller($id) === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }
    $st = ah_db()->prepare(
        "SELECT COUNT(*) FROM \"" . ah_ident(SELLER_TABLE) . "\"
         WHERE \"" . SELLER_ROLE_COL . "\" = ?"
    );
    $st->execute([SELLER_ROLE]);
    if ((int) $st->fetchColumn() <= 1) {
        throw new RuntimeException('Minimal 1 seller harus tersisa.');
    }

    ah_db()->prepare(
        "DELETE FROM \"" . ah_ident(SELLER_TABLE) . "\"
         WHERE \"" . SELLER_ID_COL . "\" = ? AND \"" . SELLER_ROLE_COL . "\" = ?"
    )->execute([$id, SELLER_ROLE]);
}

/** Jumlah seller aktif (untuk dashboard). */
function seller_active_count(): int
{
    try {
        $st = ah_db()->prepare(
            "SELECT COUNT(*) FROM \"" . ah_ident(SELLER_TABLE) . "\"
             WHERE \"" . SELLER_ROLE_COL . "\" = ? AND \"is_active\" = 1"
        );
        $st->execute([SELLER_ROLE]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ========================================================= APP_SETTINGS ===== */

/** Deteksi skema otomatis: (key,value) atau (skey,sval) + updated_at opsional. */
function app_settings_cols(): array
{
    static $cols = null;
    if ($cols !== null) {
        return $cols;
    }

    $present = [];
    try {
        $present = ah_table_info(APP_SETTINGS_TABLE)['columns'];
    } catch (Throwable $e) {
        $present = [];
    }

    $key = in_array('key', $present, true)   ? 'key'
         : (in_array('skey', $present, true) ? 'skey' : 'key');
    $val = in_array('value', $present, true) ? 'value'
         : (in_array('sval', $present, true) ? 'sval' : 'value');

    return $cols = [
        'key'        => $key,
        'value'      => $val,
        'updated_at' => in_array('updated_at', $present, true) ? 'updated_at' : null,
    ];
}

/** setting_get($pdo,$key,$default) ATAU setting_get($key,$default). */
function setting_get(...$args): string
{
    ah_pdo($args);
    $key     = (string) ($args[0] ?? '');
    $default = (string) ($args[1] ?? '');
    if ($key === '') {
        return $default;
    }

    try {
        $c  = app_settings_cols();
        $st = ah_db()->prepare(sprintf(
            'SELECT "%s" FROM "%s" WHERE "%s" = ? LIMIT 1',
            $c['value'], APP_SETTINGS_TABLE, $c['key']
        ));
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? $default : (string) $v;
    } catch (Throwable $e) {
        return $default;                        // jangan pernah bikin halaman fatal
    }
}

/** setting_set($pdo,$k,$v) ATAU setting_set($k,$v) — upsert atomik. */
function setting_set(...$args): void
{
    ah_pdo($args);
    $key   = (string) ($args[0] ?? '');
    $value = (string) ($args[1] ?? '');
    if ($key === '') {
        return;
    }

    $c     = app_settings_cols();
    $hasTa = $c['updated_at'] !== null;

    $sql = sprintf(
        'INSERT INTO "%s" ("%s", "%s"%s) VALUES (?, ?%s)
         ON CONFLICT("%s") DO UPDATE SET "%s" = excluded."%s"%s',
        APP_SETTINGS_TABLE,
        $c['key'], $c['value'],
        $hasTa ? ', "' . $c['updated_at'] . '"' : '',
        $hasTa ? ", datetime('now', '+7 hours')" : '',
        $c['key'],
        $c['value'], $c['value'],
        $hasTa ? ', "' . $c['updated_at'] . "\" = datetime('now', '+7 hours')" : ''
    );

    ah_db()->prepare($sql)->execute([$key, $value]);
}

function setting_delete(...$args): void
{
    ah_pdo($args);
    $key = (string) ($args[0] ?? '');
    if ($key === '') {
        return;
    }
    $c = app_settings_cols();
    ah_db()->prepare(
        sprintf('DELETE FROM "%s" WHERE "%s" = ?', APP_SETTINGS_TABLE, $c['key'])
    )->execute([$key]);
}

/** Semua setting Telegram sebagai array key => value (prefix dilepas). */
function telegram_settings_get(...$args): array
{
    ah_pdo($args);
    $prefix = (string) ($args[0] ?? TELEGRAM_SETTING_PREFIX);
    $c      = app_settings_cols();

    try {
        $st = ah_db()->prepare(sprintf(
            'SELECT "%s" AS k, "%s" AS v FROM "%s" WHERE "%s" LIKE ?',
            $c['key'], $c['value'], APP_SETTINGS_TABLE, $c['key']
        ));
        $st->execute([$prefix . '%']);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[substr((string) $row['k'], strlen($prefix))] = (string) $row['v'];
    }
    return $out;
}

/**
 * Simpan setting Telegram.
 * Boolean TIDAK lagi "skip kalau tak ada key" — itu membuat checkbox tidak bisa
 * dimatikan. Form wajib mengirim hidden sentinel:  <input type="hidden" name="_has[k]" value="1">
 */
function telegram_settings_save(array $data, ?string $prefix = null): void
{
    $prefix   = $prefix ?? TELEGRAM_SETTING_PREFIX;
    $allowed  = [
        'bot_token', 'enabled', 'admin_chat', 'chat_id', 'extra_chat_ids', 'api_url',
        'notify_payment_paid', 'notify_purchase_new',
        'notify_voucher_used', 'notify_payment_failed',
    ];
    $booleans = [
        'enabled', 'notify_payment_paid', 'notify_purchase_new',
        'notify_voucher_used', 'notify_payment_failed',
    ];
    $has = (array) ($data['_has'] ?? []);

    foreach ($allowed as $k) {
        if (in_array($k, $booleans, true)) {
            if (isset($has[$k]) || array_key_exists($k, $data)) {
                setting_set($prefix . $k, (($data[$k] ?? '') === '1') ? '1' : '0');
            }
            continue;                            // boolean sudah selesai
        }
        if (!array_key_exists($k, $data)) {
            continue;                            // field teks tak dikirim ? jangan timpa
        }
        setting_set($prefix . $k, trim((string) $data[$k]));
    }
}

/* ====================================================== SCHEMA / MIGRASI ==== */

/** ensure_schema($pdo) atau ensure_schema() — idempoten, aman tiap request. */
function ensure_schema(...$args): void
{
    ah_pdo($args);
    $pdo = ah_db();

    /* ---------- users (seller + admin) ---------- */
    $users = ah_ident_safe_exec($pdo, SELLER_TABLE, '
        CREATE TABLE IF NOT EXISTS "%TABLE%" (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            username      TEXT UNIQUE NOT NULL,
            password_hash TEXT NOT NULL,
            role          TEXT NOT NULL DEFAULT \'seller\',
            phone         TEXT,
            telegram      TEXT,
            chat_id       TEXT,
            balance       REAL NOT NULL DEFAULT 0,
            is_active     INTEGER NOT NULL DEFAULT 1,
            created_at    TEXT DEFAULT (datetime(\'now\', \'+7 hours\'))
        )');

    $need = [
        'username'      => 'TEXT',
        'password_hash' => 'TEXT',
        'role'          => "TEXT NOT NULL DEFAULT 'seller'",
        'phone'         => 'TEXT',
        'telegram'      => 'TEXT',
        'chat_id'       => 'TEXT',
        'balance'       => 'REAL NOT NULL DEFAULT 0',
        'is_active'     => 'INTEGER NOT NULL DEFAULT 1',
        'created_at'    => 'TEXT',
    ];
    $cols = db_table_columns($users) ?? [];
    foreach ($need as $col => $def) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec('ALTER TABLE "' . $users . '" ADD COLUMN "' . $col . '" ' . $def);
        }
    }
    // Kompatibilitas skema lama: kolom `password` ? salsekkan ke password_hash sekali.
    if (in_array('password', $cols, true) && !in_array('password_hash', $cols, true)) {
        $pdo->exec('ALTER TABLE "' . $users . '" ADD COLUMN "password_hash" TEXT');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS "idx_' . $users . '_role" ON "' . $users . '"("role")');

    /* ---------- app_settings: pertahankan skema lama (skey/sval) ---------- */
    $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        skey       TEXT UNIQUE NOT NULL,
        sval       TEXT,
        updated_at TEXT)');

    $asCols = db_table_columns('app_settings') ?? [];
    if (!in_array('updated_at', $asCols, true)) {
        $pdo->exec('ALTER TABLE app_settings ADD COLUMN updated_at TEXT');
    }

    // Jamin unique constraint agar ON CONFLICT(...) selalu valid.
    $c = app_settings_cols();
    $idx = $c['key'] === 'skey'
        ? 'CREATE UNIQUE INDEX IF NOT EXISTS idx_app_settings_skey ON app_settings(skey)'
        : 'CREATE UNIQUE INDEX IF NOT EXISTS idx_app_settings_key ON app_settings("key")';
    try {
        $pdo->exec($idx);
    } catch (Throwable $e) {
        error_log('[admin_helper] index app_settings: ' . $e->getMessage());
    }

    /* ---------- tabel generik lain ---------- */
    $pdo->exec("CREATE TABLE IF NOT EXISTS profiles (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        username   TEXT UNIQUE NOT NULL,
        password   TEXT NOT NULL,
        full_name  TEXT,
        role       TEXT DEFAULT 'user',
        created_at TEXT DEFAULT (datetime('now', '+7 hours')))");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mikrotik_devices (
        id       INTEGER PRIMARY KEY AUTOINCREMENT,
        name     TEXT NOT NULL,
        host     TEXT NOT NULL,
        port     INTEGER DEFAULT 8728,
        login    TEXT,
        password TEXT,
        active   INTEGER DEFAULT 1)");

    assert_config_consistent(false);
}

/** Helper create-table dengan placeholder %TABLE% yang sudah divalidasi. */
function ah_ident_safe_exec(PDO $pdo, string $table, string $tpl): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
        $table = 'users';
    }
    $pdo->exec(str_replace('%TABLE%', $table, $tpl));
    // pastikan tabel terlihat oleh cache ident
    safe_ident($table);
    return $table;
}

/* ==================================================== UTILITAS VIEW / HTTP == */

function session_ensure(): void
{
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure'   => !empty($_SERVER['HTTPS']),
            'use_strict_mode' => true,
        ]);
    }
}

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Bangun URL admin.php; nilai null/'' dibuang (untuk reset param). */
function url(array $params = []): string
{
    $base = strtok($_SERVER['REQUEST_URI'] ?? '/admin.php', '?') ?: '/admin.php';
    $q    = array_merge($_GET, $params);
    $q    = array_filter($q, fn($v) => $v !== null && $v !== '');
    return $base . ($q ? '?' . http_build_query($q) : '');
}

function q_str(string $k, string $default = ''): string
{
    $v = $_GET[$k] ?? $default;
    return is_scalar($v) ? trim((string) $v) : $default;
}

function q_int(string $k, int $default = 0): int
{
    $v = $_GET[$k] ?? null;
    return is_scalar($v) && ctype_digit((string) $v) ? (int) $v : $default;
}

function p_str(string $k, array $src = null): string
{
    $src = $src ?? $_POST;
    $v   = $src[$k] ?? '';
    return is_array($v) ? '' : trim((string) $v);
}

function p_int(string $k, int $default = 0, array $src = null): int
{
    $src = $src ?? $_POST;
    $v   = $src[$k] ?? null;
    return is_scalar($v) && preg_match('/^-?\d+$/', (string) $v) ? (int) $v : $default;
}

/** Token CSRF — dulu tidak pernah dibuat sehingga csrf_ok() selalu false. */
function csrf_token(): string
{
    session_ensure();
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf']) || strlen($_SESSION['csrf']) < 32) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** Valid untuk $_POST maupun form-urlencoded body lain. */
function csrf_ok(?array $src = null): bool
{
    session_ensure();
    $src   = $src ?? $_POST;
    $token = (string) ($_SESSION['csrf'] ?? '');
    $sent  = is_scalar($src['csrf'] ?? null) ? (string) $src['csrf'] : '';
    return $token !== '' && hash_equals($token, $sent);
}

/** Guard satu baris untuk aksi destruktif. */
function require_csrf(): void
{
    if (!csrf_ok()) {
        http_response_code(419);
        flash('err', 'Token CSRF tidak valid. Muat ulang halaman lalu coba lagi.');
        redirect(url(['t' => q_str('t')]));
    }
}

function flash(string $kind, string $msg): void
{
    session_ensure();
    $_SESSION['flash'][] = ['kind' => $kind, 'msg' => $msg];
    if (count($_SESSION['flash']) > 10) {
        $_SESSION['flash'] = array_slice($_SESSION['flash'], -10);
    }
}

function take_flashes(): array
{
    session_ensure();
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $to): never
{
    if (!headers_sent()) {
        header('Location: ' . $to);
    }
    exit;
}

/** Peta label kolom seller — dipakai view & db_render_table. */
function seller_labels(): array
{
    return [
        'id'         => 'ID',
        'username'   => 'Username',
        'phone'      => 'Phone',
        'telegram'   => 'Telegram',
        'chat_id'    => 'Chat ID',
        'balance'    => 'Saldo',
        'is_active'  => 'Status',
        'created_at' => 'Dibuat',
    ];
}

/** Render daftar seller jadi HTML (fallback bila views/ tidak dipakai). */
function render_seller_table(?string $search = null): string
{
    $rows   = list_sellers($search);
    $labels = seller_labels();
    $cols   = array_values(array_intersect(seller_fields(), array_keys($labels)));

    $h  = fn($v) => h($v);
    $sv = rawurlencode(SELLER_VIEW);

    $out = '<h3>Seller</h3>'
         . '<form method="get"><input type="hidden" name="t" value="' . $h(SELLER_VIEW) . '">'
         . '<input type="text" name="q" value="' . $h((string) $search) . '" placeholder="Cari username / phone / telegram">'
         . ' <button>Cari</button> <a href="' . $h(url(['t' => SELLER_VIEW, 'add' => '1', 'q' => null])) . '">+ Tambah baru</a></form>';

    $out .= '<table border="1" cellpadding="4"><tr>';
    foreach ($cols as $c) {
        $out .= '<th>' . $h($labels[$c] ?? $c) . '</th>';
    }
    $out .= '<th>aksi</th></tr>';

    if (!$rows) {
        $out .= '<tr><td colspan="' . (count($cols) + 1) . '">Belum ada seller.</td></tr>';
    }

    foreach ($rows as $r) {
        $id     = (int) ($r['id'] ?? 0);
        $active = (int) ($r['is_active'] ?? 0) === 1;
        $out .= '<tr>';
        foreach ($cols as $c) {
            $val = (string) ($r[$c] ?? '');
            if ($c === 'balance') {
                $val = format_balance((float) $val);
            } elseif ($c === 'is_active') {
                $val = $active ? 'aktif' : 'nonaktif';
            } elseif ($c === 'chat_id' && $val !== '') {
                $val = str_repeat('•', 8);
            }
            $out .= '<td>' . $h($val) . '</td>';
        }
        $out .= '<td>'
              . '<a href="?t=' . $sv . '&amp;edit=' . $id . '">edit</a> | '
              . '<a href="?t=' . $sv . '&amp;edit=' . $id . '&amp;pw=1#new_password">reset pw</a>'
              . '<form method="post" style="display:inline">' . csrf_field()
              . '<input type="hidden" name="_form" value="seller_toggle">'
              . '<input type="hidden" name="id" value="' . $id . '">'
              . '<button type="submit" onclick="return confirm(\'Ubah status seller ini?\')">'
              . ($active ? 'nonaktifkan' : 'aktifkan') . '</button></form>'
              . '</td></tr>';
    }

    return $out . '</table>';
}

/** Render tabel generik + sensor kolom rahasia + aksi POST/CSRF. */
function db_render_table(string $table, ?string $q = null, int $limit = 300): string
{
    $table = ah_ident($table);
    $info  = ah_table_info($table);

    $columnMap = array_combine($info['columns'], $info['columns']) ?: [];
    $rows   = fetch_rows($table, $columnMap, $q, $limit);
    $t      = rawurlencode($table);
    $pk     = $info['pk'];
    $masked = 0;

    $html = '<h3>' . h($table) . '</h3><table border="1" cellpadding="4"><tr>';
    foreach ($info['columns'] as $c) {
        $html .= '<th>' . h($c) . '</th>';
    }
    $html .= '<th>aksi</th></tr>';

    if (!$rows) {
        $html .= '<tr><td colspan="' . (count($info['columns']) + 1) . '">Belum ada data.</td></tr>';
    }

    foreach ($rows as $r) {
        $html .= '<tr>';
        foreach ($info['columns'] as $c) {
            $val = (string) ($r[$c] ?? '');
            if ($val !== '' && preg_match(SECRET_COLUMN_RE, $c)) {
                $val    = str_repeat('•', 8);
                $masked++;
            }
            $html .= '<td>' . h($val) . '</td>';
        }

        $html .= '<td>';
        if ($pk !== null && isset($r[$pk]) && (string) $r[$pk] !== '') {
            $id = rawurlencode((string) $r[$pk]);
            $html .= '<a href="?t=' . $t . '&amp;edit=' . $id . '">edit</a>';
            if (is_generic_table($table)) {
                // HAPUS via POST + CSRF, bukan link GET (prefetch/clickjacking).
                $js = htmlspecialchars(json_encode('Hapus baris ini?'), ENT_QUOTES);
                $html .= ' <form method="post" style="display:inline">' . csrf_field()
                       . '<input type="hidden" name="_form" value="generic_delete">'
                       . '<input type="hidden" name="t" value="' . h($table) . '">'
                       . '<input type="hidden" name="id" value="' . h((string) $r[$pk]) . '">'
                       . '<button type="submit" onclick="return confirm(' . $js . ')">hapus</button></form>';
            }
        } else {
            $html .= '&mdash;';
        }
        $html .= '</td></tr>';
    }

    $html .= '</table>';
    if ($masked > 0) {
        $html .= '<p style="color:#888;font-size:12px">'
               . $masked . ' nilai kolom rahasia disensor.</p>';
    }
    return $html;
}

/**
 * Render view + layout. $view dibersihkan, realpath divalidasi dalam ADMIN_VIEW_DIR.
 */
function render(string $view, array $data = []): void
{
    $view = str_replace(['..', "\0"], '', $view);
    $view = preg_replace('#[^A-Za-z0-9_\-/]#', '', $view) ?? '';
    $view = ltrim($view, '/');
    if ($view === '') {
        http_response_code(500);
        exit('Nama view kosong.');
    }

    $base = defined('ADMIN_VIEW_DIR')
        ? rtrim((string) ADMIN_VIEW_DIR, '/\\')
        : __DIR__ . '/../views';
    $baseReal = realpath($base);
    if ($baseReal === false) {
        http_response_code(500);
        exit('Direktori view tidak ada: ' . h($base));
    }

    $viewFile = realpath($baseReal . DIRECTORY_SEPARATOR . $view . '.php');
    if ($viewFile === false || !str_starts_with($viewFile, $baseReal . DIRECTORY_SEPARATOR)) {
        http_response_code(500);
        exit('View tidak ditemukan: ' . h($view));
    }

    extract($data, EXTR_SKIP);

    ob_start();
    include $viewFile;
    $content = ob_get_clean();

    $layout = realpath($baseReal . DIRECTORY_SEPARATOR . 'layout.php');
    if ($layout !== false) {
        include $layout;
    } else {
        echo $content;
    }
}

/* =============================================== FEATURE FLAG (shim JS) ==== */

function feature_flags(bool $refresh = false): array
{
    static $flags = null;
    if ($flags !== null && !$refresh) {
        return $flags;
    }

    $flags = [];
    try {
        $c  = app_settings_cols();
        $st = ah_db()->prepare(sprintf(
            'SELECT "%s" AS k, "%s" AS v FROM "%s" WHERE "%s" LIKE ?',
            $c['key'], $c['value'], APP_SETTINGS_TABLE, $c['key']
        ));
        $st->execute(['feature.%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = substr((string) $row['k'], strlen('feature.'));
            if ($name !== '') {
                $flags[$name] = ((string) $row['v'] === '1');
            }
        }
    } catch (Throwable $e) {
        $flags = [];
    }
    return $flags;
}

function feature_enabled(string $name): bool
{
    return !empty(feature_flags()[$name]);
}

/** Taruh di <head> views/layout.php:  <?= feature_manager_js() ?> */
function feature_manager_js(array $extra = []): string
{
    $flags = array_merge(feature_flags(), $extra);
    $json  = json_encode(
        $flags,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    if ($json === false) {
        $json = '{}';
    }

    return <<<HTML
<script>
(function (w) {
    'use strict';
    var FLAGS = {$json};
    var FM = w.FeatureManager || (w.FeatureManager = {});
    FM._features = Object.assign({}, FLAGS, FM._features || {});
    FM.isFeatureEnabled = function (name) {
        if (name == null || !FM._features) { return false; }
        if (Object.prototype.hasOwnProperty.call(FM._features, name)) {
            return !!FM._features[name];
        }
        var alt = String(name).replace(/^feature\./, '');
        return !!(FM._features[alt] || FLAGS[String(name)] || FLAGS[alt]);
    };
    if (typeof w.isFeatureEnabled !== 'function') {
        w.isFeatureEnabled = function (n) { return w.FeatureManager.isFeatureEnabled(n); };
    }
}(window));
</script>
HTML;
}