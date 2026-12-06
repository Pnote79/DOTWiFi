<?php
declare(strict_types=1);

require_once __DIR__ . '/db/install_guard.php';
if (doitNeedsInstall()) {
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
    if ($base === '.') {
        $base = '';
    }
    doitRedirectToInstaller($base);
}

// Fallback kompatibilitas jika ada klien lama memanggil endpoint AJAX ke index.php?action=...
if (!empty($_GET['action'])) {
    require __DIR__ . '/Tagihan/index.php';
    exit;
}

// Header keamanan standar
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header_remove('X-Powered-By');
}

// Arahkan langsung dari root ke halaman login panel (simple/login -> simple/login.php)
$base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
if ($base === '.') {
    $base = '';
}
$qs = !empty($_SERVER['QUERY_STRING']) ? ('?' . $_SERVER['QUERY_STRING']) : '';

header('Location: ' . $base . '/simple/login' . $qs, true, 302);
exit;
