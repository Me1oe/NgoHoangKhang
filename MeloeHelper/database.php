<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

startAppSession();

function getProductsCollection(): MongoDB\Collection
{
    if (!extension_loaded('mongodb')) {
        throw new RuntimeException('PHP MongoDB extension is not enabled. Enable extension=mongodb in php.ini.');
    }

    $uri = getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017';
    $databaseName = getenv('MONGODB_DATABASE') ?: 'bh_NgoHoangKhang';
    $collectionName = getenv('MONGODB_COLLECTION') ?: 'hanghoa_NgoHoangKhang';

    return (new MongoDB\Client($uri))->selectCollection($databaseName, $collectionName);
}

function getUsersCollection(): MongoDB\Collection
{
    $databaseName = getenv('MONGODB_DATABASE') ?: 'bh_NgoHoangKhang';
    $collectionName = getenv('MONGODB_USERS_COLLECTION') ?: 'users';

    return (new MongoDB\Client(getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017'))
        ->selectCollection($databaseName, $collectionName);
}

function isAdmin(): bool
{
    return ($_SESSION['role'] ?? '') === 'admin';
}

function isLoggedIn(): bool
{
    return isset($_SESSION['username']);
}

function requireAdmin(): void
{
    if (!isAdmin()) {
        header('Location: login.php?next=manage.php');
        exit;
    }
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(mixed $token): bool
{
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function brandFilter(string $brand): array
{
    $filters = [
        'Apple' => [
            '$or' => [
                ['brand' => new MongoDB\BSON\Regex('^(Apple|Iphone)$', 'i')],
                ['name' => new MongoDB\BSON\Regex('^iPhone', 'i')],
            ],
        ],
        'Samsung' => [
            '$or' => [
                ['brand' => new MongoDB\BSON\Regex('^Samsung$', 'i')],
                ['name' => new MongoDB\BSON\Regex('^Samsung', 'i')],
            ],
        ],
        'Xiaomi' => [
            '$and' => [
                [
                    '$or' => [
                        ['brand' => new MongoDB\BSON\Regex('^Xiaomi$', 'i')],
                        ['name' => new MongoDB\BSON\Regex('^Xiaomi', 'i')],
                    ],
                ],
                ['name' => ['$not' => new MongoDB\BSON\Regex('^Samsung', 'i')]],
            ],
        ],
        'Honor' => [
            '$or' => [
                ['brand' => new MongoDB\BSON\Regex('^Honor( Device)?$', 'i')],
                ['name' => new MongoDB\BSON\Regex('^Honor', 'i')],
            ],
        ],
    ];

    return $filters[$brand] ?? ['_id' => null];
}

function displayProductBrand(string $name, string $brand): string
{
    if (preg_match('/^iPhone/i', $name) === 1) {
        return 'Apple';
    }

    if (preg_match('/^Samsung/i', $name) === 1) {
        return 'Samsung';
    }

    if (preg_match('/^Xiaomi/i', $name) === 1) {
        return 'Xiaomi';
    }

    if (preg_match('/^Honor/i', $name) === 1) {
        return 'Honor';
    }

    if (preg_match('/^Honor( Device)?$/i', $brand) === 1) {
        return 'Honor';
    }

    return $brand !== '' ? $brand : 'Điện thoại';
}

function productImage(string $image): string
{
    $imagePath = str_replace('\\', '/', $image);
    if (preg_match('#^images/uploads/[a-f0-9]{32}\.(jpg|webp)$#i', $imagePath) === 1) {
        $relativePath = $imagePath;
    } else {
        $fileName = basename($imagePath);
        $relativePath = 'images/' . $fileName;
    }

    $absolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

    return is_file($absolutePath) ? $relativePath : 'images/product-placeholder.svg';
}

function deleteUploadedProductImage(string $image): void
{
    if (preg_match('#^images/uploads/[a-f0-9]{32}\.(jpg|webp)$#i', $image) !== 1) {
        return;
    }

    $absolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $image);
    if (is_file($absolutePath) && !unlink($absolutePath)) {
        error_log('Unable to delete managed product image: ' . $absolutePath);
    }
}
