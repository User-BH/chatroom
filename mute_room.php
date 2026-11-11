<?php
/**
 * بی‌صدا کردن اعلان‌های یک گفتگو برای خود کاربر
 *   duration: off | 1h | 8h | 2d | forever
 * این با «ساکت کردن» مدیر (is_muted) فرق دارد و فقط اعلان را خاموش می‌کند.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'mute_room', 30);
session_write_close();

$durations = [
    'off' => null,
    '1h' => 3600,
    '8h' => 8 * 3600,
    '2d' => 2 * 86400,
    // TIMESTAMP در MySQL تا 2038 است
    'forever' => 'forever'
];
$duration = postString('duration');
if (!array_key_exists($duration, $durations)) {
    jsonError('مدت نامعتبر است.');
}

$value = $durations[$duration];
if ($value === null) {
    $sql = "NULL";
} elseif ($value === 'forever') {
    $sql = "'2037-12-31 00:00:00'";
} else {
    $sql = "DATE_ADD(NOW(), INTERVAL " . (int)$value . " SECOND)";
}

try {
    $stmt = getDB()->prepare("UPDATE users_rooms SET notify_muted_until = $sql WHERE user_id = :user AND room_id = :room");
    $stmt->execute([':user' => $access['user_id'], ':room' => $access['room_id']]);
    jsonSuccess([
        'muted' => $value !== null,
        'rooms' => getRoomList($access['user_id'])
    ], $value === null ? 'اعلان‌ها روشن شد.' : 'اعلان‌ها بی‌صدا شد.');
} catch (PDOException $e) {
    error_log('Mute room error: ' . $e->getMessage());
    jsonError('خطا در تنظیم اعلان.', 500);
}
