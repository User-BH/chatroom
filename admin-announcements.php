<?php
/**
 * اطلاعیه سراسری: پیامی که بالای صفحه چت همه کاربران نمایش داده می‌شود تا آن را ببندند
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireAdminLogin();

$db = getDB();
$adminId = (int)$_SESSION['admin_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = postString('action');

    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        setFlash('error', 'توکن امنیتی نامعتبر است.');
    } elseif ($action === 'create') {
        $title = trim(cleanInput($_POST['title'] ?? ''));
        $body = trim(postString('body'));
        $level = postString('level') === 'warning' ? 'warning' : 'info';
        $days = postString('days');

        if ($title === '' || mb_strlen($title, 'UTF-8') > 150) {
            setFlash('error', 'عنوان باید بین 1 تا 150 کاراکتر باشد.');
        } elseif ($body === '' || !mb_check_encoding($body, 'UTF-8') || mb_strlen($body, 'UTF-8') > 2000) {
            setFlash('error', 'متن اطلاعیه باید بین 1 تا 2000 کاراکتر باشد.');
        } elseif ($days !== '' && (!ctype_digit($days) || (int)$days < 1 || (int)$days > 365)) {
            setFlash('error', 'مدت نمایش باید بین 1 تا 365 روز باشد یا خالی بماند.');
        } else {
            $expires = $days === '' ? 'NULL' : 'DATE_ADD(NOW(), INTERVAL ' . (int)$days . ' DAY)';
            $stmt = $db->prepare("INSERT INTO announcements (title, body, level, expires_at, created_by) VALUES (:title, :body, :level, $expires, :admin)");
            $stmt->execute([':title' => $title, ':body' => $body, ':level' => $level, ':admin' => $adminId]);
            // کلاینت‌ها در همگام‌سازی بعدی اطلاعیه را می‌گیرند
            @touch(EVENT_SIGNAL_FILE);
            logSecurityEvent('announcement_created', null, $adminId, ['id' => (int)$db->lastInsertId(), 'title' => $title]);
            setFlash('success', 'اطلاعیه منتشر شد.');
        }
    } elseif ($action === 'deactivate') {
        $id = validatePositiveInt($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("UPDATE announcements SET is_active = 0 WHERE id = :id")->execute([':id' => $id]);
            logSecurityEvent('announcement_deactivated', null, $adminId, ['id' => $id]);
            setFlash('success', 'اطلاعیه برداشته شد.');
        }
    }
    redirect('admin-announcements.php');
}

$announcements = $db->query("
    SELECT a.id, a.title, a.body, a.level, a.is_active, a.expires_at, a.created_at,
        (a.is_active = 1 AND (a.expires_at IS NULL OR a.expires_at > NOW())) AS live,
        (SELECT COUNT(*) FROM announcement_dismissals d WHERE d.announcement_id = a.id) AS dismissed
    FROM announcements a
    ORDER BY a.id DESC
    LIMIT 50
")->fetchAll();

adminPageStart('اطلاعیه‌ها', 'announcements');
?>
<div class="grid-2">
    <div class="card">
        <h2>اطلاعیه جدید</h2>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <div class="form-group">
                <label for="title">عنوان</label>
                <input type="text" id="title" name="title" required maxlength="150">
            </div>
            <div class="form-group">
                <label for="body">متن</label>
                <textarea id="body" name="body" rows="4" required maxlength="2000"></textarea>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="level">نوع</label>
                    <select id="level" name="level">
                        <option value="info">اطلاع‌رسانی</option>
                        <option value="warning">هشدار</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="days">مدت نمایش (روز)</label>
                    <input type="number" id="days" name="days" min="1" max="365" placeholder="بدون پایان">
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><?php echo icon('bell'); ?>انتشار برای همه</button>
        </form>
    </div>

    <div class="card">
        <h2>منتشرشده‌ها</h2>
        <div class="table-wrap">
            <table class="responsive">
                <thead><tr><th>عنوان</th><th>وضعیت</th><th>بسته‌شده</th><th>تاریخ</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($announcements as $a): ?>
                    <tr>
                        <td class="cell-main"><?php echo sanitize($a['title']); ?></td>
                        <td data-label="وضعیت"><span class="badge <?php echo $a['live'] ? 'badge-active' : 'badge-muted'; ?>"><?php echo $a['live'] ? 'فعال' : 'پایان یافته'; ?></span></td>
                        <td data-label="بسته‌شده توسط"><?php echo (int)$a['dismissed']; ?> کاربر</td>
                        <td data-label="تاریخ"><?php echo sanitize(jdate('Y/m/d H:i', strtotime($a['created_at']))); ?></td>
                        <td class="actions-cell">
                            <?php if ($a['live']): ?>
                            <form method="POST" class="inline-form">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="deactivate">
                                <input type="hidden" name="id" value="<?php echo (int)$a['id']; ?>">
                                <button type="submit" class="btn btn-secondary btn-small">برداشتن</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$announcements): ?>
                    <tr><td colspan="5" class="muted-text">هنوز اطلاعیه‌ای منتشر نشده است.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php
adminPageEnd();
