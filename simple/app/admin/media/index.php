<?php
/**
 * ==========================================================================
 * simple/app/admin/media/index.php — Studio Editor Icon, Logo, Banner & Gambar
 * Route                            : /simple/admin/media
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/media.php';

session_ensure();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    if (!empty($_POST['ajax']) || !empty($_GET['ajax'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Sesi admin berakhir. Silakan login ulang.']);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

if (empty($_SESSION['media_csrf'])) {
    $_SESSION['media_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['media_csrf'];
$rootUrl   = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';

function mediaBuildEditorState(string $rootPrefix): array
{
    $raw      = mediaLoadRawSettings();
    $resolved = mediaPublicConfig($rootPrefix);
    $banners  = [];
    foreach ($raw['banners'] as $b) {
        $b['resolved_url'] = mediaResolveUrl((string) ($b['image'] ?? ''), $rootPrefix);
        $banners[] = $b;
    }
    $raw['banners'] = $banners;

    return [
        'settings' => $raw,
        'resolved' => $resolved,
        'gallery'  => mediaListGallery($rootPrefix),
    ];
}

function mediaJsonOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ==================== AJAX API ENDPOINT ==================== */
$ajax = trim((string) ($_POST['ajax'] ?? $_GET['ajax'] ?? ''));
if ($ajax !== '') {
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            mediaJsonOut(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
        }
        $sentCsrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $sentCsrf)) {
            mediaJsonOut(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman.'], 403);
        }

        if ($ajax === 'upload') {
            if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
                mediaJsonOut(['ok' => false, 'message' => 'Pilih file gambar terlebih dahulu.'], 400);
            }
            $cat     = trim((string) ($_POST['category'] ?? 'img'));
            $label   = trim((string) ($_POST['label'] ?? ''));
            $replace = trim((string) ($_POST['replace_filename'] ?? ''));
            $slot    = trim((string) ($_POST['assign_slot'] ?? ''));

            $res = mediaHandleUpload($_FILES['file'], $cat, $label, $replace);
            if (empty($res['ok'])) {
                mediaJsonOut(['ok' => false, 'message' => (string) ($res['error'] ?? 'Upload gagal.')], 400);
            }

            $newPath = (string) $res['path'];

            // Jika replace file dan nama/ekstensi berubah, perbarui referensi otomatis
            if ($replace !== '' && basename($replace) !== (string) $res['filename']) {
                $oldRel = 'uploads/media/' . basename($replace);
                $raw    = mediaLoadRawSettings();
                if ($raw['favicon'] === $oldRel) mediaSetSetting('media_favicon', $newPath);
                if ($raw['logo'] === $oldRel) mediaSetSetting('media_logo', $newPath);
                if ($raw['login_bg'] === $oldRel) mediaSetSetting('media_login_bg', $newPath);
                $changed = false;
                foreach ($raw['banners'] as &$b) {
                    if (($b['image'] ?? '') === $oldRel) {
                        $b['image'] = $newPath;
                        $changed = true;
                    }
                }
                unset($b);
                if ($changed) {
                    mediaSetSetting('media_portal_banners', json_encode($raw['banners'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');
                }
            }

            // Opsional: langsung pasang ke slot favicon / logo / login_bg
            if (in_array($slot, ['favicon', 'logo', 'login_bg'], true)) {
                mediaSetSetting('media_' . $slot, $newPath);
            }

            mediaJsonOut([
                'ok'       => true,
                'filename' => $res['filename'],
                'path'     => $newPath,
                'url'      => mediaResolveUrl($newPath, $rootUrl),
                'state'    => mediaBuildEditorState($rootUrl),
            ]);
        }

        if ($ajax === 'set_slot') {
            $slot = trim((string) ($_POST['slot'] ?? ''));
            $val  = mediaSanitizeUrl((string) ($_POST['value'] ?? ''));
            if (!in_array($slot, ['favicon', 'logo', 'login_bg'], true)) {
                mediaJsonOut(['ok' => false, 'message' => 'Slot tidak dikenal.'], 400);
            }
            mediaSetSetting('media_' . $slot, $val);
            mediaJsonOut(['ok' => true, 'state' => mediaBuildEditorState($rootUrl)]);
        }

        if ($ajax === 'save_banner') {
            $raw     = mediaLoadRawSettings();
            $banners = $raw['banners'];
            $idx     = (int) ($_POST['index'] ?? -1);
            $image   = mediaSanitizeUrl((string) ($_POST['image'] ?? ''));
            if ($image === '') {
                mediaJsonOut(['ok' => false, 'message' => 'Gambar banner wajib dipilih.'], 400);
            }
            $item = [
                'id'       => trim((string) ($_POST['id'] ?? '')) ?: ('bnr_' . bin2hex(random_bytes(4))),
                'image'    => $image,
                'title'    => substr(trim((string) ($_POST['title'] ?? '')), 0, 120),
                'subtitle' => substr(trim((string) ($_POST['subtitle'] ?? '')), 0, 220),
                'link'     => mediaSanitizeUrl((string) ($_POST['link'] ?? '')),
                'active'   => ((string) ($_POST['active'] ?? '1')) === '1',
            ];
            if ($idx >= 0 && isset($banners[$idx])) {
                $banners[$idx] = $item;
            } else {
                $banners[] = $item;
            }
            mediaSetSetting('media_portal_banners', json_encode(array_values($banners), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');
            mediaJsonOut(['ok' => true, 'state' => mediaBuildEditorState($rootUrl)]);
        }

        if ($ajax === 'banner_action') {
            $raw     = mediaLoadRawSettings();
            $banners = $raw['banners'];
            $sub     = trim((string) ($_POST['sub'] ?? ''));
            $idx     = (int) ($_POST['index'] ?? -1);
            if (!isset($banners[$idx])) {
                mediaJsonOut(['ok' => false, 'message' => 'Banner tidak ditemukan.'], 404);
            }
            if ($sub === 'toggle') {
                $banners[$idx]['active'] = empty($banners[$idx]['active']);
            } elseif ($sub === 'delete') {
                array_splice($banners, $idx, 1);
            } elseif ($sub === 'up' && $idx > 0) {
                [$banners[$idx - 1], $banners[$idx]] = [$banners[$idx], $banners[$idx - 1]];
            } elseif ($sub === 'down' && $idx < count($banners) - 1) {
                [$banners[$idx + 1], $banners[$idx]] = [$banners[$idx], $banners[$idx + 1]];
            }
            mediaSetSetting('media_portal_banners', json_encode(array_values($banners), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');
            mediaJsonOut(['ok' => true, 'state' => mediaBuildEditorState($rootUrl)]);
        }

        if ($ajax === 'save_banner_options') {
            $mode = trim((string) ($_POST['hero_mode'] ?? 'both'));
            if (!in_array($mode, ['both', 'replace', 'overlay'], true)) {
                $mode = 'both';
            }
            $autoplay = max(0, min(30, (int) ($_POST['autoplay'] ?? 5)));
            mediaSetSetting('media_portal_hero_mode', $mode);
            mediaSetSetting('media_banner_autoplay', (string) $autoplay);
            mediaJsonOut(['ok' => true, 'state' => mediaBuildEditorState($rootUrl)]);
        }

        if ($ajax === 'update_meta') {
            $filename = basename(trim((string) ($_POST['filename'] ?? '')));
            $label    = substr(trim((string) ($_POST['label'] ?? '')), 0, 80);
            $cat      = trim((string) ($_POST['category'] ?? 'img'));
            if (!in_array($cat, ['icon', 'banner', 'img'], true)) {
                $cat = 'img';
            }
            $meta = json_decode(mediaGetSetting('media_gallery_meta', '{}'), true);
            if (!is_array($meta)) {
                $meta = [];
            }
            $meta[$filename] = [
                'label'      => $label !== '' ? $label : pathinfo($filename, PATHINFO_FILENAME),
                'category'   => $cat,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            mediaSetSetting('media_gallery_meta', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
            mediaJsonOut(['ok' => true, 'state' => mediaBuildEditorState($rootUrl)]);
        }

        if ($ajax === 'delete_file') {
            $filename = trim((string) ($_POST['filename'] ?? ''));
            if ($filename === '' || !mediaDeleteFile($filename)) {
                mediaJsonOut(['ok' => false, 'message' => 'Gagal menghapus file.'], 400);
            }
            mediaJsonOut(['ok' => true, 'state' => mediaBuildEditorState($rootUrl)]);
        }

        mediaJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenali.'], 400);
    } catch (Throwable $e) {
        error_log('[admin/media] ajax error: ' . $e->getMessage());
        mediaJsonOut(['ok' => false, 'message' => $e->getMessage()], 500);
    }
}

$initState = mediaBuildEditorState($rootUrl);
$pageTitle = 'Editor Icon, Banner & Media';
$pageCss   = ['css/media-editor.css'];

require_once __DIR__ . '/../../../partials/layout.php';
?>

<div class="container-fluid py-3">
    <!-- HERO -->
    <section class="me-hero">
        <div>
            <h3>🖼️ Studio Icon, Banner &amp; Galeri Media</h3>
            <p>Edit, ganti, dan tambah Favicon, Logo Brand, Background Login, Banner Promo Portal, serta kelola gambar dalam satu tempat.</p>
        </div>
        <div class="me-stat-pills">
            <span class="me-stat-pill">🎯 Branding: <b id="stat-brand-status">-</b></span>
            <span class="me-stat-pill">🖼️ Banner Aktif: <b id="stat-banner-cnt">0/0</b></span>
            <span class="me-stat-pill">📂 Galeri Img: <b id="stat-gallery-cnt">0</b></span>
        </div>
    </section>

    <!-- TABS -->
    <div class="me-tabs" role="tablist">
        <button type="button" class="me-tab-btn active" data-tab="branding">🎯 Icon &amp; Logo Utama</button>
        <button type="button" class="me-tab-btn" data-tab="banners">🖼️ Banner Promo Portal</button>
        <button type="button" class="me-tab-btn" data-tab="gallery">📂 Galeri Media / Img</button>
    </div>

    <!-- ==================== TAB 1: ICON & LOGO UTAMA ==================== -->
    <section class="me-tab-pane active" id="tab-branding">
        <div class="row">
            <!-- FAVICON -->
            <div class="col-lg-4 mb-3">
                <div class="me-card">
                    <div class="me-card-head">
                        <div>
                            <h5 class="me-card-title">⭐ Favicon (Icon Tab Browser)</h5>
                            <p class="me-card-sub">Tampil di tab browser Admin, Portal Tagihan, Login, Seller &amp; Teknisi.</p>
                        </div>
                    </div>
                    <div class="me-tab-mock">
                        <img id="mock-tab-favicon" src="" alt="Fav">
                        <span><?= htmlspecialchars(trim($dn . $ns), ENT_QUOTES, 'UTF-8') ?> · Portal</span>
                    </div>
                    <div class="me-preview-box" id="prev-favicon"></div>
                    <div class="d-flex flex-wrap mb-2" style="gap:6px;">
                        <label class="btn btn-primary btn-sm mb-0 font-weight-bold">
                            📤 Upload Icon
                            <input type="file" hidden accept=".png,.ico,.svg,.webp,.jpg,.jpeg" data-slot-upload="favicon">
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm font-weight-bold" data-slot-pick="favicon">📂 Pilih Galeri</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-slot-reset="favicon">↺ Default</button>
                    </div>
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control" id="inp-favicon" placeholder="Atau tempel URL / path gambar...">
                        <div class="input-group-append">
                            <button type="button" class="btn btn-dark" data-slot-save="favicon" data-input="inp-favicon">Simpan</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- LOGO BRAND -->
            <div class="col-lg-4 mb-3">
                <div class="me-card">
                    <div class="me-card-head">
                        <div>
                            <h5 class="me-card-title">🎯 Logo / Icon Brand Utama</h5>
                            <p class="me-card-sub">Tampil di Sidebar Admin, Header Portal Tagihan, Kartu Login, Seller &amp; Teknisi.</p>
                        </div>
                    </div>
                    <div class="me-preview-box" id="prev-logo"></div>
                    <div class="d-flex flex-wrap mb-2" style="gap:6px;">
                        <label class="btn btn-primary btn-sm mb-0 font-weight-bold">
                            📤 Upload Logo
                            <input type="file" hidden accept=".png,.svg,.webp,.jpg,.jpeg,.gif" data-slot-upload="logo">
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm font-weight-bold" data-slot-pick="logo">📂 Pilih Galeri</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-slot-reset="logo">↺ Default</button>
                    </div>
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control" id="inp-logo" placeholder="Atau tempel URL / path gambar...">
                        <div class="input-group-append">
                            <button type="button" class="btn btn-dark" data-slot-save="logo" data-input="inp-logo">Simpan</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- LOGIN BACKGROUND BANNER -->
            <div class="col-lg-4 mb-3">
                <div class="me-card">
                    <div class="me-card-head">
                        <div>
                            <h5 class="me-card-title">🌅 Background Halaman Login</h5>
                            <p class="me-card-sub">Opsional: gambar wallpaper latar belakang di halaman login Admin/Seller/Teknisi.</p>
                        </div>
                    </div>
                    <div class="me-preview-box banner-ratio" id="prev-login-bg"></div>
                    <div class="d-flex flex-wrap mb-2" style="gap:6px;">
                        <label class="btn btn-primary btn-sm mb-0 font-weight-bold">
                            📤 Upload Wallpaper
                            <input type="file" hidden accept=".jpg,.jpeg,.png,.webp" data-slot-upload="login_bg">
                        </label>
                        <button type="button" class="btn btn-outline-primary btn-sm font-weight-bold" data-slot-pick="login_bg">📂 Pilih Galeri</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-slot-reset="login_bg">↺ Default</button>
                    </div>
                    <div class="input-group input-group-sm">
                        <input type="text" class="form-control" id="inp-login-bg" placeholder="Atau tempel URL / path gambar...">
                        <div class="input-group-append">
                            <button type="button" class="btn btn-dark" data-slot-save="login_bg" data-input="inp-login-bg">Simpan</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ==================== TAB 2: BANNER PROMO PORTAL ==================== -->
    <section class="me-tab-pane" id="tab-banners">
        <div class="row">
            <div class="col-lg-8 mb-3">
                <div class="me-card">
                    <div class="me-card-head flex-wrap">
                        <div>
                            <h5 class="me-card-title">🖼️ Daftar Slide Banner Portal Tagihan &amp; Promo</h5>
                            <p class="me-card-sub">Tambah, edit, ganti gambar, atur urutan, atau aktif/nonaktifkan banner yang tampil di HP pelanggan.</p>
                        </div>
                        <button type="button" class="btn btn-primary btn-sm font-weight-bold" id="btn-add-banner">➕ Tambah Banner</button>
                    </div>

                    <!-- OPSI TAMPILAN BANNER -->
                    <div class="p-3 rounded mb-3" style="background:#f8fafc;border:1px solid #e2e8f0;">
                        <div class="form-row align-items-end">
                            <div class="col-md-6 mb-2 mb-md-0">
                                <label class="small font-weight-bold mb-1" for="sel-hero-mode">Mode Tampilan di Portal</label>
                                <select class="form-control form-control-sm" id="sel-hero-mode">
                                    <option value="both">Slider Banner di Atas + Kartu Hero Promo</option>
                                    <option value="replace">Ganti Hero Promo dengan Slider Banner Gambar</option>
                                    <option value="overlay">Jadikan Banner Pertama sebagai Background Hero</option>
                                </select>
                            </div>
                            <div class="col-md-3 mb-2 mb-md-0">
                                <label class="small font-weight-bold mb-1" for="inp-autoplay">Auto-Slide (detik)</label>
                                <input type="number" class="form-control form-control-sm" id="inp-autoplay" min="0" max="30" value="5">
                            </div>
                            <div class="col-md-3">
                                <button type="button" class="btn btn-dark btn-sm btn-block font-weight-bold" id="btn-save-banner-opts">💾 Simpan Mode</button>
                            </div>
                        </div>
                    </div>

                    <div id="me-banner-list"></div>
                </div>
            </div>

            <!-- LIVE PREVIEW HP -->
            <div class="col-lg-4 mb-3">
                <div class="me-card text-center">
                    <h5 class="me-card-title mb-1">📱 Live Preview Portal HP</h5>
                    <p class="me-card-sub mb-3">Simulasi tampilan logo &amp; banner di layar pelanggan</p>
                    <div class="me-phone text-left">
                        <div class="me-phone-screen">
                            <div class="me-phone-head">
                                <div class="me-phone-logo" id="phone-logo-slot">📶</div>
                                <div>
                                    <div style="font-size:12px;font-weight:800;color:#0f172a;line-height:1.1;">
                                        <span style="color:#e11d48;"><?= htmlspecialchars($dn, ENT_QUOTES, 'UTF-8') ?></span><span style="color:#2563eb;"><?= htmlspecialchars($ns, ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <div style="font-size:9px;color:#64748b;">Portal Layanan &amp; Tagihan Wi-Fi</div>
                                </div>
                            </div>
                            <div class="me-phone-body">
                                <div id="phone-banner-wrap" style="display:none;"></div>
                                <div id="phone-hero-card" style="background:linear-gradient(135deg,#0f172a,#2563eb);color:#fff;border-radius:12px;padding:12px;margin-bottom:8px;">
                                    <div style="font-size:9px;font-weight:700;opacity:.9;">⚡ Wi-Fi Cepat &amp; Stabil</div>
                                    <div style="font-size:12.5px;font-weight:800;margin:3px 0;">Internet Cepat Tanpa Ribet</div>
                                    <div style="font-size:9.5px;opacity:.85;">Beli voucher QRIS, cek tagihan, atau pasang baru.</div>
                                </div>
                                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:9px;margin-bottom:8px;">
                                    <div style="font-size:10px;font-weight:800;color:#0f172a;margin-bottom:5px;">Cek Tagihan &amp; Voucher</div>
                                    <div style="height:24px;border-radius:6px;background:#f1f5f9;border:1px solid #e2e8f0;"></div>
                                </div>
                                <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                                    <div style="background:#2563eb;color:#fff;border-radius:9px;padding:8px;font-size:10px;font-weight:800;">1 HARI<br>Rp 3.000</div>
                                    <div style="background:#7c3aed;color:#fff;border-radius:9px;padding:8px;font-size:10px;font-weight:800;">6 HARI<br>Rp 10.000</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ==================== TAB 3: GALERI MEDIA / IMG ==================== -->
    <section class="me-tab-pane" id="tab-gallery">
        <div class="me-card mb-3">
            <div class="form-row align-items-center mb-3">
                <div class="col-md-4 mb-2 mb-md-0">
                    <label class="small font-weight-bold mb-1" for="me-upload-cat">Kategori Upload Baru</label>
                    <select class="form-control form-control-sm" id="me-upload-cat">
                        <option value="banner">🖼️ Banner Promo</option>
                        <option value="icon">⭐ Icon / Logo</option>
                        <option value="img" selected>📷 Gambar Umum (Img)</option>
                    </select>
                </div>
                <div class="col-md-8">
                    <div class="me-dropzone" id="me-dropzone">
                        <div class="dz-ico">☁️</div>
                        <div class="dz-title">Tarik &amp; Lepas Gambar di Sini atau Klik untuk Upload</div>
                        <div class="dz-sub">Mendukung multi-upload · PNG, JPG, WEBP, GIF, ICO, SVG (maks. 3 MB per file)</div>
                        <input type="file" id="me-gal-file" hidden multiple accept=".png,.jpg,.jpeg,.webp,.gif,.ico,.svg">
                    </div>
                </div>
            </div>

            <!-- FILTER & SEARCH -->
            <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap:8px;">
                <div class="btn-group btn-group-sm" role="group">
                    <button type="button" class="btn btn-primary" data-gal-filter="all">Semua</button>
                    <button type="button" class="btn btn-outline-secondary" data-gal-filter="icon">⭐ Icon</button>
                    <button type="button" class="btn btn-outline-secondary" data-gal-filter="banner">🖼️ Banner</button>
                    <button type="button" class="btn btn-outline-secondary" data-gal-filter="img">📷 Img</button>
                </div>
                <input type="search" class="form-control form-control-sm" id="me-gal-search" placeholder="🔍 Cari nama gambar..." style="max-width:240px;">
            </div>

            <div class="me-gallery-grid" id="me-gallery-grid"></div>
        </div>
        <input type="file" id="me-replace-file" hidden accept=".png,.jpg,.jpeg,.webp,.gif,.ico,.svg">
    </section>
</div>

<!-- MODAL EDITOR BANNER -->
<div class="modal fade" id="modalBannerEditor" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form class="modal-content" id="form-banner-editor" style="border-radius:16px;overflow:hidden;">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title font-weight-bold" id="bnr-modal-title">Tambah Banner Promo</h6>
                <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="bnr-edit-idx" value="-1">
                <input type="hidden" id="bnr-id" value="">

                <div class="me-preview-box banner-ratio mb-2" id="bnr-modal-preview"></div>
                <div class="d-flex flex-wrap mb-3" style="gap:6px;">
                    <label class="btn btn-primary btn-sm mb-0 font-weight-bold">
                        📤 Upload Gambar Banner
                        <input type="file" id="bnr-file-upload" hidden accept=".jpg,.jpeg,.png,.webp,.gif">
                    </label>
                    <button type="button" class="btn btn-outline-primary btn-sm font-weight-bold" id="btn-bnr-pick-gal">📂 Pilih dari Galeri</button>
                </div>

                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1" for="bnr-image">Path / URL Gambar Banner</label>
                    <input type="text" class="form-control form-control-sm" id="bnr-image" placeholder="uploads/media/... atau https://..." required>
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1" for="bnr-title">Judul Overlay (Opsional)</label>
                    <input type="text" class="form-control form-control-sm" id="bnr-title" placeholder="Contoh: Promo Pasang Baru Gratis Instalasi!">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1" for="bnr-subtitle">Subjudul / Keterangan (Opsional)</label>
                    <input type="text" class="form-control form-control-sm" id="bnr-subtitle" placeholder="Contoh: Internet unlimited mulai Rp 100rb/bulan">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold mb-1" for="bnr-link">Link Saat Banner Diklik (Opsional)</label>
                    <input type="text" class="form-control form-control-sm" id="bnr-link" placeholder="Contoh: https://wa.me/628xxxx">
                </div>
                <div class="custom-control custom-switch mt-2">
                    <input type="checkbox" class="custom-control-input" id="bnr-active" checked>
                    <label class="custom-control-label small font-weight-bold" for="bnr-active">Tampilkan banner ini di Portal</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm font-weight-bold">💾 Simpan Banner</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL PILIH DARI GALERI -->
<div class="modal fade" id="modalGalleryPicker" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content" style="border-radius:16px;overflow:hidden;">
            <div class="modal-header">
                <h6 class="modal-title font-weight-bold">📂 Pilih Gambar dari Galeri</h6>
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="me-picker-grid" id="me-picker-grid"></div>
            </div>
        </div>
    </div>
</div>

<script>
window.DOIT_MEDIA_BOOT = <?= json_encode([
    'apiUrl'   => defined('URL_MEDIA') ? URL_MEDIA : (BASE_URL . '/admin/media'),
    'csrf'     => $csrfToken,
    'settings' => $initState['settings'],
    'resolved' => $initState['resolved'],
    'gallery'  => $initState['gallery'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
</script>
<script src="<?= htmlspecialchars(backend_asset('js/media-editor.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>

</div><!-- /#main-content -->
</body>
</html>
