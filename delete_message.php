<?php
/**
 * API حذف یک یا چند پیام
 * message_id برای یک پیام یا message_ids (با کاما) برای حذف گروهی.
 * حذف گروهی همه یا هیچ است: اگر حتی یک پیام مجاز نباشد چیزی حذف نمی‌شود.
 * چت روم پیشرفته - نسخه 3.0
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'delete_message', 30);
$userId = $access['user_id'];
$roomId = $access['room_id'];
$db = getDB();

$messageIds = requestedMessageIds();

if (!$messageIds) {
    jsonError('شناسه پیام نامعتبر است');
}
if (count($messageIds) > MAX_FORWARD_MESSAGES) {
    jsonError('در هر بار حداکثر ' . MAX_FORWARD_MESSAGES . ' پیام قابل حذف است.');
}

try {
    // پیام‌ها باید متعلق به همین روم باشند؛ مدیر یک روم به پیام روم دیگر دسترسی ندارد
    $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
    $stmt = $db->prepare("
        SELECT id, user_id
        FROM messages
        WHERE id IN ($placeholders) AND room_id = ? AND is_deleted = 0
    ");
    $stmt->execute(array_merge($messageIds, [$roomId]));
    $messages = $stmt->fetchAll();

    if (count($messages) !== count($messageIds)) {
        jsonError('پیام یافت نشد', 404);
    }

    // فقط صاحب پیام یا مدیر همین روم می‌تواند حذف کند
    $isModerator = in_array($access['membership']['role'], ['admin', 'moderator'], true)
        && $access['membership']['type'] !== 'direct';
    $othersMessages = [];
    foreach ($messages as $message) {
        if ((int)$message['user_id'] !== $userId) {
            if (!$isModerator) {
                jsonError('شما مجاز به حذف این پیام نیستید', 403);
            }
            $othersMessages[] = (int)$message['id'];
        }
    }

    $db->beginTransaction();
    // حذف نرم؛ پاکسازی نهایی با scripts/cleanup.php انجام می‌شود
    $update = $db->prepare("UPDATE messages SET is_deleted = 1, deleted_at = NOW(), pinned_at = NULL, pinned_by = NULL WHERE id = :id AND room_id = :room_id");
    foreach ($messageIds as $messageId) {
        $update->execute([':id' => $messageId, ':room_id' => $roomId]);
        recordRoomEvent($roomId, 'message_delete', $messageId, $userId);
        recordRoomEvent($roomId, 'pin', $messageId, $userId);
    }
    $db->commit();

    foreach ($othersMessages as $messageId) {
        logSecurityEvent('message_deleted_by_moderator', $userId, null, [
            'message_id' => $messageId,
            'room_id' => $roomId
        ]);
    }

    jsonSuccess(['message_id' => $messageIds[0], 'deleted' => count($messageIds)], 'پیام حذف شد');

} catch (PDOException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log("Delete message error: " . $e->getMessage());
    jsonError('خطا در حذف پیام', 500);
}
