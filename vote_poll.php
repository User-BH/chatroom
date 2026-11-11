<?php
/**
 * رأی دادن، پس گرفتن رأی و بستن نظرسنجی
 *   action=vote با option_ids (با کاما)؛ رأی قبلی جایگزین می‌شود
 *   action=retract رأی کاربر را پاک می‌کند
 *   action=close فقط سازنده یا مدیر روم (در گفتگوی خصوصی هر دو طرف)
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'vote_poll', 30);
$userId = $access['user_id'];
$roomId = $access['room_id'];
$messageId = validatePositiveInt($_POST['message_id'] ?? 0);
$action = postString('action');

if (!$messageId || !in_array($action, ['vote', 'retract', 'close'], true)) {
    jsonError('درخواست نامعتبر است.');
}

$db = getDB();

try {
    $db->beginTransaction();
    // قفل ردیف نظرسنجی تا بستن و رأی همزمان با هم تداخل نکنند
    $stmt = $db->prepare("
        SELECT p.id, p.allows_multiple, p.created_by, p.closed_at
        FROM polls p
        JOIN messages m ON m.id = p.message_id AND m.room_id = :room AND m.is_deleted = 0
        WHERE p.message_id = :message
        FOR UPDATE
    ");
    $stmt->execute([':room' => $roomId, ':message' => $messageId]);
    $poll = $stmt->fetch();

    if (!$poll) {
        $db->rollBack();
        jsonError('نظرسنجی یافت نشد.', 404);
    }
    if ($poll['closed_at'] !== null) {
        $db->rollBack();
        jsonError('این نظرسنجی بسته شده است.', 409);
    }
    $pollId = (int)$poll['id'];

    if ($action === 'close') {
        $canClose = (int)$poll['created_by'] === $userId
            || $access['membership']['type'] === 'direct'
            || in_array($access['membership']['role'], ['admin', 'moderator'], true);
        if (!$canClose) {
            $db->rollBack();
            jsonError('فقط سازنده نظرسنجی یا مدیر روم می‌تواند آن را ببندد.', 403);
        }
        $db->prepare("UPDATE polls SET closed_at = NOW() WHERE id = :id")->execute([':id' => $pollId]);
    } elseif ($action === 'retract') {
        $db->prepare("DELETE FROM poll_votes WHERE poll_id = :poll AND user_id = :user")->execute([':poll' => $pollId, ':user' => $userId]);
    } else {
        $optionIds = [];
        foreach (explode(',', postString('option_ids')) as $part) {
            $id = validatePositiveInt(trim($part));
            if ($id) {
                $optionIds[$id] = $id;
            }
        }
        $optionIds = array_values($optionIds);
        if (!$optionIds || (!$poll['allows_multiple'] && count($optionIds) !== 1)) {
            $db->rollBack();
            jsonError($poll['allows_multiple'] ? 'حداقل یک گزینه را انتخاب کنید.' : 'فقط یک گزینه قابل انتخاب است.');
        }
        $placeholders = implode(',', array_fill(0, count($optionIds), '?'));
        $stmt = $db->prepare("SELECT COUNT(*) FROM poll_options WHERE poll_id = ? AND id IN ($placeholders)");
        $stmt->execute(array_merge([$pollId], $optionIds));
        if ((int)$stmt->fetchColumn() !== count($optionIds)) {
            $db->rollBack();
            jsonError('گزینه نامعتبر است.');
        }
        $db->prepare("DELETE FROM poll_votes WHERE poll_id = :poll AND user_id = :user")->execute([':poll' => $pollId, ':user' => $userId]);
        $insert = $db->prepare("INSERT INTO poll_votes (poll_id, option_id, user_id) VALUES (:poll, :option, :user)");
        foreach ($optionIds as $optionId) {
            $insert->execute([':poll' => $pollId, ':option' => $optionId, ':user' => $userId]);
        }
    }

    // نتیجه تازه با رویداد ویرایش به همه اعضا می‌رسد
    recordRoomEvent($roomId, 'message_edit', $messageId, $userId);
    $db->commit();
} catch (PDOException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Vote poll error: ' . $e->getMessage());
    jsonError('خطا در ثبت رأی.', 500);
}

$stmt = $db->prepare(MESSAGE_SELECT . " WHERE m.id = :id");
$stmt->execute([':id' => $messageId]);
$messages = serializeMessages($stmt->fetchAll(), $userId, $access['membership']);

jsonSuccess(['message' => $messages[0] ?? null], $action === 'close' ? 'نظرسنجی بسته شد.' : 'ثبت شد.');
