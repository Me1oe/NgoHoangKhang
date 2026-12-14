<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

$id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
$product = null;
$databaseError = '';

if (preg_match('/^[a-f\d]{24}$/i', $id) !== 1) {
    http_response_code(404);
} else {
    try {
        $product = getProductsCollection()->findOne(['_id' => new MongoDB\BSON\ObjectId($id)]);
        if ($product === null) {
            http_response_code(404);
        }
    } catch (MongoDB\Driver\Exception\Exception | RuntimeException $error) {
        $databaseError = $error->getMessage();
    }
}

$productName = $product === null ? 'Không tìm thấy sản phẩm' : (string) $product['name'];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escapeHtml($productName) ?> | DJBlackjack Mobile</title>
    <link rel="stylesheet" href="style/style.css">
</head>
<body class="store-page">
    <header class="site-header store-header">
        <div class="store-header-inner">
            <a class="store-logo" href="index.php" aria-label="DJBlackjack Mobile - Trang chủ">
                <img src="Images/logo.jpg" alt="">
                <span>DJBLACKJACK<span class="store-logo-accent">MOBILE</span></span>
            </a>
            <nav class="nav-menu store-nav" aria-label="Menu chính">
                <a href="index.php">Trang chủ</a>
                <a href="index.php?brand=Apple">Apple</a>
                <a href="index.php?brand=Samsung">Samsung</a>
                <a href="index.php?brand=Xiaomi">Xiaomi</a>
                <a href="index.php?brand=Honor">Honor</a>
            </nav>
            <form class="store-search" action="index.php" method="get" role="search">
                <label class="visually-hidden" for="product-search">Tìm theo tên sản phẩm</label>
                <input id="product-search" name="q" type="search" placeholder="Tìm sản phẩm..." required>
                <button type="submit" aria-label="Tìm kiếm">Tìm</button>
            </form>
            <?php if (isLoggedIn()): ?>
                <?php if (isAdmin()): ?>
                    <a class="store-account-link" href="manage.php">Quản lý</a>
                <?php else: ?>
                    <form class="store-logout" action="logout.php" method="post">
                        <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                        <button class="store-account-link" type="submit">Đăng xuất</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <a class="store-account-link" href="login.php">Đăng nhập</a>
            <?php endif; ?>
        </div>
    </header>

    <main class="store-main product-detail-main">
        <?php if ($databaseError !== ''): ?>
            <div class="store-alert" role="alert">
                <strong>Không thể tải dữ liệu sản phẩm từ MongoDB.</strong>
                <span><?= escapeHtml($databaseError) ?></span>
            </div>
        <?php elseif ($product === null): ?>
            <section class="empty-state product-not-found">
                <h1>Không tìm thấy sản phẩm</h1>
                <p>Sản phẩm có thể đã bị xóa hoặc đường dẫn không hợp lệ.</p>
                <a class="back-link" href="index.php">← Quay lại trang chủ</a>
            </section>
        <?php else: ?>
            <a class="back-link" href="index.php">← Quay lại cửa hàng</a>
            <article class="product-detail">
                <div class="product-detail-image">
                    <img src="<?= escapeHtml(productImage((string) ($product['image'] ?? ''))) ?>" alt="<?= escapeHtml((string) $product['name']) ?>">
                </div>
                <div class="product-detail-info">
                    <p class="eyebrow"><?= escapeHtml(displayProductBrand((string) $product['name'], (string) ($product['brand'] ?? ''))) ?></p>
                    <h1><?= escapeHtml((string) $product['name']) ?></h1>
                    <p class="product-detail-price"><?= number_format((float) $product['price'], 0, ',', '.') ?> ₫</p>
                    <p class="product-detail-description">Sản phẩm chính hãng, thiết kế hiện đại cùng hiệu năng mạnh mẽ cho nhu cầu sử dụng mỗi ngày.</p>
                    <?php if (isset($product['ngaycapnhat'])): ?>
                        <p class="product-updated">Cập nhật: <?= escapeHtml($product['ngaycapnhat']->toDateTime()->format('d/m/Y')) ?></p>
                    <?php endif; ?>
                    <a class="purchase-link" href="index.php">Tiếp tục mua sắm</a>
                </div>
            </article>
        <?php endif; ?>
    </main>

    <footer class="site-footer store-footer">
        <p>© <?= date('Y') ?> DJBlackjack Mobile · Điện thoại chính hãng</p>
    </footer>
</body>
</html>
