<?php
/**
 * فعال‌سازی و مدیریت ورود دومرحله‌ای ادمین
 * کلید تا وقتی ادمین با رمز فعلی و یک کد درست تأیید نکند فقط در session می‌ماند.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireAdminLogin();

$db = getDB();
$adminId = (int)$_SESSION['admin_id'];

$loadAdmin = function () use ($db, $adminId) {
    $stmt = $db->prepare("SELECT * FROM admins WHERE id = :id");
    $stmt->execute([':id' => $adminId]);
    return $stmt->fetch();
};
$admin = $loadAdmin();
$enabled = $admin['totp_enabled_at'] !== null;
$newCodes = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = postString('action');
    $password = postString('password');
    $code = postString('code');

    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        setFlash('error', 'توکن امنیتی نامعتبر است.');
    } elseif (!checkRateLimit('admin_2fa_' . $adminId, 10, 300)) {
        setFlash('error', 'تلاش‌ها بیش از حد مجاز است. چند دقیقه صبر کنید.');
    } elseif (!verifyPassword($password, $admin['password'])) {
        logSecurityEvent('admin_2fa_password_failed', null, $adminId, ['action' => $action]);
        setFlash('error', 'رمز عبور فعلی درست نیست.');
    } elseif ($action === 'enable' && !$enabled) {
        $secret = $_SESSION['pending_totp_secret'] ?? '';
        $step = $secret !== '' ? totpVerify($secret, $code) : false;
        if ($step === false) {
            setFlash('error', 'کد برنامه درست نیست. ساعت گوشی و سرور را بررسی کنید.');
        } else {
            $stmt = $db->prepare("UPDATE admins SET totp_secret = :secret, totp_enabled_at = NOW(), totp_last_step = :step WHERE id = :id");
            $stmt->execute([':secret' => $secret, ':step' => $step, ':id' => $adminId]);
            unset($_SESSION['pending_totp_secret']);
            $newCodes = adminCreateRecoveryCodes($adminId);
            logSecurityEvent('admin_2fa_enabled', null, $adminId);
        }
    } elseif ($action === 'disable' && $enabled) {
        if (adminVerifySecondFactor($admin, $code) === '') {
            setFlash('error', 'کد برنامه یا کد بازیابی درست نیست.');
        } else {
            $db->prepare("UPDATE admins SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL WHERE id = :id")->execute([':id' => $adminId]);
            $db->prepare("DELETE FROM admin_recovery_codes WHERE admin_id = :id")->execute([':id' => $adminId]);
            logSecurityEvent('admin_2fa_disabled', null, $adminId);
            setFlash('success', 'ورود دومرحله‌ای غیرفعال شد.');
        }
    } elseif ($action === 'codes' && $enabled) {
        if (adminVerifySecondFactor($admin, $code) === '') {
            setFlash('error', 'کد برنامه یا کد بازیابی درست نیست.');
        } else {
            $newCodes = adminCreateRecoveryCodes($adminId);
            logSecurityEvent('admin_2fa_recovery_regenerated', null, $adminId);
        }
    }

    // کدهای بازیابی فقط همین یک بار نمایش داده می‌شوند و redirect نمی‌شود
    if ($newCodes === null) {
        redirect('admin-2fa.php');
    }
    $admin = $loadAdmin();
    $enabled = $admin['totp_enabled_at'] !== null;
}

if (!$enabled && empty($_SESSION['pending_totp_secret'])) {
    $_SESSION['pending_totp_secret'] = totpGenerateSecret();
}

$stmt = $db->prepare("SELECT COUNT(*) FROM admin_recovery_codes WHERE admin_id = :id AND used_at IS NULL");
$stmt->execute([':id' => $adminId]);
$remainingCodes = (int)$stmt->fetchColumn();

adminPageStart('ورود دومرحله‌ای', '2fa', true);

if ($newCodes !== null): ?>
<div class="card">
    <h2>کدهای بازیابی</h2>
    <p class="muted-text">این کدها فقط همین یک بار نمایش داده می‌شوند. آن‌ها را جای امنی (مثلاً روی کاغذ) نگه دارید. اگر گوشی در دسترس نبود، هر کد یک بار به جای کد برنامه کار می‌کند.</p>
    <ul class="recovery-codes ltr">
        <?php foreach ($newCodes as $recovery): ?>
        <li><?php echo sanitize($recovery); ?></li>
        <?php endforeach; ?>
    </ul>
    <a class="btn btn-primary" href="admin-2fa.php">ذخیره کردم</a>
</div>
<?php elseif ($enabled): ?>
<div class="card">
    <h2><?php echo icon('shield'); ?> ورود دومرحله‌ای فعال است</h2>
    <p class="muted-text">فعال از <?php echo sanitize(jdate('Y/m/d H:i', strtotime($admin['totp_enabled_at']))); ?> — <?php echo (int)$remainingCodes; ?> کد بازیابی استفاده‌نشده</p>
</div>

<div class="card">
    <h2>کدهای بازیابی تازه</h2>
    <p class="muted-text">کدهای قبلی باطل می‌شوند.</p>
    <form method="POST" autocomplete="off">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="codes">
        <div class="form-row">
            <div class="form-group"><label for="codes-password">رمز عبور فعلی</label><input type="password" id="codes-password" name="password" required autocomplete="current-password"></div>
            <div class="form-group"><label for="codes-code">کد برنامه</label><input type="text" id="codes-code" name="code" dir="ltr" inputmode="numeric" required autocomplete="one-time-code"></div>
        </div>
        <button type="submit" class="btn btn-secondary">ساخت کدهای تازه</button>
    </form>
</div>

<div class="card">
    <h2>غیرفعال کردن</h2>
    <form method="POST" autocomplete="off">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="disable">
        <div class="form-row">
            <div class="form-group"><label for="disable-password">رمز عبور فعلی</label><input type="password" id="disable-password" name="password" required autocomplete="current-password"></div>
            <div class="form-group"><label for="disable-code">کد برنامه یا کد بازیابی</label><input type="text" id="disable-code" name="code" dir="ltr" required autocomplete="one-time-code"></div>
        </div>
        <button type="submit" class="btn btn-danger">غیرفعال کردن ورود دومرحله‌ای</button>
    </form>
</div>
<?php else:
    $secret = $_SESSION['pending_totp_secret'];
    $uri = totpUri($secret, $admin['username'], 'ChatRoom');
?>
<div class="card">
    <h2>فعال‌سازی</h2>
    <ol class="steps">
        <li>یک برنامه احراز هویت مثل Google Authenticator، Aegis یا FreeOTP روی گوشی نصب کنید (به اینترنت نیاز ندارد).</li>
        <li>کد QR را اسکن کنید یا کلید زیر را دستی وارد کنید.</li>
        <li>کد ۶ رقمی برنامه و رمز فعلی خود را وارد کنید.</li>
    </ol>
    <div class="totp-setup">
        <div class="qr-box"><?php echo qrSvg($uri, 200); ?></div>
        <div>
            <div class="form-group">
                <label for="totp-secret">کلید دستی</label>
                <input type="text" id="totp-secret" class="ltr mono" readonly value="<?php echo sanitize(trim(chunk_split($secret, 4, ' '))); ?>">
            </div>
            <form method="POST" autocomplete="off">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="enable">
                <div class="form-group"><label for="enable-code">کد برنامه</label><input type="text" id="enable-code" name="code" dir="ltr" inputmode="numeric" maxlength="6" required autocomplete="one-time-code"></div>
                <div class="form-group"><label for="enable-password">رمز عبور فعلی</label><input type="password" id="enable-password" name="password" required autocomplete="current-password"></div>
                <button type="submit" class="btn btn-primary">فعال‌سازی</button>
            </form>
        </div>
    </div>
</div>
<?php endif;
adminPageEnd();
