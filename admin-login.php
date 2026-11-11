<?php
/**
 * صفحه ورود ادمین
 * اگر ورود دومرحله‌ای فعال باشد، پس از رمز عبور کد برنامه احراز هویت یا کد بازیابی خواسته می‌شود.
 * کد اشتباه مثل رمز اشتباه در محدودیت تلاش ورود شمرده می‌شود.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';

// اگر ادمین لاگین است به پنل برود
if (isAdminLoggedIn()) {
    redirect('admin.php');
}

$error = '';
$db = getDB();
$pending = $_SESSION['pending_admin_2fa'] ?? null;
if ($pending && time() - (int)$pending['at'] > PENDING_LOGIN_TTL) {
    unset($_SESSION['pending_admin_2fa']);
    $pending = null;
    $error = 'زمان وارد کردن کد تمام شد. دوباره وارد شوید.';
}

/**
 * پایان ورود موفق ادمین
 * @param array $admin
 * @param array $details
 */
function completeAdminLogin(array $admin, array $details) {
    rotateSessionAfterLogin();
    unset($_SESSION['pending_admin_2fa']);

    $_SESSION['admin_id'] = (int)$admin['id'];
    $_SESSION['admin_username'] = $admin['username'];
    $_SESSION['admin_session_version'] = (int)$admin['session_version'];

    $stmt = getDB()->prepare("UPDATE admins SET last_login = NOW() WHERE id = :id");
    $stmt->execute([':id' => $admin['id']]);

    logSecurityEvent('admin_login', null, $admin['id'], ['username' => $admin['username']] + $details);
    redirect('admin.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $step = postString('step');

    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'درخواست نامعتبر است. لطفاً دوباره تلاش کنید.';
    } elseif ($step === 'cancel') {
        unset($_SESSION['pending_admin_2fa']);
        redirect('admin-login.php');
    } elseif ($step === 'code' && $pending) {
        $ip = getClientIP();
        $stmt = $db->prepare("SELECT * FROM admins WHERE id = :id AND is_active = 1");
        $stmt->execute([':id' => $pending['id']]);
        $admin = $stmt->fetch();

        if (!$admin || $admin['totp_enabled_at'] === null || (int)$admin['session_version'] !== (int)$pending['version']) {
            unset($_SESSION['pending_admin_2fa']);
            redirect('admin-login.php');
        }
        if (isLoginBlocked($ip, $admin['username'], 'admin')) {
            unset($_SESSION['pending_admin_2fa']);
            logSecurityEvent('admin_login_blocked', null, $admin['id'], ['username' => $admin['username'], 'stage' => '2fa']);
            $error = 'تعداد تلاش‌های ورود بیش از حد مجاز است. لطفاً ' . ceil(LOGIN_LOCKOUT_TIME / 60) . ' دقیقه صبر کنید.';
            $pending = null;
        } else {
            $method = adminVerifySecondFactor($admin, postString('code'));
            if ($method === '') {
                logLoginAttempt($ip, $admin['username'], 'admin', false);
                logSecurityEvent('admin_2fa_failed', null, $admin['id'], ['username' => $admin['username']]);
                $error = 'کد وارد شده درست نیست.';
            } else {
                logLoginAttempt($ip, $admin['username'], 'admin', true);
                completeAdminLogin($admin, ['second_factor' => $method]);
            }
        }
    } else {
        $username = cleanInput($_POST['username'] ?? '');
        $password = postString('password');

        $result = attemptLogin('admin', $username, $password);

        if (!$result['account']) {
            $error = $result['error'];
        } elseif ($result['account']['totp_enabled_at'] !== null) {
            // رمز درست است ولی ورود هنوز کامل نیست؛ شناسه session هم عوض می‌شود
            rotateSessionAfterLogin();
            $_SESSION['pending_admin_2fa'] = [
                'id' => (int)$result['account']['id'],
                'version' => (int)$result['account']['session_version'],
                'at' => time()
            ];
            redirect('admin-login.php');
        } else {
            completeAdminLogin($result['account'], []);
        }
    }
}
$pending = $_SESSION['pending_admin_2fa'] ?? null;
?>
<?php echo pageHead('ورود مدیریت'); ?>
<body>
<main class="auth-page">
    <div class="auth-tools"><?php echo themeToggle(); ?></div>
    <div class="auth-card">
        <?php if ($pending): ?>
        <form method="POST" autocomplete="off">
            <?php echo csrfField(); ?>
            <input type="hidden" name="step" value="code">
            <div class="auth-brand">
                <div class="brand-mark"><?php echo icon('key'); ?></div>
                <h1>ورود دومرحله‌ای</h1>
                <p>کد ۶ رقمی برنامه احراز هویت یا یکی از کدهای بازیابی را وارد کنید</p>
            </div>

            <?php if ($error): ?>
                <div class="error-message"><?php echo icon('shield'); ?>
                    <?php echo sanitize($error); ?>
                </div>
            <?php endif; ?>

            <div class="field">
                <label for="admin-code">کد تأیید</label>
                <div class="input-wrap"><?php echo icon('key'); ?><input type="text" id="admin-code" name="code" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus></div>
            </div>
            <button type="submit" class="btn btn-primary btn-block">تأیید و ورود</button>
        </form>
        <form method="POST" class="auth-foot">
            <?php echo csrfField(); ?>
            <input type="hidden" name="step" value="cancel">
            <span class="secure-note"><?php echo icon('shield'); ?>کد هر ۳۰ ثانیه عوض می‌شود</span>
            <button type="submit" class="link-btn">انصراف</button>
        </form>
        <?php else: ?>
        <form method="POST" autocomplete="off">
            <?php echo csrfField(); ?>
            <input type="hidden" name="step" value="password">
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
        <?php endif; ?>
    </div>
</main>
</body>
</html>
