<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

if (isAdmin()) {
    header('Location: manage.php');
    exit;
}

$error = '';
$username = '';
$registered = isset($_GET['registered']) && $_GET['registered'] === '1';
$next = isset($_GET['next']) && $_GET['next'] === 'manage.php' ? 'manage.php' : 'index.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $next = isset($_POST['next']) && $_POST['next'] === 'manage.php' ? 'manage.php' : 'index.php';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Phiên đăng nhập không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } else {
        $adminUsername = getenv('ADMIN_USERNAME') ?: '';
        $adminPassword = getenv('ADMIN_PASSWORD') ?: '';
        $isAdminUsername = $adminUsername !== '' && hash_equals($adminUsername, $username);

        if ($isAdminUsername && $adminPassword !== '' && hash_equals($adminPassword, $password)) {
            session_regenerate_id(true);
            $_SESSION['username'] = $username;
            $_SESSION['role'] = 'admin';
            header('Location: ' . $next);
            exit;
        }

        if ($isAdminUsername) {
            $error = 'Tên đăng nhập hoặc mật khẩu không chính xác.';
        } else {
            try {
                $account = getUsersCollection()->findOne(['username' => $username]);
                $passwordHash = $account['passwordHash'] ?? '';
                $role = $account['role'] ?? '';

                if (
                    is_string($passwordHash)
                    && $passwordHash !== ''
                    && password_verify($password, $passwordHash)
                    && in_array($role, ['admin', 'user'], true)
                ) {
                    session_regenerate_id(true);
                    $_SESSION['username'] = $username;
                    $_SESSION['role'] = $role;
                    header('Location: ' . ($role === 'admin' ? 'manage.php' : 'index.php'));
                    exit;
                }

                $error = 'Tên đăng nhập hoặc mật khẩu không chính xác.';
            } catch (MongoDB\Driver\Exception\Exception | RuntimeException $databaseException) {
                $error = 'Không thể xác thực tài khoản qua MongoDB: ' . $databaseException->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng nhập | DJBlackjack Mobile</title>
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
            <h1>Đăng nhập</h1>
            <p class="auth-intro">Đăng nhập để tiếp tục sử dụng cửa hàng.</p>
            <?php if ($registered): ?>
                <p class="management-message" role="status">Đăng ký thành công. Bạn có thể đăng nhập.</p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="management-message error" role="alert"><?= escapeHtml($error) ?></p>
            <?php endif; ?>
            <form class="auth-form" action="login.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="next" value="<?= escapeHtml($next) ?>">
                <label for="username">Tên đăng nhập</label>
                <input id="username" name="username" type="text" value="<?= escapeHtml($username) ?>" autocomplete="username" required>
                <label for="password">Mật khẩu</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button class="management-button primary-button auth-submit" type="submit">Đăng nhập</button>
            </form>
            <p class="auth-switch">Chưa có tài khoản? <a href="register.php">Đăng ký</a></p>
        </section>
    </main>
    <footer class="site-footer store-footer"><p>© <?= date('Y') ?> DJBlackjack Mobile</p></footer>
</body>
</html>
