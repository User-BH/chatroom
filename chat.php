<?php
/**
 * صفحه چت
 * روم از آدرس صفحه می‌آید تا هر تب روم خودش را داشته باشد.
 * چت روم پیشرفته - نسخه 3.0
 * سازگار با PHP 8.5
 */

require_once __DIR__ . '/functions.php';
requireUserLogin();

$userId = (int)$_SESSION['user_id'];

// حساب غیرفعال شده یا رمز عوض شده است
if (!isCurrentAccountValid()) {
    clearUserSession();
    redirect('login.php');
}

$rooms = getRoomList($userId);

// عضو هیچ رومی نیست؛ session پاک می‌شود تا login.php و chat.php مدام به هم ریدایرکت نکنند
if (!$rooms) {
    clearUserSession();
    redirect('login.php');
}

$requestedRoom = validatePositiveInt($_GET['room'] ?? 0) ?: (int)$_SESSION['room_id'];
$roomIds = array_column($rooms, 'id');
$roomId = in_array($requestedRoom, $roomIds, true) ? $requestedRoom : $roomIds[0];
$_SESSION['room_id'] = $roomId;

updateUserOnlineStatus($userId);
?>
<?php echo pageHead(SITE_NAME, ['app', 'chat']); ?>
<body class="chat-page room-open"
    data-csrf-token="<?php echo sanitize(generateCSRFToken()); ?>"
    data-csrf-name="<?php echo sanitize(CSRF_TOKEN_NAME); ?>"
    data-user-id="<?php echo $userId; ?>"
    data-room-id="<?php echo $roomId; ?>"
    data-site-name="<?php echo sanitize(SITE_NAME); ?>"
    data-max-file-size="<?php echo (int)MAX_FILE_SIZE; ?>"
    data-heartbeat-ms="<?php echo HEARTBEAT_INTERVAL * 1000; ?>">

<aside class="sidebar" id="sidebar">
    <div class="side-head">
        <div class="me">
            <div class="avatar sm" style="background:<?php echo sanitize(getAvatarColor($_SESSION['name'] ?? '')); ?>"><?php echo sanitize(getInitials($_SESSION['name'] ?? '')); ?></div>
            <div class="me-text"><strong><?php echo sanitize($_SESSION['name'] ?? ''); ?></strong><span>آنلاین</span></div>
        </div>
        <button type="button" class="icon-btn" id="newChatBtn" title="گفتگوی خصوصی جدید" aria-label="گفتگوی خصوصی جدید"><?php echo icon('compose'); ?></button>
        <?php echo themeToggle(); ?>
    </div>
    <div class="side-search">
        <div class="input-wrap"><?php echo icon('search'); ?><input type="search" id="roomSearch" placeholder="جست‌وجوی گفتگو" aria-label="جست‌وجوی گفتگو"></div>
    </div>
    <div class="seg" id="roomFilter" role="tablist" aria-label="نوع گفتگو">
        <button type="button" class="on" data-filter="all">همه</button>
        <button type="button" data-filter="group">گروه‌ها</button>
        <button type="button" data-filter="direct">خصوصی</button>
    </div>
    <nav class="room-list" id="roomList" aria-label="گفتگوها">
    </nav>
    <div class="side-foot">
        <button type="button" class="icon-btn" id="notifyBtn" title="اعلان‌ها" aria-label="اعلان‌ها"><?php echo icon('bell'); ?></button>
        <a class="icon-btn" href="change-password.php" title="تغییر رمز عبور" aria-label="تغییر رمز عبور"><?php echo icon('key'); ?></a>
        <form method="POST" action="logout.php" id="logoutForm">
            <?php echo csrfField(); ?>
            <button type="submit" class="icon-btn" title="خروج" aria-label="خروج"><?php echo icon('logout'); ?></button>
        </form>
    </div>
</aside>

<main class="chat">
    <header class="chat-head">
        <button type="button" class="icon-btn back-btn" id="backBtn" aria-label="بازگشت به گفتگوها"><?php echo icon('back'); ?></button>
        <button type="button" class="chat-info-btn" id="chatInfoBtn" aria-label="اطلاعات گفتگو">
            <span class="avatar sm" id="roomAvatar"><span class="online-dot" id="roomOnlineDot" hidden></span></span>
            <span class="chat-title">
                <strong><span id="roomName"></span><span class="muted-icon" id="roomMutedIcon" hidden><?php echo icon('bell-off'); ?></span></strong>
                <span id="roomStatus"></span>
            </span>
        </button>
        <button type="button" class="icon-btn" id="searchBtn" title="جست‌وجو در گفتگو" aria-label="جست‌وجو در گفتگو"><?php echo icon('search'); ?></button>
        <button type="button" class="icon-btn" id="infoBtn" title="اطلاعات گفتگو" aria-label="اطلاعات گفتگو"><?php echo icon('more'); ?></button>
        <div class="select-bar" id="selectBar" hidden>
            <button type="button" class="icon-btn" id="selectClose" aria-label="لغو انتخاب"><?php echo icon('close'); ?></button>
            <strong id="selectCount"></strong>
            <button type="button" class="icon-btn" id="selectCopy" title="کپی" aria-label="کپی"><?php echo icon('copy'); ?></button>
            <button type="button" class="icon-btn" id="selectForward" title="فوروارد" aria-label="فوروارد"><?php echo icon('forward'); ?></button>
            <button type="button" class="icon-btn danger" id="selectDelete" title="حذف" aria-label="حذف"><?php echo icon('trash'); ?></button>
        </div>
    </header>

    <div class="announcements" id="announcements"></div>

    <div class="connection-bar" id="connectionBar" hidden></div>

    <button type="button" class="pinned-bar" id="pinnedBar" hidden>
        <?php echo icon('pin'); ?>
        <span class="pinned-body"><b>پیام سنجاق‌شده</b><span id="pinnedText"></span></span>
    </button>

    <div class="messages" id="messages" aria-live="polite">
        <div class="loading" id="loadingIndicator">در حال بارگذاری...</div>
    </div>

    <button type="button" class="scroll-bottom-btn" id="scrollBottomBtn" aria-label="رفتن به آخرین پیام"><?php echo icon('chevron-down'); ?></button>

    <div class="composer" id="composer">
        <div class="composer-bar" id="composerBar" hidden>
            <?php echo icon('reply'); ?>
            <div class="composer-bar-content">
                <b id="composerBarName"></b>
                <span id="composerBarText"></span>
            </div>
            <button type="button" class="icon-btn" id="composerBarClose" aria-label="لغو"><?php echo icon('close'); ?></button>
        </div>
        <div class="upload-progress" id="uploadProgress" hidden><div class="upload-progress-bar" id="uploadProgressBar"></div></div>
        <div class="mention-box" id="mentionBox" hidden></div>
        <div class="compose-row">
            <div class="compose-box">
                <textarea class="message-input" id="messageInput" placeholder="پیام بنویسید…" rows="1" aria-label="متن پیام"></textarea>
                <button type="button" class="icon-btn" id="attachBtn" title="پیوست" aria-label="پیوست" aria-haspopup="menu"><?php echo icon('attach'); ?></button>
                <div class="attach-menu" id="attachMenu" role="menu" hidden>
                    <button type="button" role="menuitem" id="attachFile"><?php echo icon('image'); ?>عکس یا فایل</button>
                    <button type="button" role="menuitem" id="attachPoll"><?php echo icon('poll'); ?>نظرسنجی</button>
                </div>
                <input type="file" id="fileInput" multiple hidden accept="image/jpeg,image/png,image/gif,image/webp,application/pdf,.doc,.docx,audio/*">
            </div>
            <button type="button" class="round-btn" id="voiceBtn" title="ضبط پیام صوتی" aria-label="ضبط پیام صوتی"><?php echo icon('mic'); ?></button>
            <button type="button" class="round-btn" id="sendBtn" title="ارسال" aria-label="ارسال"><?php echo icon('send'); ?></button>
        </div>
    </div>

    <div class="drop-overlay" id="dropOverlay" hidden>فایل را اینجا رها کنید</div>
</main>

<aside class="search-panel" id="searchPanel" hidden>
    <div class="search-head">
        <div class="input-wrap"><?php echo icon('search'); ?><input type="search" id="searchInput" placeholder="جست‌وجو در این گفتگو" aria-label="عبارت جست‌وجو"></div>
        <button type="button" class="icon-btn" id="searchClose" aria-label="بستن"><?php echo icon('close'); ?></button>
    </div>
    <div class="search-results" id="searchResults"></div>
</aside>

<div class="context-menu" id="contextMenu" role="menu">
    <div class="reaction-row" id="reactionRow"></div>
    <button type="button" class="context-menu-item menu-seen" id="menuInfo"><?php echo icon('eye'); ?><span id="menuInfoLabel">جزئیات</span></button>
    <button type="button" class="context-menu-item" id="menuReply"><?php echo icon('reply'); ?>پاسخ</button>
    <button type="button" class="context-menu-item" id="menuCopy"><?php echo icon('copy'); ?>کپی متن</button>
    <button type="button" class="context-menu-item" id="menuForward"><?php echo icon('forward'); ?>فوروارد</button>
    <button type="button" class="context-menu-item" id="menuEdit"><?php echo icon('edit'); ?>ویرایش</button>
    <button type="button" class="context-menu-item" id="menuPin"><?php echo icon('pin'); ?><span id="menuPinLabel">سنجاق</span></button>
    <button type="button" class="context-menu-item" id="menuRetract"><?php echo icon('undo'); ?>پس گرفتن رأی</button>
    <button type="button" class="context-menu-item" id="menuClosePoll"><?php echo icon('lock'); ?>پایان نظرسنجی</button>
    <button type="button" class="context-menu-item" id="menuSelect"><?php echo icon('check-circle'); ?>انتخاب</button>
    <button type="button" class="context-menu-item danger" id="menuDelete"><?php echo icon('trash'); ?>حذف</button>
</div>

<div class="modal" id="contactsModal" hidden>
    <div class="modal-card" role="dialog" aria-labelledby="contactsTitle">
        <div class="modal-head">
            <h2 id="contactsTitle">گفتگوی خصوصی جدید</h2>
            <button type="button" class="icon-btn" id="contactsClose" aria-label="بستن"><?php echo icon('close'); ?></button>
        </div>
        <div class="contact-list" id="contactList"></div>
    </div>
</div>

<div class="menu-backdrop" id="menuBackdrop" hidden></div>

<aside class="search-panel info-panel" id="infoPanel" hidden aria-labelledby="infoTitle">
    <div class="search-head">
        <h2 id="infoTitle">اطلاعات گفتگو</h2>
        <button type="button" class="icon-btn" id="infoClose" aria-label="بستن"><?php echo icon('close'); ?></button>
    </div>
    <div class="info-body" id="infoBody"></div>
</aside>

<div class="modal" id="forwardModal" hidden>
    <div class="modal-card" role="dialog" aria-labelledby="forwardTitle">
        <div class="modal-head">
            <h2 id="forwardTitle">فوروارد به…</h2>
            <button type="button" class="icon-btn" id="forwardClose" aria-label="بستن"><?php echo icon('close'); ?></button>
        </div>
        <div class="input-wrap modal-search"><?php echo icon('search'); ?><input type="search" id="forwardSearch" placeholder="جست‌وجوی گفتگو" aria-label="جست‌وجوی گفتگو"></div>
        <div class="contact-list" id="forwardList"></div>
    </div>
</div>

<div class="modal" id="pollModal" hidden>
    <form class="modal-card" id="pollForm" role="dialog" aria-labelledby="pollTitle">
        <div class="modal-head">
            <h2 id="pollTitle">نظرسنجی جدید</h2>
            <button type="button" class="icon-btn" id="pollClose" aria-label="بستن"><?php echo icon('close'); ?></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label for="pollQuestion">سؤال</label>
                <input type="text" id="pollQuestion" maxlength="300" required>
            </div>
            <label>گزینه‌ها</label>
            <div class="poll-options-edit" id="pollOptions"></div>
            <button type="button" class="btn btn-secondary btn-small" id="pollAddOption"><?php echo icon('plus'); ?>افزودن گزینه</button>
            <div class="checkbox-group"><input type="checkbox" id="pollAnonymous" checked><label for="pollAnonymous">رأی‌ها ناشناس باشد</label></div>
            <div class="checkbox-group"><input type="checkbox" id="pollMultiple"><label for="pollMultiple">انتخاب چند گزینه</label></div>
        </div>
        <div class="modal-foot">
            <button type="submit" class="btn btn-primary" id="pollSubmit">ارسال نظرسنجی</button>
        </div>
    </form>
</div>

<div class="modal" id="messageInfoModal" hidden>
    <div class="modal-card" role="dialog" aria-labelledby="messageInfoTitle">
        <div class="modal-head">
            <h2 id="messageInfoTitle">جزئیات پیام</h2>
            <button type="button" class="icon-btn" id="messageInfoClose" aria-label="بستن"><?php echo icon('close'); ?></button>
        </div>
        <div class="modal-body" id="messageInfoBody"></div>
    </div>
</div>

<div class="toast" id="toast" role="status"></div>
<script src="assets/js/chat-app.js?v=<?php echo UI_VERSION; ?>" defer></script>
</body>
</html>
