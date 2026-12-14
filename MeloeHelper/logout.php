<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && verifyCsrfToken($_POST['csrf_token'] ?? null)
) {
    $_SESSION = [];
    session_destroy();
}

header('Location: index.php');
exit;
