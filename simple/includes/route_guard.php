<?php
/**
 * ==========================================================================
 * route_guard.php — Pemblokir Akses Manual ke Path Internal (.php)
 * Path            : simple/includes/route_guard.php
 *
 * Mencegah pengguna mengetik langsung URL seperti:
 *   /simple/app/seller/dashboard.php
 *   /simple/app/admin/mikrotik/pppoe.php
 *   /simple/api/mikrotik.php
 * Bekerja di Apache, Nginx, LiteSpeed, maupun PHP built-in server.
 * ==========================================================================
 */

declare(strict_types=1);

if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
    return;
}

if (!defined('DOIT_ROUTER')) {
    $scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $reqPath    = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');

    $isDirectInternal = preg_match(
        '#/(?:app|includes|partials|data|auth|api|views|sections|actions)/.+\.php$#i',
        $scriptPath
    ) === 1 || preg_match(
        '#/(?:app|includes|partials|data|auth|api|views|sections|actions)/#i',
        $reqPath
    ) === 1;

    if ($isDirectInternal) {
        if (!headers_sent()) {
            http_response_code(404);
            header('Content-Type: text/html; charset=utf-8');
            header('X-Robots-Tag: noindex, nofollow');
        }
        exit('<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>404 Not Found</title></head>'
           . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#cbd5e1;font-family:system-ui,sans-serif;">'
           . '<div style="text-align:center"><h1 style="margin:0;font-size:3rem;color:#f8fafc;">404</h1>'
           . '<p style="margin:.5rem 0 0;color:#94a3b8;">Halaman tidak ditemukan.</p></div></body></html>');
    }
}
