<?php
/**
 * ==========================================================================
 * update.php — Sistem Update Otomatis dari GitHub (Diff File, Backup & Rollback)
 * Path       : simple/app/admin/dashboard/update.php (Route: /simple/admin/update)
 * Default    : https://github.com/Pnote79/DOTWiFi.git
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/db.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    if (!empty($_GET['ajax']) || !empty($_POST['ajax'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Akses ditolak.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

if (empty($_SESSION['gh_upd_csrf'])) {
    $_SESSION['gh_upd_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['gh_upd_csrf'];

const GH_DEFAULT_REPO = 'https://github.com/Pnote79/DOTWiFi.git';

$projectRoot = realpath(dirname(__DIR__, 4)) ?: dirname(__DIR__, 4);
$backupBase  = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';

/* ==========================================================================
 * HELPER KONFIGURASI & KEAMANAN FILE
 * ========================================================================== */
function updEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function updJsonOut(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function updSettingsSchema(PDO $pdo): array
{
    $cols = [];
    try {
        foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string) ($c['name'] ?? '')] = true;
        }
    } catch (Throwable) {
        $cols = [];
    }
    if (empty($cols)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (\"key\" TEXT PRIMARY KEY, \"value\" TEXT NOT NULL DEFAULT '', updated_at DATETIME DEFAULT (datetime('now', '+7 hours')))");
        return ['k' => 'key', 'v' => 'value', 'ts' => true];
    }
    return [
        'k'  => isset($cols['key']) ? 'key' : (isset($cols['skey']) ? 'skey' : 'key'),
        'v'  => isset($cols['value']) ? 'value' : (isset($cols['sval']) ? 'sval' : 'value'),
        'ts' => isset($cols['updated_at']),
    ];
}

function updLoadConfig(): array
{
    $cfg = [
        'gh_repo_url'       => GH_DEFAULT_REPO,
        'gh_branch'         => '',
        'gh_token'          => '',
        'gh_last_sha'       => '',
        'gh_last_msg'       => '',
        'gh_last_updated'   => '',
        'gh_last_file_cnt'  => '0',
    ];
    try {
        $pdo = db();
        $sch = updSettingsSchema($pdo);
        $kC  = '"' . $sch['k'] . '"';
        $vC  = '"' . $sch['v'] . '"';
        $rows = $pdo->query("SELECT {$kC} AS k, {$vC} AS v FROM app_settings WHERE {$kC} LIKE 'gh_%'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = (string) ($r['k'] ?? '');
            if (array_key_exists($k, $cfg)) {
                $cfg[$k] = trim((string) ($r['v'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        error_log('updLoadConfig: ' . $e->getMessage());
    }
    if ($cfg['gh_repo_url'] === '') {
        $cfg['gh_repo_url'] = GH_DEFAULT_REPO;
    }
    return $cfg;
}

function updSaveConfig(array $pairs): void
{
    $pdo = db();
    $sch = updSettingsSchema($pdo);
    $kC  = '"' . $sch['k'] . '"';
    $vC  = '"' . $sch['v'] . '"';
    $upd = $pdo->prepare(
        $sch['ts']
            ? "UPDATE app_settings SET {$vC} = :v, updated_at = datetime('now', '+7 hours') WHERE {$kC} = :k"
            : "UPDATE app_settings SET {$vC} = :v WHERE {$kC} = :k"
    );
    $ins = $pdo->prepare(
        $sch['ts']
            ? "INSERT INTO app_settings ({$kC}, {$vC}, updated_at) VALUES (:k, :v, datetime('now', '+7 hours'))"
            : "INSERT INTO app_settings ({$kC}, {$vC}) VALUES (:k, :v)"
    );
    foreach ($pairs as $k => $v) {
        $upd->execute([':k' => (string) $k, ':v' => (string) $v]);
        if ($upd->rowCount() === 0) {
            $ins->execute([':k' => (string) $k, ':v' => (string) $v]);
        }
    }
}

/**
 * Ekstrak owner & repo dari URL GitHub (https://github.com/Pnote79/DOTWiFi.git).
 *
 * @return array{owner:string, repo:string}
 */
function updParseGitHubRepo(string $url): array
{
    $url = trim($url);
    if (preg_match('#github\.com[:/]+([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?/?$#i', $url, $m)) {
        return ['owner' => $m[1], 'repo' => $m[2]];
    }
    if (preg_match('#^([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?$#', $url, $m)) {
        return ['owner' => $m[1], 'repo' => $m[2]];
    }
    throw new InvalidArgumentException('URL repository GitHub tidak valid. Contoh: https://github.com/Pnote79/DOTWiFi.git');
}

/**
 * Normalisasi & validasi path relatif terhadap root proyek (anti path traversal).
 */
function updCleanRelPath(string $rel): ?string
{
    $rel = str_replace('\\', '/', trim($rel));
    $rel = ltrim($rel, '/');
    if ($rel === '' || str_contains($rel, "\0")) {
        return null;
    }
    $parts = explode('/', $rel);
    foreach ($parts as $p) {
        if ($p === '' || $p === '.' || $p === '..') {
            return null;
        }
    }
    return implode('/', $parts);
}

/**
 * Daftar file/folder yang DILINDUNGI agar database, konfigurasi lokal, & backup tidak pernah tertimpa.
 */
function updIsProtectedPath(string $relPath): bool
{
    $low = strtolower($relPath);
    if (
        str_starts_with($low, 'storage/')
        || str_starts_with($low, '.git/')
        || str_starts_with($low, 'backups/')
        || $low === '.env'
        || $low === 'config/local.php'
        || $low === 'storage'
    ) {
        return true;
    }
    if (preg_match('/\.(sqlite|sqlite3|db|db-wal|db-shm|log|bak)$/i', $low)) {
        return true;
    }
    return false;
}

/**
 * Hitung Git Blob SHA-1 lokal (membandingkan raw dan LF-normalized agar CRLF/LF Windows-Linux tidak false positive).
 */
function updLocalMatchesGitSha(string $absPath, string $gitSha): bool
{
    if (!is_file($absPath)) {
        return false;
    }
    $raw = @file_get_contents($absPath);
    if ($raw === false) {
        return false;
    }
    $shaRaw = sha1('blob ' . strlen($raw) . "\0" . $raw);
    if (hash_equals($gitSha, $shaRaw)) {
        return true;
    }
    if (str_contains($raw, "\r\n")) {
        $lf    = str_replace("\r\n", "\n", $raw);
        $shaLf = sha1('blob ' . strlen($lf) . "\0" . $lf);
        if (hash_equals($gitSha, $shaLf)) {
            return true;
        }
    }
    return false;
}

/**
 * HTTP GET ke GitHub API / Raw file menggunakan cURL (fallback stream context).
 *
 * @return array{code:int, body:string, error:string}
 */
function updHttpGet(string $url, string $token = '', bool $isJsonApi = true, int $timeout = 30): array
{
    $headers = [
        'User-Agent: DOiTWiFi-Updater/1.0',
    ];
    if ($isJsonApi) {
        $headers[] = 'Accept: application/vnd.github+json';
        $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
    }
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['code' => 0, 'body' => '', 'error' => $err ?: 'Gagal terhubung ke GitHub.'];
        }
        return ['code' => $code, 'body' => (string) $body, 'error' => ''];
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'header'        => implode("\r\n", $headers) . "\r\n",
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string) $http_response_header[0], $m)) {
        $code = (int) $m[1];
    }
    if ($body === false) {
        return ['code' => 0, 'body' => '', 'error' => 'Tidak dapat membuka koneksi HTTPS ke GitHub (aktifkan ekstensi php-curl atau allow_url_fopen).'];
    }
    return ['code' => $code, 'body' => (string) $body, 'error' => ''];
}

function updGhJson(string $url, string $token = ''): array
{
    $res = updHttpGet($url, $token, true, 25);
    if ($res['code'] === 0) {
        throw new RuntimeException($res['error'] ?: 'Koneksi ke GitHub gagal.');
    }
    $data = json_decode($res['body'], true);
    if ($res['code'] >= 400 || !is_array($data)) {
        $msg = is_array($data) ? (string) ($data['message'] ?? '') : '';
        if ($res['code'] === 404) {
            throw new RuntimeException('Repository atau branch tidak ditemukan di GitHub (404). Jika repository bersifat Private, masukkan GitHub Token (PAT).');
        }
        if ($res['code'] === 403 && str_contains(strtolower($msg), 'rate limit')) {
            throw new RuntimeException('Batas request GitHub API (rate limit) tercapai. Masukkan GitHub Token (PAT) gratis agar limit naik menjadi 5.000/jam.');
        }
        throw new RuntimeException('GitHub API error (' . $res['code'] . '): ' . ($msg !== '' ? $msg : 'Respons tidak valid.'));
    }
    return $data;
}

function updFormatWibIso(string $iso): string
{
    $ts = strtotime($iso);
    return $ts === false ? $iso : date('d M Y H:i', $ts) . ' WIB';
}

function updCheckGitHub(array $cfg, string $projectRoot): array
{
    $parsed = updParseGitHubRepo($cfg['gh_repo_url']);
    $owner  = $parsed['owner'];
    $repo   = $parsed['repo'];
    $token  = (string) ($cfg['gh_token'] ?? '');

    // 1. Metadata repo + default branch
    $repoMeta = updGhJson("https://api.github.com/repos/{$owner}/{$repo}", $token);
    $branch   = trim((string) ($cfg['gh_branch'] ?? ''));
    if ($branch === '') {
        $branch = (string) ($repoMeta['default_branch'] ?? 'main');
    }

    // 2. Commit terbaru & daftar 5 commit terakhir
    $commits = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/commits?sha=" . rawurlencode($branch) . '&per_page=5', $token);
    if (empty($commits) || !isset($commits[0]['sha'])) {
        throw new RuntimeException("Branch \"{$branch}\" belum memiliki commit.");
    }
    $latest    = $commits[0];
    $latestSha = (string) $latest['sha'];
    $treeSha   = (string) ($latest['commit']['tree']['sha'] ?? $latestSha);

    $recentCommits = [];
    foreach ($commits as $c) {
        $recentCommits[] = [
            'sha'     => substr((string) ($c['sha'] ?? ''), 0, 7),
            'message' => trim(strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: ''),
            'author'  => (string) ($c['commit']['author']['name'] ?? ($c['author']['login'] ?? '-')),
            'date'    => updFormatWibIso((string) ($c['commit']['author']['date'] ?? '')),
            'url'     => (string) ($c['html_url'] ?? ''),
        ];
    }

    // 3. Ambil seluruh daftar file & Git Blob SHA-1 dari GitHub Tree API
    $treeRes = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/git/trees/" . rawurlencode($treeSha) . '?recursive=1', $token);
    $tree    = is_array($treeRes['tree'] ?? null) ? $treeRes['tree'] : [];

    $changed   = [];
    $protected = [];
    $sameCount = 0;

    foreach ($tree as $item) {
        if (($item['type'] ?? '') !== 'blob') {
            continue;
        }
        $rel = updCleanRelPath((string) ($item['path'] ?? ''));
        if ($rel === null) {
            continue;
        }
        if (updIsProtectedPath($rel)) {
            $protected[] = $rel;
            continue;
        }
        $gitSha  = (string) ($item['sha'] ?? '');
        $size    = (int) ($item['size'] ?? 0);
        $absPath = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);

        if (!is_file($absPath)) {
            $changed[] = [
                'path'   => $rel,
                'status' => 'new',
                'size'   => $size,
                'sha'    => $gitSha,
            ];
        } elseif (!updLocalMatchesGitSha($absPath, $gitSha)) {
            $changed[] = [
                'path'   => $rel,
                'status' => 'modified',
                'size'   => $size,
                'sha'    => $gitSha,
            ];
        } else {
            $sameCount++;
        }
    }

    usort($changed, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

    return [
        'owner'          => $owner,
        'repo'           => $repo,
        'branch'         => $branch,
        'private'        => !empty($repoMeta['private']),
        'latest_sha'     => $latestSha,
        'latest_short'   => substr($latestSha, 0, 7),
        'latest_msg'     => trim(strtok((string) ($latest['commit']['message'] ?? ''), "\n") ?: ''),
        'latest_author'  => (string) ($latest['commit']['author']['name'] ?? '-'),
        'latest_date'    => updFormatWibIso((string) ($latest['commit']['author']['date'] ?? '')),
        'latest_url'     => (string) ($latest['html_url'] ?? ''),
        'recent_commits' => $recentCommits,
        'changed_files'  => $changed,
        'changed_count'  => count($changed),
        'same_count'     => $sameCount,
        'protected_cnt'  => count($protected),
        'checked_at'     => date('d M Y H:i:s') . ' WIB',
    ];
}

function updListBackups(string $backupBase): array
{
    if (!is_dir($backupBase)) {
        return [];
    }
    $dirs = glob($backupBase . DIRECTORY_SEPARATOR . 'update-*', GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    $out = [];
    foreach (array_slice($dirs, 0, 15) as $d) {
        $id = basename($d);
        $mf = $d . DIRECTORY_SEPARATOR . 'manifest.json';
        $meta = is_file($mf) ? (json_decode((string) @file_get_contents($mf), true) ?: []) : [];
        $out[] = [
            'id'         => $id,
            'created_at' => (string) ($meta['created_at'] ?? $id),
            'target_sha' => substr((string) ($meta['target_sha'] ?? ''), 0, 7),
            'target_msg' => (string) ($meta['target_msg'] ?? ''),
            'backed_cnt' => count((array) ($meta['backed_up'] ?? [])),
            'added_cnt'  => count((array) ($meta['added'] ?? [])),
        ];
    }
    return $out;
}

function updRemoveDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

/* ==========================================================================
 * HANDLER AJAX (CHECK / APPLY / SAVE_CONFIG / ROLLBACK / DELETE_BACKUP)
 * ========================================================================== */
$ajaxAct = trim((string) ($_GET['ajax'] ?? $_POST['ajax'] ?? ''));
if ($ajaxAct !== '') {
    $rawBody = file_get_contents('php://input') ?: '';
    $jsonIn  = json_decode($rawBody, true);
    $in      = is_array($jsonIn) ? array_merge($_POST, $jsonIn) : $_POST;

    $isMutating = in_array($ajaxAct, ['save_config', 'apply', 'rollback', 'delete_backup'], true);
    if ($isMutating) {
        $sentCsrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $in['csrf'] ?? ''));
        if (!hash_equals($csrfToken, $sentCsrf)) {
            updJsonOut(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'], 403);
        }
    }

    try {
        if ($ajaxAct === 'save_config') {
            $repoUrl = trim((string) ($in['gh_repo_url'] ?? GH_DEFAULT_REPO));
            $branch  = trim((string) ($in['gh_branch'] ?? ''));
            $token   = trim((string) ($in['gh_token'] ?? ''));
            $clearTk = !empty($in['clear_token']);

            updParseGitHubRepo($repoUrl); // validasi format URL
            $save = [
                'gh_repo_url' => $repoUrl,
                'gh_branch'   => preg_replace('/[^A-Za-z0-9._\-\/]/', '', $branch) ?? '',
            ];
            if ($clearTk) {
                $save['gh_token'] = '';
            } elseif ($token !== '') {
                $save['gh_token'] = $token;
            }
            updSaveConfig($save);
            updJsonOut(['ok' => true, 'message' => 'Pengaturan repository GitHub berhasil disimpan.']);
        }

        if ($ajaxAct === 'check') {
            $cfg = updLoadConfig();
            $res = updCheckGitHub($cfg, $projectRoot);
            updJsonOut(['ok' => true, 'data' => $res, 'backups' => updListBackups($backupBase)]);
        }

        if ($ajaxAct === 'apply') {
            @set_time_limit(180);
            $cfg   = updLoadConfig();
            $check = updCheckGitHub($cfg, $projectRoot);
            $owner = $check['owner'];
            $repo  = $check['repo'];
            $sha   = $check['latest_sha'];
            $token = (string) ($cfg['gh_token'] ?? '');

            $selectedInput = $in['files'] ?? null;
            $wantedMap     = [];
            if (is_array($selectedInput) && count($selectedInput) > 0) {
                foreach ($selectedInput as $p) {
                    $clean = updCleanRelPath((string) $p);
                    if ($clean !== null && !updIsProtectedPath($clean)) {
                        $wantedMap[$clean] = true;
                    }
                }
            }

            $targets = [];
            foreach ($check['changed_files'] as $cf) {
                $p = (string) $cf['path'];
                if ($wantedMap !== [] && !isset($wantedMap[$p])) {
                    continue;
                }
                if (!updIsProtectedPath($p)) {
                    $targets[$p] = $cf;
                }
            }

            if (empty($targets)) {
                updJsonOut(['ok' => false, 'message' => 'Tidak ada file yang perlu diupdate. Semua file sudah versi terbaru.'], 400);
            }

            // Siapkan folder backup otomatis
            if (!is_dir($backupBase) && !@mkdir($backupBase, 0750, true) && !is_dir($backupBase)) {
                throw new RuntimeException('Gagal membuat direktori backup di storage/backups.');
            }
            $bkId  = 'update-' . date('Ymd-His');
            $bkDir = $backupBase . DIRECTORY_SEPARATOR . $bkId;
            if (!@mkdir($bkDir, 0750, true)) {
                throw new RuntimeException('Gagal membuat folder backup ' . $bkId);
            }

            $fileContents = [];
            $usedZip      = false;

            // Mode 1 (cepat): gunakan ZipArchive jika tersedia dan lebih dari 2 file berubah
            if (class_exists('ZipArchive') && count($targets) > 2) {
                $zipRes = updHttpGet("https://api.github.com/repos/{$owner}/{$repo}/zipball/" . rawurlencode($sha), $token, false, 90);
                if ($zipRes['code'] >= 200 && $zipRes['code'] < 300 && strlen($zipRes['body']) > 100) {
                    $tmpZip = $backupBase . DIRECTORY_SEPARATOR . '_tmp_' . bin2hex(random_bytes(4)) . '.zip';
                    file_put_contents($tmpZip, $zipRes['body']);
                    $zip = new ZipArchive();
                    if ($zip->open($tmpZip) === true) {
                        for ($i = 0; $i < $zip->numFiles; $i++) {
                            $entryName = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                            $slashPos  = strpos($entryName, '/');
                            if ($slashPos === false) {
                                continue;
                            }
                            $rel = updCleanRelPath(substr($entryName, $slashPos + 1));
                            if ($rel !== null && isset($targets[$rel])) {
                                $raw = $zip->getFromIndex($i);
                                if ($raw !== false) {
                                    $fileContents[$rel] = $raw;
                                }
                            }
                        }
                        $zip->close();
                        $usedZip = (count($fileContents) === count($targets));
                    }
                    @unlink($tmpZip);
                }
            }

            // Mode 2 (fallback / sedikit file): unduh langsung per file dari GitHub
            if (!$usedZip) {
                foreach ($targets as $rel => $cf) {
                    if (isset($fileContents[$rel])) {
                        continue;
                    }
                    if ($token !== '') {
                        // Untuk repo private / dengan token, gunakan Git Blob API (base64)
                        $blob = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/git/blobs/" . rawurlencode((string) $cf['sha']), $token);
                        $dec  = base64_decode((string) ($blob['content'] ?? ''), true);
                        if ($dec === false) {
                            throw new RuntimeException('Gagal decode isi file dari GitHub: ' . $rel);
                        }
                        $fileContents[$rel] = $dec;
                    } else {
                        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $rel)));
                        $rawUrl      = "https://raw.githubusercontent.com/{$owner}/{$repo}/" . rawurlencode($sha) . '/' . $encodedPath;
                        $rawRes      = updHttpGet($rawUrl, '', false, 30);
                        if ($rawRes['code'] < 200 || $rawRes['code'] >= 300) {
                            throw new RuntimeException("Gagal mengunduh file {$rel} (HTTP {$rawRes['code']}).");
                        }
                        $fileContents[$rel] = $rawRes['body'];
                    }
                }
            }

            // Backup file lama lalu tulis file baru
            $backedUp = [];
            $added    = [];
            $updated  = [];
            $failed   = [];

            foreach ($targets as $rel => $cf) {
                if (!isset($fileContents[$rel])) {
                    $failed[] = $rel . ' (tidak ditemukan di arsip)';
                    continue;
                }
                $absTarget = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $targetDir = dirname($absTarget);

                if (is_file($absTarget)) {
                    $bkFile = $bkDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    if (!is_dir(dirname($bkFile))) {
                        @mkdir(dirname($bkFile), 0750, true);
                    }
                    @copy($absTarget, $bkFile);
                    $backedUp[] = $rel;
                } else {
                    $added[] = $rel;
                }

                if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
                    $failed[] = $rel . ' (gagal membuat folder)';
                    continue;
                }
                if (@file_put_contents($absTarget, $fileContents[$rel]) === false) {
                    $failed[] = $rel . ' (gagal menulis — cek permission folder)';
                    continue;
                }
                $updated[] = $rel;
            }

            file_put_contents(
                $bkDir . DIRECTORY_SEPARATOR . 'manifest.json',
                (string) json_encode([
                    'id'         => $bkId,
                    'created_at' => date('Y-m-d H:i:s') . ' WIB',
                    'repo'       => $cfg['gh_repo_url'],
                    'branch'     => $check['branch'],
                    'target_sha' => $sha,
                    'target_msg' => $check['latest_msg'],
                    'backed_up'  => $backedUp,
                    'added'      => $added,
                    'updated'    => $updated,
                    'failed'     => $failed,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );

            updSaveConfig([
                'gh_last_sha'      => $sha,
                'gh_last_msg'      => mb_substr($check['latest_msg'], 0, 180),
                'gh_last_updated'  => date('Y-m-d H:i:s') . ' WIB',
                'gh_last_file_cnt' => (string) count($updated),
            ]);

            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            $msg = 'Update selesai! ' . count($updated) . ' file diperbarui (Backup: ' . $bkId . ').';
            if (!empty($failed)) {
                $msg .= ' Gagal: ' . count($failed) . ' file.';
            }

            updJsonOut([
                'ok'        => empty($failed) || !empty($updated),
                'message'   => $msg,
                'backup_id' => $bkId,
                'updated'   => $updated,
                'failed'    => $failed,
                'used_zip'  => $usedZip,
                'backups'   => updListBackups($backupBase),
            ]);
        }

        if ($ajaxAct === 'rollback') {
            $bkId = basename(trim((string) ($in['backup_id'] ?? '')));
            if (!preg_match('/^update-\d{8}-\d{6}$/', $bkId)) {
                throw new InvalidArgumentException('ID backup tidak valid.');
            }
            $bkDir = $backupBase . DIRECTORY_SEPARATOR . $bkId;
            $mf    = $bkDir . DIRECTORY_SEPARATOR . 'manifest.json';
            if (!is_dir($bkDir) || !is_file($mf)) {
                throw new RuntimeException('Folder backup tidak ditemukan.');
            }
            $meta = json_decode((string) file_get_contents($mf), true);
            if (!is_array($meta)) {
                throw new RuntimeException('Manifest backup rusak.');
            }

            $restored = 0;
            foreach ((array) ($meta['backed_up'] ?? []) as $relRaw) {
                $rel = updCleanRelPath((string) $relRaw);
                if ($rel === null || updIsProtectedPath($rel)) {
                    continue;
                }
                $src = $bkDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $dst = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (is_file($src)) {
                    if (!is_dir(dirname($dst))) {
                        @mkdir(dirname($dst), 0755, true);
                    }
                    if (@copy($src, $dst)) {
                        $restored++;
                    }
                }
            }

            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            updJsonOut([
                'ok'      => true,
                'message' => "Rollback berhasil! {$restored} file dikembalikan dari backup {$bkId}.",
                'backups' => updListBackups($backupBase),
            ]);
        }

        if ($ajaxAct === 'delete_backup') {
            $bkId = basename(trim((string) ($in['backup_id'] ?? '')));
            if (!preg_match('/^update-\d{8}-\d{6}$/', $bkId)) {
                throw new InvalidArgumentException('ID backup tidak valid.');
            }
            $bkDir = $backupBase . DIRECTORY_SEPARATOR . $bkId;
            if (is_dir($bkDir)) {
                updRemoveDirRecursive($bkDir);
            }
            updJsonOut([
                'ok'      => true,
                'message' => "Backup {$bkId} dihapus.",
                'backups' => updListBackups($backupBase),
            ]);
        }

        updJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    } catch (Throwable $e) {
        updJsonOut(['ok' => false, 'message' => $e->getMessage()], 400);
    }
}

$cfg       = updLoadConfig();
$backups   = updListBackups($backupBase);
$hasCurl   = function_exists('curl_init');
$hasZip    = class_exists('ZipArchive');
$isWritable = is_writable($projectRoot);

$pageTitle = 'Update dari GitHub';
require_once __DIR__ . '/../../../partials/layout.php';
?>
<style>
.upd-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    box-shadow: 0 8px 22px -14px rgba(15, 23, 42, .14);
}
.upd-file-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 12px;
    border-bottom: 1px solid #f1f5f9;
    font-size: 13px;
}
.upd-file-row:last-child { border-bottom: 0; }
.upd-file-path { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12.5px; color: #0f172a; word-break: break-all; }
.upd-badge-new { background: #dbeafe; color: #1d4ed8; font-size: 10.5px; font-weight: 800; padding: 2px 7px; border-radius: 999px; }
.upd-badge-mod { background: #fef3c7; color: #92400e; font-size: 10.5px; font-weight: 800; padding: 2px 7px; border-radius: 999px; }
.upd-commit-item { padding: 8px 0; border-bottom: 1px dashed #e2e8f0; font-size: 12.5px; }
.upd-commit-item:last-child { border-bottom: 0; }
</style>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap:10px;">
        <div>
            <h4 class="mb-0 font-weight-bold">🔄 Update Sistem dari GitHub</h4>
            <small class="text-muted">Cek perubahan file secara otomatis dari repository GitHub, backup file lama sebelum timpa, dan lindungi database SQLite lokal.</small>
        </div>
        <div class="d-flex flex-wrap" style="gap:8px;">
            <button type="button" class="btn btn-primary font-weight-bold" id="btn-check-gh">🔍 Cek Update Sekarang</button>
        </div>
    </div>

    <!-- INFO LINGKUNGAN & STATUS TERAKHIR -->
    <div class="row mb-3">
        <div class="col-md-4 mb-2">
            <div class="upd-card p-3 h-100">
                <div class="text-muted small font-weight-bold text-uppercase">Repository Aktif</div>
                <div class="font-weight-bold mt-1 text-truncate" title="<?= updEsc($cfg['gh_repo_url']) ?>">
                    <a href="<?= updEsc(preg_replace('/\.git$/i', '', $cfg['gh_repo_url'])) ?>" target="_blank" rel="noopener"><?= updEsc($cfg['gh_repo_url']) ?></a>
                </div>
                <div class="small text-muted mt-1">
                    Branch: <b><?= updEsc($cfg['gh_branch'] !== '' ? $cfg['gh_branch'] : 'Otomatis (Default)') ?></b> ·
                    Token: <b><?= $cfg['gh_token'] !== '' ? '🔐 Terpasang' : 'Publik' ?></b>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-2">
            <div class="upd-card p-3 h-100">
                <div class="text-muted small font-weight-bold text-uppercase">Update Terakhir</div>
                <div class="font-weight-bold mt-1">
                    <?= $cfg['gh_last_updated'] !== '' ? updEsc($cfg['gh_last_updated']) : 'Belum pernah update via panel' ?>
                </div>
                <div class="small text-muted mt-1 text-truncate">
                    <?= $cfg['gh_last_sha'] !== '' ? ('Commit <code>' . updEsc(substr($cfg['gh_last_sha'], 0, 7)) . '</code> · ' . updEsc($cfg['gh_last_msg'])) : 'Klik "Cek Update Sekarang" untuk membandingkan file.' ?>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-2">
            <div class="upd-card p-3 h-100">
                <div class="text-muted small font-weight-bold text-uppercase">Kesiapan Server</div>
                <div class="mt-1 small">
                    <span class="badge badge-<?= $hasCurl ? 'success' : 'warning' ?>">cURL: <?= $hasCurl ? 'OK' : 'Fallback' ?></span>
                    <span class="badge badge-<?= $hasZip ? 'success' : 'info' ?>">ZipArchive: <?= $hasZip ? 'OK (Cepat)' : 'Per-File' ?></span>
                    <span class="badge badge-<?= $isWritable ? 'success' : 'danger' ?>">Folder: <?= $isWritable ? 'Writable' : 'Read-Only!' ?></span>
                </div>
                <div class="small text-muted mt-1">
                    🛡️ Dilindungi: <code>storage/</code>, <code>*.sqlite</code>, <code>.env</code>, <code>config/local.php</code>
                </div>
            </div>
        </div>
    </div>

    <div id="upd-alert" class="alert d-none"></div>

    <div class="row">
        <!-- PANEL HASIL CEK & DAFTAR FILE BERUBAH -->
        <div class="col-lg-8 mb-3">
            <div class="upd-card p-3 mb-3">
                <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:8px;">
                    <div>
                        <h6 class="font-weight-bold mb-0">📦 Perubahan File dari GitHub</h6>
                        <small class="text-muted" id="upd-status-sub">Klik tombol "Cek Update Sekarang" untuk memeriksa perubahan file terbaru.</small>
                    </div>
                    <div class="d-flex align-items-center" style="gap:6px;">
                        <label class="small font-weight-bold mb-0 mr-1 d-none" id="upd-sel-all-wrap" style="cursor:pointer;">
                            <input type="checkbox" id="upd-sel-all" checked> Pilih Semua
                        </label>
                        <button type="button" class="btn btn-sm btn-success font-weight-bold d-none" id="btn-apply-gh">⬇️ Terapkan Update Terpilih</button>
                    </div>
                </div>

                <div id="upd-diff-box" class="border rounded" style="max-height:420px;overflow-y:auto;background:#fcfdff;">
                    <div class="text-center text-muted py-4 small">Belum ada hasil pengecekan.</div>
                </div>
            </div>

            <!-- RIWAYAT BACKUP & ROLLBACK -->
            <div class="upd-card p-3">
                <h6 class="font-weight-bold mb-2">🛡️ Riwayat Backup Otomatis &amp; Rollback</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>ID Backup</th>
                                <th>Waktu (WIB)</th>
                                <th>Commit</th>
                                <th>File</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="upd-backup-tbody"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PANEL PENGATURAN REPO & COMMIT TERBARU -->
        <div class="col-lg-4 mb-3">
            <div class="upd-card p-3 mb-3">
                <h6 class="font-weight-bold mb-2">⚙️ Pengaturan Sumber GitHub</h6>
                <form id="upd-cfg-form">
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-1">URL Repository GitHub</label>
                        <input type="text" class="form-control form-control-sm" id="cfg-repo" name="gh_repo_url" value="<?= updEsc($cfg['gh_repo_url']) ?>" required>
                    </div>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-1">Branch (kosong = otomatis default branch)</label>
                        <input type="text" class="form-control form-control-sm" id="cfg-branch" name="gh_branch" value="<?= updEsc($cfg['gh_branch']) ?>" placeholder="main / master">
                    </div>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-1">GitHub Token / PAT (opsional, untuk repo Private)</label>
                        <input type="password" class="form-control form-control-sm" id="cfg-token" name="gh_token" placeholder="<?= $cfg['gh_token'] !== '' ? '•••••• (tersimpan, isi bila ganti)' : 'ghp_xxxxxxxx (opsional)' ?>">
                        <?php if ($cfg['gh_token'] !== ''): ?>
                            <label class="small text-danger mt-1 mb-0" style="cursor:pointer;">
                                <input type="checkbox" id="cfg-clear-token"> Hapus token tersimpan
                            </label>
                        <?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-sm btn-outline-primary btn-block font-weight-bold">💾 Simpan Pengaturan Repo</button>
                </form>
            </div>

            <div class="upd-card p-3">
                <h6 class="font-weight-bold mb-2">📝 5 Commit Terakhir di GitHub</h6>
                <div id="upd-commits-box" class="small text-muted">Klik "Cek Update Sekarang" untuk memuat riwayat commit.</div>
            </div>
        </div>
    </div>
</div>

<script>
const UPD_URL  = <?= json_encode(URL_UPDATE, JSON_UNESCAPED_SLASHES) ?>;
const UPD_CSRF = <?= json_encode($csrfToken) ?>;
let lastCheckData = null;
let backupsList   = <?= json_encode($backups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function uEsc(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function showUpdAlert(msg, type = 'info') {
    const el = document.getElementById('upd-alert');
    el.className = 'alert alert-' + type;
    el.textContent = msg;
}

function fmtBytes(b) {
    const n = Number(b) || 0;
    if (n >= 1024 * 1024) return (n / (1024 * 1024)).toFixed(2) + ' MB';
    if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
    return n + ' B';
}

function renderBackups(list) {
    backupsList = Array.isArray(list) ? list : [];
    const tb = document.getElementById('upd-backup-tbody');
    if (!backupsList.length) {
        tb.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3 small">Belum ada backup update.</td></tr>';
        return;
    }
    tb.innerHTML = backupsList.map(b => `
        <tr>
            <td><code>${uEsc(b.id)}</code></td>
            <td class="small">${uEsc(b.created_at)}</td>
            <td class="small"><code>${uEsc(b.target_sha || '-')}</code></td>
            <td class="small">${b.backed_cnt} lama / ${b.added_cnt} baru</td>
            <td class="text-right text-nowrap">
                <button type="button" class="btn btn-xs btn-sm btn-outline-warning font-weight-bold" onclick="doRollback('${uEsc(b.id)}')">↺ Rollback</button>
                <button type="button" class="btn btn-xs btn-sm btn-outline-danger" onclick="doDeleteBackup('${uEsc(b.id)}')">🗑️</button>
            </td>
        </tr>
    `).join('');
}

async function checkGitHubUpdate() {
    const btn = document.getElementById('btn-check-gh');
    const box = document.getElementById('upd-diff-box');
    const sub = document.getElementById('upd-status-sub');
    btn.disabled = true;
    btn.textContent = '⏳ Mengecek GitHub...';
    box.innerHTML = '<div class="text-center text-muted py-4 small">Menghubungi GitHub API &amp; membandingkan hash SHA-1 seluruh file lokal...</div>';

    try {
        const res = await fetch(`${UPD_URL}?ajax=check`, { cache: 'no-store' });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal mengecek GitHub.');
        lastCheckData = json.data;
        renderBackups(json.backups || backupsList);

        const d = json.data;
        sub.innerHTML = `Branch <b>${uEsc(d.branch)}</b> · Commit terbaru <code>${uEsc(d.latest_short)}</code> (${uEsc(d.latest_date)}) · Sama: <b>${d.same_count}</b> file · Berubah/Baru: <b>${d.changed_count}</b> file`;

        // Render commits
        const cBox = document.getElementById('upd-commits-box');
        cBox.innerHTML = (d.recent_commits || []).map(c => `
            <div class="upd-commit-item">
                <div class="font-weight-bold text-dark">${uEsc(c.message)}</div>
                <div class="text-muted"><code>${uEsc(c.sha)}</code> · ${uEsc(c.author)} · ${uEsc(c.date)}</div>
            </div>
        `).join('') || 'Tidak ada riwayat commit.';

        const files = d.changed_files || [];
        const applyBtn = document.getElementById('btn-apply-gh');
        const selWrap  = document.getElementById('upd-sel-all-wrap');

        if (!files.length) {
            box.innerHTML = '<div class="text-center text-success font-weight-bold py-4">✅ Semua file lokal sudah 100% sama dengan GitHub versi terbaru!</div>';
            applyBtn.classList.add('d-none');
            selWrap.classList.add('d-none');
            showUpdAlert('Sistem sudah versi terbaru (' + d.latest_short + '). Tidak ada file yang perlu diupdate.', 'success');
        } else {
            box.innerHTML = files.map(f => `
                <label class="upd-file-row mb-0" style="cursor:pointer;">
                    <div class="d-flex align-items-center" style="gap:8px;min-width:0;">
                        <input type="checkbox" class="upd-file-chk" value="${uEsc(f.path)}" checked>
                        <span class="upd-file-path">${uEsc(f.path)}</span>
                    </div>
                    <div class="d-flex align-items-center text-nowrap" style="gap:6px;">
                        <small class="text-muted">${fmtBytes(f.size)}</small>
                        <span class="${f.status === 'new' ? 'upd-badge-new' : 'upd-badge-mod'}">${f.status === 'new' ? 'BARU' : 'BERUBAH'}</span>
                    </div>
                </label>
            `).join('');
            applyBtn.classList.remove('d-none');
            selWrap.classList.remove('d-none');
            document.getElementById('upd-sel-all').checked = true;
            showUpdAlert(`Ditemukan ${files.length} file baru/berubah di GitHub (Commit ${d.latest_short}: "${d.latest_msg}"). File database & storage tetap dilindungi.`, 'warning');
        }
    } catch (err) {
        box.innerHTML = '<div class="text-center text-danger py-4 small">⚠️ ' + uEsc(err.message) + '</div>';
        showUpdAlert(err.message, 'danger');
    } finally {
        btn.disabled = false;
        btn.textContent = '🔍 Cek Update Sekarang';
    }
}

document.getElementById('btn-check-gh').addEventListener('click', checkGitHubUpdate);

document.getElementById('upd-sel-all').addEventListener('change', (e) => {
    document.querySelectorAll('.upd-file-chk').forEach(c => { c.checked = e.target.checked; });
});

document.getElementById('btn-apply-gh').addEventListener('click', async () => {
    const selected = Array.from(document.querySelectorAll('.upd-file-chk:checked')).map(c => c.value);
    if (!selected.length) {
        showUpdAlert('Pilih minimal 1 file untuk diupdate.', 'warning');
        return;
    }
    if (!confirm(`Terapkan update untuk ${selected.length} file dari GitHub?\n\nFile lama akan dibackup otomatis ke storage/backups/ sebelum ditimpa, dan database SQLite tidak akan tersentuh.`)) {
        return;
    }
    const btn = document.getElementById('btn-apply-gh');
    btn.disabled = true;
    btn.textContent = '⏳ Mengunduh & Menerapkan...';
    try {
        const res = await fetch(`${UPD_URL}?ajax=apply`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify({ csrf: UPD_CSRF, files: selected })
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal menerapkan update.');
        renderBackups(json.backups || backupsList);
        showUpdAlert('✅ ' + json.message, 'success');
        await checkGitHubUpdate();
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    } finally {
        btn.disabled = false;
        btn.textContent = '⬇️ Terapkan Update Terpilih';
    }
});

document.getElementById('upd-cfg-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
        csrf: UPD_CSRF,
        gh_repo_url: document.getElementById('cfg-repo').value.trim(),
        gh_branch: document.getElementById('cfg-branch').value.trim(),
        gh_token: document.getElementById('cfg-token').value.trim(),
        clear_token: !!document.getElementById('cfg-clear-token')?.checked
    };
    try {
        const res = await fetch(`${UPD_URL}?ajax=save_config`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal menyimpan pengaturan.');
        showUpdAlert('✅ ' + json.message, 'success');
        setTimeout(() => location.reload(), 900);
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    }
});

async function doRollback(bkId) {
    if (!confirm(`Kembalikan file ke kondisi sebelum update (${bkId})?`)) return;
    try {
        const res = await fetch(`${UPD_URL}?ajax=rollback`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify({ csrf: UPD_CSRF, backup_id: bkId })
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Rollback gagal.');
        renderBackups(json.backups || backupsList);
        showUpdAlert('✅ ' + json.message, 'success');
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    }
}

async function doDeleteBackup(bkId) {
    if (!confirm(`Hapus folder backup ${bkId}?`)) return;
    try {
        const res = await fetch(`${UPD_URL}?ajax=delete_backup`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify({ csrf: UPD_CSRF, backup_id: bkId })
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal menghapus backup.');
        renderBackups(json.backups || backupsList);
        showUpdAlert('✅ ' + json.message, 'info');
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    }
}

renderBackups(backupsList);
</script>

</div><!-- /#main-content -->
</body>
</html>
