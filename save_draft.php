<?php
/**
 * ذخیره پیش‌نویس روم روی سرور تا در دستگاه‌های دیگر کاربر هم باشد
 * متن خالی پیش‌نویس را پاک می‌کند. با sendBeacon هم صدا زده می‌شود (توکن در فرم).
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'save_draft', 60);
session_write_close();

$userId = $access['user_id'];
$roomId = $access['room_id'];
$text = postString('text');
$replyTo = validatePositiveInt($_POST['reply_to'] ?? 0) ?: null;

if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > MAX_MESSAGE_LENGTH) {
    jsonError('پیش‌نویس بیش از حد طولانی است.');
}

$db = getDB();

try {
    if (trim($text) === '') {
        $text = null;
        $replyTo = null;
    } elseif ($replyTo !== null) {
        $stmt = $db->prepare("SELECT 1 FROM messages WHERE id = :id AND room_id = :room AND is_deleted = 0");
        $stmt->execute([':id' => $replyTo, ':room' => $roomId]);
        if (!$stmt->fetchColumn()) {
            $replyTo = null;
        }
    }

    $stmt = $db->prepare("
        UPDATE users_rooms
        SET draft_text = :text, draft_reply_to = :reply, draft_updated_at = IF(:has_text, NOW(), NULL)
        WHERE user_id = :user AND room_id = :room
    ");
    $stmt->execute([
        ':text' => $text,
        ':reply' => $replyTo,
        ':has_text' => $text === null ? 0 : 1,
        ':user' => $userId,
        ':room' => $roomId
    ]);

    jsonSuccess(['saved' => $text !== null]);
} catch (PDOException $e) {
    error_log('Save draft error: ' . $e->getMessage());
    jsonError('خطا در ذخیره پیش‌نویس.', 500);
}
