<?php
/**
 * ساخت نظرسنجی در روم
 *   question، options[] (۲ تا POLL_MAX_OPTIONS گزینه یکتا)، anonymous و multiple (0 یا 1)
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'create_poll', 10);
$userId = $access['user_id'];
$roomId = $access['room_id'];

if (isMembershipMuted($access['membership'])) {
    jsonError('شما در این روم ساکت شده‌اید و امکان ارسال پیام ندارید.', 403);
}

$question = trim(preg_replace('/\s+/u', ' ', postString('question')));
if ($question === '' || !mb_check_encoding($question, 'UTF-8') || mb_strlen($question, 'UTF-8') > 300) {
    jsonError('سؤال نظرسنجی باید بین 1 تا 300 کاراکتر باشد.');
}

$rawOptions = $_POST['options'] ?? [];
if (!is_array($rawOptions)) {
    jsonError('گزینه‌ها نامعتبر است.');
}
$options = [];
$seen = [];
foreach ($rawOptions as $option) {
    if (!is_string($option)) {
        jsonError('گزینه‌ها نامعتبر است.');
    }
    $option = trim(preg_replace('/\s+/u', ' ', $option));
    if ($option === '') {
        continue;
    }
    if (!mb_check_encoding($option, 'UTF-8') || mb_strlen($option, 'UTF-8') > 100) {
        jsonError('هر گزینه حداکثر 100 کاراکتر است.');
    }
    $key = mb_strtolower($option, 'UTF-8');
    if (isset($seen[$key])) {
        jsonError('گزینه تکراری مجاز نیست.');
    }
    $seen[$key] = true;
    $options[] = $option;
}
if (count($options) < 2 || count($options) > POLL_MAX_OPTIONS) {
    jsonError('نظرسنجی باید بین 2 تا ' . POLL_MAX_OPTIONS . ' گزینه داشته باشد.');
}

$anonymous = postString('anonymous') !== '0';
$multiple = postString('multiple') === '1';

$db = getDB();
try {
    $db->beginTransaction();
    $stmt = $db->prepare("INSERT INTO messages (room_id, user_id, message, message_type, created_at) VALUES (:room, :user, :question, 'poll', NOW())");
    $stmt->execute([':room' => $roomId, ':user' => $userId, ':question' => $question]);
    $messageId = (int)$db->lastInsertId();
    insertPoll($messageId, $userId, $question, $options, $anonymous, $multiple);
    recordRoomEvent($roomId, 'message_new', $messageId, $userId);
    markOwnMessageRead($userId, $roomId, $messageId);
    $db->commit();
} catch (PDOException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Create poll error: ' . $e->getMessage());
    jsonError('خطا در ساخت نظرسنجی.', 500);
}

clearTyping($roomId, $userId);
updateUserOnlineStatus($userId);
jsonSuccess(['message_id' => $messageId], 'نظرسنجی ساخته شد.');
