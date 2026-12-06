<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';

session_ensure();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$result = Auth::attempt(
    $_POST['mtUsername'] ?? '',
    $_POST['mtPassword'] ?? '',
    $_POST['csrf'] ?? ''
);

if (!$result['ok']) {
    header('Location: ' . URL_LOGIN . '?error=' . $result['error']);
    exit;
}

header('Location: ' . $result['redirect']);
exit;
