<?php
/**
 * غیرفعال کردن ورود دومرحله‌ای ادمینی که گوشی و کدهای بازیابی‌اش را از دست داده است
 *
 *   php scripts/admin-2fa-reset.php USERNAME
 *
 * فقط کسی که به سرور دسترسی دارد می‌تواند این دستور را اجرا کند. همه نشست‌های آن ادمین هم بسته می‌شوند.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require_once dirname(__DIR__) . '/functions.php';

$username = $argv[1] ?? '';
if ($username === '') {
    fwrite(STDERR, "Usage: php scripts/admin-2fa-reset.php USERNAME\n");
    exit(1);
}

$db = getDB();
$stmt = $db->prepare("SELECT id FROM admins WHERE username = :username");
$stmt->execute([':username' => $username]);
$adminId = $stmt->fetchColumn();

if (!$adminId) {
    fwrite(STDERR, "Admin '{$username}' not found.\n");
    exit(1);
}

$db->prepare("
    UPDATE admins
    SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL, session_version = session_version + 1
    WHERE id = :id
")->execute([':id' => $adminId]);
$db->prepare("DELETE FROM admin_recovery_codes WHERE admin_id = :id")->execute([':id' => $adminId]);
logSecurityEvent('admin_2fa_reset_cli', null, (int)$adminId, ['username' => $username]);

fwrite(STDOUT, "Two-factor login disabled for admin '{$username}'. Their sessions were closed.\n");
