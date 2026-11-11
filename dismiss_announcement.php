<?php
/**
 * بستن اطلاعیه ادمین برای همین کاربر
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

define('API_REQUEST', true);
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

$access = requireChatApiAccess('POST', 'dismiss_announcement', 30);
session_write_close();

$announcementId = validatePositiveInt($_POST['announcement_id'] ?? 0);
if (!$announcementId) {
    jsonError('اطلاعیه نامعتبر است.');
}

try {
    $stmt = getDB()->prepare("
        INSERT IGNORE INTO announcement_dismissals (announcement_id, user_id)
        SELECT id, :user FROM announcements WHERE id = :id
    ");
    $stmt->execute([':user' => $access['user_id'], ':id' => $announcementId]);
    jsonSuccess(['announcements' => getActiveAnnouncements($access['user_id'])]);
} catch (PDOException $e) {
    error_log('Dismiss announcement error: ' . $e->getMessage());
    jsonError('خطا در بستن اطلاعیه.', 500);
}
