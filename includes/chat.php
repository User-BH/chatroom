<?php
/**
 * منطق مشترک چت: رویدادها، پیام‌ها، روم‌ها و رسیدها
 * چت روم پیشرفته - نسخه 3.0
 * سازگار با PHP 8.5
 */

const REACTION_EMOJIS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

// ==============================================
// رویدادها
// ==============================================

/**
 * ثبت تغییر در فید رویداد روم؛ کلاینت‌ها با این فید همگام می‌شوند
 * @param int $roomId
 * @param string $type
 * @param int|null $messageId
 * @param int|null $actorId
 */
function recordRoomEvent($roomId, $type, $messageId = null, $actorId = null) {
    $stmt = getDB()->prepare("INSERT INTO room_events (room_id, type, message_id, actor_id) VALUES (:room, :type, :message, :actor)");
    $stmt->execute([':room' => $roomId, ':type' => $type, ':message' => $messageId, ':actor' => $actorId]);
    @touch(EVENT_SIGNAL_FILE);
}

/**
 * @return int
 */
function latestEventId() {
    return (int)getDB()->query("SELECT COALESCE(MAX(id), 0) FROM room_events")->fetchColumn();
}

/**
 * آیا رسید پیام برای این روم فعال است؟ در روم‌های بزرگ هر پیام هزاران رویداد می‌ساخت
 * @param int $roomId
 * @return bool
 */
function roomHasReceipts($roomId) {
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM users_rooms WHERE room_id = :room");
    $stmt->execute([':room' => $roomId]);
    return (int)$stmt->fetchColumn() <= RECEIPT_ROOM_LIMIT;
}

// ==============================================
// پیام‌ها
// ==============================================

/**
 * بخش ثابت انتخاب پیام؛ متن پیام حذف‌شده از طریق پاسخ‌ها لو نمی‌رود
 */
const MESSAGE_SELECT = "
    SELECT
        m.id, m.room_id, m.user_id, m.message, m.reply_to, m.message_type,
        m.file_path, m.file_name, m.file_size, m.file_mime, m.created_at, m.is_edited, m.pinned_at,
        m.forwarded_from_name,
        u.name AS sender_name,
        r.message AS reply_message,
        r.message_type AS reply_type,
        ru.name AS reply_sender_name
    FROM messages m
    JOIN users u ON m.user_id = u.id
    LEFT JOIN messages r ON m.reply_to = r.id AND r.is_deleted = 0
    LEFT JOIN users ru ON r.user_id = ru.id
";

/**
 * تبدیل ردیف‌های پیام به خروجی API برای یک بیننده مشخص
 * @param array $rows
 * @param int $viewerId
 * @param array $membership
 * @return array
 */
function serializeMessages(array $rows, $viewerId, array $membership) {
    if (!$rows) {
        return [];
    }

    $db = getDB();
    $ids = implode(',', array_map('intval', array_column($rows, 'id')));

    $reactions = [];
    $stmt = $db->prepare("
        SELECT message_id, emoji, COUNT(*) AS total, SUM(user_id = :viewer) AS mine
        FROM message_reactions
        WHERE message_id IN ($ids)
        GROUP BY message_id, emoji
    ");
    $stmt->execute([':viewer' => $viewerId]);
    foreach ($stmt->fetchAll() as $row) {
        $reactions[(int)$row['message_id']][] = [
            'emoji' => $row['emoji'],
            'count' => (int)$row['total'],
            'mine' => (int)$row['mine'] > 0
        ];
    }

    $stmt = $db->prepare("SELECT message_id FROM message_mentions WHERE user_id = :viewer AND message_id IN ($ids)");
    $stmt->execute([':viewer' => $viewerId]);
    $mentions = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

    $isModerator = in_array($membership['role'], ['admin', 'moderator'], true);
    $isDirect = ($membership['type'] ?? 'group') === 'direct';
    $muted = isMembershipMuted($membership);

    $pollMessageIds = [];
    foreach ($rows as $row) {
        if ($row['message_type'] === 'poll') {
            $pollMessageIds[] = (int)$row['id'];
        }
    }
    $polls = serializePolls($pollMessageIds, $viewerId, $isModerator || $isDirect);

    $messages = [];
    foreach ($rows as $msg) {
        $id = (int)$msg['id'];
        $isMine = (int)$msg['user_id'] === (int)$viewerId;
        $messages[] = [
            'id' => $id,
            'room_id' => (int)$msg['room_id'],
            'user_id' => (int)$msg['user_id'],
            'message' => $msg['message'],
            'reply_to' => $msg['reply_to'] ? (int)$msg['reply_to'] : null,
            'reply_message' => $msg['reply_message'],
            'reply_type' => $msg['reply_type'],
            'reply_sender_name' => $msg['reply_sender_name'],
            'message_type' => $msg['message_type'],
            'forwarded_from' => $msg['forwarded_from_name'],
            'poll' => $polls[$id] ?? null,
            // فایل فقط از مسیر کنترل‌شده دانلود می‌شود، نه با آدرس مستقیم
            'file_url' => $msg['file_path'] ? 'download.php?id=' . $id : null,
            'file_name' => $msg['file_name'],
            'file_size' => $msg['file_size'] !== null ? (int)$msg['file_size'] : null,
            'sender_name' => $msg['sender_name'],
            'time' => formatTime($msg['created_at']),
            'full_time' => $msg['created_at'],
            'is_edited' => (bool)$msg['is_edited'],
            'is_mine' => $isMine,
            'is_pinned' => $msg['pinned_at'] !== null,
            'mentions_me' => isset($mentions[$id]),
            'reactions' => $reactions[$id] ?? [],
            'can_edit' => $isMine && !$muted && $msg['message_type'] === 'text'
                && time() - strtotime($msg['created_at']) <= MESSAGE_EDIT_WINDOW,
            'can_delete' => $isMine || ($isModerator && !$isDirect),
            'can_pin' => $isModerator || $isDirect,
            'avatar_color' => getAvatarColor($msg['sender_name']),
            'initials' => getInitials($msg['sender_name'])
        ];
    }
    return $messages;
}

/**
 * پیام‌های متنی منشن‌شده را ثبت می‌کند؛ فقط اعضای همان روم
 * @param int $messageId
 * @param int $roomId
 * @param string $text
 */
function saveMessageMentions($messageId, $roomId, $text) {
    $db = getDB();
    $db->prepare("DELETE FROM message_mentions WHERE message_id = :id")->execute([':id' => $messageId]);

    if (!preg_match_all('/(?<![a-zA-Z0-9_])@([a-zA-Z0-9_]{3,50})/', $text, $matches)) {
        return;
    }

    $find = $db->prepare("
        SELECT u.id FROM users u
        JOIN users_rooms ur ON ur.user_id = u.id AND ur.room_id = :room
        WHERE u.username = :username AND u.is_active = 1
    ");
    $insert = $db->prepare("INSERT IGNORE INTO message_mentions (message_id, user_id) VALUES (:message, :user)");
    foreach (array_slice(array_unique($matches[1]), 0, 20) as $username) {
        $find->execute([':room' => $roomId, ':username' => $username]);
        $userId = $find->fetchColumn();
        if ($userId) {
            $insert->execute([':message' => $messageId, ':user' => $userId]);
        }
    }
}

/**
 * پیام‌های سنجاق‌شده روم
 * @param int $roomId
 * @return array
 */
function getPinnedMessages($roomId) {
    $stmt = getDB()->prepare("
        SELECT m.id, m.message, m.message_type, m.file_name, u.name AS sender_name
        FROM messages m
        JOIN users u ON u.id = m.user_id
        WHERE m.room_id = :room AND m.pinned_at IS NOT NULL AND m.is_deleted = 0
        ORDER BY m.pinned_at DESC
        LIMIT 5
    ");
    $stmt->execute([':room' => $roomId]);
    return array_map(function ($row) {
        $text = $row['message'] !== '' ? $row['message'] : (string)$row['file_name'];
        return [
            'id' => (int)$row['id'],
            'text' => mb_substr($text, 0, 120, 'UTF-8'),
            'sender_name' => $row['sender_name']
        ];
    }, $stmt->fetchAll());
}

// ==============================================
// روم‌ها و رسیدها
// ==============================================

/**
 * فهرست روم‌های کاربر برای نوار کناری
 * @param int $userId
 * @return array
 */
function getRoomList($userId) {
    $stmt = getDB()->prepare("
        SELECT r.id, r.type, r.name, ur.role, ur.draft_text,
            (ur.notify_muted_until IS NOT NULL AND ur.notify_muted_until > NOW()) AS notify_muted,
            (SELECT COUNT(*) FROM messages m
             WHERE m.room_id = r.id AND m.id > ur.last_read_message_id AND m.is_deleted = 0 AND m.user_id <> :u1) AS unread,
            (SELECT COUNT(*) FROM message_mentions mm
             JOIN messages m2 ON m2.id = mm.message_id
             WHERE mm.user_id = :u2 AND m2.room_id = r.id AND m2.id > ur.last_read_message_id AND m2.is_deleted = 0) AS mentions,
            (SELECT MAX(m3.id) FROM messages m3 WHERE m3.room_id = r.id AND m3.is_deleted = 0) AS last_message_id,
            (SELECT u.name FROM users_rooms p JOIN users u ON u.id = p.user_id
             WHERE p.room_id = r.id AND p.user_id <> :u3 LIMIT 1) AS peer_name
        FROM users_rooms ur
        JOIN rooms r ON r.id = ur.room_id AND r.is_active = 1
        WHERE ur.user_id = :u4
        ORDER BY last_message_id DESC, r.id DESC
    ");
    $stmt->execute([':u1' => $userId, ':u2' => $userId, ':u3' => $userId, ':u4' => $userId]);
    $rows = $stmt->fetchAll();

    // آخرین پیام هر روم برای پیش‌نمایش در فهرست
    $last = [];
    $ids = array_filter(array_map('intval', array_column($rows, 'last_message_id')));
    if ($ids) {
        $lastRows = getDB()->query("
            SELECT m.id, m.message, m.message_type, m.file_name, m.created_at, m.user_id, u.name AS sender_name
            FROM messages m JOIN users u ON u.id = m.user_id
            WHERE m.id IN (" . implode(',', $ids) . ")
        ")->fetchAll();
        foreach ($lastRows as $row) {
            $last[(int)$row['id']] = $row;
        }
    }

    // طرف مقابل گفتگوهای خصوصی برای نقطه آنلاین و آخرین بازدید
    $peers = [];
    $directIds = array_map('intval', array_column(array_filter($rows, function ($row) { return $row['type'] === 'direct'; }), 'id'));
    if ($directIds) {
        $stmt = getDB()->prepare("
            SELECT p.room_id, u.id, u.last_seen, " . ONLINE_SQL . " AS online
            FROM users_rooms p JOIN users u ON u.id = p.user_id
            WHERE p.room_id IN (" . implode(',', $directIds) . ") AND p.user_id <> :me
        ");
        $stmt->bindValue(':me', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':online_timeout', ONLINE_TIMEOUT, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll() as $peer) {
            $peers[(int)$peer['room_id']] = ['id' => (int)$peer['id'], 'online' => (bool)$peer['online'], 'last_seen' => $peer['last_seen']];
        }
    }

    return array_map(function ($row) use ($last, $userId, $peers) {
        $name = $row['type'] === 'direct' ? ($row['peer_name'] ?? 'گفتگوی خصوصی') : $row['name'];
        return [
            'id' => (int)$row['id'],
            'type' => $row['type'],
            'name' => $name,
            'initials' => getInitials($name),
            'color' => getAvatarColor($name),
            'role' => $row['role'],
            'unread' => (int)$row['unread'],
            'mentions' => (int)$row['mentions'],
            'muted' => (bool)$row['notify_muted'],
            'draft' => ($row['draft_text'] ?? '') !== '' ? mb_substr(preg_replace('/\s+/u', ' ', $row['draft_text']), 0, 80, 'UTF-8') : null,
            'peer' => $peers[(int)$row['id']] ?? null,
            'last' => isset($last[(int)$row['last_message_id']]) ? lastMessagePreview($last[(int)$row['last_message_id']], $userId, $row['type']) : null
        ];
    }, $rows);
}

/**
 * پیش‌نمایش کوتاه آخرین پیام برای فهرست روم‌ها
 * @param array $row
 * @param int $viewerId
 * @param string $roomType
 * @return array
 */
function lastMessagePreview(array $row, $viewerId, $roomType) {
    $labels = ['image' => '🖼 تصویر', 'voice' => '🎤 پیام صوتی', 'file' => '📎 ' . (string)$row['file_name']];
    $text = $row['message'] !== '' ? $row['message'] : ($labels[$row['message_type']] ?? '');
    if ($row['message_type'] === 'poll') {
        $text = '📊 ' . $row['message'];
    }
    $sender = null;
    if ((int)$row['user_id'] === (int)$viewerId) {
        $sender = 'شما';
    } elseif ($roomType !== 'direct') {
        $sender = $row['sender_name'];
    }
    return [
        'id' => (int)$row['id'],
        'mine' => (int)$row['user_id'] === (int)$viewerId,
        'text' => mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 80, 'UTF-8'),
        'sender' => $sender,
        'time' => $row['created_at']
    ];
}

/**
 * نشانگرهای تحویل و خواندن سایر اعضا
 * @param int $roomId
 * @param int $viewerId
 * @return array|null null یعنی رسید برای این روم فعال نیست
 */
function getRoomReceipts($roomId, $viewerId) {
    if (!roomHasReceipts($roomId)) {
        return null;
    }
    $stmt = getDB()->prepare("
        SELECT user_id, last_read_message_id, last_delivered_message_id
        FROM users_rooms
        WHERE room_id = :room AND user_id <> :viewer
    ");
    $stmt->execute([':room' => $roomId, ':viewer' => $viewerId]);
    return array_map(function ($row) {
        return [
            'user_id' => (int)$row['user_id'],
            'read' => (int)$row['last_read_message_id'],
            'delivered' => max((int)$row['last_read_message_id'], (int)$row['last_delivered_message_id'])
        ];
    }, $stmt->fetchAll());
}

/**
 * جلو بردن نشانگر خواندن یا تحویل؛ فقط رو به جلو و فقط تا آخرین پیام واقعی روم
 * @param int $userId
 * @param int $roomId
 * @param int $messageId
 * @param string $kind read|delivered
 * @return bool آیا نشانگر جلو رفت
 */
function advanceReadCursor($userId, $roomId, $messageId, $kind) {
    $db = getDB();
    $column = $kind === 'read' ? 'last_read_message_id' : 'last_delivered_message_id';

    $stmt = $db->prepare("
        UPDATE users_rooms ur
        JOIN (SELECT COALESCE(MAX(id), 0) AS newest FROM messages WHERE room_id = :room1) x
        SET ur.$column = LEAST(:id1, x.newest)
        WHERE ur.user_id = :user AND ur.room_id = :room2 AND ur.$column < LEAST(:id2, x.newest)
    ");
    $stmt->execute([':room1' => $roomId, ':id1' => $messageId, ':user' => $userId, ':room2' => $roomId, ':id2' => $messageId]);

    $moved = $stmt->rowCount() > 0;
    if ($moved && roomHasReceipts($roomId)) {
        recordRoomEvent($roomId, 'receipt', null, $userId);
    }
    return $moved;
}

// ==============================================
// همگام‌سازی
// ==============================================

/**
 * تغییرات پس از cursor برای یک کاربر؛ مشترک بین SSE و polling
 * @param int $userId
 * @param int $activeRoomId
 * @param array $membership عضویت کاربر در روم فعال
 * @param int $cursor
 * @return array
 */
function buildSyncPayload($userId, $activeRoomId, array $membership, $cursor) {
    $db = getDB();

    // فاصله بیش از حد: رویدادهای لازم پاک شده‌اند و کلاینت باید از نو بارگذاری کند
    $oldest = (int)$db->query("SELECT COALESCE(MIN(id), 0) FROM room_events")->fetchColumn();
    $payload = [
        'cursor' => $cursor,
        'resync' => $cursor > 0 && $oldest > $cursor + 1,
        'messages' => [],
        'deleted_ids' => [],
        'online_count' => count(getOnlineUsers($activeRoomId)),
        'typing' => getTypingUsers($activeRoomId, $userId),
        'announcements' => getActiveAnnouncements($userId)
    ];

    $stmt = $db->prepare("
        SELECT e.id, e.room_id, e.type, e.message_id, e.actor_id
        FROM room_events e
        JOIN users_rooms ur ON ur.room_id = e.room_id AND ur.user_id = :user
        WHERE e.id > :cursor
        ORDER BY e.id ASC
        LIMIT :limit
    ");
    $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
    $stmt->bindValue(':limit', MAX_EVENTS_PER_SYNC, PDO::PARAM_INT);
    $stmt->execute();
    $events = $stmt->fetchAll();

    if (!$events) {
        return $payload;
    }

    $payload['cursor'] = (int)end($events)['id'];

    $changedIds = [];
    $pinChanged = false;
    $receiptChanged = false;
    $newestByRoom = [];

    foreach ($events as $event) {
        $roomId = (int)$event['room_id'];
        if ($event['type'] === 'message_new' && (int)$event['actor_id'] !== (int)$userId) {
            $newestByRoom[$roomId] = max($newestByRoom[$roomId] ?? 0, (int)$event['message_id']);
        }
        if ($roomId !== (int)$activeRoomId) {
            continue;
        }
        if ($event['type'] === 'receipt') {
            $receiptChanged = true;
        } elseif ($event['type'] === 'pin' || $event['type'] === 'message_edit') {
            // متن نوار سنجاق هم باید با ویرایش پیام به‌روز شود
            $pinChanged = true;
            $changedIds[(int)$event['message_id']] = true;
        } elseif ($event['message_id'] !== null) {
            $changedIds[(int)$event['message_id']] = true;
        }
    }

    // هر پیام جدیدی که به این کاربر رسیده تحویل‌شده است؛ در روم بزرگ رسید خاموش است و
    // این نوشتن به ازای هر کاربر و هر پیام، ارسال بلادرنگ را کند می‌کرد
    foreach ($newestByRoom as $roomId => $messageId) {
        if (roomHasReceipts($roomId)) {
            advanceReadCursor($userId, $roomId, $messageId, 'delivered');
        }
    }

    if ($changedIds) {
        $ids = implode(',', array_map('intval', array_keys($changedIds)));
        $rows = $db->query(MESSAGE_SELECT . " WHERE m.id IN ($ids) AND m.room_id = " . (int)$activeRoomId . " AND m.is_deleted = 0 ORDER BY m.id ASC")->fetchAll();
        $payload['messages'] = serializeMessages($rows, $userId, $membership);
        $payload['deleted_ids'] = array_values(array_diff(array_keys($changedIds), array_map('intval', array_column($rows, 'id'))));
    }
    if ($pinChanged) {
        $payload['pinned'] = getPinnedMessages($activeRoomId);
    }
    if ($receiptChanged) {
        $payload['receipts'] = getRoomReceipts($activeRoomId, $userId);
    }
    $payload['rooms'] = getRoomList($userId);

    return $payload;
}

// ==============================================
// دعوت
// ==============================================

/**
 * دعوت معتبر بر اساس توکن خام؛ خود توکن هرگز در دیتابیس ذخیره نمی‌شود
 * @param mixed $token
 * @return array|null
 */
function findValidInvite($token) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = getDB()->prepare("
        SELECT i.id, i.room_id, r.name AS room_name
        FROM room_invites i
        JOIN rooms r ON r.id = i.room_id AND r.is_active = 1 AND r.type = 'group'
        WHERE i.token_hash = :hash
        AND i.revoked_at IS NULL
        AND (i.expires_at IS NULL OR i.expires_at > NOW())
        AND (i.max_uses IS NULL OR i.uses < i.max_uses)
    ");
    $stmt->execute([':hash' => hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}

/**
 * پیوستن کاربر به روم با دعوت
 * سقف استفاده با UPDATE شرطی کنترل می‌شود تا درخواست‌های همزمان از آن رد نشوند
 * @param int $userId
 * @param array $invite
 * @return bool
 */
function redeemInvite($userId, array $invite) {
    $db = getDB();
    $roomId = (int)$invite['room_id'];

    $stmt = $db->prepare("SELECT 1 FROM users_rooms WHERE user_id = :user AND room_id = :room");
    $stmt->execute([':user' => $userId, ':room' => $roomId]);
    if ($stmt->fetch()) {
        return true; // از قبل عضو است و ظرفیت دعوت مصرف نمی‌شود
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("UPDATE room_invites SET uses = uses + 1 WHERE id = :id AND (max_uses IS NULL OR uses < max_uses)");
        $stmt->execute([':id' => $invite['id']]);
        if ($stmt->rowCount() === 0) {
            $db->rollBack();
            return false;
        }
        // عضو جدید پیام‌های قبلی را خوانده‌نشده نمی‌بیند
        $stmt = $db->prepare("
            INSERT INTO users_rooms (user_id, room_id, role, last_read_message_id, last_delivered_message_id)
            SELECT :user, :room1, 'member', COALESCE(MAX(id), 0), COALESCE(MAX(id), 0) FROM messages WHERE room_id = :room2
        ");
        $stmt->execute([':user' => $userId, ':room1' => $roomId, ':room2' => $roomId]);
        $db->commit();
    } catch (PDOException $e) {
        $db->rollBack();
        throw $e;
    }

    logSecurityEvent('room_joined_by_invite', $userId, null, ['room_id' => $roomId, 'invite_id' => (int)$invite['id']]);
    return true;
}

// ==============================================
// آنلاین، در حال نوشتن و اطلاعیه
// ==============================================

/**
 * شرط آنلاین بودن کاربر u؛ پارامتر :online_timeout باید bind شود
 */
const ONLINE_SQL = "(u.status <> 'offline' AND u.last_seen > DATE_SUB(NOW(), INTERVAL :online_timeout SECOND))";

/**
 * اعضایی از روم که همین الان در حال نوشتن هستند (به جز بیننده)
 * @param int $roomId
 * @param int $viewerId
 * @return array
 */
function getTypingUsers($roomId, $viewerId) {
    $stmt = getDB()->prepare("
        SELECT u.id, u.name
        FROM typing_status t
        JOIN users u ON u.id = t.user_id AND u.is_active = 1
        WHERE t.room_id = :room AND t.user_id <> :viewer
        AND t.updated_at > DATE_SUB(NOW(), INTERVAL :ttl SECOND)
        ORDER BY t.updated_at DESC
        LIMIT 5
    ");
    $stmt->bindValue(':room', $roomId, PDO::PARAM_INT);
    $stmt->bindValue(':viewer', $viewerId, PDO::PARAM_INT);
    $stmt->bindValue(':ttl', TYPING_TTL, PDO::PARAM_INT);
    $stmt->execute();
    return array_map(function ($row) {
        return ['id' => (int)$row['id'], 'name' => $row['name']];
    }, $stmt->fetchAll());
}

/**
 * پاک کردن وضعیت «در حال نوشتن»؛ پس از ارسال پیام هم صدا زده می‌شود
 * @param int $roomId
 * @param int $userId
 */
function clearTyping($roomId, $userId) {
    $stmt = getDB()->prepare("DELETE FROM typing_status WHERE room_id = :room AND user_id = :user");
    $stmt->execute([':room' => $roomId, ':user' => $userId]);
    if ($stmt->rowCount() > 0) {
        @touch(EVENT_SIGNAL_FILE);
    }
}

/**
 * اطلاعیه‌های فعال ادمین که کاربر هنوز نبسته است
 * @param int $userId
 * @return array
 */
function getActiveAnnouncements($userId) {
    $stmt = getDB()->prepare("
        SELECT a.id, a.title, a.body, a.level, a.created_at
        FROM announcements a
        LEFT JOIN announcement_dismissals d ON d.announcement_id = a.id AND d.user_id = :user
        WHERE a.is_active = 1 AND (a.expires_at IS NULL OR a.expires_at > NOW()) AND d.user_id IS NULL
        ORDER BY a.id DESC
        LIMIT 3
    ");
    $stmt->execute([':user' => $userId]);
    return array_map(function ($row) {
        return [
            'id' => (int)$row['id'],
            'title' => $row['title'],
            'body' => $row['body'],
            'level' => $row['level'],
            'time' => $row['created_at']
        ];
    }, $stmt->fetchAll());
}

// ==============================================
// نظرسنجی
// ==============================================

/**
 * داده نظرسنجی پیام‌ها برای یک بیننده
 * تا وقتی بیننده رأی نداده و نظرسنجی باز است، تعداد رأی‌ها فرستاده نمی‌شود
 * @param int[] $messageIds
 * @param int $viewerId
 * @param bool $canModerate مدیر روم یا گفتگوی خصوصی
 * @return array کلید: شناسه پیام
 */
function serializePolls(array $messageIds, $viewerId, $canModerate) {
    if (!$messageIds) {
        return [];
    }
    $db = getDB();
    $ids = implode(',', array_map('intval', $messageIds));
    $polls = $db->query("
        SELECT id, message_id, question, is_anonymous, allows_multiple, created_by, closed_at
        FROM polls WHERE message_id IN ($ids)
    ")->fetchAll();
    if (!$polls) {
        return [];
    }
    $pollIds = implode(',', array_map('intval', array_column($polls, 'id')));

    $stmt = $db->prepare("
        SELECT o.id, o.poll_id, o.text, COUNT(v.user_id) AS votes, COALESCE(SUM(v.user_id = :viewer), 0) AS mine
        FROM poll_options o
        LEFT JOIN poll_votes v ON v.option_id = o.id
        WHERE o.poll_id IN ($pollIds)
        GROUP BY o.id, o.poll_id, o.text, o.position
        ORDER BY o.poll_id, o.position
    ");
    $stmt->execute([':viewer' => $viewerId]);
    $options = [];
    foreach ($stmt->fetchAll() as $row) {
        $options[(int)$row['poll_id']][] = $row;
    }

    $voters = [];
    foreach ($db->query("SELECT poll_id, COUNT(DISTINCT user_id) AS total FROM poll_votes WHERE poll_id IN ($pollIds) GROUP BY poll_id") as $row) {
        $voters[(int)$row['poll_id']] = (int)$row['total'];
    }

    $result = [];
    foreach ($polls as $poll) {
        $pollId = (int)$poll['id'];
        $closed = $poll['closed_at'] !== null;
        $voted = false;
        foreach ($options[$pollId] ?? [] as $option) {
            if ((int)$option['mine'] > 0) {
                $voted = true;
            }
        }
        $showResults = $voted || $closed;
        $result[(int)$poll['message_id']] = [
            'id' => $pollId,
            'question' => $poll['question'],
            'anonymous' => (bool)$poll['is_anonymous'],
            'multiple' => (bool)$poll['allows_multiple'],
            'closed' => $closed,
            'voted' => $voted,
            'total_voters' => $showResults ? ($voters[$pollId] ?? 0) : null,
            'can_close' => !$closed && ($canModerate || (int)$poll['created_by'] === (int)$viewerId),
            'options' => array_map(function ($option) use ($showResults) {
                return [
                    'id' => (int)$option['id'],
                    'text' => $option['text'],
                    'votes' => $showResults ? (int)$option['votes'] : null,
                    'mine' => (int)$option['mine'] > 0
                ];
            }, $options[$pollId] ?? [])
        ];
    }
    return $result;
}

/**
 * ساخت نظرسنجی برای یک پیام تازه؛ داخل تراکنش فراخواننده اجرا می‌شود
 * @param int $messageId
 * @param int $userId
 * @param string $question
 * @param string[] $options
 * @param bool $anonymous
 * @param bool $multiple
 */
function insertPoll($messageId, $userId, $question, array $options, $anonymous, $multiple) {
    $db = getDB();
    $stmt = $db->prepare("
        INSERT INTO polls (message_id, question, is_anonymous, allows_multiple, created_by)
        VALUES (:message, :question, :anonymous, :multiple, :user)
    ");
    $stmt->execute([
        ':message' => $messageId,
        ':question' => $question,
        ':anonymous' => $anonymous ? 1 : 0,
        ':multiple' => $multiple ? 1 : 0,
        ':user' => $userId
    ]);
    $pollId = (int)$db->lastInsertId();
    $insert = $db->prepare("INSERT INTO poll_options (poll_id, position, text) VALUES (:poll, :position, :text)");
    foreach (array_values($options) as $position => $text) {
        $insert->execute([':poll' => $pollId, ':position' => $position, ':text' => $text]);
    }
}

// ==============================================
// فضای ذخیره و ابزار پیام
// ==============================================

/**
 * حجم همه فایل‌های کاربر که هنوز روی دیسک هستند (پیام حذف‌شده تا پاکسازی نهایی می‌ماند)
 * @param int $userId
 * @return int بایت
 */
function getUserStorageUsage($userId) {
    $stmt = getDB()->prepare("SELECT COALESCE(SUM(file_size), 0) FROM messages WHERE user_id = :user AND file_path IS NOT NULL");
    $stmt->execute([':user' => $userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * سهمیه فضای کاربر؛ صفر یعنی بدون محدودیت
 * @param int $userId
 * @return int بایت
 */
function getUserStorageQuota($userId) {
    $stmt = getDB()->prepare("SELECT storage_quota_mb FROM users WHERE id = :user");
    $stmt->execute([':user' => $userId]);
    $value = $stmt->fetchColumn();
    $mb = ($value === null || $value === false) ? (int)STORAGE_QUOTA_MB : (int)$value;
    return $mb * 1024 * 1024;
}

/**
 * آیا افزودن این حجم از سهمیه فضای کاربر بیشتر می‌شود؟
 * @param int $userId
 * @param int $bytes
 * @return bool
 */
function exceedsStorageQuota($userId, $bytes) {
    $quota = getUserStorageQuota($userId);
    return $quota > 0 && getUserStorageUsage($userId) + $bytes > $quota;
}

/**
 * پیام فرستنده خوانده‌شده حساب می‌شود و پیش‌نویس روم پاک می‌شود
 * @param int $userId
 * @param int $roomId
 * @param int $messageId
 * @param bool $clearDraft فوروارد پیش‌نویس روم مقصد را پاک نمی‌کند
 */
function markOwnMessageRead($userId, $roomId, $messageId, $clearDraft = true) {
    $stmt = getDB()->prepare("
        UPDATE users_rooms
        SET last_read_message_id = GREATEST(last_read_message_id, :id1),
            last_delivered_message_id = GREATEST(last_delivered_message_id, :id2),
            draft_text = IF(:clear1, NULL, draft_text), draft_reply_to = IF(:clear2, NULL, draft_reply_to),
            draft_updated_at = IF(:clear3, NULL, draft_updated_at)
        WHERE user_id = :user AND room_id = :room
    ");
    $stmt->execute([':clear1' => (int)$clearDraft, ':clear2' => (int)$clearDraft, ':clear3' => (int)$clearDraft, ':id1' => $messageId, ':id2' => $messageId, ':user' => $userId, ':room' => $roomId]);
}

/**
 * شناسه‌های پیام از ورودی message_ids (با کاما) یا message_id، بدون تکرار
 * @return int[]
 */
function requestedMessageIds() {
    $raw = $_POST['message_ids'] ?? ($_POST['message_id'] ?? '');
    if (!is_string($raw)) {
        return [];
    }
    $ids = [];
    foreach (explode(',', $raw) as $part) {
        $id = validatePositiveInt(trim($part));
        if ($id) {
            $ids[$id] = $id;
        }
    }
    return array_values($ids);
}

/**
 * نام نمایشی هر روم کاربر (برای روم خصوصی نام طرف مقابل)
 * @param int $userId
 * @return array کلید: شناسه روم
 */
function roomDisplayNames($userId) {
    $names = [];
    foreach (getRoomList($userId) as $room) {
        $names[$room['id']] = $room['name'];
    }
    return $names;
}
