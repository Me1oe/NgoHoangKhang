<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

$brand = isset($_GET['brand']) && is_string($_GET['brand']) ? $_GET['brand'] : '';
$brands = ['Apple', 'Samsung', 'Xiaomi', 'Honor'];
$brand = in_array($brand, $brands, true) ? $brand : '';
$search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$products = [];
$featured = [];
$databaseError = '';

try {
    $collection = getProductsCollection();

    if ($brand !== '' || $search !== '') {
        $filters = [];
        if ($brand !== '') {
            $filters[] = brandFilter($brand);
        }
        if ($search !== '') {
            $filters[] = ['name' => new MongoDB\BSON\Regex(preg_quote($search), 'i')];
        }

        $filter = count($filters) > 1 ? ['$and' => $filters] : $filters[0];
        $products = iterator_to_array(
            $collection->find($filter, ['sort' => ['ngaycapnhat' => -1]]),
            false
        );
    } else {
        foreach ($brands as $featuredBrand) {
            $featured[$featuredBrand] = iterator_to_array(
                $collection->find(
                    brandFilter($featuredBrand),
                    ['sort' => ['ngaycapnhat' => -1], 'limit' => 3]
                ),
                false
            );
        }
    }
} catch (MongoDB\Driver\Exception\Exception | RuntimeException $error) {
    $databaseError = $error->getMessage();
}

$pageTitle = $brand !== '' ? $brand . ' - Điện thoại' : ($search !== '' ? 'Tìm kiếm sản phẩm' : 'Điện thoại chính hãng');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escapeHtml($pageTitle) ?> | DJBlackjack Mobile</title>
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
                <a href="index.php"<?= $brand === '' && $search === '' ? ' aria-current="page"' : '' ?>>Trang chủ</a>
                <?php foreach ($brands as $menuBrand): ?>
                    <a href="index.php?brand=<?= rawurlencode($menuBrand) ?>"<?= $brand === $menuBrand ? ' aria-current="page"' : '' ?>><?= escapeHtml($menuBrand) ?></a>
                <?php endforeach; ?>
            </nav>
            <form class="store-search" action="index.php" method="get" role="search">
                <?php if ($brand !== ''): ?>
                    <input type="hidden" name="brand" value="<?= escapeHtml($brand) ?>">
                <?php endif; ?>
                <label class="visually-hidden" for="product-search">Tìm theo tên sản phẩm</label>
                <input id="product-search" name="q" type="search" value="<?= escapeHtml($search) ?>" placeholder="Tìm sản phẩm..." required>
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

    <main class="store-main">
        <?php if ($databaseError !== ''): ?>
            <div class="store-alert" role="alert">
                <strong>Không thể tải dữ liệu sản phẩm từ MongoDB.</strong>
                <span><?= escapeHtml($databaseError) ?></span>
            </div>
        <?php elseif ($brand !== '' || $search !== ''): ?>
            <section class="catalog-heading">
                <p class="eyebrow">DJBLACKJACK MOBILE · SẢN PHẨM</p>
                <h1><?= escapeHtml($brand !== '' ? $brand : 'Kết quả tìm kiếm') ?></h1>
                <?php if ($search !== ''): ?>
                    <p>Kết quả cho “<?= escapeHtml($search) ?>”</p>
                <?php endif; ?>
            </section>
            <?php if ($products === []): ?>
                <p class="empty-state">Không tìm thấy sản phẩm phù hợp.</p>
            <?php else: ?>
                <section class="product-grid" aria-label="Danh sách sản phẩm">
                    <?php foreach ($products as $product): ?>
                        <?php $id = (string) $product['_id']; ?>
                        <article class="product-card">
                            <a class="product-image-link" href="product.php?id=<?= escapeHtml($id) ?>">
                                <img src="<?= escapeHtml(productImage((string) ($product['image'] ?? ''))) ?>" alt="<?= escapeHtml((string) $product['name']) ?>" loading="lazy">
                            </a>
                            <div class="product-card-info">
                                <p class="product-brand"><?= escapeHtml(displayProductBrand((string) $product['name'], (string) ($product['brand'] ?? ''))) ?></p>
                                <h2><a href="product.php?id=<?= escapeHtml($id) ?>"><?= escapeHtml((string) $product['name']) ?></a></h2>
                                <p class="product-price"><?= number_format((float) $product['price'], 0, ',', '.') ?> ₫</p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <section class="store-hero">
                <p class="eyebrow">CÔNG NGHỆ TRONG TẦM TAY</p>
                <h1>Chọn chất riêng.<br><span>Chọn chiếc điện thoại của bạn.</span></h1>
                <p>Khám phá những mẫu điện thoại mới nhất từ Apple, Samsung, Xiaomi và Honor.</p>
                <a class="hero-link" href="index.php?brand=Apple">Khám phá sản phẩm <span aria-hidden="true">→</span></a>
                <div class="hero-orbit hero-orbit-one" aria-hidden="true"></div>
                <div class="hero-orbit hero-orbit-two" aria-hidden="true"></div>
            </section>
            <?php foreach ($featured as $featuredBrand => $brandProducts): ?>
                <section class="brand-section">
                    <div class="section-heading">
                        <div>
                            <p class="eyebrow">BỘ SƯU TẬP</p>
                            <h2><?= escapeHtml($featuredBrand) ?></h2>
                        </div>
                        <a href="index.php?brand=<?= rawurlencode($featuredBrand) ?>">Xem tất cả <span aria-hidden="true">→</span></a>
                    </div>
                    <?php if ($brandProducts === []): ?>
                        <p class="empty-state">Chưa có sản phẩm <?= escapeHtml($featuredBrand) ?>.</p>
                    <?php else: ?>
                        <div class="product-grid">
                            <?php foreach ($brandProducts as $product): ?>
                                <?php $id = (string) $product['_id']; ?>
                                <article class="product-card">
                                    <a class="product-image-link" href="product.php?id=<?= escapeHtml($id) ?>">
                                        <img src="<?= escapeHtml(productImage((string) ($product['image'] ?? ''))) ?>" alt="<?= escapeHtml((string) $product['name']) ?>" loading="lazy">
                                    </a>
                                    <div class="product-card-info">
                                        <p class="product-brand"><?= escapeHtml(displayProductBrand((string) $product['name'], (string) ($product['brand'] ?? ''))) ?></p>
                                        <h3><a href="product.php?id=<?= escapeHtml($id) ?>"><?= escapeHtml((string) $product['name']) ?></a></h3>
                                        <p class="product-price"><?= number_format((float) $product['price'], 0, ',', '.') ?> ₫</p>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>

    <footer class="site-footer store-footer">
        <p>© <?= date('Y') ?> DJBlackjack Mobile · Điện thoại chính hãng</p>
    </footer>
</body>
</html>
