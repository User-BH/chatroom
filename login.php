<?php
/**
 * صفحه ورود کاربر
 * ورود دو مرحله‌ای است: اول رمز عبور، بعد انتخاب روم. نام روم‌ها فقط بعد از
 * تایید هویت و فقط برای روم‌های خود کاربر نمایش داده می‌شود.
 * چت روم پیشرفته - نسخه 2.1
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';

// اگر لاگین است، به چت برود
if (isUserLoggedIn()) {
    redirect('chat.php');
}

$error = '';
$success = '';

// پیام خروج موفق
if (isset($_GET['logout']) && $_GET['logout'] === '1') {
    $success = 'با موفقیت از سیستم خارج شدید.';
}
if (isset($_GET['invite'])) {
    $success = 'برای پیوستن به روم، وارد حساب خود شوید.';
}
if (isset($_GET['error']) && $_GET['error'] === 'session') {
    $error = 'نشست شما منقضی شده است. لطفاً دوباره وارد شوید.';
}

$db = getDB();

/**
 * ورود نهایی کاربر به یک روم
 * @param array $pending
 * @param int $roomId
 */
function completeLogin($pending, $roomId) {
    $userId = (int)$pending['user_id'];

    unset($_SESSION['pending_login']);
    $_SESSION['user_id'] = $userId;
    $_SESSION['username'] = $pending['username'];
    $_SESSION['name'] = $pending['name'];
    $_SESSION['room_id'] = $roomId;
    $_SESSION['session_version'] = (int)$pending['session_version'];
    $_SESSION['login_time'] = time();

    updateUserOnlineStatus($userId);
    logSecurityEvent('login_success', $userId, null, ['room_id' => $roomId]);

    redirect('chat.php');
}

// مرحله انتخاب روم فقط پس از تایید رمز و برای مدت کوتاه معتبر است
$pending = $_SESSION['pending_login'] ?? null;
if ($pending && $pending['expires'] < time()) {
    unset($_SESSION['pending_login']);
    $pending = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $step = postString('step');

    // بررسی CSRF
    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        $error = 'توکن امنیتی نامعتبر است. لطفاً صفحه را رفرش کنید.';
    } elseif ($step === 'cancel') {
        unset($_SESSION['pending_login']);
        $pending = null;
    } elseif ($step === 'room') {
        if (!$pending) {
            $error = 'مهلت انتخاب روم تمام شده است. لطفاً دوباره وارد شوید.';
        } else {
            $selectedRoom = validatePositiveInt($_POST['room_id'] ?? 0);
            if (!$selectedRoom || !getActiveMembership((int)$pending['user_id'], $selectedRoom)) {
                $error = 'لطفاً یکی از روم‌های خود را انتخاب کنید.';
            } else {
                completeLogin($pending, $selectedRoom);
            }
        }
    } else {
        $username = cleanInput($_POST['username'] ?? '');
        $password = postString('password');

        $result = attemptLogin('user', $username, $password);

        if (!$result['account']) {
            $error = $result['error'];
        } else {
            $account = $result['account'];
            rotateSessionAfterLogin();

            $pending = [
                'user_id' => (int)$account['id'],
                'username' => $account['username'],
                'name' => $account['name'],
                'session_version' => (int)$account['session_version'],
                'expires' => time() + PENDING_LOGIN_TTL
            ];

            // کاربر با لینک دعوت آمده و هویتش تایید شد: مستقیم وارد همان روم می‌شود
            $invite = findValidInvite($_SESSION['pending_invite'] ?? '');
            unset($_SESSION['pending_invite']);
            if ($invite && redeemInvite((int)$account['id'], $invite)) {
                completeLogin($pending, (int)$invite['room_id']);
            }

            $userRooms = getUserRooms((int)$account['id']);

            if (count($userRooms) === 0) {
                $pending = null;
                $error = 'شما هنوز عضو هیچ روم فعالی نیستید. با مدیر تماس بگیرید.';
            } elseif (count($userRooms) === 1) {
                completeLogin($pending, (int)$userRooms[0]['id']);
            } else {
                $_SESSION['pending_login'] = $pending;
            }
        }
    }
}

// فقط روم‌های خود کاربر و فقط در مرحله دوم
$rooms = $pending ? getUserRooms((int)$pending['user_id']) : [];
?>
<?php echo pageHead('ورود'); ?>
<body>
<main class="auth-page">
    <div class="auth-tools"><?php echo themeToggle(); ?></div>
    <div class="auth-card">
        <form method="POST" autocomplete="off">
            <?php echo csrfField(); ?>
            <div class="auth-brand">
                <?php echo brandMark(); ?>
                <h1><?php echo sanitize(SITE_NAME); ?></h1>
                <p><?php echo $pending ? 'سلام ' . sanitize($pending['name']) . '، روم موردنظر را انتخاب کنید' : 'برای ادامه وارد حساب خود شوید'; ?></p>
            </div>

            <?php if ($success): ?>
                <div class="success-message"><?php echo icon('shield'); ?> <?php echo sanitize($success); ?></div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="error-message"><?php echo icon('shield'); ?>
                    <?php echo sanitize($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($pending): ?>
                <input type="hidden" name="step" value="room">
                <div class="field">
                    <label for="room_id">روم</label>
                    <select id="room_id" name="room_id" required autofocus>
                        <option value="">یک روم انتخاب کنید</option>
                        <?php foreach ($rooms as $room): ?>
                            <option value="<?php echo (int)$room['id']; ?>"><?php echo sanitize($room['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary btn-block">ورود به چت</button>
            <?php else: ?>
                <input type="hidden" name="step" value="password">
                <div class="field">
                    <label for="username">نام کاربری</label>
                    <div class="input-wrap"><?php echo icon('user'); ?><input type="text" id="username" name="username" dir="ltr" autocomplete="username" required autofocus></div>
                </div>
                <div class="field">
                    <label for="password">رمز عبور</label>
                    <div class="input-wrap"><?php echo icon('lock'); ?><input type="password" id="password" name="password" autocomplete="current-password" required></div>
                </div>
                <button type="submit" class="btn btn-primary btn-block">ورود</button>
            <?php endif; ?>
        </form>

        <div class="auth-foot">
            <span class="secure-note"><?php echo icon('shield'); ?>اتصال داخلی و بدون سرویس خارجی</span>
            <?php if ($pending): ?>
                <form method="POST">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="step" value="cancel">
                    <button type="submit" class="link-button">ورود با حساب دیگر</button>
                </form>
            <?php else: ?>
                <a href="admin-login.php">ورود مدیر</a>
            <?php endif; ?>
        </div>
    </div>
</main>
</body>
</html>
