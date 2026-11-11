<?php
/**
 * صفحه ورود ادمین
 * چت روم پیشرفته - نسخه 2.0
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';

// اگر ادمین لاگین است به پنل برود
if (isAdminLoggedIn()) {
    redirect('admin.php');
}

$error = '';
$db = getDB();

// پردازش فرم ورود
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // اعتبارسنجی CSRF
    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'درخواست نامعتبر است. لطفاً دوباره تلاش کنید.';
    } else {
        $username = cleanInput($_POST['username'] ?? '');
        $password = postString('password');

        $result = attemptLogin('admin', $username, $password);

        if (!$result['account']) {
            $error = $result['error'];
        } else {
            $admin = $result['account'];
            rotateSessionAfterLogin();

            $_SESSION['admin_id'] = (int)$admin['id'];
            $_SESSION['admin_username'] = $admin['username'];
            $_SESSION['admin_session_version'] = (int)$admin['session_version'];

            // بروزرسانی last_login
            $stmt = $db->prepare("UPDATE admins SET last_login = NOW() WHERE id = :id");
            $stmt->execute([':id' => $admin['id']]);

            logSecurityEvent('admin_login', null, $admin['id'], ['username' => $username]);

            redirect('admin.php');
        }
    }
}
?>
<?php echo pageHead('ورود مدیریت'); ?>
<body>
<main class="auth-page">
    <div class="auth-tools"><?php echo themeToggle(); ?></div>
    <div class="auth-card">
        <form method="POST" autocomplete="off">
            <?php echo csrfField(); ?>
            <div class="auth-brand">
                <div class="brand-mark"><?php echo icon('shield'); ?></div>
                <h1>پنل مدیریت</h1>
                <p>فقط برای مدیران سیستم</p>
            </div>

            <?php if ($error): ?>
                <div class="error-message"><?php echo icon('shield'); ?>
                    <?php echo sanitize($error); ?>
                </div>
            <?php endif; ?>

            <div class="field">
                <label for="admin-username">نام کاربری</label>
                <div class="input-wrap"><?php echo icon('user'); ?><input type="text" id="admin-username" name="username" dir="ltr" autocomplete="username" required autofocus></div>
            </div>
            <div class="field">
                <label for="admin-password">رمز عبور</label>
                <div class="input-wrap"><?php echo icon('lock'); ?><input type="password" id="admin-password" name="password" autocomplete="current-password" required></div>
            </div>
            <button type="submit" class="btn btn-primary btn-block">ورود به پنل</button>
        </form>
        <div class="auth-foot">
            <span class="secure-note"><?php echo icon('shield'); ?>تلاش‌های ناموفق ثبت می‌شوند</span>
            <a href="login.php">ورود کاربران</a>
        </div>
    </div>
</main>
</body>
</html>
