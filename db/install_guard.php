<?php
declare(strict_types=1);

/**
 * install_guard.php — Deteksi apakah database DOiTWiFi (app.sqlite & order.sqlite)
 * sudah dibuat & siap pakai. Jika belum, arahkan ke install.php (Wizard Setup).
 */

if (!function_exists('doitNeedsInstall')) {
    function doitNeedsInstall(): bool
    {
        $rootDir   = dirname(__DIR__);
        $appDb     = $rootDir . '/storage/app.sqlite';
        $orderDb   = $rootDir . '/storage/order.sqlite';

        if (!is_file($appDb) || filesize($appDb) === 0) {
            return true;
        }
        if (!is_file($orderDb) || filesize($orderDb) === 0) {
            return true;
        }

        try {
            $pdo = new PDO('sqlite:' . $appDb);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $hasUsers = (bool) $pdo->query(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name='users' LIMIT 1"
            )->fetchColumn();
            if (!$hasUsers) {
                return true;
            }
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ($adminCount <= 0) {
                return true;
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }
}

if (!function_exists('doitRedirectToInstaller')) {
    function doitRedirectToInstaller(string $basePrefix = ''): never
    {
        $prefix = rtrim(str_replace('\\', '/', $basePrefix), '/');
        $target = ($prefix === '' || $prefix === '.')
            ? '/install.php'
            : ($prefix . '/install.php');
        if (!headers_sent()) {
            header('Location: ' . $target, true, 302);
        }
        exit;
    }
}
