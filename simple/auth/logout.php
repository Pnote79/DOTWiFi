<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';

Auth::logout();

header('Location: ' . URL_LOGIN);
exit;
