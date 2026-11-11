<?php
/**
 * تغییر رمز عبور کاربر
 * چت روم پیشرفته - نسخه 2.2
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireUserLogin();

if (!isCurrentAccountValid()) {
    clearUserSession();
    redirect('login.php');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'توکن امنیتی نامعتبر است. لطفاً صفحه را رفرش کنید.';
    } else {
        $error = changeOwnPassword(
            'user',
            (int)$_SESSION['user_id'],
            postString('current_password'),
            postString('new_password'),
            postString('confirm_password')
        );
        if ($error === '') {
            $success = 'رمز عبور تغییر کرد. نشست شما در دستگاه‌های دیگر بسته شد.';
        }
    }
}
?>
<?php echo pageHead('تغییر رمز عبور'); ?>
<body>
<main class="auth-page">
    <div class="auth-tools"><?php echo themeToggle(); ?></div>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="brand-mark"><?php echo icon('key'); ?></div>
            <h1>تغییر رمز عبور</h1>
            <p>پس از تغییر، نشست شما در دستگاه‌های دیگر بسته می‌شود.</p>
        </div>
        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo icon('shield'); ?><span><?php echo sanitize($error); ?></span></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo icon('shield'); ?><span><?php echo sanitize($success); ?></span></div>
        <?php endif; ?>
        <form method="POST" autocomplete="off">
            <?php echo csrfField(); ?>
            <div class="field">
                <label for="current_password">رمز عبور فعلی</label>
                <div class="input-wrap"><?php echo icon('lock'); ?><input type="password" id="current_password" name="current_password" autocomplete="current-password" required></div>
            </div>
            <div class="field">
                <label for="new_password">رمز عبور جدید</label>
                <div class="input-wrap"><?php echo icon('key'); ?><input type="password" id="new_password" name="new_password" autocomplete="new-password" required></div>
                <span class="hint">حداقل ۸ کاراکتر، شامل حرف بزرگ، حرف کوچک و عدد</span>
            </div>
            <div class="field">
                <label for="confirm_password">تکرار رمز عبور جدید</label>
                <div class="input-wrap"><?php echo icon('key'); ?><input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required></div>
            </div>
            <button type="submit" class="btn btn-primary btn-block">تغییر رمز</button>
        </form>
        <div class="auth-foot"><a href="chat.php">بازگشت به چت</a></div>
    </div>
</main>
</body>
</html>
