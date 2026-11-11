<?php
/**
 * فوروارد پیام‌ها به روم دیگری که کاربر عضو آن است
 *   room_id: روم مبدأ، message_ids: شناسه‌ها با کاما، target_room_id: روم مقصد
 * فایل‌ها کپی می‌شوند تا حذف یا پاکسازی پیام مبدأ فایل فوروارد‌شده را از بین نبرد.
 * نظرسنجی با همان سؤال و گزینه‌ها ولی بدون رأی کپی می‌شود تا رأی اعضای دو روم قاطی نشود.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'forward', 20);
$userId = $access['user_id'];
$sourceRoomId = $access['room_id'];
$db = getDB();

$messageIds = requestedMessageIds();
$targetRoomId = validatePositiveInt($_POST['target_room_id'] ?? 0);

if (!$messageIds || !$targetRoomId) {
    jsonError('پیام یا مقصد نامعتبر است.');
}
if (count($messageIds) > MAX_FORWARD_MESSAGES) {
    jsonError('در هر بار حداکثر ' . MAX_FORWARD_MESSAGES . ' پیام قابل فوروارد است.');
}

// عضویت در مقصد همان بررسی‌های روم مبدأ را دارد
$target = getCurrentUserMembership($targetRoomId);
if (!$target) {
    jsonError('دسترسی شما به روم مقصد وجود ندارد.', 403);
}
if (isMembershipMuted($target)) {
    jsonError('شما در روم مقصد ساکت شده‌اید.', 403);
}

$placeholders = implode(',', array_fill(0, count($messageIds), '?'));
$stmt = $db->prepare("
    SELECT m.id, m.user_id, m.message, m.message_type, m.file_path, m.file_name, m.file_size, m.file_mime,
        m.forwarded_from_user_id, m.forwarded_from_name, u.name AS sender_name
    FROM messages m
    JOIN users u ON u.id = m.user_id
    WHERE m.id IN ($placeholders) AND m.room_id = ? AND m.is_deleted = 0
    ORDER BY m.id ASC
");
$stmt->execute(array_merge($messageIds, [$sourceRoomId]));
$messages = $stmt->fetchAll();

if (count($messages) !== count($messageIds)) {
    jsonError('پیام یافت نشد', 404);
}
foreach ($messages as $message) {
    if ($message['message_type'] === 'system') {
        jsonError('پیام سیستمی قابل فوروارد نیست.');
    }
}

$fileBytes = array_sum(array_map(function ($m) { return $m['file_path'] ? (int)$m['file_size'] : 0; }, $messages));
if ($fileBytes > 0 && exceedsStorageQuota($userId, $fileBytes)) {
    jsonError('فضای ذخیره فایل شما برای این فوروارد کافی نیست.', 413);
}

$polls = [];
$pollMessageIds = array_map('intval', array_column(array_filter($messages, function ($m) { return $m['message_type'] === 'poll'; }), 'id'));
if ($pollMessageIds) {
    $rows = $db->query("SELECT id, message_id, question, is_anonymous, allows_multiple FROM polls WHERE message_id IN (" . implode(',', $pollMessageIds) . ")")->fetchAll();
    foreach ($rows as $row) {
        $options = $db->prepare("SELECT text FROM poll_options WHERE poll_id = :poll ORDER BY position");
        $options->execute([':poll' => $row['id']]);
        $row['options'] = $options->fetchAll(PDO::FETCH_COLUMN);
        $polls[(int)$row['message_id']] = $row;
    }
}

$copiedFiles = [];
$baseDir = realpath(UPLOAD_DIR);

try {
    $db->beginTransaction();
    $insert = $db->prepare("
        INSERT INTO messages (room_id, user_id, message, message_type, file_path, file_name, file_size, file_mime,
            forwarded_from_user_id, forwarded_from_name, created_at)
        VALUES (:room, :user, :message, :type, :path, :name, :size, :mime, :from_id, :from_name, NOW())
    ");
    $newIds = [];
    foreach ($messages as $message) {
        $relativePath = null;
        if ($message['file_path']) {
            $source = realpath(UPLOAD_DIR . $message['file_path']);
            if ($baseDir === false || $source === false || strpos($source, $baseDir . DIRECTORY_SEPARATOR) !== 0) {
                throw new RuntimeException('source file missing');
            }
            $subDir = date('Y/m/');
            if (!is_dir(UPLOAD_DIR . $subDir) && !mkdir(UPLOAD_DIR . $subDir, 0750, true) && !is_dir(UPLOAD_DIR . $subDir)) {
                throw new RuntimeException('cannot create upload directory');
            }
            $extension = pathinfo($message['file_path'], PATHINFO_EXTENSION);
            $relativePath = $subDir . generateSecureFileName($extension);
            if (!copy($source, UPLOAD_DIR . $relativePath)) {
                throw new RuntimeException('copy failed');
            }
            chmod(UPLOAD_DIR . $relativePath, 0640);
            $copiedFiles[] = UPLOAD_DIR . $relativePath;
        }

        // فوروارد پیام فوروارد‌شده، نام فرستنده اصلی را نگه می‌دارد
        $originalId = $message['forwarded_from_name'] !== null ? $message['forwarded_from_user_id'] : (int)$message['user_id'];
        $originalName = $message['forwarded_from_name'] ?? $message['sender_name'];

        $insert->execute([
            ':room' => $targetRoomId,
            ':user' => $userId,
            ':message' => $message['message'],
            ':type' => $message['message_type'],
            ':path' => $relativePath,
            ':name' => $relativePath ? $message['file_name'] : null,
            ':size' => $relativePath ? $message['file_size'] : null,
            ':mime' => $relativePath ? $message['file_mime'] : null,
            ':from_id' => $originalId,
            ':from_name' => $originalName
        ]);
        $newId = (int)$db->lastInsertId();
        $newIds[] = $newId;

        if (isset($polls[(int)$message['id']])) {
            $poll = $polls[(int)$message['id']];
            insertPoll($newId, $userId, $poll['question'], $poll['options'], (bool)$poll['is_anonymous'], (bool)$poll['allows_multiple']);
        }
        recordRoomEvent($targetRoomId, 'message_new', $newId, $userId);
    }
    markOwnMessageRead($userId, $targetRoomId, max($newIds), false);
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    foreach ($copiedFiles as $path) {
        @unlink($path);
    }
    error_log('Forward error: ' . $e->getMessage());
    jsonError('خطا در فوروارد پیام.', 500);
}

updateUserOnlineStatus($userId);
jsonSuccess(['message_ids' => $newIds, 'target_room_id' => $targetRoomId], 'فوروارد شد.');
