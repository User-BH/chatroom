<?php
/**
 * ایجاد روم جدید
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
        $description = cleanInput($_POST['description'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($name === '') {
            $error = 'نام روم الزامی است.';
        } elseif (mb_strlen($name, 'UTF-8') < 2 || mb_strlen($name, 'UTF-8') > 100) {
            $error = 'نام روم باید بین 2 تا 100 کاراکتر باشد.';
        } elseif (mb_strlen($description, 'UTF-8') > 2000) {
            $error = 'توضیحات نباید بیشتر از 2000 کاراکتر باشد.';
        } else {
            // بررسی تکراری نبودن نام
            $stmt = $db->prepare("SELECT id FROM rooms WHERE name = :name AND type = 'group'");
            $stmt->execute([':name' => $name]);

            if ($stmt->fetch()) {
                $error = 'روم با این نام قبلاً وجود دارد.';
            } else {
                // ایجاد روم
                $stmt = $db->prepare("
                    INSERT INTO rooms (name, description, is_active, created_by, created_at)
                    VALUES (:name, :description, :is_active, :created_by, NOW())
                ");

                $result = $stmt->execute([
                    ':name' => $name,
                    ':description' => $description,
                    ':is_active' => $isActive,
                    ':created_by' => $_SESSION['admin_id']
                ]);

                if ($result) {
                    $newRoomId = $db->lastInsertId();
                    logSecurityEvent('room_created', null, $_SESSION['admin_id'], [
                        'room_id' => $newRoomId,
                        'room_name' => $name
                    ]);
                    $success = 'روم با موفقیت ایجاد شد.';
                } else {
                    $error = 'خطا در ایجاد روم.';
                }
            }
        }
    }
}
?>
<?php adminPageStart('روم جدید', 'rooms', true); ?>
<div class="card">
    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo sanitize($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success"><?php echo sanitize($success); ?></div>
    <?php endif; ?>
    <form method="POST">
        <?php echo csrfField(); ?>
        <div class="form-group">
            <label for="name">نام روم</label>
            <input type="text" id="name" name="name" required maxlength="100" placeholder="مثال: تیم فنی">
        </div>
        <div class="form-group">
            <label for="description">توضیحات (اختیاری)</label>
            <textarea id="description" name="description" maxlength="2000"></textarea>
        </div>
        <div class="form-group checkbox-group">
            <input type="checkbox" name="is_active" id="is_active" checked>
            <label for="is_active">روم فعال باشد</label>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary">ایجاد روم</button>
            <a class="btn btn-secondary" href="admin-rooms.php">انصراف</a>
        </div>
    </form>
</div>
<?php adminPageEnd(); ?>
