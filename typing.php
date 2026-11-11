<?php
/**
 * اعلام «در حال نوشتن»
 *   state=1 تا TYPING_TTL ثانیه معتبر است و کلاینت هنگام نوشتن آن را تمدید می‌کند
 *   state=0 پاک می‌کند (پاک کردن متن یا ترک روم)
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'typing', 40);
session_write_close();

$userId = $access['user_id'];
$roomId = $access['room_id'];

try {
    if (postString('state') !== '1') {
        clearTyping($roomId, $userId);
        jsonSuccess(['typing' => false]);
    }

    // کاربر ساکت‌شده پیامی نمی‌فرستد و «در حال نوشتن» او هم معنا ندارد
    if (isMembershipMuted($access['membership'])) {
        jsonError('شما در این روم ساکت شده‌اید.', 403);
    }

    $stmt = getDB()->prepare("
        INSERT INTO typing_status (room_id, user_id, updated_at) VALUES (:room, :user, NOW())
        ON DUPLICATE KEY UPDATE updated_at = NOW()
    ");
    $stmt->execute([':room' => $roomId, ':user' => $userId]);
    @touch(EVENT_SIGNAL_FILE);

    jsonSuccess(['typing' => true]);
} catch (PDOException $e) {
    error_log('Typing error: ' . $e->getMessage());
    jsonError('خطا در ثبت وضعیت.', 500);
}
