<?php
/**
 * تخصیص کاربر به روم
 * چت روم پیشرفته - نسخه 2.0
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireAdminLogin();

$db = getDB();
$error = '';
$success = '';

// دریافت لیست کاربران
$stmt = $db->query("SELECT id, name, username FROM users WHERE is_active = 1 ORDER BY name");
$users = $stmt->fetchAll();

// دریافت لیست روم‌ها
$stmt = $db->query("SELECT id, name FROM rooms WHERE is_active = 1 AND type = 'group' ORDER BY name");
$rooms = $stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // بررسی CSRF
    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'توکن امنیتی نامعتبر است.';
    } else {
        $userId = (int)validatePositiveInt($_POST['user_id'] ?? 0);
        $roomId = (int)validatePositiveInt($_POST['room_id'] ?? 0);
        $role = cleanInput($_POST['role'] ?? '');

        // اعتبارسنجی نقش
        $validRoles = ['member', 'moderator', 'admin'];
        if (!in_array($role, $validRoles)) {
            $role = 'member';
        }

        if ($userId <= 0 || $roomId <= 0) {
            $error = 'لطفاً کاربر و روم را انتخاب کنید.';
        } else {
            // بررسی وجود کاربر و روم
            $stmt = $db->prepare("SELECT id FROM users WHERE id = :id AND is_active = 1");
            $stmt->execute([':id' => $userId]);
            $userExists = $stmt->fetch();

            $stmt = $db->prepare("SELECT id FROM rooms WHERE id = :id AND is_active = 1 AND type = 'group'");
            $stmt->execute([':id' => $roomId]);
            $roomExists = $stmt->fetch();

            if (!$userExists || !$roomExists) {
                $error = 'کاربر یا روم نامعتبر است.';
            } else {
                // بررسی عضویت قبلی
                $stmt = $db->prepare("SELECT id FROM users_rooms WHERE user_id = :user_id AND room_id = :room_id");
                $stmt->execute([':user_id' => $userId, ':room_id' => $roomId]);
                $existing = $stmt->fetch();

                if ($existing) {
                    // به‌روزرسانی نقش
                    $stmt = $db->prepare("UPDATE users_rooms SET role = :role WHERE user_id = :user_id AND room_id = :room_id");
                    $result = $stmt->execute([
                        ':role' => $role,
                        ':user_id' => $userId,
                        ':room_id' => $roomId
                    ]);

                    if ($result) {
                        logSecurityEvent('user_room_role_changed', $userId, $_SESSION['admin_id'], [
                            'room_id' => $roomId,
                            'role' => $role
                        ]);
                        $success = 'نقش کاربر در روم به‌روزرسانی شد.';
                    } else {
                        $error = 'خطا در به‌روزرسانی.';
                    }
                } else {
                    // اضافه کردن عضویت جدید
                    $stmt = $db->prepare("
                        INSERT INTO users_rooms (user_id, room_id, role, joined_at)
                        VALUES (:user_id, :room_id, :role, NOW())
                    ");

                    $result = $stmt->execute([
                        ':user_id' => $userId,
                        ':room_id' => $roomId,
                        ':role' => $role
                    ]);

                    if ($result) {
                        logSecurityEvent('user_assigned_to_room', $userId, $_SESSION['admin_id'], [
                            'room_id' => $roomId,
                            'role' => $role
                        ]);
                        $success = 'کاربر با موفقیت به روم اضافه شد.';
                    } else {
                        $error = 'خطا در اضافه کردن کاربر به روم.';
                    }
                }
            }
        }
    }
}

// دریافت عضویت‌های فعلی
$stmt = $db->query("
    SELECT ur.*, u.name as user_name, u.username, r.name as room_name
    FROM users_rooms ur
    JOIN users u ON ur.user_id = u.id
    JOIN rooms r ON ur.room_id = r.id AND r.type = 'group'
    ORDER BY ur.joined_at DESC
    LIMIT 20
");
$assignments = $stmt->fetchAll();
?>
<?php adminPageStart('تخصیص کاربر به روم', 'assign'); ?>
<div class="card">
    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo sanitize($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success"><?php echo sanitize($success); ?></div>
    <?php endif; ?>
    <form method="POST">
        <?php echo csrfField(); ?>
        <div class="form-row">
            <div class="form-group">
                <label for="user_id">کاربر</label>
                <select id="user_id" name="user_id" required>
                    <option value="">انتخاب کاربر</option>
                    <?php foreach ($users as $user): ?>
                        <option value="<?php echo (int)$user['id']; ?>"><?php echo sanitize($user['name']); ?> (<?php echo sanitize($user['username']); ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="room_id">روم</label>
                <select id="room_id" name="room_id" required>
                    <option value="">انتخاب روم</option>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?php echo (int)$room['id']; ?>"><?php echo sanitize($room['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="role">نقش</label>
                <select id="role" name="role">
                    <option value="member">عضو عادی</option>
                    <option value="moderator">مدیر روم</option>
                    <option value="admin">ادمین روم</option>
                </select>
            </div>
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-primary">تخصیص</button></div>
    </form>
</div>

<div class="card">
    <h2>عضویت‌های اخیر</h2>
    <div class="table-wrap">
        <table class="responsive">
            <thead><tr><th>کاربر</th><th>روم</th><th>نقش</th></tr></thead>
            <tbody>
                <?php foreach ($assignments as $a): ?>
                <?php
                $roleText = ['member' => 'عضو', 'moderator' => 'مدیر روم', 'admin' => 'ادمین روم'][$a['role']] ?? $a['role'];
                ?>
                <tr>
                    <td class="cell-main"><?php echo sanitize($a['user_name']); ?></td>
                    <td data-label="روم"><?php echo sanitize($a['room_name']); ?></td>
                    <td data-label="نقش"><?php echo sanitize($roleText); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php adminPageEnd(); ?>
