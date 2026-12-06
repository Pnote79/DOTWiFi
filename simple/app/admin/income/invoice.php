<?php
/**
 * ==========================================================================
 * invoice.php — Preview Invoice / Kwitansi & Generator PDF Native (Tanpa Library)
 * Path        : simple/app/admin/income/invoice.php
 *
 * Mode:
 *   - Default        : Tampilan HTML Invoice rapi + tombol Download PDF, Cetak, Kirim WA
 *   - ?mode=pdf      : Mengeluarkan file PDF 1.4 asli (application/pdf)
 *   - ?mode=pdf&dl=1 : Langsung unduh file .pdf (attachment)
 *
 * Akses:
 *   - Admin yang sedang login, ATAU
 *   - Tautan publik bertanda-tangan HMAC (?d=...&sig=...) agar pelanggan
 *     bisa membuka/mengunduh PDF invoice langsung dari WhatsApp.
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';

session_ensure();

/* ---------- HELPER TANDA TANGAN HMAC ---------- */
function invoiceSigningSecret(): string
{
    $parts = [
        defined('ROUTER_PASS') ? (string) ROUTER_PASS : '',
        defined('ROUTER_HOST') ? (string) ROUTER_HOST : '',
        defined('PAYHOOK_WEBHOOK_SECRET') ? (string) PAYHOOK_WEBHOOK_SECRET : '',
        __DIR__,
        'DOiTWiFi-INV-v1',
    ];
    return hash('sha256', implode('|', $parts));
}

function invoiceEncodePayload(array $data): array
{
    $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $b64  = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    $sig  = hash_hmac('sha256', $b64, invoiceSigningSecret());
    return ['d' => $b64, 'sig' => substr($sig, 0, 32)];
}

function invoiceDecodePayload(string $d, string $sig): ?array
{
    if ($d === '' || $sig === '') {
        return null;
    }
    $expected = substr(hash_hmac('sha256', $d, invoiceSigningSecret()), 0, 32);
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $pad  = str_repeat('=', (4 - strlen($d) % 4) % 4);
    $raw  = base64_decode(strtr($d, '-_', '+/') . $pad, true);
    if ($raw === false) {
        return null;
    }
    $arr = json_decode($raw, true);
    return is_array($arr) ? $arr : null;
}

function invEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function invFmtRp(int $amount): string
{
    return 'Rp ' . number_format($amount, 0, ',', '.');
}

function invCleanPhone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) < 8) {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        return '62' . substr($digits, 1);
    }
    if (!str_starts_with($digits, '62')) {
        return '62' . $digits;
    }
    return $digits;
}

/* ---------- VALIDASI AKSES & AMBIL DATA INVOICE ---------- */
$dParam   = trim((string) ($_GET['d'] ?? ''));
$sigParam = trim((string) ($_GET['sig'] ?? ''));
$isAdmin  = (($_SESSION['role'] ?? '') === 'admin');

$inv = null;
if ($dParam !== '' && $sigParam !== '') {
    $inv = invoiceDecodePayload($dParam, $sigParam);
}

// Fallback admin preview via query langsung jika tidak pakai payload bertanda-tangan
if ($inv === null && $isAdmin && isset($_GET['name'])) {
    $inv = [
        'no'     => trim((string) ($_GET['no'] ?? ('INV-' . date('Ym') . '-' . substr(md5((string) $_GET['name']), 0, 5)))),
        'name'   => trim((string) ($_GET['name'] ?? 'Pelanggan')),
        'host'   => trim((string) ($_GET['host'] ?? '-')),
        'phone'  => trim((string) ($_GET['phone'] ?? '')),
        'due'    => trim((string) ($_GET['due'] ?? date('Y-m-d'))),
        'amount' => max(0, (int) ($_GET['amount'] ?? 0)),
        'paid'   => (($_GET['paid'] ?? '0') === '1'),
        'status' => trim((string) ($_GET['st'] ?? '')),
        'period' => trim((string) ($_GET['period'] ?? date('F Y'))),
        'issued' => date('Y-m-d H:i'),
    ];
    $signed   = invoiceEncodePayload($inv);
    $dParam   = $signed['d'];
    $sigParam = $signed['sig'];
}

if ($inv === null) {
    http_response_code($isAdmin ? 400 : 403);
    exit('Tautan invoice tidak valid atau kedaluwarsa.');
}

$brandDn  = 'DOiT';
$brandNs  = 'WiFi';
$dnsRaw   = defined('HOTSPOT_DNS') ? trim((string) HOTSPOT_DNS) : '';
if ($dnsRaw !== '') {
    if (str_contains($dnsRaw, '@')) {
        [$brandDn, $brandNs] = array_map('trim', explode('@', $dnsRaw, 2));
    } elseif (str_contains($dnsRaw, ' ')) {
        [$brandDn, $brandNs] = array_map('trim', explode(' ', $dnsRaw, 2));
    } elseif (str_contains($dnsRaw, '.')) {
        [$brandDn, $brandNs] = array_map('trim', explode('.', $dnsRaw, 2));
    } else {
        $brandDn = $dnsRaw;
        $brandNs = '';
    }
    if ($brandDn === '') {
        $brandDn = 'DOiT';
        $brandNs = 'WiFi';
    }
}
$brandName = $brandDn . $brandNs;

// Gunakan alamat / tagline bisnis (JANGAN tampilkan nama/IP router agar tidak ter-expose)
$brandTagline = '';
if (function_exists('setting')) {
    $brandTagline = trim((string) (
        setting('invoice_tagline', '')
        ?: setting('company_address', '')
        ?: setting('brand_tagline', '')
    ));
}
if ($brandTagline === '') {
    $brandTagline = 'Layanan Internet Wi-Fi & Broadband Cepat';
}
$invNo      = trim((string) ($inv['no'] ?? 'INV-' . date('Ymd')));
$clientName = trim((string) ($inv['name'] ?? 'Pelanggan'));
$clientHost = trim((string) ($inv['host'] ?? '-')) ?: '-';
$clientPhone= trim((string) ($inv['phone'] ?? ''));
$dueDate    = trim((string) ($inv['due'] ?? '-')) ?: '-';
$amount     = max(0, (int) ($inv['amount'] ?? 0));
$isPaid     = !empty($inv['paid']);
$rawStatus  = strtoupper(trim((string) ($inv['status'] ?? ($isPaid ? 'L' : 'BELUM'))));
$period     = trim((string) ($inv['period'] ?? ''));
if ($period === '') {
    $monthsId = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    $period = ($monthsId[(int) date('n')] ?? date('F')) . ' ' . date('Y');
}
$issuedAt   = trim((string) ($inv['issued'] ?? date('Y-m-d H:i')));
$docTitle   = $isPaid ? 'KWITANSI PEMBAYARAN' : 'INVOICE TAGIHAN';
$statusText = $isPaid ? 'LUNAS (PAID)' : 'BELUM BAYAR (UNPAID)';

$safeFileBase = preg_replace('/[^A-Za-z0-9\-_]+/', '_', ($isPaid ? 'Kwitansi-' : 'Invoice-') . $clientName . '-' . date('Ym')) ?? 'Invoice';
$pdfFilename  = trim($safeFileBase, '_') . '.pdf';

/* ==========================================================================
 * PURE PHP NATIVE PDF 1.4 GENERATOR (ZERO EXTERNAL DEPENDENCIES)
 * ========================================================================== */
function pdfAscii(string $text): string
{
    $clean = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
}

/**
 * Perkiraan lebar string Helvetica (dalam points) untuk perataan kanan yang rapi.
 */
function pdfTextWidth(string $text, float $fontSize, bool $bold = false): float
{
    $narrow = 'ilI1.,:;|!()[]\' ';
    $wide   = 'MWGOQ@#%&';
    $units  = 0.0;
    $len    = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if (str_contains($narrow, $ch)) {
            $units += 0.28;
        } elseif (str_contains($wide, $ch)) {
            $units += 0.78;
        } elseif ($ch >= 'A' && $ch <= 'Z') {
            $units += 0.64;
        } else {
            $units += 0.53;
        }
    }
    return $units * $fontSize * ($bold ? 1.05 : 1.0);
}

function pdfTextCmd(float $x, float $y, string $text, float $size = 10.0, bool $bold = false, string $rgb = '0.06 0.09 0.16', string $align = 'left'): string
{
    $font = $bold ? '/F2' : '/F1';
    if ($align === 'right') {
        $x -= pdfTextWidth($text, $size, $bold);
    } elseif ($align === 'center') {
        $x -= pdfTextWidth($text, $size, $bold) / 2.0;
    }
    return sprintf(
        "BT %s %.2f Tf %s rg %.2f %.2f Td (%s) Tj ET\n",
        $font,
        $size,
        $rgb,
        $x,
        $y,
        pdfAscii($text)
    );
}

function pdfRectCmd(float $x, float $y, float $w, float $h, string $fillRgb = '', string $strokeRgb = '', float $lineW = 0.75): string
{
    $out = '';
    if ($fillRgb !== '') {
        $out .= sprintf("%s rg %.2f %.2f %.2f %.2f re f\n", $fillRgb, $x, $y, $w, $h);
    }
    if ($strokeRgb !== '') {
        $out .= sprintf("%.2f w %s RG %.2f %.2f %.2f %.2f re S\n", $lineW, $strokeRgb, $x, $y, $w, $h);
    }
    return $out;
}

function pdfLineCmd(float $x1, float $y1, float $x2, float $y2, string $strokeRgb = '0.85 0.88 0.92', float $lineW = 0.75): string
{
    return sprintf("%.2f w %s RG %.2f %.2f m %.2f %.2f l S\n", $lineW, $strokeRgb, $x1, $y1, $x2, $y2);
}

function buildInvoicePdf(array $d): string
{
    $pageW = 595.28; // A4 width pt
    $pageH = 841.89; // A4 height pt
    $mL    = 44.0;
    $mR    = $pageW - 44.0;
    $cW    = $mR - $mL;

    $isPaid     = (bool) $d['is_paid'];
    $accentFill = $isPaid ? '0.09 0.64 0.29' : '0.88 0.11 0.28'; // Green vs Rose
    $accentSoft = $isPaid ? '0.92 0.99 0.94' : '1.00 0.94 0.95';
    $navyFill   = '0.06 0.11 0.22';
    $blueFill   = '0.15 0.39 0.92';
    $softBox    = '0.96 0.97 0.99';
    $borderCol  = '0.86 0.89 0.93';
    $textDark   = '0.06 0.09 0.16';
    $textMuted  = '0.39 0.45 0.55';
    $white      = '1 1 1';

    $brandRed   = '0.94 0.27 0.27';

    $s = '';

    // 1. HEADER BANNER (Top of A4: y=718..842)
    $s .= pdfRectCmd(0, 722, $pageW, 120, $navyFill);
    $s .= pdfRectCmd(0, 717, $pageW, 5, $isPaid ? '0.09 0.64 0.29' : $blueFill);

    $dnTxt = (string) ($d['brand_dn'] ?? 'DOiT');
    $nsTxt = (string) ($d['brand_ns'] ?? 'WiFi');
    $s .= pdfTextCmd($mL, 796, $dnTxt, 22, true, $brandRed);
    if ($nsTxt !== '') {
        $dnWidth = pdfTextWidth($dnTxt, 22, true);
        $s .= pdfTextCmd($mL + $dnWidth, 796, $nsTxt, 22, true, $white);
    }
    $s .= pdfTextCmd($mL, 774, $d['tagline'], 10, false, '0.78 0.84 0.94');
    $s .= pdfTextCmd($mL, 756, 'Koneksi Stabil  |  Dukungan Cepat  |  Billing Otomatis', 8.8, false, '0.62 0.70 0.82');

    // Judul Dokumen + Status Badge di kanan header
    $s .= pdfTextCmd($mR, 798, $d['doc_title'], 16, true, $white, 'right');
    $s .= pdfTextCmd($mR, 779, 'No: ' . $d['inv_no'], 9.5, false, '0.82 0.88 0.96', 'right');

    // Badge status warna
    $badgeW = 132.0;
    $badgeH = 22.0;
    $badgeX = $mR - $badgeW;
    $badgeY = 744.0;
    $s .= pdfRectCmd($badgeX, $badgeY, $badgeW, $badgeH, $accentFill);
    $s .= pdfTextCmd($badgeX + $badgeW / 2, $badgeY + 7.5, $d['status_text'], 9.5, true, $white, 'center');

    // 2. KARTU INFO PELANGGAN & DETAIL TAGIHAN (y=585..695)
    $colGap = 14.0;
    $halfW  = ($cW - $colGap) / 2.0;
    $boxY   = 588.0;
    $boxH   = 106.0;

    // Box Kiri: Ditagihkan Kepada
    $s .= pdfRectCmd($mL, $boxY, $halfW, $boxH, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($mL + 14, $boxY + 86, 'DITAGIHKAN KEPADA', 8, true, $textMuted);
    $s .= pdfTextCmd($mL + 14, $boxY + 66, $d['client_name'], 13, true, $textDark);
    $s .= pdfTextCmd($mL + 14, $boxY + 48, 'IP / Target : ' . $d['client_host'], 9.5, false, $textMuted);
    $s .= pdfTextCmd($mL + 14, $boxY + 32, 'WhatsApp    : ' . ($d['client_phone'] !== '' ? $d['client_phone'] : '-'), 9.5, false, $textMuted);
    $s .= pdfTextCmd($mL + 14, $boxY + 16, 'Kategori    : Pelanggan Bulanan', 9.5, false, $textMuted);

    // Box Kanan: Informasi Invoice
    $rx = $mL + $halfW + $colGap;
    $s .= pdfRectCmd($rx, $boxY, $halfW, $boxH, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($rx + 14, $boxY + 86, 'INFORMASI TAGIHAN', 8, true, $textMuted);
    $s .= pdfTextCmd($rx + 14, $boxY + 66, 'Periode', 9.5, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 66, $d['period'], 9.5, true, $textDark, 'right');

    $s .= pdfTextCmd($rx + 14, $boxY + 48, 'Jatuh Tempo', 9.5, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 48, $d['due_date'], 9.5, true, $textDark, 'right');

    $s .= pdfTextCmd($rx + 14, $boxY + 30, 'Tanggal Cetak', 9.5, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 30, $d['issued_at'], 9.5, false, $textDark, 'right');

    $s .= pdfTextCmd($rx + 14, $boxY + 12, 'Status Pembayaran', 9.5, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 12, $isPaid ? 'LUNAS' : 'BELUM BAYAR', 9.5, true, $accentFill, 'right');

    // 3. TABEL RINCIAN ITEM (y=460..564)
    $tblTop = 562.0;
    $s .= pdfRectCmd($mL, $tblTop - 26, $cW, 26, $navyFill);
    $s .= pdfTextCmd($mL + 14, $tblTop - 16.5, 'DESKRIPSI LAYANAN', 8.5, true, $white);
    $s .= pdfTextCmd($mL + 275, $tblTop - 16.5, 'PERIODE', 8.5, true, $white);
    $s .= pdfTextCmd($mL + 375, $tblTop - 16.5, 'STATUS', 8.5, true, $white);
    $s .= pdfTextCmd($mR - 14, $tblTop - 16.5, 'NOMINAL', 8.5, true, $white, 'right');

    // Baris 1
    $rowY = $tblTop - 76;
    $s .= pdfRectCmd($mL, $rowY, $cW, 50, '1 1 1', $borderCol, 0.8);
    $s .= pdfTextCmd($mL + 14, $rowY + 30, 'Langganan Internet Wi-Fi Bulanan', 10.5, true, $textDark);
    $s .= pdfTextCmd($mL + 14, $rowY + 14, 'Akun: ' . $d['client_name'] . ' (' . $d['client_host'] . ')', 8.8, false, $textMuted);
    $s .= pdfTextCmd($mL + 275, $rowY + 22, $d['period'], 9.5, false, $textDark);
    $s .= pdfTextCmd($mL + 375, $rowY + 22, $isPaid ? 'Lunas' : 'Belum Bayar', 9.5, true, $accentFill);
    $s .= pdfTextCmd($mR - 14, $rowY + 22, $d['amount_fmt'], 10.5, true, $textDark, 'right');

    // 4. RINGKASAN TOTAL + STEMPEL STATUS (y=360..465)
    $sumBoxW = 240.0;
    $sumBoxX = $mR - $sumBoxW;
    $sumBoxY = 382.0;

    // Stempel status di sisi kiri
    $s .= pdfRectCmd($mL, $sumBoxY + 10, 225, 74, $accentSoft, $accentFill, 1.4);
    $s .= pdfTextCmd($mL + 112.5, $sumBoxY + 56, $isPaid ? 'PEMBAYARAN LUNAS' : 'MENUNGGU PEMBAYARAN', 11.5, true, $accentFill, 'center');
    $s .= pdfTextCmd(
        $mL + 112.5,
        $sumBoxY + 38,
        $isPaid ? 'Terima kasih, tagihan Anda telah diterima.' : 'Mohon selesaikan sebelum jatuh tempo.',
        8.5,
        false,
        $textMuted,
        'center'
    );
    $s .= pdfTextCmd(
        $mL + 112.5,
        $sumBoxY + 22,
        $isPaid ? 'Dokumen ini sah sebagai bukti pembayaran.' : 'Jatuh Tempo: ' . $d['due_date'],
        8.5,
        true,
        $textDark,
        'center'
    );

    // Box Total di kanan
    $s .= pdfRectCmd($sumBoxX, $sumBoxY + 52, $sumBoxW, 32, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($sumBoxX + 14, $sumBoxY + 64, 'Subtotal', 9.5, false, $textMuted);
    $s .= pdfTextCmd($sumBoxX + $sumBoxW - 14, $sumBoxY + 64, $d['amount_fmt'], 9.5, true, $textDark, 'right');

    $s .= pdfRectCmd($sumBoxX, $sumBoxY + 10, $sumBoxW, 42, $accentFill);
    $s .= pdfTextCmd($sumBoxX + 14, $sumBoxY + 27, $isPaid ? 'TOTAL DIBAYAR' : 'TOTAL TAGIHAN', 9.5, true, $white);
    $s .= pdfTextCmd($sumBoxX + $sumBoxW - 14, $sumBoxY + 25, $d['amount_fmt'], 13.5, true, $white, 'right');

    // 5. CATATAN & FOOTER
    $noteY = 304.0;
    $s .= pdfRectCmd($mL, $noteY, $cW, 56, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($mL + 14, $noteY + 39, 'CATATAN:', 8.5, true, $textDark);
    if ($isPaid) {
        $s .= pdfTextCmd($mL + 14, $noteY + 24, '- Status layanan internet Anda AKTIF. Simpan kwitansi ini sebagai bukti pembayaran resmi.', 8.5, false, $textMuted);
        $s .= pdfTextCmd($mL + 14, $noteY + 11, '- Jika terdapat kendala koneksi, silakan hubungi admin melalui WhatsApp.', 8.5, false, $textMuted);
    } else {
        $s .= pdfTextCmd($mL + 14, $noteY + 24, '- Harap melakukan pembayaran sebelum tanggal jatuh tempo (' . $d['due_date'] . ') untuk menghindari isolir otomatis.', 8.5, false, $textMuted);
        $s .= pdfTextCmd($mL + 14, $noteY + 11, '- Setelah melakukan pembayaran, konfirmasi kepada admin untuk aktivasi layanan.', 8.5, false, $textMuted);
    }

    // Garis & Footer bawah
    $s .= pdfLineCmd($mL, 74, $mR, 74, $borderCol, 0.8);
    $s .= pdfTextCmd($mL, 56, $d['brand'] . ' - Sistem Billing Otomatis', 8.5, true, $textMuted);
    $s .= pdfTextCmd($mR, 56, 'Dicetak pada ' . $d['issued_at'] . ' WIB', 8.5, false, $textMuted, 'right');

    // Susun Objek PDF 1.4
    $objects = [];
    $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[3] = sprintf(
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
        $pageW,
        $pageH
    );
    $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objects[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
    $objects[6] = "<< /Length " . strlen($s) . " >>\nstream\n" . $s . "endstream";

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0 => 0];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $count      = count($objects) + 1;
    $pdf .= "xref\n0 {$count}\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

    return $pdf;
}

$pdfData = [
    'brand'        => $brandName,
    'brand_dn'     => $brandDn,
    'brand_ns'     => $brandNs,
    'tagline'      => $brandTagline,
    'doc_title'    => $docTitle,
    'inv_no'       => $invNo,
    'status_text'  => $statusText,
    'client_name'  => $clientName,
    'client_host'  => $clientHost,
    'client_phone' => $clientPhone,
    'period'       => $period,
    'due_date'     => $dueDate,
    'issued_at'    => $issuedAt,
    'amount_fmt'   => invFmtRp($amount),
    'is_paid'      => $isPaid,
];

/* ---------- OUTPUT PDF LANGSUNG JIKA ?mode=pdf ---------- */
if (strtolower((string) ($_GET['mode'] ?? '')) === 'pdf') {
    $pdfBinary   = buildInvoicePdf($pdfData);
    $disposition = (($_GET['dl'] ?? '0') === '1') ? 'attachment' : 'inline';

    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $disposition . '; filename="' . $pdfFilename . '"');
    header('Content-Length: ' . strlen($pdfBinary));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdfBinary;
    exit;
}

/* ---------- TAMPILAN HTML PREVIEW INVOICE (CLEAN & PRINT-READY) ---------- */
$scheme     = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$hostHeader = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptPath = defined('URL_INVOICE') ? URL_INVOICE : (strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') ?: (BASE_URL . '/invoice'));
$baseQuery  = 'd=' . rawurlencode($dParam) . '&sig=' . rawurlencode($sigParam);
$pdfViewUrl = $scriptPath . '?' . $baseQuery . '&mode=pdf';
$pdfDlUrl   = $scriptPath . '?' . $baseQuery . '&mode=pdf&dl=1';
$fullPdfUrl = $scheme . '://' . $hostHeader . $pdfViewUrl;

$waDigits   = invCleanPhone($clientPhone);
$waMsg      = ($isPaid
    ? "*KWITANSI PEMBAYARAN LUNAS - {$brandName}*\n"
    : "*INVOICE TAGIHAN WI-FI - {$brandName}*\n")
    . "No: {$invNo}\n"
    . "Pelanggan: {$clientName}\n"
    . "Periode: {$period}\n"
    . "Jatuh Tempo: {$dueDate}\n"
    . "Nominal: " . invFmtRp($amount) . "\n"
    . "Status: " . ($isPaid ? "LUNAS" : "BELUM BAYAR") . "\n\n"
    . ($isPaid
        ? "Terima kasih atas pembayarannya. Layanan Anda aktif."
        : "Mohon segera menyelesaikan pembayaran sebelum jatuh tempo.")
    . "\n\nUnduh Invoice PDF:\n{$fullPdfUrl}";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= invEsc($docTitle . ' - ' . $clientName) ?></title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #eef2f6;
            color: #0f172a;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            padding: 20px 14px 40px;
        }
        .action-bar {
            max-width: 780px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .btn-group { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 15px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #0f172a;
            font-size: .84rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: all .15s;
        }
        .btn:hover { filter: brightness(.97); }
        .btn-pdf  { background: linear-gradient(135deg, #2563eb, #0ea5e9); border: 0; color: #fff; }
        .btn-wa   { background: linear-gradient(135deg, #16a34a, #22c55e); border: 0; color: #fff; }

        .sheet {
            max-width: 780px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 18px;
            overflow: hidden;
            box-shadow: 0 18px 42px -16px rgba(15, 23, 42, .18);
            border: 1px solid #e2e8f0;
        }
        .inv-hd {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #ffffff;
            padding: 26px 30px;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 16px;
            border-bottom: 5px solid <?= $isPaid ? '#16a34a' : '#2563eb' ?>;
        }
        .brand { font-size: 1.5rem; font-weight: 900; letter-spacing: .3px; }
        .brand-sub { font-size: .82rem; color: #cbd5e1; margin-top: 4px; }
        .doc-right { text-align: right; }
        .doc-title { font-size: 1.15rem; font-weight: 800; letter-spacing: .5px; }
        .doc-no { font-size: .82rem; color: #cbd5e1; font-family: monospace; margin-top: 3px; }
        .status-pill {
            display: inline-block;
            margin-top: 10px;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: .78rem;
            font-weight: 800;
            letter-spacing: .5px;
            background: <?= $isPaid ? '#16a34a' : '#e11d48' ?>;
            color: #ffffff;
        }

        .inv-body { padding: 26px 30px 30px; }
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
            margin-bottom: 22px;
        }
        @media (max-width: 600px) {
            .info-grid { grid-template-columns: 1fr; }
            .doc-right { text-align: left; }
            .inv-hd, .inv-body { padding: 18px; }
        }
        .info-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 14px 16px;
        }
        .info-lbl { font-size: .7rem; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: .6px; margin-bottom: 8px; }
        .cust-name { font-size: 1.1rem; font-weight: 800; color: #0f172a; margin-bottom: 6px; }
        .kv { display: flex; justify-content: space-between; gap: 8px; font-size: .84rem; margin-top: 5px; }
        .kv span:first-child { color: #64748b; }
        .kv span:last-child { font-weight: 700; color: #0f172a; }

        table.items {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
            margin-bottom: 22px;
        }
        table.items th {
            background: #0f172a;
            color: #ffffff;
            text-align: left;
            padding: 11px 14px;
            font-size: .74rem;
            text-transform: uppercase;
            letter-spacing: .5px;
        }
        table.items td {
            padding: 14px;
            font-size: .88rem;
            border-top: 1px solid #e2e8f0;
        }
        .num { text-align: right; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }

        .total-grid {
            display: grid;
            grid-template-columns: 1fr 270px;
            gap: 16px;
            align-items: stretch;
            margin-bottom: 22px;
        }
        @media (max-width: 600px) { .total-grid { grid-template-columns: 1fr; } }

        .stamp-box {
            border: 2px solid <?= $isPaid ? '#16a34a' : '#e11d48' ?>;
            background: <?= $isPaid ? '#f0fdf4' : '#fff1f2' ?>;
            border-radius: 12px;
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            text-align: center;
        }
        .stamp-title {
            font-size: 1rem;
            font-weight: 900;
            color: <?= $isPaid ? '#16a34a' : '#e11d48' ?>;
            letter-spacing: .4px;
        }
        .stamp-sub { font-size: .78rem; color: #475569; margin-top: 4px; }

        .sum-box {
            border-radius: 12px;
            overflow: hidden;
            border: 1px solid #e2e8f0;
        }
        .sum-row {
            display: flex;
            justify-content: space-between;
            padding: 10px 14px;
            background: #f8fafc;
            font-size: .85rem;
        }
        .sum-total {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 13px 14px;
            background: <?= $isPaid ? 'linear-gradient(135deg,#16a34a,#10b981)' : 'linear-gradient(135deg,#e11d48,#f97316)' ?>;
            color: #ffffff;
            font-weight: 800;
        }
        .sum-total .big { font-size: 1.15rem; font-variant-numeric: tabular-nums; }

        .note-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 13px 16px;
            font-size: .8rem;
            color: #475569;
            line-height: 1.6;
        }
        .inv-foot {
            margin-top: 20px;
            padding-top: 12px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            font-size: .76rem;
            color: #64748b;
        }

        .toast-bar {
            position: fixed;
            bottom: 18px;
            left: 50%;
            transform: translateX(-50%);
            background: #0f172a;
            color: #ffffff;
            padding: 10px 16px;
            border-radius: 10px;
            font-size: .82rem;
            font-weight: 700;
            box-shadow: 0 10px 26px rgba(0, 0, 0, .28);
            display: none;
            z-index: 9999;
        }

        @media print {
            body { background: #fff; padding: 0; }
            .action-bar, .toast-bar { display: none !important; }
            .sheet { box-shadow: none; border: 0; border-radius: 0; max-width: 100%; }
        }
    </style>
</head>
<body>

<div class="action-bar">
    <?php if ($isAdmin): ?>
        <a class="btn" href="<?= invEsc(URL_INCOME_LIST) ?>">← Kembali</a>
    <?php else: ?>
        <span></span>
    <?php endif; ?>

    <div class="btn-group">
        <a class="btn btn-pdf" href="<?= invEsc($pdfDlUrl) ?>">📥 Download PDF</a>
        <button type="button" class="btn" onclick="window.print()">🖨️ Cetak</button>
        <button type="button" class="btn btn-wa" onclick="shareWaPdf()">💬 Kirim PDF ke WA</button>
    </div>
</div>

<article class="sheet">
    <header class="inv-hd">
        <div>
            <div class="brand"><span style="color:#ef4444;"><?= invEsc($brandDn) ?></span><span style="color:#ffffff;"><?= invEsc($brandNs) ?></span></div>
            <div class="brand-sub"><?= invEsc($brandTagline) ?></div>
        </div>
        <div class="doc-right">
            <div class="doc-title"><?= invEsc($docTitle) ?></div>
            <div class="doc-no">No: <?= invEsc($invNo) ?></div>
            <span class="status-pill"><?= invEsc($statusText) ?></span>
        </div>
    </header>

    <div class="inv-body">
        <section class="info-grid">
            <div class="info-box">
                <div class="info-lbl">Ditagihkan Kepada</div>
                <div class="cust-name"><?= invEsc($clientName) ?></div>
                <div class="kv"><span>IP / Target</span><span style="font-family:monospace;"><?= invEsc($clientHost) ?></span></div>
                <div class="kv"><span>WhatsApp</span><span><?= invEsc($clientPhone ?: '-') ?></span></div>
            </div>

            <div class="info-box">
                <div class="info-lbl">Informasi Tagihan</div>
                <div class="kv"><span>Periode</span><span><?= invEsc($period) ?></span></div>
                <div class="kv"><span>Jatuh Tempo</span><span><?= invEsc($dueDate) ?></span></div>
                <div class="kv"><span>Tanggal Cetak</span><span><?= invEsc($issuedAt) ?> WIB</span></div>
                <div class="kv">
                    <span>Status</span>
                    <span style="color:<?= $isPaid ? '#16a34a' : '#e11d48' ?>;"><?= $isPaid ? '✔ LUNAS' : '⏳ BELUM BAYAR' ?></span>
                </div>
            </div>
        </section>

        <table class="items">
            <thead>
                <tr>
                    <th>Deskripsi Layanan</th>
                    <th>Periode</th>
                    <th>Status</th>
                    <th style="text-align:right;">Nominal</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>
                        <strong>Langganan Internet Wi-Fi Bulanan</strong><br>
                        <small style="color:#64748b;">Pelanggan: <?= invEsc($clientName) ?> (<?= invEsc($clientHost) ?>)</small>
                    </td>
                    <td><?= invEsc($period) ?></td>
                    <td style="font-weight:700;color:<?= $isPaid ? '#16a34a' : '#e11d48' ?>;"><?= $isPaid ? 'Lunas' : 'Belum Bayar' ?></td>
                    <td class="num"><?= invEsc(invFmtRp($amount)) ?></td>
                </tr>
            </tbody>
        </table>

        <section class="total-grid">
            <div class="stamp-box">
                <div class="stamp-title"><?= $isPaid ? '✔ PEMBAYARAN LUNAS' : '⏳ MENUNGGU PEMBAYARAN' ?></div>
                <div class="stamp-sub">
                    <?= $isPaid
                        ? 'Terima kasih, pembayaran Anda telah diterima. Dokumen ini sah sebagai bukti bayar.'
                        : 'Mohon selesaikan pembayaran sebelum ' . invEsc($dueDate) . ' agar layanan tetap aktif.' ?>
                </div>
            </div>

            <div class="sum-box">
                <div class="sum-row"><span>Subtotal</span><strong><?= invEsc(invFmtRp($amount)) ?></strong></div>
                <div class="sum-total">
                    <span><?= $isPaid ? 'TOTAL DIBAYAR' : 'TOTAL TAGIHAN' ?></span>
                    <span class="big"><?= invEsc(invFmtRp($amount)) ?></span>
                </div>
            </div>
        </section>

        <div class="note-box">
            <strong>Catatan:</strong><br>
            <?php if ($isPaid): ?>
                • Status layanan internet Anda <strong>AKTIF</strong>. Simpan file PDF ini sebagai bukti pembayaran resmi.<br>
                • Hubungi admin melalui WhatsApp jika memerlukan bantuan teknis.
            <?php else: ?>
                • Harap menyelesaikan tagihan sebelum tanggal jatuh tempo (<strong><?= invEsc($dueDate) ?></strong>) untuk menghindari isolir otomatis.<br>
                • Setelah transfer/bayar, silakan konfirmasi ke admin agar status segera diperbarui menjadi Lunas.
            <?php endif; ?>
        </div>

        <footer class="inv-foot">
            <span><?= invEsc($brandName) ?> · Billing Otomatis</span>
            <span>Dicetak <?= invEsc($issuedAt) ?> WIB</span>
        </footer>
    </div>
</article>

<div class="toast-bar" id="toastBar"></div>

<script>
const PDF_URL      = <?= json_encode($pdfDlUrl) ?>;
const PDF_FILENAME = <?= json_encode($pdfFilename) ?>;
const WA_DIGITS    = <?= json_encode($waDigits) ?>;
const WA_MESSAGE   = <?= json_encode($waMsg) ?>;

function showToast(msg) {
    const el = document.getElementById('toastBar');
    el.textContent = msg;
    el.style.display = 'block';
    setTimeout(() => { el.style.display = 'none'; }, 4200);
}

async function shareWaPdf() {
    // 1. Jika browser mobile mendukung Web Share API file (langsung kirim file .pdf ke WhatsApp!)
    try {
        if (navigator.canShare && navigator.share) {
            const resp = await fetch(PDF_URL);
            const blob = await resp.blob();
            const file = new File([blob], PDF_FILENAME, { type: 'application/pdf' });
            if (navigator.canShare({ files: [file] })) {
                await navigator.share({
                    title: PDF_FILENAME,
                    text: WA_MESSAGE,
                    files: [file]
                });
                return;
            }
        }
    } catch (err) {
        if (err && err.name === 'AbortError') return;
    }

    // 2. Fallback Desktop: otomatis unduh PDF + buka WhatsApp dengan pesan invoice & link PDF
    let phone = WA_DIGITS;
    if (!phone) {
        const input = prompt('Nomor WhatsApp pelanggan belum tercatat. Masukkan No. WA (mis. 08123456789):', '');
        if (!input) return;
        phone = input.replace(/\D+/g, '');
        if (phone.startsWith('0')) phone = '62' + phone.slice(1);
        else if (!phone.startsWith('62')) phone = '62' + phone;
    }

    // Trigger unduh PDF otomatis
    const a = document.createElement('a');
    a.href = PDF_URL;
    a.download = PDF_FILENAME;
    document.body.appendChild(a);
    a.click();
    a.remove();

    showToast('PDF diunduh! Lampirkan file ' + PDF_FILENAME + ' di chat WhatsApp.');
    const waUrl = 'https://wa.me/' + phone + '?text=' + encodeURIComponent(WA_MESSAGE);
    window.open(waUrl, '_blank', 'noopener');
}
</script>
</body>
</html>
