<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';
requireAdmin();

$allowedBrands = ['Apple', 'Samsung', 'Xiaomi', 'Honor'];
$brand = isset($_GET['brand']) && is_string($_GET['brand']) ? $_GET['brand'] : '';
$brand = in_array($brand, ['Apple', 'Samsung'], true) ? $brand : '';
$editId = isset($_GET['edit']) && is_string($_GET['edit']) ? $_GET['edit'] : '';
$editProduct = null;
$products = [];
$errors = [];
$databaseError = '';
$flash = $_SESSION['management_flash'] ?? '';
unset($_SESSION['management_flash']);
$formValues = ['name' => '', 'brand' => 'Apple', 'price' => '', 'image' => ''];
$showForm = isset($_GET['add']) || $editId !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $submittedId = isset($_POST['id']) && is_string($_POST['id']) ? $_POST['id'] : '';
    $formValues = [
        'name' => isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '',
        'brand' => isset($_POST['brand']) && is_string($_POST['brand']) ? $_POST['brand'] : '',
        'price' => isset($_POST['price']) && is_string($_POST['price']) ? $_POST['price'] : '',
        'image' => isset($_POST['image']) && is_string($_POST['image']) ? trim($_POST['image']) : '',
    ];

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Phiên thao tác không hợp lệ. Vui lòng tải lại trang.';
    } else {
        try {
            $collection = getProductsCollection();

            if ($action === 'delete') {
                if (preg_match('/^[a-f\d]{24}$/i', $submittedId) !== 1) {
                    $errors[] = 'Mã sản phẩm không hợp lệ.';
                } else {
                    $productToDelete = $collection->findOne(
                        ['_id' => new MongoDB\BSON\ObjectId($submittedId)],
                        ['projection' => ['image' => 1]]
                    );
                    $result = $collection->deleteOne(['_id' => new MongoDB\BSON\ObjectId($submittedId)]);
                    if ($result->getDeletedCount() === 0) {
                        $errors[] = 'Không tìm thấy sản phẩm cần xóa.';
                    } else {
                        deleteUploadedProductImage((string) ($productToDelete['image'] ?? ''));
                        $_SESSION['management_flash'] = 'Đã xóa sản phẩm.';
                        header('Location: manage.php' . ($brand !== '' ? '?brand=' . rawurlencode($brand) : ''));
                        exit;
                    }
                }
            } elseif ($action === 'save') {
                $isUpdate = $submittedId !== '';
                if ($isUpdate && preg_match('/^[a-f\d]{24}$/i', $submittedId) !== 1) {
                    $errors[] = 'Mã sản phẩm không hợp lệ.';
                }
                if ($formValues['name'] === '') {
                    $errors[] = 'Vui lòng nhập tên sản phẩm.';
                }
                if (!in_array($formValues['brand'], $allowedBrands, true)) {
                    $errors[] = 'Vui lòng chọn thương hiệu hợp lệ.';
                }
                if (!is_numeric($formValues['price']) || !is_finite((float) $formValues['price']) || (float) $formValues['price'] <= 0) {
                    $errors[] = 'Giá bán phải là số lớn hơn 0.';
                }

                $imagePath = str_replace('\\', '/', $formValues['image']);
                $imageFile = basename($imagePath);
                $currentProduct = null;
                if ($isUpdate && preg_match('/^[a-f\d]{24}$/i', $submittedId) === 1) {
                    $currentProduct = $collection->findOne(['_id' => new MongoDB\BSON\ObjectId($submittedId)]);
                }

                $fileUpload = $_FILES['image_file'] ?? null;
                $uploadTemporaryPath = null;
                $newUploadPath = null;
                if (is_array($fileUpload) && ($fileUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $uploadError = $fileUpload['error'] ?? UPLOAD_ERR_NO_FILE;
                    if ($uploadError !== UPLOAD_ERR_OK || !is_string($fileUpload['tmp_name'] ?? null)) {
                        $errors[] = 'Không thể tải ảnh lên. Vui lòng chọn lại tệp.';
                    } elseif (($fileUpload['size'] ?? 0) > 5 * 1024 * 1024) {
                        $errors[] = 'Ảnh tải lên không được vượt quá 5 MB.';
                    } else {
                        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                        $mimeType = $fileInfo->file($fileUpload['tmp_name']);
                        $extensionsByMime = ['image/jpeg' => 'jpg', 'image/webp' => 'webp'];
                        if (!is_string($mimeType) || !isset($extensionsByMime[$mimeType])) {
                            $errors[] = 'Chỉ chấp nhận ảnh JPG, JPEG hoặc WebP hợp lệ.';
                        } else {
                            $uploadTemporaryPath = $fileUpload['tmp_name'];
                            $newUploadPath = 'images/uploads/' . bin2hex(random_bytes(16)) . '.' . $extensionsByMime[$mimeType];
                        }
                    }
                }

                $isManagedImage = preg_match('#^images/uploads/[a-f\d]{32}\.(jpg|webp)$#i', $imagePath) === 1;
                if ($imagePath !== '' && !$isManagedImage && ($imageFile === '' || !in_array($imagePath, [$imageFile, 'images/' . $imageFile], true))) {
                    $errors[] = 'Đường dẫn ảnh không hợp lệ.';
                }

                if ($errors === []) {
                    $currentImage = (string) ($currentProduct['image'] ?? '');
                    $imageToSave = $imagePath === ''
                        ? ($isUpdate ? $currentImage : '')
                        : ($isManagedImage ? $imagePath : 'images/' . $imageFile);
                    $uploadedAbsolutePath = null;
                    if ($uploadTemporaryPath !== null && $newUploadPath !== null) {
                        $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'uploads';
                        if (
                            is_link($uploadDirectory)
                            || (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory))
                        ) {
                            throw new RuntimeException('Không thể tạo thư mục lưu ảnh tải lên.');
                        }

                        $uploadedAbsolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $newUploadPath);
                        if (!move_uploaded_file($uploadTemporaryPath, $uploadedAbsolutePath)) {
                            throw new RuntimeException('Không thể lưu ảnh tải lên. Kiểm tra quyền ghi thư mục images/uploads.');
                        }
                        $imageToSave = $newUploadPath;
                    }

                    $values = [
                        'name' => $formValues['name'],
                        'brand' => $formValues['brand'],
                        'price' => (float) $formValues['price'],
                        'image' => $imageToSave,
                        'ngaycapnhat' => new MongoDB\BSON\UTCDateTime((int) round(microtime(true) * 1000)),
                    ];

                    try {
                        if ($isUpdate) {
                            $result = $collection->updateOne(
                                ['_id' => new MongoDB\BSON\ObjectId($submittedId)],
                                ['$set' => $values]
                            );
                            if ($result->getMatchedCount() === 0) {
                                $errors[] = 'Không tìm thấy sản phẩm cần cập nhật.';
                                if ($uploadedAbsolutePath !== null && is_file($uploadedAbsolutePath)) {
                                    deleteUploadedProductImage($newUploadPath);
                                }
                            } else {
                                if ($imageToSave !== $currentImage) {
                                    deleteUploadedProductImage($currentImage);
                                }
                                $_SESSION['management_flash'] = 'Đã cập nhật sản phẩm.';
                            }
                        } else {
                            $collection->insertOne($values);
                            $_SESSION['management_flash'] = 'Đã thêm sản phẩm mới.';
                        }
                    } catch (MongoDB\Driver\Exception\Exception | RuntimeException $saveError) {
                        if ($uploadedAbsolutePath !== null && is_file($uploadedAbsolutePath)) {
                            deleteUploadedProductImage($newUploadPath);
                        }
                        throw $saveError;
                    }

                    if ($errors === []) {
                        header('Location: manage.php');
                        exit;
                    }
                }

                $showForm = true;
                $editId = $submittedId;
            } else {
                $errors[] = 'Thao tác không hợp lệ.';
            }
        } catch (MongoDB\Driver\Exception\Exception | RuntimeException $error) {
            $databaseError = $error->getMessage();
        }
    }
}

try {
    $collection = getProductsCollection();

    if ($editId !== '' && preg_match('/^[a-f\d]{24}$/i', $editId) === 1) {
        $editProduct = $collection->findOne(['_id' => new MongoDB\BSON\ObjectId($editId)]);
        if ($editProduct !== null && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            $formValues = [
                'name' => (string) $editProduct['name'],
                'brand' => displayProductBrand((string) $editProduct['name'], (string) ($editProduct['brand'] ?? '')),
                'price' => (string) $editProduct['price'],
                'image' => (string) ($editProduct['image'] ?? ''),
            ];
        }
        $showForm = true;
    } elseif ($editId !== '' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $errors[] = 'Mã sản phẩm cần sửa không hợp lệ.';
    }

    $filter = $brand !== '' ? brandFilter($brand) : [];
    $products = iterator_to_array($collection->find($filter, ['sort' => ['ngaycapnhat' => -1]]), false);
} catch (MongoDB\Driver\Exception\Exception | RuntimeException $error) {
    $databaseError = $error->getMessage();
}

?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản lý sản phẩm | DJBlackjack Mobile</title>
    <link rel="stylesheet" href="style/style.css">
</head>
<body class="management-page">
    <header class="site-header management-header">
        <h1>Quản lý sản phẩm</h1>
        <nav class="management-toolbar">
            <span>Xin chào, <?= escapeHtml((string) $_SESSION['username']) ?></span>
            <a class="management-button" href="Helper.php">SQL &amp; Excel Helper</a>
            <a class="management-button" href="index.php">Xem cửa hàng</a>
            <form action="logout.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <button class="management-button" type="submit">Đăng xuất</button>
            </form>
        </nav>
    </header>

    <main class="management-wrap">
        <?php if ($databaseError !== ''): ?>
            <div class="management-message error" role="alert">Lỗi MongoDB: <?= escapeHtml($databaseError) ?></div>
        <?php endif; ?>
        <?php if ($flash !== ''): ?>
            <p class="management-message" role="status"><?= escapeHtml((string) $flash) ?></p>
        <?php endif; ?>

        <section class="management-list-section">
            <div class="management-toolbar">
                <a class="management-button primary-button" href="manage.php?add=1#product-form">Thêm mới</a>
                <a class="management-button<?= $brand === '' ? ' is-active' : '' ?>" href="manage.php">Tất cả</a>
                <a class="management-button<?= $brand === 'Apple' ? ' is-active' : '' ?>" href="manage.php?brand=Apple">Apple</a>
                <a class="management-button<?= $brand === 'Samsung' ? ' is-active' : '' ?>" href="manage.php?brand=Samsung">Samsung</a>
                <button class="management-button" type="button" onclick="window.print()">Xuất dữ liệu PDF</button>
            </div>
            <div class="list-heading">
                <h2>Danh sách sản phẩm</h2>
                <p>Sắp xếp theo ngày cập nhật mới nhất</p>
            </div>
            <div class="management-table-wrap">
                <table class="management-table">
                    <thead>
                        <tr>
                            <th>_id</th>
                            <th>Hình ảnh</th>
                            <th>Tên sản phẩm</th>
                            <th>Thương hiệu</th>
                            <th>Giá bán</th>
                            <th>Ngày cập nhật</th>
                            <th class="no-print">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($products === []): ?>
                            <tr><td class="empty-row" colspan="7">Chưa có sản phẩm.</td></tr>
                        <?php else: ?>
                            <?php foreach ($products as $product): ?>
                                <?php $productId = (string) $product['_id']; ?>
                                <tr>
                                    <td><code><?= escapeHtml($productId) ?></code></td>
                                    <td><img class="management-thumbnail" src="<?= escapeHtml(productImage((string) ($product['image'] ?? ''))) ?>" alt="<?= escapeHtml((string) $product['name']) ?>"></td>
                                    <td><?= escapeHtml((string) $product['name']) ?></td>
                                    <td><?= escapeHtml(displayProductBrand((string) $product['name'], (string) ($product['brand'] ?? ''))) ?></td>
                                    <td><?= number_format((float) $product['price'], 0, ',', '.') ?> ₫</td>
                                    <td><?= isset($product['ngaycapnhat']) ? escapeHtml($product['ngaycapnhat']->toDateTime()->format('d/m/Y H:i')) : '—' ?></td>
                                    <td class="no-print">
                                        <div class="row-actions">
                                            <a class="management-button" href="manage.php?edit=<?= rawurlencode($productId) ?>#product-form">Sửa</a>
                                            <form action="manage.php<?= $brand !== '' ? '?brand=' . rawurlencode($brand) : '' ?>" method="post" onsubmit="return confirm('Bạn có chắc muốn xóa sản phẩm này?')">
                                                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= escapeHtml($productId) ?>">
                                                <button class="management-button danger-button" type="submit">Xóa</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($showForm): ?>
            <section id="product-form" class="management-form-section">
                <h2><?= $editId !== '' ? 'Cập nhật sản phẩm' : 'Thêm sản phẩm mới' ?></h2>
                <?php foreach ($errors as $error): ?>
                    <p class="management-message error" role="alert"><?= escapeHtml($error) ?></p>
                <?php endforeach; ?>
                <form class="book-edit-form" action="manage.php<?= $brand !== '' ? '?brand=' . rawurlencode($brand) : '' ?>#product-form" method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= escapeHtml($editId) ?>">
                    <label for="name">Tên sản phẩm
                        <input id="name" name="name" type="text" value="<?= escapeHtml($formValues['name']) ?>" required>
                    </label>
                    <label for="brand">Thương hiệu
                        <select id="brand" name="brand" required>
                            <?php foreach ($allowedBrands as $allowedBrand): ?>
                                <option value="<?= escapeHtml($allowedBrand) ?>"<?= $formValues['brand'] === $allowedBrand ? ' selected' : '' ?>><?= escapeHtml($allowedBrand) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label for="price">Giá bán (₫)
                        <input id="price" name="price" type="number" min="0.01" step="any" value="<?= escapeHtml($formValues['price']) ?>" required>
                    </label>
                    <label for="image">Đường dẫn ảnh có sẵn (tùy chọn)
                        <input id="image" name="image" type="text" value="<?= escapeHtml($formValues['image']) ?>" placeholder="iphone-18-pro.webp">
                        <small>Để trống để giữ ảnh hiện tại khi sửa hoặc dùng ảnh mặc định khi thêm mới.</small>
                    </label>
                    <label for="image-file">Chọn ảnh từ thiết bị (JPG, JPEG, WebP)
                        <input id="image-file" name="image_file" type="file" accept=".jpg,.jpeg,.webp,image/jpeg,image/webp">
                        <small>Tối đa 5 MB. Nếu chọn tệp mới, ảnh tải lên sẽ được ưu tiên.</small>
                    </label>
                    <?php if ($editId !== '' && $formValues['image'] !== ''): ?>
                        <div class="management-image-preview">
                            <span>Ảnh hiện tại</span>
                            <img src="<?= escapeHtml(productImage($formValues['image'])) ?>" alt="Ảnh hiện tại của sản phẩm">
                        </div>
                    <?php endif; ?>
                    <div class="form-actions">
                        <button class="management-button primary-button" type="submit">Lưu sản phẩm</button>
                        <a class="management-button" href="manage.php<?= $brand !== '' ? '?brand=' . rawurlencode($brand) : '' ?>">Hủy</a>
                    </div>
                </form>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
