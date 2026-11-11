<?php
/**
 * داشبورد مدیریت
 * چت روم پیشرفته - نسخه 2.0
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireAdminLogin();

$db = getDB();

// آمار کلی
$stats = [];

// تعداد کاربران
$stmt = $db->query("SELECT COUNT(*) as total FROM users WHERE is_active = 1");
$stats['users'] = $stmt->fetch()['total'];

// تعداد روم‌ها
$stmt = $db->query("SELECT COUNT(*) as total FROM rooms WHERE is_active = 1 AND type = 'group'");
$stats['rooms'] = $stmt->fetch()['total'];

// تعداد پیام‌ها
$stmt = $db->query("SELECT COUNT(*) as total FROM messages WHERE is_deleted = 0");
$stats['messages'] = $stmt->fetch()['total'];

// کاربران آنلاین
$stmt = $db->prepare("
    SELECT COUNT(*) as total FROM users 
    WHERE is_active = 1 AND status <> 'offline' AND last_seen > DATE_SUB(NOW(), INTERVAL :timeout SECOND)
");
$stmt->execute([':timeout' => ONLINE_TIMEOUT]);
$stats['online'] = $stmt->fetch()['total'];

// لیست کاربران
$stmt = $db->query("
    SELECT u.id, u.name, u.username, u.is_active,
           (SELECT COUNT(*) FROM users_rooms WHERE user_id = u.id) as room_count
    FROM users u 
    ORDER BY u.created_at DESC 
    LIMIT 10
");
$recentUsers = $stmt->fetchAll();

// لیست روم‌ها
$stmt = $db->query("
    SELECT r.*, 
           (SELECT COUNT(*) FROM users_rooms WHERE room_id = r.id) as member_count,
           (SELECT COUNT(*) FROM messages WHERE room_id = r.id AND is_deleted = 0) as message_count
    FROM rooms r 
    WHERE r.type = 'group'
    ORDER BY r.created_at DESC 
    LIMIT 10
");
$recentRooms = $stmt->fetchAll();
?>
<?php adminPageStart('داشبورد', 'dashboard', false, '<a class="btn btn-primary" href="admin-create-user.php">' . icon('plus') . 'کاربر جدید</a>'); ?>
<div class="stats">
    <div class="stat"><div class="ic"><?php echo icon('users'); ?></div><div><b><?php echo number_format($stats['users']); ?></b><span>کل کاربران</span></div></div>
    <div class="stat"><div class="ic"><?php echo icon('hash'); ?></div><div><b><?php echo number_format($stats['rooms']); ?></b><span>کل روم‌ها</span></div></div>
    <div class="stat"><div class="ic"><?php echo icon('chart'); ?></div><div><b><?php echo number_format($stats['messages']); ?></b><span>کل پیام‌ها</span></div></div>
    <div class="stat"><div class="ic"><?php echo icon('bell'); ?></div><div><b><?php echo number_format($stats['online']); ?></b><span>کاربران آنلاین</span></div></div>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-header"><h2>آخرین کاربران</h2><a href="admin-users.php">همه کاربران</a></div>
        <div class="table-wrap">
            <table class="responsive">
                <thead><tr><th>کاربر</th><th>روم‌ها</th><th>وضعیت</th></tr></thead>
                <tbody>
                    <?php foreach ($recentUsers as $u): ?>
                    <tr>
                        <td class="cell-main"><div class="person"><div class="avatar sm" style="background:<?php echo sanitize(getAvatarColor($u['name'])); ?>"><?php echo sanitize(getInitials($u['name'])); ?></div><div><?php echo sanitize($u['name']); ?><small class="ltr"><?php echo sanitize($u['username']); ?></small></div></div></td>
                        <td data-label="روم‌ها"><?php echo (int)$u['room_count']; ?></td>
                        <td>
                            <?php if ($u['is_active']): ?>
                                <span class="badge badge-active">فعال</span>
                            <?php else: ?>
                                <span class="badge badge-inactive">غیرفعال</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h2>آخرین روم‌ها</h2><a href="admin-rooms.php">همه روم‌ها</a></div>
        <div class="table-wrap">
            <table class="responsive">
                <thead><tr><th>روم</th><th>اعضا</th><th>پیام‌ها</th><th>وضعیت</th></tr></thead>
                <tbody>
                    <?php foreach ($recentRooms as $r): ?>
                    <tr>
                        <td class="cell-main"><a href="admin-room-edit.php?id=<?php echo (int)$r['id']; ?>"><?php echo sanitize($r['name']); ?></a></td>
                        <td data-label="اعضا"><?php echo (int)$r['member_count']; ?></td>
                        <td data-label="پیام‌ها"><?php echo number_format($r['message_count']); ?></td>
                        <td>
                            <?php if ($r['is_active']): ?>
                                <span class="badge badge-active">فعال</span>
                            <?php else: ?>
                                <span class="badge badge-inactive">غیرفعال</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php adminPageEnd(); ?>
