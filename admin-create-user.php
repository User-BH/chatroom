<?php
/**
 * ایجاد کاربر جدید
 * چت روم پیشرفته - نسخه 2.0
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireAdminLogin();

$db = getDB();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // بررسی CSRF
    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'توکن امنیتی نامعتبر است.';
    } else {
        $name = cleanInput($_POST['name'] ?? '');
        $username = cleanInput($_POST['username'] ?? '');
        $password = postString('password');
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        // اعتبارسنجی
        $usernameErrors = validateUsername($username);
        $passwordErrors = validatePassword($password);

        if ($name === '') {
            $error = 'نام الزامی است.';
        } elseif (mb_strlen($name, 'UTF-8') > 100) {
            $error = 'نام نباید بیشتر از 100 کاراکتر باشد.';
        } elseif (!empty($usernameErrors)) {
            $error = implode('، ', $usernameErrors);
        } elseif (!empty($passwordErrors)) {
            $error = implode('، ', $passwordErrors);
        } else {
            // بررسی تکراری نبودن نام کاربری
            $stmt = $db->prepare("SELECT id FROM users WHERE username = :username");
            $stmt->execute([':username' => $username]);

            if ($stmt->fetch()) {
                $error = 'این نام کاربری قبلاً استفاده شده است.';
            } else {
                // ایجاد کاربر
                $hashedPassword = hashPassword($password);

                $stmt = $db->prepare("
                    INSERT INTO users (name, username, password, is_active, created_at)
                    VALUES (:name, :username, :password, :is_active, NOW())
                ");

                $result = $stmt->execute([
                    ':name' => $name,
                    ':username' => $username,
                    ':password' => $hashedPassword,
                    ':is_active' => $isActive
                ]);

                if ($result) {
                    $newUserId = $db->lastInsertId();
                    logSecurityEvent('user_created', $newUserId, $_SESSION['admin_id'], [
                        'username' => $username,
                        'name' => $name
                    ]);
                    $success = 'کاربر با موفقیت ایجاد شد.';
                } else {
                    $error = 'خطا در ایجاد کاربر.';
                }
            }
        }
    }
}
?>
<?php adminPageStart('کاربر جدید', 'users', true); ?>
<div class="card">
    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo sanitize($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success"><?php echo sanitize($success); ?></div>
    <?php endif; ?>
    <form method="POST" autocomplete="off">
        <?php echo csrfField(); ?>
        <div class="form-group">
            <label for="name">نام کامل</label>
            <input type="text" id="name" name="name" required maxlength="100" placeholder="مثال: علی محمدی">
        </div>
        <div class="form-group">
            <label for="username">نام کاربری</label>
            <input type="text" id="username" name="username" required pattern="[a-zA-Z0-9_]+" dir="ltr" placeholder="ali_mohammadi">
            <span class="hint">فقط حروف انگلیسی، عدد و _</span>
        </div>
        <div class="form-group">
            <label for="password">رمز عبور</label>
            <input type="password" id="password" name="password" required autocomplete="new-password">
            <span class="hint">حداقل ۸ کاراکتر، شامل حرف بزرگ، حرف کوچک و عدد</span>
        </div>
        <div class="form-group checkbox-group">
            <input type="checkbox" name="is_active" id="is_active" checked>
            <label for="is_active">حساب فعال باشد</label>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">ایجاد کاربر</button>
            <a class="btn btn-secondary" href="admin-users.php">انصراف</a>
        </div>
    </form>
</div>
<?php adminPageEnd(); ?>
