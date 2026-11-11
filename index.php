<?php
/**
 * صفحه اصلی
 * چت روم پیشرفته - نسخه 2.0
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';

// اگر کاربر لاگین است به چت برود
if (isUserLoggedIn()) {
    redirect('chat.php');
}

// اگر ادمین لاگین است به پنل برود
if (isAdminLoggedIn()) {
    redirect('admin.php');
}
?>
<?php echo pageHead('خوش آمدید'); ?>
<body>
<main class="auth-page">
    <div class="auth-tools"><?php echo themeToggle(); ?></div>
    <div class="auth-card">
        <div class="auth-brand">
            <?php echo brandMark(); ?>
            <h1><?php echo sanitize(SITE_NAME); ?></h1>
            <p>گفتگوی گروهی و خصوصی روی سرور داخلی</p>
        </div>
        <div class="feature-list">
            <div class="feature-item"><div class="ic"><?php echo icon('shield'); ?></div><div><b>بدون سرویس خارجی</b><span>همه چیز روی همین سرور می‌ماند</span></div></div>
            <div class="feature-item"><div class="ic"><?php echo icon('users'); ?></div><div><b>روم‌ها و گفتگوی خصوصی</b><span>پیام، فایل، تصویر و پیام صوتی</span></div></div>
            <div class="feature-item"><div class="ic"><?php echo icon('lock'); ?></div><div><b>دسترسی فقط برای اعضا</b><span>حساب‌ها را مدیر سیستم می‌سازد</span></div></div>
        </div>
        <div class="auth-actions">
            <a href="login.php" class="btn btn-primary btn-block">ورود به چت</a>
            <a href="admin-login.php" class="btn btn-secondary btn-block">پنل مدیریت</a>
        </div>
    </div>
</main>
</body>
</html>
