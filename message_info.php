<?php
/**
 * جزئیات پیام: چه کسانی خواندند، چه کسانی واکنش دادند و رأی‌دهندگان نظرسنجی آشکار
 * - «خوانده‌شده توسط» فقط برای فرستنده پیام و فقط وقتی رسید روم فعال است
 * - رأی‌دهندگان فقط برای نظرسنجی غیرناشناس و پس از رأی دادن بیننده یا بسته شدن نظرسنجی
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('GET', 'message_info', 60);
session_write_close();

$userId = $access['user_id'];
$roomId = $access['room_id'];
$messageId = validatePositiveInt($_GET['message_id'] ?? 0);
$db = getDB();

if (!$messageId) {
    jsonError('شناسه پیام نامعتبر است');
}

$person = function ($row) {
    return [
        'id' => (int)$row['id'],
        'name' => $row['name'],
        'initials' => getInitials($row['name']),
        'color' => getAvatarColor($row['name'])
    ];
};

try {
    $stmt = $db->prepare("SELECT id, user_id, message_type FROM messages WHERE id = :id AND room_id = :room AND is_deleted = 0");
    $stmt->execute([':id' => $messageId, ':room' => $roomId]);
    $message = $stmt->fetch();
    if (!$message) {
        jsonError('پیام یافت نشد', 404);
    }

    $readers = null;
    if ((int)$message['user_id'] === $userId && roomHasReceipts($roomId)) {
        $stmt = $db->prepare("
            SELECT u.id, u.name
            FROM users_rooms ur
            JOIN users u ON u.id = ur.user_id AND u.is_active = 1
            WHERE ur.room_id = :room AND ur.user_id <> :viewer AND ur.last_read_message_id >= :message
            ORDER BY u.name
        ");
        $stmt->execute([':room' => $roomId, ':viewer' => $userId, ':message' => $messageId]);
        $readers = array_map($person, $stmt->fetchAll());
    }

    $stmt = $db->prepare("
        SELECT r.emoji, u.id, u.name
        FROM message_reactions r
        JOIN users u ON u.id = r.user_id
        WHERE r.message_id = :message
        ORDER BY r.created_at
    ");
    $stmt->execute([':message' => $messageId]);
    $reactions = [];
    foreach ($stmt->fetchAll() as $row) {
        $reactions[$row['emoji']][] = $person($row);
    }
    $reactionList = [];
    foreach ($reactions as $emoji => $users) {
        $reactionList[] = ['emoji' => (string)$emoji, 'users' => $users];
    }

    $voters = null;
    if ($message['message_type'] === 'poll') {
        $stmt = $db->prepare("SELECT id, is_anonymous, closed_at FROM polls WHERE message_id = :message");
        $stmt->execute([':message' => $messageId]);
        $poll = $stmt->fetch();
        if ($poll && !$poll['is_anonymous']) {
            $stmt = $db->prepare("SELECT 1 FROM poll_votes WHERE poll_id = :poll AND user_id = :viewer LIMIT 1");
            $stmt->execute([':poll' => $poll['id'], ':viewer' => $userId]);
            if ($poll['closed_at'] !== null || $stmt->fetchColumn()) {
                $stmt = $db->prepare("
                    SELECT o.id AS option_id, o.text, u.id, u.name
                    FROM poll_options o
                    LEFT JOIN poll_votes v ON v.option_id = o.id
                    LEFT JOIN users u ON u.id = v.user_id
                    WHERE o.poll_id = :poll
                    ORDER BY o.position, v.created_at
                ");
                $stmt->execute([':poll' => $poll['id']]);
                $byOption = [];
                foreach ($stmt->fetchAll() as $row) {
                    $optionId = (int)$row['option_id'];
                    if (!isset($byOption[$optionId])) {
                        $byOption[$optionId] = ['option_id' => $optionId, 'text' => $row['text'], 'users' => []];
                    }
                    if ($row['id'] !== null) {
                        $byOption[$optionId]['users'][] = $person($row);
                    }
                }
                $voters = array_values($byOption);
            }
        }
    }

    jsonSuccess([
        'message_id' => $messageId,
        'readers' => $readers,
        'reactions' => $reactionList,
        'voters' => $voters
    ]);
} catch (PDOException $e) {
    error_log('Message info error: ' . $e->getMessage());
    jsonError('خطا در دریافت جزئیات پیام.', 500);
}
