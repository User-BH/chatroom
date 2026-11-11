<?php
/**
 * ساخت دسته‌جمعی کاربران از فایل CSV
 * ستون‌ها: name,username,password,rooms
 *   password خالی: رمز قوی ساخته و فقط یک بار نمایش داده می‌شود
 *   rooms: شناسه یا نام روم‌های گروهی، جدا با «|»
 * مرحله اول فقط بررسی است؛ تا تأیید ادمین چیزی ساخته نمی‌شود.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireAdminLogin();

const IMPORT_MAX_ROWS = 500;

$db = getDB();
$adminId = (int)$_SESSION['admin_id'];
$created = null;

/**
 * رمز تصادفی که قوانین رمز را رعایت می‌کند
 * @return string
 */
function generateImportPassword() {
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    while (count($chars) < 12) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/**
 * خواندن و بررسی همه ردیف‌ها
 * @param string $path
 * @return array ['rows' => array, 'error' => string]
 */
function parseImportFile($path) {
    $db = getDB();
    $content = file_get_contents($path);
    if ($content === false || !mb_check_encoding($content, 'UTF-8')) {
        return ['rows' => [], 'error' => 'فایل باید CSV با کدگذاری UTF-8 باشد.'];
    }
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content); // BOM اکسل
    $lines = preg_split('/\r\n|\n|\r/', trim($content));
    if (count($lines) < 2) {
        return ['rows' => [], 'error' => 'فایل خالی است یا فقط سطر عنوان دارد.'];
    }
    $header = array_map(function ($h) { return strtolower(trim($h)); }, str_getcsv(array_shift($lines), ',', '"', ''));
    foreach (['name', 'username'] as $required) {
        if (!in_array($required, $header, true)) {
            return ['rows' => [], 'error' => 'سطر اول باید ستون‌های name و username را داشته باشد.'];
        }
    }
    if (count($lines) > IMPORT_MAX_ROWS) {
        return ['rows' => [], 'error' => 'حداکثر ' . IMPORT_MAX_ROWS . ' کاربر در هر فایل.'];
    }

    $groupRooms = $db->query("SELECT id, name FROM rooms WHERE type = 'group' AND is_active = 1")->fetchAll();
    $roomsById = [];
    $roomsByName = [];
    foreach ($groupRooms as $room) {
        $roomsById[(int)$room['id']] = $room;
        $roomsByName[mb_strtolower($room['name'], 'UTF-8')] = $room;
    }
    $existing = $db->prepare("SELECT 1 FROM users WHERE username = :username");

    $rows = [];
    $seen = [];
    foreach ($lines as $index => $line) {
        if (trim($line) === '') {
            continue;
        }
        $values = str_getcsv($line, ',', '"', '');
        $data = [];
        foreach ($header as $i => $key) {
            $data[$key] = trim((string)($values[$i] ?? ''));
        }
        $row = [
            'line' => $index + 2,
            'name' => $data['name'] ?? '',
            'username' => $data['username'] ?? '',
            'password' => $data['password'] ?? '',
            'rooms' => [],
            'errors' => []
        ];
        if ($row['name'] === '' || mb_strlen($row['name'], 'UTF-8') > 100) {
            $row['errors'][] = 'نام باید بین 1 تا 100 کاراکتر باشد';
        }
        $row['errors'] = array_merge($row['errors'], validateUsername($row['username']));
        $key = strtolower($row['username']);
        if (isset($seen[$key])) {
            $row['errors'][] = 'نام کاربری در فایل تکراری است';
        }
        $seen[$key] = true;
        $existing->execute([':username' => $row['username']]);
        if ($existing->fetchColumn()) {
            $row['errors'][] = 'این نام کاربری قبلاً وجود دارد';
        }
        if ($row['password'] !== '') {
            $row['errors'] = array_merge($row['errors'], validatePassword($row['password']));
        }
        foreach (array_filter(array_map('trim', explode('|', $data['rooms'] ?? ''))) as $roomRef) {
            $room = ctype_digit($roomRef) ? ($roomsById[(int)$roomRef] ?? null) : ($roomsByName[mb_strtolower($roomRef, 'UTF-8')] ?? null);
            if ($room) {
                $row['rooms'][(int)$room['id']] = $room['name'];
            } else {
                $row['errors'][] = 'روم «' . $roomRef . '» پیدا نشد';
            }
        }
        $rows[] = $row;
    }
    return ['rows' => $rows, 'error' => ''];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = postString('action');
    if (!validateCSRFToken($_POST[CSRF_TOKEN_NAME] ?? '')) {
        setFlash('error', 'توکن امنیتی نامعتبر است.');
        redirect('admin-import-users.php');
    }

    if ($action === 'preview') {
        $file = $_FILES['csv'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            setFlash('error', 'فایل CSV انتخاب نشده است.');
        } elseif ($file['size'] > 512 * 1024) {
            setFlash('error', 'حجم فایل CSV حداکثر ۵۱۲ کیلوبایت است.');
        } else {
            $parsed = parseImportFile($file['tmp_name']);
            if ($parsed['error'] !== '') {
                setFlash('error', $parsed['error']);
            } else {
                $_SESSION['user_import'] = ['rows' => $parsed['rows'], 'at' => time()];
            }
        }
        redirect('admin-import-users.php');
    }

    if ($action === 'cancel') {
        unset($_SESSION['user_import']);
        redirect('admin-import-users.php');
    }

    if ($action === 'import') {
        $import = $_SESSION['user_import'] ?? null;
        unset($_SESSION['user_import']);
        if (!$import || time() - $import['at'] > 1800) {
            setFlash('error', 'پیش‌نمایش منقضی شده است. فایل را دوباره بارگذاری کنید.');
            redirect('admin-import-users.php');
        }
        foreach ($import['rows'] as $row) {
            if ($row['errors']) {
                setFlash('error', 'تا وقتی ردیف خطادار هست ورود انجام نمی‌شود.');
                redirect('admin-import-users.php');
            }
        }

        $created = [];
        try {
            $db->beginTransaction();
            $insertUser = $db->prepare("INSERT INTO users (name, username, password, is_active, created_at) VALUES (:name, :username, :password, 1, NOW())");
            $insertMember = $db->prepare("
                INSERT IGNORE INTO users_rooms (user_id, room_id, role, last_read_message_id, last_delivered_message_id)
                SELECT :user, :room1, 'member', COALESCE(MAX(id), 0), COALESCE(MAX(id), 0) FROM messages WHERE room_id = :room2
            ");
            foreach ($import['rows'] as $row) {
                $generated = $row['password'] === '';
                $password = $generated ? generateImportPassword() : $row['password'];
                $insertUser->execute([':name' => $row['name'], ':username' => $row['username'], ':password' => hashPassword($password)]);
                $userId = (int)$db->lastInsertId();
                foreach (array_keys($row['rooms']) as $roomId) {
                    $insertMember->execute([':user' => $userId, ':room1' => $roomId, ':room2' => $roomId]);
                }
                $created[] = ['name' => $row['name'], 'username' => $row['username'], 'password' => $generated ? $password : null, 'rooms' => $row['rooms']];
            }
            $db->commit();
        } catch (PDOException $e) {
            $db->rollBack();
            error_log('User import error: ' . $e->getMessage());
            setFlash('error', 'ورود کاربران انجام نشد؛ هیچ کاربری ساخته نشد.');
            redirect('admin-import-users.php');
        }
        logSecurityEvent('users_imported', null, $adminId, ['count' => count($created)]);
    }
}

$import = $_SESSION['user_import'] ?? null;
$hasErrors = $import && array_filter($import['rows'], function ($row) { return (bool)$row['errors']; });

adminPageStart('ورود گروهی کاربران', 'users', false, '<a class="btn btn-secondary" href="admin-users.php">' . icon('users') . 'فهرست کاربران</a>');

if ($created !== null): ?>
<div class="alert alert-success"><?php echo count($created); ?> کاربر ساخته شد.</div>
<div class="card">
    <h2>اطلاعات ورود</h2>
    <p class="muted-text">رمزهای ساخته‌شده فقط همین یک بار نمایش داده می‌شوند. متن زیر را کپی و به هر کاربر جداگانه برسانید.</p>
    <?php
    $csv = "name,username,password\n";
    foreach ($created as $user) {
        $csv .= '"' . str_replace('"', '""', $user['name']) . '",' . $user['username'] . ',' . ($user['password'] ?? '(رمز فایل)') . "\n";
    }
    ?>
    <textarea class="ltr mono credentials" rows="<?php echo min(16, count($created) + 2); ?>" readonly><?php echo sanitize($csv); ?></textarea>
    <a class="btn btn-primary" href="admin-users.php">رفتن به فهرست کاربران</a>
</div>
<?php elseif ($import): ?>
<div class="card">
    <div class="card-header">
        <h2>پیش‌نمایش (<?php echo count($import['rows']); ?> ردیف)</h2>
    </div>
    <?php if ($hasErrors): ?>
    <div class="alert alert-error">ردیف‌های قرمز را در فایل اصلاح و دوباره بارگذاری کنید. تا وقتی خطا هست کاربری ساخته نمی‌شود.</div>
    <?php endif; ?>
    <div class="table-wrap">
        <table class="responsive">
            <thead><tr><th>سطر</th><th>نام</th><th>نام کاربری</th><th>رمز</th><th>روم‌ها</th><th>وضعیت</th></tr></thead>
            <tbody>
                <?php foreach ($import['rows'] as $row): ?>
                <tr class="<?php echo $row['errors'] ? 'row-error' : ''; ?>">
                    <td data-label="سطر"><?php echo (int)$row['line']; ?></td>
                    <td class="cell-main"><?php echo sanitize($row['name']); ?></td>
                    <td class="ltr" data-label="نام کاربری"><?php echo sanitize($row['username']); ?></td>
                    <td data-label="رمز"><?php echo $row['password'] === '' ? 'ساخته می‌شود' : 'از فایل'; ?></td>
                    <td data-label="روم‌ها"><?php echo sanitize(implode('، ', $row['rooms']) ?: '-'); ?></td>
                    <td data-label="وضعیت"><?php echo $row['errors'] ? sanitize(implode('، ', $row['errors'])) : 'آماده'; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="form-actions">
        <?php if (!$hasErrors): ?>
        <form method="POST" class="inline-form">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="import">
            <button type="submit" class="btn btn-primary">ساخت <?php echo count($import['rows']); ?> کاربر</button>
        </form>
        <?php endif; ?>
        <form method="POST" class="inline-form">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="cancel">
            <button type="submit" class="btn btn-secondary">انصراف</button>
        </form>
    </div>
</div>
<?php else: ?>
<div class="card">
    <h2>بارگذاری فایل CSV</h2>
    <p class="muted-text">سطر اول عنوان ستون‌هاست. اگر رمز خالی باشد، رمز قوی ساخته می‌شود. روم‌ها با شناسه یا نام و جدا با <span class="ltr">|</span> نوشته می‌شوند. در اکسل «CSV UTF-8» ذخیره کنید.</p>
    <pre class="ltr mono sample">name,username,password,rooms
علی رضایی,ali_rezaei,,1|تیم فنی
سارا محمدی,sara_m,Str0ngPass9,2</pre>
    <form method="POST" enctype="multipart/form-data">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="preview">
        <div class="form-group">
            <label for="csv">فایل CSV</label>
            <input type="file" id="csv" name="csv" accept=".csv,text/csv" required>
        </div>
        <button type="submit" class="btn btn-primary">بررسی فایل</button>
    </form>
</div>
<?php endif;
adminPageEnd();
