<?php
/**
 * ==========================================================================
 * media.php — Engine Penyimpanan & Pengelolaan Icon, Logo, Banner & Gambar
 * Path      : db/media.php
 * Storage   : uploads/media/ + storage/app.sqlite (app_settings)
 * ==========================================================================
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

if (!function_exists('mediaProjectRoot')) {
    function mediaProjectRoot(): string
    {
        return dirname(__DIR__);
    }
}

if (!function_exists('mediaUploadDir')) {
    function mediaUploadDir(): string
    {
        return mediaProjectRoot() . '/uploads/media';
    }
}

if (!function_exists('mediaEnsureStorage')) {
    function mediaEnsureStorage(): string
    {
        $dir = mediaUploadDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // Proteksi keamanan: larang eksekusi PHP/script di dalam folder uploads/media
        $ht = $dir . '/.htaccess';
        if (!is_file($ht)) {
            $htContent = "Options -Indexes -ExecCGI\n"
                . "<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|php8|phar|cgi|pl|py|sh|exe)$\">\n"
                . "    <IfModule mod_authz_core.c>\n"
                . "        Require all denied\n"
                . "    </IfModule>\n"
                . "    <IfModule !mod_authz_core.c>\n"
                . "        Order allow,deny\n"
                . "        Deny from all\n"
                . "    </IfModule>\n"
                . "</FilesMatch>\n";
            @file_put_contents($ht, $htContent);
        }

        $idx = $dir . '/index.php';
        if (!is_file($idx)) {
            @file_put_contents($idx, "<?php http_response_code(403); exit('Forbidden');\n");
        }

        return $dir;
    }
}

if (!function_exists('mediaOpenDb')) {
    function mediaOpenDb(): ?PDO
    {
        try {
            if (!function_exists('db') && is_file(__DIR__ . '/db.php')) {
                require_once __DIR__ . '/db.php';
            }
            if (function_exists('db')) {
                return db();
            }
        } catch (Throwable $e) {
            error_log('[media] db() error: ' . $e->getMessage());
        }
        $path = mediaProjectRoot() . '/storage/app.sqlite';
        if (!is_file($path)) {
            return null;
        }
        try {
            $pdo = new PDO('sqlite:' . $path);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $pdo;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('mediaSettingsSchema')) {
    /**
     * Deteksi kolom tabel app_settings (mendukung key/value maupun skey/sval).
     *
     * @return array{k:string, v:string, has_updated:bool}
     */
    function mediaSettingsSchema(PDO $pdo): array
    {
        $cols = [];
        try {
            foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[(string) ($c['name'] ?? '')] = true;
            }
        } catch (Throwable $e) {
            $cols = [];
        }
        if (empty($cols)) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS app_settings (
                    \"key\" TEXT PRIMARY KEY,
                    \"value\" TEXT NOT NULL DEFAULT '',
                    updated_at DATETIME DEFAULT (datetime('now', '+7 hours'))
                )
            ");
            return ['k' => '"key"', 'v' => '"value"', 'has_updated' => true];
        }
        $k = isset($cols['key']) ? '"key"' : (isset($cols['skey']) ? '"skey"' : '"key"');
        $v = isset($cols['value']) ? '"value"' : (isset($cols['sval']) ? '"sval"' : '"value"');
        return ['k' => $k, 'v' => $v, 'has_updated' => isset($cols['updated_at'])];
    }
}

if (!function_exists('mediaGetSetting')) {
    function mediaGetSetting(string $key, string $default = ''): string
    {
        $pdo = mediaOpenDb();
        if (!$pdo instanceof PDO) {
            return $default;
        }
        try {
            $s  = mediaSettingsSchema($pdo);
            $st = $pdo->prepare("SELECT {$s['v']} FROM app_settings WHERE {$s['k']} = :k LIMIT 1");
            $st->execute([':k' => $key]);
            $val = $st->fetchColumn();
            return $val === false ? $default : (string) $val;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

if (!function_exists('mediaSetSetting')) {
    function mediaSetSetting(string $key, string $value): bool
    {
        $pdo = mediaOpenDb();
        if (!$pdo instanceof PDO) {
            return false;
        }
        $s   = mediaSettingsSchema($pdo);
        $now = date('Y-m-d H:i:s');
        if ($s['has_updated']) {
            $sql = "INSERT INTO app_settings ({$s['k']}, {$s['v']}, updated_at) VALUES (:k, :v, :u) "
                 . "ON CONFLICT({$s['k']}) DO UPDATE SET {$s['v']} = excluded.{$s['v']}, updated_at = excluded.updated_at";
            $st = $pdo->prepare($sql);
            return $st->execute([':k' => $key, ':v' => $value, ':u' => $now]);
        }
        $sql = "INSERT INTO app_settings ({$s['k']}, {$s['v']}) VALUES (:k, :v) "
             . "ON CONFLICT({$s['k']}) DO UPDATE SET {$s['v']} = excluded.{$s['v']}";
        $st = $pdo->prepare($sql);
        return $st->execute([':k' => $key, ':v' => $value]);
    }
}

if (!function_exists('mediaSanitizeUrl')) {
    function mediaSanitizeUrl(string $raw): string
    {
        $u = trim($raw);
        if ($u === '') {
            return '';
        }
        if (preg_match('#^(javascript|vbscript|data:text/html):#i', $u)) {
            return '';
        }
        if (preg_match('#^https?://#i', $u)) {
            return $u;
        }
        // Path lokal aman (uploads/media/... atau assets/...)
        $u = ltrim(str_replace('\\', '/', $u), '/');
        if (str_contains($u, '..')) {
            return '';
        }
        return $u;
    }
}

if (!function_exists('mediaResolveUrl')) {
    /**
     * Resolve path lokal menjadi URL publik + cache-buster (?v=mtime).
     */
    function mediaResolveUrl(string $raw, string $rootPrefix = ''): string
    {
        $clean = mediaSanitizeUrl($raw);
        if ($clean === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $clean)) {
            return $clean;
        }
        $abs    = mediaProjectRoot() . '/' . $clean;
        $ver    = is_file($abs) ? (string) (@filemtime($abs) ?: 1) : '';
        $prefix = rtrim($rootPrefix, '/');
        $url    = ($prefix !== '' ? $prefix . '/' : '') . $clean;
        return $ver !== '' ? ($url . '?v=' . $ver) : $url;
    }
}

if (!function_exists('mediaLoadRawSettings')) {
    /**
     * Muat konfigurasi mentah media (path relatif / URL).
     *
     * @return array<string, mixed>
     */
    function mediaLoadRawSettings(): array
    {
        $banners = json_decode(mediaGetSetting('media_portal_banners', '[]'), true);
        if (!is_array($banners)) {
            $banners = [];
        }
        $cleanBanners = [];
        foreach ($banners as $b) {
            if (!is_array($b)) {
                continue;
            }
            $img = mediaSanitizeUrl((string) ($b['image'] ?? ''));
            if ($img === '') {
                continue;
            }
            $cleanBanners[] = [
                'id'       => trim((string) ($b['id'] ?? '')) ?: ('bnr_' . bin2hex(random_bytes(4))),
                'image'    => $img,
                'title'    => trim((string) ($b['title'] ?? '')),
                'subtitle' => trim((string) ($b['subtitle'] ?? '')),
                'link'     => mediaSanitizeUrl((string) ($b['link'] ?? '')),
                'active'   => !isset($b['active']) || (bool) $b['active'],
            ];
        }

        $galleryMeta = json_decode(mediaGetSetting('media_gallery_meta', '{}'), true);
        if (!is_array($galleryMeta)) {
            $galleryMeta = [];
        }

        $heroMode = mediaGetSetting('media_portal_hero_mode', 'both');
        if (!in_array($heroMode, ['both', 'replace', 'overlay'], true)) {
            $heroMode = 'both';
        }
        $autoplay = max(0, min(30, (int) mediaGetSetting('media_banner_autoplay', '5')));

        return [
            'favicon'        => mediaSanitizeUrl(mediaGetSetting('media_favicon', '')),
            'logo'           => mediaSanitizeUrl(mediaGetSetting('media_logo', '')),
            'login_bg'       => mediaSanitizeUrl(mediaGetSetting('media_login_bg', '')),
            'banners'        => $cleanBanners,
            'hero_mode'      => $heroMode,
            'autoplay'       => $autoplay,
            'gallery_meta'   => $galleryMeta,
        ];
    }
}

if (!function_exists('mediaPublicConfig')) {
    /**
     * Konfigurasi media siap tampil di frontend/panel (URL sudah resolved + cache-busting).
     *
     * @return array<string, mixed>
     */
    function mediaPublicConfig(string $rootPrefix = ''): array
    {
        $raw = mediaLoadRawSettings();
        $activeBanners = [];
        foreach ($raw['banners'] as $b) {
            if (empty($b['active'])) {
                continue;
            }
            $url = mediaResolveUrl((string) $b['image'], $rootPrefix);
            if ($url === '') {
                continue;
            }
            $activeBanners[] = [
                'id'       => $b['id'],
                'image'    => $url,
                'raw_path' => $b['image'],
                'title'    => $b['title'],
                'subtitle' => $b['subtitle'],
                'link'     => $b['link'],
            ];
        }

        return [
            'favicon'   => mediaResolveUrl((string) $raw['favicon'], $rootPrefix),
            'logo'      => mediaResolveUrl((string) $raw['logo'], $rootPrefix),
            'login_bg'  => mediaResolveUrl((string) $raw['login_bg'], $rootPrefix),
            'hero_mode' => $raw['hero_mode'],
            'autoplay'  => $raw['autoplay'],
            'banners'   => $activeBanners,
        ];
    }
}

if (!function_exists('mediaListGallery')) {
    /**
     * Daftar seluruh file gambar di uploads/media/ lengkap dengan dimensi, ukuran, dan kategori.
     *
     * @return array<int, array<string, mixed>>
     */
    function mediaListGallery(string $rootPrefix = ''): array
    {
        $dir  = mediaEnsureStorage();
        $meta = json_decode(mediaGetSetting('media_gallery_meta', '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }

        $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'ico', 'svg'];
        $items      = [];
        $entries    = @scandir($dir);
        if (!is_array($entries)) {
            return [];
        }

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExt, true)) {
                continue;
            }
            $abs = $dir . '/' . $name;
            if (!is_file($abs)) {
                continue;
            }
            $rel   = 'uploads/media/' . $name;
            $size  = (int) (@filesize($abs) ?: 0);
            $mtime = (int) (@filemtime($abs) ?: time());
            $w = 0;
            $h = 0;
            if ($ext !== 'svg' && $ext !== 'ico' && function_exists('getimagesize')) {
                $info = @getimagesize($abs);
                if (is_array($info)) {
                    $w = (int) ($info[0] ?? 0);
                    $h = (int) ($info[1] ?? 0);
                }
            }
            $m   = is_array($meta[$name] ?? null) ? $meta[$name] : [];
            $cat = (string) ($m['category'] ?? '');
            if (!in_array($cat, ['icon', 'banner', 'img'], true)) {
                if (str_starts_with($name, 'icon_') || $ext === 'ico' || ($w > 0 && $w <= 256 && $h <= 256)) {
                    $cat = 'icon';
                } elseif (str_starts_with($name, 'banner_') || ($w > 0 && $h > 0 && ($w / max(1, $h)) >= 1.6)) {
                    $cat = 'banner';
                } else {
                    $cat = 'img';
                }
            }

            $items[] = [
                'filename'   => $name,
                'path'       => $rel,
                'url'        => mediaResolveUrl($rel, $rootPrefix),
                'label'      => trim((string) ($m['label'] ?? '')) ?: pathinfo($name, PATHINFO_FILENAME),
                'category'   => $cat,
                'ext'        => $ext,
                'size'       => $size,
                'size_human' => $size >= 1048576
                    ? number_format($size / 1048576, 2) . ' MB'
                    : number_format($size / 1024, 1) . ' KB',
                'width'      => $w,
                'height'     => $h,
                'mtime'      => $mtime,
                'updated_at' => date('d M Y H:i', $mtime) . ' WIB',
            ];
        }

        usort($items, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return $items;
    }
}

if (!function_exists('mediaSanitizeSvg')) {
    function mediaSanitizeSvg(string $svg): string
    {
        // Buang tag berbahaya & event handler inline
        $svg = preg_replace('#<\s*(script|foreignObject|iframe|object|embed|link|meta)[^>]*>.*?<\s*/\s*\1\s*>#is', '', $svg) ?? $svg;
        $svg = preg_replace('#<\s*(script|foreignObject|iframe|object|embed|link|meta)[^>]*\/?\s*>#is', '', $svg) ?? $svg;
        $svg = preg_replace('#\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $svg) ?? $svg;
        $svg = preg_replace('#(?:href|xlink:href)\s*=\s*(?:"\s*javascript:[^"]*"|\'\s*javascript:[^\']*\')#i', '', $svg) ?? $svg;
        return $svg;
    }
}

if (!function_exists('mediaHandleUpload')) {
    /**
     * Validasi & simpan upload gambar (baru atau replace file yang sudah ada).
     *
     * @param array<string, mixed> $file Entri dari $_FILES
     * @return array{ok:bool, filename?:string, path?:string, error?:string}
     */
    function mediaHandleUpload(
        array $file,
        string $category = 'img',
        string $label = '',
        string $replaceFilename = ''
    ): array {
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'Upload gagal (kode ' . $errCode . '). Pastikan file dipilih.'];
        }
        $tmp  = (string) ($file['tmp_name'] ?? '');
        $orig = (string) ($file['name'] ?? '');
        $size = (int) ($file['size'] ?? 0);

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'File upload tidak valid.'];
        }
        if ($size <= 0 || $size > 3 * 1024 * 1024) {
            return ['ok' => false, 'error' => 'Ukuran file maksimal 3 MB.'];
        }

        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'ico', 'svg'];
        if (!in_array($ext, $allowedExt, true)) {
            return ['ok' => false, 'error' => 'Format tidak didukung. Gunakan PNG, JPG, WEBP, GIF, ICO, atau SVG.'];
        }

        // Validasi isi biner / MIME nyata
        $rawContent = @file_get_contents($tmp);
        if ($rawContent === false || $rawContent === '') {
            return ['ok' => false, 'error' => 'Gagal membaca konten file.'];
        }
        if ($ext === 'svg') {
            if (stripos($rawContent, '<svg') === false) {
                return ['ok' => false, 'error' => 'File SVG tidak valid.'];
            }
            $rawContent = mediaSanitizeSvg($rawContent);
        } elseif ($ext === 'ico') {
            // Header ICO (00 00 01 00) atau PNG embedded
            $sig4 = substr($rawContent, 0, 4);
            if ($sig4 !== "\x00\x00\x01\x00" && $sig4 !== "\x89PNG") {
                return ['ok' => false, 'error' => 'File ICO tidak valid.'];
            }
        } else {
            if (function_exists('getimagesize')) {
                $imgInfo = @getimagesize($tmp);
                if (!is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
                    return ['ok' => false, 'error' => 'File bukan gambar valid.'];
                }
            }
        }

        $dir = mediaEnsureStorage();
        if (!in_array($category, ['icon', 'banner', 'img'], true)) {
            $category = 'img';
        }

        $targetName = '';
        if ($replaceFilename !== '') {
            $base = basename($replaceFilename);
            if (preg_match('/^[A-Za-z0-9._-]+$/', $base) && is_file($dir . '/' . $base)) {
                // Jika ekstensi sama, timpa langsung agar semua referensi URL otomatis update!
                $oldExt = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                if ($oldExt === $ext) {
                    $targetName = $base;
                } else {
                    $stem       = pathinfo($base, PATHINFO_FILENAME);
                    $targetName = $stem . '.' . $ext;
                    @unlink($dir . '/' . $base);
                }
            }
        }

        if ($targetName === '') {
            $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', pathinfo($orig, PATHINFO_FILENAME)) ?? '', '-'));
            $slug = substr($slug ?: 'media', 0, 28);
            $targetName = $category . '_' . $slug . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(2)) . '.' . $ext;
        }

        $dest = $dir . '/' . $targetName;
        if (@file_put_contents($dest, $rawContent) === false) {
            return ['ok' => false, 'error' => 'Gagal menyimpan file ke direktori media. Periksa izin folder uploads/media.'];
        }

        // Simpan metadata label & kategori
        $meta = json_decode(mediaGetSetting('media_gallery_meta', '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $cleanLabel = trim($label) !== '' ? trim($label) : pathinfo($orig, PATHINFO_FILENAME);
        $meta[$targetName] = [
            'label'      => substr($cleanLabel, 0, 80),
            'category'   => $category,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($replaceFilename !== '' && basename($replaceFilename) !== $targetName) {
            unset($meta[basename($replaceFilename)]);
        }
        mediaSetSetting('media_gallery_meta', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return [
            'ok'       => true,
            'filename' => $targetName,
            'path'     => 'uploads/media/' . $targetName,
        ];
    }
}

if (!function_exists('mediaDeleteFile')) {
    function mediaDeleteFile(string $filename): bool
    {
        $base = basename($filename);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $base)) {
            return false;
        }
        $abs = mediaUploadDir() . '/' . $base;
        $rel = 'uploads/media/' . $base;
        if (is_file($abs)) {
            @unlink($abs);
        }

        // Bersihkan referensi dari slot utama & banner jika memakai file ini
        $raw = mediaLoadRawSettings();
        if ($raw['favicon'] === $rel) {
            mediaSetSetting('media_favicon', '');
        }
        if ($raw['logo'] === $rel) {
            mediaSetSetting('media_logo', '');
        }
        if ($raw['login_bg'] === $rel) {
            mediaSetSetting('media_login_bg', '');
        }
        $banners = array_values(array_filter(
            $raw['banners'],
            static fn(array $b): bool => ($b['image'] ?? '') !== $rel
        ));
        if (count($banners) !== count($raw['banners'])) {
            mediaSetSetting('media_portal_banners', json_encode($banners, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');
        }

        $meta = json_decode(mediaGetSetting('media_gallery_meta', '{}'), true);
        if (is_array($meta) && isset($meta[$base])) {
            unset($meta[$base]);
            mediaSetSetting('media_gallery_meta', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        }
        return true;
    }
}
