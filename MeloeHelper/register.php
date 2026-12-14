<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

if (isLoggedIn()) {
    header('Location: ' . (isAdmin() ? 'manage.php' : 'index.php'));
    exit;
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Phiên đăng ký không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } elseif (preg_match('/^[\p{L}\p{N}_.-]{3,30}$/u', $username) !== 1) {
        $error = 'Tên đăng nhập phải dài 3–30 ký tự, chỉ gồm chữ, số, dấu chấm, gạch ngang hoặc gạch dưới.';
    } elseif (strlen($password) < 8) {
        $error = 'Mật khẩu phải có ít nhất 8 ký tự.';
    } elseif (
        ($adminUsername = getenv('ADMIN_USERNAME') ?: '') !== ''
        && strcasecmp($username, $adminUsername) === 0
    ) {
        $error = 'Tên đăng nhập này đã được hệ thống sử dụng.';
    } else {
        try {
            $users = getUsersCollection();
            $users->createIndex(['username' => 1], ['unique' => true]);
            $users->insertOne([
                'username' => $username,
                'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'user',
                'createdAt' => new MongoDB\BSON\UTCDateTime((int) round(microtime(true) * 1000)),
            ]);

            header('Location: login.php?registered=1');
            exit;
        } catch (MongoDB\Driver\Exception\BulkWriteException $error) {
            if ($error->getCode() === 11000) {
                $error = 'Tên đăng nhập đã được sử dụng.';
            } else {
                $error = 'Không thể tạo tài khoản trong MongoDB: ' . $error->getMessage();
            }
        } catch (MongoDB\Driver\Exception\Exception | RuntimeException $databaseError) {
            $error = 'Không thể kết nối MongoDB để tạo tài khoản: ' . $databaseError->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng ký | DJBlackjack Mobile</title>
    <link rel="stylesheet" href="style/style.css">
</head>
<body class="store-page auth-page">
    <header class="site-header store-header">
        <div class="store-header-inner">
            <a class="store-logo" href="index.php" aria-label="DJBlackjack Mobile - Trang chủ">
                <img src="Images/logo.jpg" alt="">
                <span>DJBLACKJACK<span class="store-logo-accent">MOBILE</span></span>
            </a>
            <a class="store-account-link" href="index.php">Về trang chủ</a>
        </div>
    </header>
    <main class="store-main auth-main">
        <section class="auth-card">
            <p class="eyebrow">DJBLACKJACK MOBILE</p>
            <h1>Tạo tài khoản</h1>
            <p class="auth-intro">Đăng ký để tiếp tục sử dụng cửa hàng.</p>
            <?php if ($error !== ''): ?>
                <p class="management-message error" role="alert"><?= escapeHtml($error) ?></p>
            <?php endif; ?>
            <form class="auth-form" action="register.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <label for="username">Tên đăng nhập</label>
                <input id="username" name="username" type="text" value="<?= escapeHtml($username) ?>" minlength="3" maxlength="30" autocomplete="username" required>
                <label for="password">Mật khẩu (ít nhất 8 ký tự)</label>
                <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required>
                <button class="management-button primary-button auth-submit" type="submit">Đăng ký</button>
            </form>
            <p class="auth-switch">Đã có tài khoản? <a href="login.php">Đăng nhập</a></p>
        </section>
    </main>
    <footer class="site-footer store-footer"><p>© <?= date('Y') ?> DJBlackjack Mobile</p></footer>
</body>
</html>
