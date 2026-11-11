<?php
/**
 * اطلاعات گفتگو: اعضا با وضعیت آنلاین و آخرین بازدید، و تنظیم اعلان کاربر
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('GET', 'room_info', 60);
session_write_close();

$userId = $access['user_id'];
$roomId = $access['room_id'];
$db = getDB();

try {
    $stmt = $db->prepare("
        SELECT r.name, r.description, r.type, ur.notify_muted_until,
            (ur.notify_muted_until IS NOT NULL AND ur.notify_muted_until > NOW()) AS notify_muted
        FROM rooms r
        JOIN users_rooms ur ON ur.room_id = r.id AND ur.user_id = :user
        WHERE r.id = :room
    ");
    $stmt->execute([':user' => $userId, ':room' => $roomId]);
    $room = $stmt->fetch();

    // آنلاین‌ها اول، بعد به ترتیب آخرین بازدید
    $stmt = $db->prepare("
        SELECT u.id, u.name, u.username, u.last_seen, ur.role, " . ONLINE_SQL . " AS online
        FROM users_rooms ur
        JOIN users u ON u.id = ur.user_id AND u.is_active = 1
        WHERE ur.room_id = :room
        ORDER BY online DESC, u.last_seen IS NULL, u.last_seen DESC, u.name
        LIMIT 500
    ");
    $stmt->bindValue(':room', $roomId, PDO::PARAM_INT);
    $stmt->bindValue(':online_timeout', ONLINE_TIMEOUT, PDO::PARAM_INT);
    $stmt->execute();

    $members = array_map(function ($row) use ($userId) {
        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'username' => $row['username'],
            'role' => $row['role'],
            'online' => (bool)$row['online'],
            'last_seen' => $row['last_seen'],
            'is_me' => (int)$row['id'] === $userId,
            'initials' => getInitials($row['name']),
            'color' => getAvatarColor($row['name'])
        ];
    }, $stmt->fetchAll());

    $peer = null;
    if ($room['type'] === 'direct') {
        foreach ($members as $member) {
            if (!$member['is_me']) {
                $peer = $member;
            }
        }
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM users_rooms ur JOIN users u ON u.id = ur.user_id AND u.is_active = 1 WHERE ur.room_id = :room");
    $stmt->execute([':room' => $roomId]);

    jsonSuccess([
        'room_id' => $roomId,
        'type' => $room['type'],
        'name' => $peer ? $peer['name'] : $room['name'],
        'description' => $room['type'] === 'group' ? $room['description'] : null,
        'role' => $access['membership']['role'],
        'member_count' => (int)$stmt->fetchColumn(),
        'notify_muted' => (bool)$room['notify_muted'],
        'notify_muted_until' => $room['notify_muted'] ? $room['notify_muted_until'] : null,
        'peer' => $peer,
        'members' => $members
    ]);
} catch (PDOException $e) {
    error_log('Room info error: ' . $e->getMessage());
    jsonError('خطا در دریافت اطلاعات گفتگو.', 500);
}
