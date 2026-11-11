<?php
/**
 * رمز یک‌بار مصرف زمانی (TOTP، RFC 6238) برای ورود دومرحله‌ای ادمین
 * با Google Authenticator، Aegis، FreeOTP و مشابه سازگار است و به اینترنت نیاز ندارد؛
 * فقط ساعت سرور و گوشی باید درست باشد.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TOTP_WINDOW = 1; // یک بازه قبل و بعد برای اختلاف ساعت
const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * @param string $bytes
 * @return string
 */
function base32Encode($bytes) {
    $bits = '';
    foreach (str_split($bytes) as $char) {
        $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 5) as $chunk) {
        $output .= BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
    }
    return $output;
}

/**
 * @param string $text
 * @return string|false
 */
function base32Decode($text) {
    $text = strtoupper(preg_replace('/[\s=-]/', '', (string)$text));
    if ($text === '' || strspn($text, BASE32_ALPHABET) !== strlen($text)) {
        return false;
    }
    $bits = '';
    foreach (str_split($text) as $char) {
        $bits .= str_pad(decbin(strpos(BASE32_ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $bytes .= chr(bindec($chunk));
        }
    }
    return $bytes;
}

/**
 * کلید تازه ۱۶۰ بیتی
 * @return string base32
 */
function totpGenerateSecret() {
    return base32Encode(random_bytes(20));
}

/**
 * کد یک بازه زمانی
 * @param string $secret base32
 * @param int $step
 * @return string
 */
function totpCode($secret, $step) {
    $key = base32Decode($secret);
    if ($key === false) {
        return '';
    }
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24)
        | (ord($hash[$offset + 1]) << 16)
        | (ord($hash[$offset + 2]) << 8)
        | ord($hash[$offset + 3]);
    return str_pad((string)($value % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/**
 * بررسی کد؛ کدی که یک بار استفاده شده (یا قدیمی‌تر از آن) دوباره پذیرفته نمی‌شود
 * @param string $secret
 * @param string $code
 * @param int|null $lastStep آخرین بازه پذیرفته‌شده
 * @param int|null $now
 * @return int|false بازه پذیرفته‌شده
 */
function totpVerify($secret, $code, $lastStep = null, $now = null) {
    $code = preg_replace('/\s+/', '', (string)$code);
    if (!preg_match('/^\d{' . TOTP_DIGITS . '}$/', $code)) {
        return false;
    }
    $current = intdiv($now ?? time(), TOTP_PERIOD);
    for ($offset = -TOTP_WINDOW; $offset <= TOTP_WINDOW; $offset++) {
        $step = $current + $offset;
        if ($lastStep !== null && $step <= (int)$lastStep) {
            continue;
        }
        if (hash_equals(totpCode($secret, $step), $code)) {
            return $step;
        }
    }
    return false;
}

/**
 * آدرس otpauth برای برنامه احراز هویت
 * @param string $secret
 * @param string $account
 * @param string $issuer
 * @return string
 */
function totpUri($secret, $account, $issuer) {
    $issuer = preg_replace('/[^A-Za-z0-9 ._-]/', '', $issuer) ?: 'ChatRoom';
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
        . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}

/**
 * کدهای بازیابی تازه؛ فقط هش آن‌ها ذخیره می‌شود
 * @param int $adminId
 * @param int $count
 * @return string[] کدهای خام برای یک بار نمایش
 */
function adminCreateRecoveryCodes($adminId, $count = 10) {
    $db = getDB();
    $db->prepare("DELETE FROM admin_recovery_codes WHERE admin_id = :id")->execute([':id' => $adminId]);
    $insert = $db->prepare("INSERT INTO admin_recovery_codes (admin_id, code_hash) VALUES (:id, :hash)");
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $raw = bin2hex(random_bytes(6));
        $code = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
        $insert->execute([':id' => $adminId, ':hash' => hash('sha256', $raw)]);
        $codes[] = $code;
    }
    return $codes;
}

/**
 * مصرف یک کد بازیابی؛ هر کد فقط یک بار
 * @param int $adminId
 * @param string $code
 * @return bool
 */
function adminUseRecoveryCode($adminId, $code) {
    $normalized = strtolower(preg_replace('/[^A-Fa-f0-9]/', '', (string)$code));
    if (strlen($normalized) !== 12) {
        return false;
    }
    $stmt = getDB()->prepare("
        UPDATE admin_recovery_codes SET used_at = NOW()
        WHERE admin_id = :id AND code_hash = :hash AND used_at IS NULL
    ");
    $stmt->execute([':id' => $adminId, ':hash' => hash('sha256', $normalized)]);
    return $stmt->rowCount() === 1;
}

/**
 * بررسی کد دومرحله‌ای ادمین (کد برنامه یا کد بازیابی) و ثبت بازه مصرف‌شده
 * @param array $admin ردیف کامل ادمین
 * @param string $code
 * @return string '' | 'totp' | 'recovery'
 */
function adminVerifySecondFactor(array $admin, $code) {
    $step = totpVerify($admin['totp_secret'], $code, $admin['totp_last_step'] !== null ? (int)$admin['totp_last_step'] : null);
    if ($step !== false) {
        // شرط روی بازه قبلی جلوی استفاده همزمان دوباره از همان کد را می‌گیرد
        $stmt = getDB()->prepare("
            UPDATE admins SET totp_last_step = :step
            WHERE id = :id AND (totp_last_step IS NULL OR totp_last_step < :step2)
        ");
        $stmt->execute([':step' => $step, ':id' => $admin['id'], ':step2' => $step]);
        return $stmt->rowCount() === 1 ? 'totp' : '';
    }
    return adminUseRecoveryCode((int)$admin['id'], $code) ? 'recovery' : '';
}
