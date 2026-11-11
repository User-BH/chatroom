/**
 * منطق صفحه چت (chat.php)
 * همگام‌سازی با SSE و در صورت نبودن آن با polling؛ پیام متنی در صف محلی می‌ماند تا
 * ارسال شود. هیچ متن کاربری به صورت HTML تفسیر نمی‌شود.
 * چت روم پیشرفته - نسخه 3.0
 */
(function () {
    'use strict';

    const config = document.body.dataset;
    const csrfToken = config.csrfToken;
    const csrfName = config.csrfName;
    const userId = Number(config.userId);
    const siteName = config.siteName;
    const maxFileSize = Number(config.maxFileSize);
    const QUEUE_KEY = 'chatroom_queue_' + userId;
    const POLL_VISIBLE_MS = 3000;
    const POLL_HIDDEN_MS = 15000;
    const SSE_RETRY_MS = 60000;
    const MAX_RECORDING_MS = 5 * 60 * 1000;
    const REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

    const state = {
        roomId: Number(config.roomId),
        roomType: 'group',
        role: 'member',
        muted: false,
        memberCount: 0,
        cursor: 0,
        rooms: [],
        messages: new Map(),
        receipts: null,
        pinned: [],
        hasOlder: false,
        loadingOlder: false,
        atLatest: true,
        lastMarkedRead: 0,
        replyTo: null,
        editing: null,
        selected: null,
        members: null,
        mentionMatches: [],
        mentionIndex: 0,
        leaving: false,
        loadToken: 0,
        roomFilter: 'all',
        roomQuery: '',
        selection: new Set(),
        typing: [],
        typingSentAt: 0,
        onlineCount: 0,
        announcements: [],
        dismissed: [],
        draftSaved: '',
        draftTimer: null,
        notifySnapshot: null,
        globalResults: null
    };

    const sync = { source: null, pollTimer: null, sseRetryTimer: null, sseFailures: 0, inFlight: false, generation: 0 };

    const $ = function (id) { return document.getElementById(id); };
    const messagesEl = $('messages');
    const input = $('messageInput');
    const contextMenu = $('contextMenu');
    const toastEl = $('toast');

    // ---------- ابزارها ----------

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    }

    const FA_DIGITS = '۰۱۲۳۴۵۶۷۸۹';

    /** اعداد لاتین به فارسی؛ فقط برای نمایش */
    function fa(value) {
        return String(value).replace(/[0-9]/g, function (digit) { return FA_DIGITS[digit]; });
    }

    function formatSize(bytes) {
        if (bytes === null || bytes === undefined) return '';
        if (bytes < 1024) return fa(bytes) + ' بایت';
        if (bytes < 1048576) return fa((bytes / 1024).toFixed(0)) + ' کیلوبایت';
        return fa((bytes / 1048576).toFixed(1)).replace('.', '٫') + ' مگابایت';
    }

    const ICON_PATHS = {
        check: 'M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z',
        checks: 'M18 7l-1.41-1.41-6.34 6.34 1.41 1.41L18 7zm4.24-1.41L11.66 16.17 7.48 12l-1.41 1.41L11.66 19l12-12-1.42-1.41zM.41 13.41L6 19l1.41-1.41L1.83 12 .41 13.41z',
        file: 'M14 2H6c-1.1 0-2 .9-2 2v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zm4 18H6V4h7v5h5v11z',
        pin: 'M16 9V4h1c.55 0 1-.45 1-1s-.45-1-1-1H7c-.55 0-1 .45-1 1s.45 1 1 1h1v5c0 1.66-1.34 3-3 3v2h5.97v7l1 1 1-1v-7H19v-2c-1.66 0-3-1.34-3-3z',
        forward: 'M12 8V4l8 8-8 8v-4H4V8z',
        close: 'M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z',
        bell: 'M12 22c1.1 0 2-.9 2-2h-4c0 1.1.9 2 2 2zm6-6v-5c0-3.07-1.63-5.64-4.5-6.32V4c0-.83-.67-1.5-1.5-1.5s-1.5.67-1.5 1.5v.68C7.64 5.36 6 7.92 6 11v5l-2 2v1h16v-1l-2-2z',
        'bell-off': 'M20 18.69L7.84 6.14 5.27 3.49 4 4.76l2.8 2.8v.01c-.52.99-.8 2.16-.8 3.42v5l-2 2v1h13.73l2 2L21 19.72l-1-1.03zM12 22c1.11 0 2-.89 2-2h-4c0 1.11.89 2 2 2zm6-7.32V11c0-3.08-1.64-5.64-4.5-6.32V4c0-.83-.67-1.5-1.5-1.5s-1.5.67-1.5 1.5v.68c-.15.03-.29.08-.42.12-.1.03-.2.07-.3.11h-.01c-.01 0-.01 0-.02.01-.23.09-.46.2-.68.31 0 0-.01 0-.01.01L18 14.68z',
        clock: 'M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z'
    };

    function svgIcon(name) {
        const svgNs = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(svgNs, 'svg');
        svg.setAttribute('class', 'i');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        const path = document.createElementNS(svgNs, 'path');
        path.setAttribute('d', ICON_PATHS[name]);
        svg.appendChild(path);
        return svg;
    }

    /** زمان سرور به صورت «Y-m-d H:i:s» و به وقت تهران است */
    function parseServerTime(value) {
        const date = new Date(String(value).replace(' ', 'T'));
        return isNaN(date) ? new Date() : date;
    }

    function sameDay(a, b) {
        return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
    }

    function dayLabel(date) {
        const today = new Date();
        const yesterday = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1);
        if (sameDay(date, today)) return 'امروز';
        if (sameDay(date, yesterday)) return 'دیروز';
        try {
            return new Intl.DateTimeFormat('fa-IR', { day: 'numeric', month: 'long', year: 'numeric' }).format(date);
        } catch (error) {
            return fa(date.toLocaleDateString());
        }
    }

    function listTime(value) {
        const date = parseServerTime(value);
        const now = new Date();
        if (sameDay(date, now)) {
            return fa(String(date.getHours()).padStart(2, '0') + ':' + String(date.getMinutes()).padStart(2, '0'));
        }
        if (sameDay(date, new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1))) return 'دیروز';
        try {
            return new Intl.DateTimeFormat('fa-IR', { day: 'numeric', month: 'short' }).format(date);
        } catch (error) {
            return fa(date.toLocaleDateString());
        }
    }

    function showToast(message) {
        toastEl.textContent = message;
        toastEl.classList.add('show');
        clearTimeout(showToast.timer);
        showToast.timer = setTimeout(function () { toastEl.classList.remove('show'); }, 3000);
    }

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }

    function goToLogin() {
        if (state.leaving) return;
        state.leaving = true;
        location.href = 'login.php?error=session';
    }

    /** درخواست به API با توکن CSRF */
    async function api(url, options) {
        const response = await fetch(url, Object.assign({
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrfToken }
        }, options));
        if (response.status === 401) {
            goToLogin();
            throw new Error('session expired');
        }
        const data = await response.json();
        data.status = response.status;
        return data;
    }

    function roomQuery() {
        return 'room_id=' + state.roomId;
    }

    function postForm(fields) {
        const form = new FormData();
        form.append('room_id', state.roomId);
        Object.keys(fields).forEach(function (key) {
            if (fields[key] !== null && fields[key] !== undefined) form.append(key, fields[key]);
        });
        return { method: 'POST', body: form };
    }

    // ---------- نوار کناری ----------

    function roomMatchesFilter(room) {
        if (state.roomFilter !== 'all' && room.type !== state.roomFilter) return false;
        return state.roomQuery === '' || room.name.toLowerCase().indexOf(state.roomQuery) !== -1;
    }

    function buildRoomItem(room) {
        const item = el('button', 'room' + (room.id === state.roomId ? ' active' : ''));
        item.type = 'button';
        item.dataset.roomId = room.id;
        if (room.id === state.roomId) item.setAttribute('aria-current', 'true');

        const avatar = el('div', 'avatar', room.initials);
        avatar.style.background = room.color;
        if (room.peer && room.peer.online) avatar.appendChild(el('span', 'online-dot'));
        item.appendChild(avatar);

        const body = el('div', 'room-body');
        const top = el('div', 'room-top');
        const name = el('span', 'room-name', room.name);
        if (room.muted) name.appendChild(svgIcon('bell-off'));
        top.appendChild(name);
        if (room.last) top.appendChild(el('span', 'room-time', listTime(room.last.time)));
        body.appendChild(top);

        const bottom = el('div', 'room-bottom');
        const last = el('span', 'room-last');
        if (room.draft && room.id !== state.roomId) {
            last.appendChild(el('b', 'draft-label', 'پیش‌نویس: '));
            last.appendChild(document.createTextNode(room.draft));
        } else if (room.last) {
            if (room.last.sender) last.appendChild(el('b', null, room.last.sender + ': '));
            appendTextWithMentions(last, room.last.text);
        } else {
            last.textContent = room.type === 'direct' ? 'گفتگوی خصوصی' : 'هنوز پیامی نیست';
        }
        bottom.appendChild(last);
        if (room.mentions > 0) bottom.appendChild(el('span', 'count mention', '@'));
        if (room.unread > 0 && room.id !== state.roomId) bottom.appendChild(el('span', 'count' + (room.muted ? ' muted' : ''), room.unread > 99 ? '+۹۹' : fa(room.unread)));
        body.appendChild(bottom);
        item.appendChild(body);

        item.addEventListener('click', function () {
            openRoomView();
            if (room.id !== state.roomId) switchRoom(room.id, true);
        });
        return item;
    }

    function renderRooms() {
        const list = $('roomList');
        list.textContent = '';
        let totalUnread = 0;
        state.rooms.forEach(function (room) {
            if (room.id !== state.roomId) totalUnread += room.unread;
            if (roomMatchesFilter(room)) list.appendChild(buildRoomItem(room));
        });
        if (!list.firstChild) {
            list.appendChild(el('div', 'rooms-empty', state.roomQuery ? 'گفتگویی با این نام پیدا نشد.' : 'گفتگویی در این دسته نیست.'));
        }
        renderGlobalResults(list);

        const current = state.rooms.find(function (room) { return room.id === state.roomId; });
        if (current) {
            $('roomName').textContent = current.name;
            const avatar = $('roomAvatar');
            avatar.replaceChildren(document.createTextNode(current.initials), $('roomOnlineDot'));
            avatar.style.background = current.color;
            document.title = (totalUnread > 0 ? '(' + fa(totalUnread) + ') ' : '') + current.name + ' - ' + siteName;
        }
        updateHeaderStatus();
    }

    // در موبایل فهرست گفتگوها و خود گفتگو جدا نمایش داده می‌شوند
    function openRoomView() { document.body.classList.add('room-open'); }
    function showRoomList() { document.body.classList.remove('room-open'); }

    function updateOnlineCount(count) {
        state.onlineCount = count;
        updateHeaderStatus();
    }

    function renderPinned() {
        const bar = $('pinnedBar');
        bar.hidden = state.pinned.length === 0;
        if (state.pinned.length > 0) {
            $('pinnedText').textContent = state.pinned[0].sender_name + ': ' + state.pinned[0].text;
        }
    }

    // ---------- بارگذاری روم ----------

    async function switchRoom(roomId, pushHistory, aroundId) {
        // پیش‌نویس روم قبلی ذخیره و جعبه نوشتن برای روم تازه خالی می‌شود
        saveDraftNow(state.roomId);
        stopTyping(state.roomId);
        stopSync();
        exitSelection();
        state.roomId = roomId;
        state.members = null;
        state.typing = [];
        cancelComposerMode();
        input.value = '';
        input.style.height = 'auto';
        syncComposerState();
        hideMentions();
        closeSearch();
        closeInfo();
        $('infoBody').textContent = '';
        if (pushHistory) history.pushState({ room: roomId }, '', 'chat.php?room=' + roomId);
        await loadRoom(aroundId);
    }

    function clearMessages() {
        state.messages.clear();
        messagesEl.textContent = '';
    }

    function applyRoomData(data) {
        state.roomType = data.room_type;
        state.role = data.role;
        state.muted = data.muted;
        state.memberCount = data.member_count;
        state.receipts = data.receipts;
        state.pinned = data.pinned;
        state.hasOlder = data.has_older;
        state.atLatest = !data.has_newer;
        state.cursor = data.cursor;
        setRooms(data.rooms);
        state.typing = data.typing || [];
        setAnnouncements(data.announcements || []);
        input.placeholder = state.muted ? 'شما در این روم ساکت شده‌اید' : 'پیام بنویسید…';
        renderRooms();
        renderPinned();
        updateOnlineCount(data.online_count);
    }

    async function loadRoom(aroundId) {
        const token = ++state.loadToken;
        clearMessages();
        const loading = el('div', 'loading', 'در حال بارگذاری...');
        messagesEl.appendChild(loading);
        state.lastMarkedRead = 0;

        try {
            const around = aroundId ? '&around_id=' + aroundId : '';
            const result = await api('get_messages.php?' + roomQuery() + '&last_id=0' + around);
            if (token !== state.loadToken) return;

            if (!result.success) {
                // دسترسی به این روم بسته شده؛ به روم دیگری برمی‌گردیم
                if (result.status === 403) {
                    showToast(result.message);
                    const fallback = state.rooms.find(function (room) { return room.id !== state.roomId; });
                    if (fallback) {
                        switchRoom(fallback.id, true);
                    } else {
                        location.href = 'chat.php';
                    }
                    return;
                }
                loading.textContent = result.message;
                return;
            }

            loading.remove();
            applyRoomData(result.data);
            result.data.messages.forEach(upsertMessage);
            renderPendingQueue();
            updateEmptyState();
            regroup();
            refreshTicks();
            renderSelection();
            applyDraft(result.data.draft);

            if (aroundId) {
                focusMessage(aroundId);
            } else {
                scrollToBottom();
                markReadSoon();
            }
            startSync();
            flushQueue();
        } catch (error) {
            if (token === state.loadToken && !state.leaving) {
                console.error('Error loading room:', error);
                loading.textContent = 'خطا در بارگذاری پیام‌ها';
                setConnectionState(false);
                setTimeout(function () {
                    if (token === state.loadToken) loadRoom(aroundId);
                }, 5000);
            }
        }
    }

    async function loadOlder() {
        if (state.loadingOlder || !state.hasOlder || state.messages.size === 0) return;
        state.loadingOlder = true;
        const oldest = Math.min.apply(null, Array.from(state.messages.keys()));
        const previousHeight = messagesEl.scrollHeight;
        const token = state.loadToken;
        try {
            const result = await api('get_messages.php?' + roomQuery() + '&last_id=0&before_id=' + oldest);
            if (token !== state.loadToken || !result.success) return;
            state.hasOlder = result.data.has_older;
            result.data.messages.forEach(upsertMessage);
            regroup();
            refreshTicks();
            messagesEl.scrollTop += messagesEl.scrollHeight - previousHeight;
        } catch (error) {
            console.error('Error loading older messages:', error);
        } finally {
            state.loadingOlder = false;
        }
    }

    function updateEmptyState() {
        const existing = messagesEl.querySelector('.empty-room');
        const isEmpty = state.messages.size === 0 && !messagesEl.querySelector('.message');
        if (isEmpty && !existing) {
            messagesEl.appendChild(el('div', 'empty-room', 'هنوز پیامی در این گفتگو نیست.'));
        } else if (!isEmpty && existing) {
            existing.remove();
        }
    }

    // ---------- نمایش پیام ----------

    function appendTextWithMentions(parent, text) {
        const parts = text.split(/(@[a-zA-Z0-9_]{3,50})/);
        parts.forEach(function (part, index) {
            if (index % 2 === 1) {
                parent.appendChild(el('span', 'mention', part));
            } else if (part) {
                parent.appendChild(document.createTextNode(part));
            }
        });
    }

    function renderAttachment(bubble, msg) {
        if (!msg.file_url) return;
        if (msg.message_type === 'image') {
            const image = el('img', 'message-image');
            image.src = msg.file_url;
            image.alt = msg.file_name || '';
            image.loading = 'lazy';
            image.addEventListener('click', function (event) {
                event.stopPropagation();
                window.open(msg.file_url, '_blank', 'noopener');
            });
            bubble.appendChild(image);
        } else if (msg.message_type === 'voice') {
            const audio = el('audio', 'message-audio');
            audio.controls = true;
            audio.preload = 'none';
            audio.src = msg.file_url;
            audio.addEventListener('click', function (event) { event.stopPropagation(); });
            bubble.appendChild(audio);
        } else {
            const link = el('a', 'message-file');
            link.href = msg.file_url;
            link.addEventListener('click', function (event) { event.stopPropagation(); });
            const iconBox = el('span', 'file-icon');
            iconBox.appendChild(svgIcon('file'));
            link.appendChild(iconBox);
            const info = el('div');
            info.appendChild(el('b', null, msg.file_name));
            info.appendChild(el('span', 'message-file-size', formatSize(msg.file_size)));
            link.appendChild(info);
            bubble.appendChild(link);
        }
    }

    function replyLabel(msg) {
        if (msg.reply_message) {
            return msg.reply_message.length > 60 ? msg.reply_message.substring(0, 60) + '...' : msg.reply_message;
        }
        return msg.reply_type === 'image' ? 'تصویر' : msg.reply_type === 'voice' ? 'پیام صوتی' : 'فایل';
    }

    function buildMessageElement(msg) {
        const row = el('div', 'message ' + (msg.is_mine ? 'outgoing' : 'incoming') + (msg.mentions_me ? ' mentioned' : '')
            + (msg.message_type === 'poll' ? ' has-poll' : '') + (state.selection.has(msg.id) ? ' selected' : ''));
        row.dataset.id = msg.id;
        row.dataset.sender = msg.user_id;

        // در گروه، کنار پیام دیگران آواتار فرستنده می‌آید
        if (!msg.is_mine && state.roomType !== 'direct') {
            const avatar = el('div', 'avatar sm', msg.initials);
            avatar.style.background = msg.avatar_color;
            avatar.title = msg.sender_name;
            row.appendChild(avatar);
        }

        row.appendChild(el('span', 'select-mark'));

        const bubble = el('div', 'message-bubble');
        bindMessageGestures(row, bubble, msg.id);

        if (msg.forwarded_from) {
            const forwarded = el('div', 'forwarded');
            forwarded.appendChild(svgIcon('forward'));
            forwarded.appendChild(el('span', null, 'فوروارد از ' + msg.forwarded_from));
            bubble.appendChild(forwarded);
        }

        if (msg.reply_to && msg.reply_sender_name) {
            const reply = el('div', 'reply-preview');
            reply.appendChild(el('div', 'reply-preview-name', msg.reply_sender_name));
            reply.appendChild(el('div', 'reply-preview-text', replyLabel(msg)));
            reply.addEventListener('click', function (event) {
                event.stopPropagation();
                jumpToMessage(msg.reply_to);
            });
            bubble.appendChild(reply);
        }

        if (!msg.is_mine && state.roomType !== 'direct') {
            const sender = el('div', 'message-sender', msg.sender_name);
            sender.style.color = msg.avatar_color;
            bubble.appendChild(sender);
        }

        renderAttachment(bubble, msg);
        renderPoll(bubble, msg);

        if (msg.message && msg.message_type !== 'poll') {
            const text = el('div', 'message-text');
            appendTextWithMentions(text, msg.message);
            bubble.appendChild(text);
        }

        if (msg.reactions.length > 0) {
            const reactions = el('div', 'reactions');
            msg.reactions.forEach(function (reaction) {
                const chip = el('button', 'reaction-chip' + (reaction.mine ? ' mine' : ''), reaction.emoji + ' ' + fa(reaction.count));
                chip.type = 'button';
                chip.addEventListener('click', function (event) {
                    event.stopPropagation();
                    toggleReaction(msg.id, reaction.emoji);
                });
                reactions.appendChild(chip);
            });
            bubble.appendChild(reactions);
        }

        const time = el('div', 'message-time');
        if (msg.is_pinned) time.appendChild(svgIcon('pin'));
        if (msg.is_edited) time.appendChild(el('span', null, 'ویرایش‌شده ·'));
        time.appendChild(el('span', null, fa(msg.time)));
        if (msg.is_mine) time.appendChild(el('span', 'tick'));
        bubble.appendChild(time);

        row.appendChild(bubble);
        return row;
    }

    /**
     * جداکننده روز و گروه‌بندی پیام‌های پشت‌سرهم یک فرستنده
     * پس از هر تغییر گروهی در فهرست پیام‌ها صدا زده می‌شود
     */
    function regroup() {
        messagesEl.querySelectorAll('.day').forEach(function (node) { node.remove(); });
        let previous = null;
        let previousDate = null;
        messagesEl.querySelectorAll('.message').forEach(function (row) {
            const msg = state.messages.get(Number(row.dataset.id));
            const date = msg ? parseServerTime(msg.full_time) : new Date();
            if (!previousDate || !sameDay(previousDate, date)) {
                messagesEl.insertBefore(el('div', 'day', dayLabel(date)), row);
                previous = null;
            }
            const same = previous !== null
                && previous.dataset.sender === row.dataset.sender
                && previous.classList.contains('outgoing') === row.classList.contains('outgoing')
                && date - previousDate < 5 * 60 * 1000;
            row.classList.toggle('same', same);
            previous = row;
            previousDate = date;
        });
    }

    /** پیام را در جای درست بر اساس شناسه قرار می‌دهد یا جایگزین می‌کند */
    function upsertMessage(msg) {
        const element = buildMessageElement(msg);
        const existing = messagesEl.querySelector('.message[data-id="' + msg.id + '"]');
        state.messages.set(msg.id, msg);
        if (existing) {
            existing.replaceWith(element);
            return;
        }
        const emptyNote = messagesEl.querySelector('.empty-room');
        if (emptyNote) emptyNote.remove();

        const rows = messagesEl.querySelectorAll('.message:not(.pending)');
        let before = null;
        for (let i = rows.length - 1; i >= 0; i--) {
            if (Number(rows[i].dataset.id) < msg.id) break;
            before = rows[i];
        }
        messagesEl.insertBefore(element, before || messagesEl.querySelector('.message.pending'));
    }

    function removeMessage(id) {
        state.messages.delete(id);
        if (state.selection.delete(id)) renderSelection();
        const row = messagesEl.querySelector('.message[data-id="' + id + '"]');
        if (row) row.remove();
        updateEmptyState();
        regroup();
    }

    /** وضعیت ارسال پیام‌های خودم از روی نشانگر سایر اعضا */
    function refreshTicks() {
        const receipts = state.receipts;
        messagesEl.querySelectorAll('.message.outgoing:not(.pending)').forEach(function (row) {
            const tick = row.querySelector('.tick');
            if (!tick) return;
            if (receipts === null || receipts.length === 0) {
                tick.replaceChildren(svgIcon('check'));
                tick.className = 'tick';
                tick.title = 'ارسال شد';
                return;
            }
            const id = Number(row.dataset.id);
            const delivered = receipts.filter(function (r) { return r.delivered >= id; }).length;
            const read = receipts.filter(function (r) { return r.read >= id; }).length;
            const allRead = read === receipts.length;
            tick.replaceChildren(svgIcon(delivered === receipts.length ? 'checks' : 'check'));
            tick.className = 'tick' + (allRead ? ' read' : '');
            tick.title = receipts.length > 1
                ? 'خوانده‌شده توسط ' + fa(read) + ' از ' + fa(receipts.length)
                : (allRead ? 'خوانده شد' : (delivered ? 'تحویل شد' : 'ارسال شد'));
        });
    }

    function focusMessage(id) {
        const row = messagesEl.querySelector('.message[data-id="' + id + '"]');
        if (!row) return false;
        row.scrollIntoView({ block: 'center' });
        row.classList.remove('highlight');
        void row.offsetHeight;
        row.classList.add('highlight');
        return true;
    }

    function jumpToMessage(id) {
        closeSearch();
        if (focusMessage(id)) return;
        stopSync();
        loadRoom(id);
    }

    function scrollToBottom() {
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function isScrolledToBottom() {
        return messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight < 100;
    }

    // ---------- همگام‌سازی ----------

    function setConnectionState(online, text) {
        const bar = $('connectionBar');
        bar.hidden = online;
        if (!online) bar.textContent = text || 'اتصال قطع است؛ پیام‌ها پس از برقراری ارسال می‌شوند.';
    }

    function applySync(payload) {
        if (payload.resync) {
            stopSync();
            loadRoom();
            return;
        }
        state.cursor = payload.cursor;
        setConnectionState(true);

        const wasAtBottom = isScrolledToBottom();
        let hasNew = false;

        payload.messages.forEach(function (msg) {
            const known = state.messages.has(msg.id);
            // وقتی کاربر پیام‌های قدیمی را می‌بیند، پیام جدید بین آن‌ها نمی‌نشیند
            if (!known && !state.atLatest) return;
            if (!known) hasNew = true;
            upsertMessage(msg);
        });
        payload.deleted_ids.forEach(removeMessage);
        regroup();

        if (payload.pinned) {
            state.pinned = payload.pinned;
            renderPinned();
        }
        if (payload.receipts !== undefined) {
            state.receipts = payload.receipts;
        }
        refreshTicks();
        state.typing = payload.typing || [];
        setAnnouncements(payload.announcements);
        if (payload.rooms) {
            setRooms(payload.rooms);
            if (!state.rooms.some(function (room) { return room.id === state.roomId; })) {
                loadRoom();
                return;
            }
            renderRooms();
        }
        updateOnlineCount(payload.online_count);
        if (state.selection.size > 0) renderSelection();

        // نوار سنجاق یا واکنش جدید ارتفاع را عوض می‌کند؛ کاربر پایین گفتگو همان‌جا می‌ماند
        if (wasAtBottom) scrollToBottom();
        if (hasNew) markReadSoon();
    }

    function startSync() {
        stopSync();
        if (window.EventSource && sync.sseFailures < 3) {
            startEventSource();
        } else {
            startPolling();
        }
    }

    function stopSync() {
        sync.generation++;
        if (sync.source) {
            sync.source.close();
            sync.source = null;
        }
        clearTimeout(sync.pollTimer);
        sync.pollTimer = null;
        clearTimeout(sync.sseRetryTimer);
        sync.sseRetryTimer = null;
    }

    function startEventSource() {
        const source = new EventSource('events.php?' + roomQuery() + '&cursor=' + state.cursor);
        sync.source = source;

        source.addEventListener('sync', function (event) {
            sync.sseFailures = 0;
            applySync(JSON.parse(event.data));
        });

        // قطع طبیعی پس از پایان عمر اتصال هم خطا گزارش می‌شود و مرورگر خودش وصل می‌شود؛
        // خطای پشت سر هم یعنی SSE در دسترس نیست (مثلاً ظرفیت پر است)
        source.addEventListener('error', function () {
            if (source !== sync.source) return;
            sync.sseFailures++;
            if (source.readyState === EventSource.CLOSED || sync.sseFailures >= 3) {
                source.close();
                sync.source = null;
                startPolling();
                sync.sseRetryTimer = setTimeout(function () {
                    sync.sseFailures = 0;
                    startSync();
                }, SSE_RETRY_MS);
            }
        });
    }

    function startPolling() {
        clearTimeout(sync.pollTimer);
        // با هر توقف نسل عوض می‌شود تا حلقه قدیمی پس از تعویض روم ادامه ندهد
        const generation = sync.generation;
        const tick = async function () {
            if (generation !== sync.generation) return;
            await pollOnce();
            if (generation !== sync.generation) return;
            sync.pollTimer = setTimeout(tick, document.hidden ? POLL_HIDDEN_MS : POLL_VISIBLE_MS);
        };
        sync.pollTimer = setTimeout(tick, 0);
    }

    async function pollOnce() {
        if (sync.inFlight) return;
        sync.inFlight = true;
        const roomId = state.roomId;
        try {
            const result = await api('sync.php?' + roomQuery() + '&cursor=' + state.cursor);
            if (roomId !== state.roomId) return;
            if (result.success) {
                applySync(result.data);
            } else if (result.status === 403) {
                loadRoom();
            }
        } catch (error) {
            if (!state.leaving) setConnectionState(false);
        } finally {
            sync.inFlight = false;
        }
    }

    function markReadSoon() {
        clearTimeout(markReadSoon.timer);
        markReadSoon.timer = setTimeout(markRead, 500);
    }

    async function markRead() {
        if (document.hidden || !state.atLatest || !isScrolledToBottom() || state.messages.size === 0) return;
        const newest = Math.max.apply(null, Array.from(state.messages.keys()));
        if (newest <= state.lastMarkedRead) return;
        state.lastMarkedRead = newest;
        try {
            const result = await api('mark_read.php', postForm({ message_id: newest }));
            if (result.success) {
                setRooms(result.data.rooms);
                renderRooms();
            }
        } catch (error) {
            state.lastMarkedRead = 0;
        }
    }

    function updateStatus() {
        api('update_status.php', postForm({ status: 'online' })).catch(function () {});
    }

    // ---------- صف ارسال ----------

    function readQueue() {
        try {
            return JSON.parse(localStorage.getItem(QUEUE_KEY)) || [];
        } catch (error) {
            return [];
        }
    }

    function writeQueue(queue) {
        try {
            if (queue.length > 0) {
                localStorage.setItem(QUEUE_KEY, JSON.stringify(queue));
            } else {
                localStorage.removeItem(QUEUE_KEY);
            }
        } catch (error) {
            console.error('Queue storage unavailable:', error);
        }
    }

    function buildPendingElement(item) {
        const row = el('div', 'message outgoing pending');
        row.dataset.token = item.token;
        row.dataset.sender = userId;
        const bubble = el('div', 'message-bubble');
        const text = el('div', 'message-text');
        appendTextWithMentions(text, item.message);
        bubble.appendChild(text);
        const time = el('div', 'message-time');
        time.appendChild(el('span', null, 'در صف ارسال'));
        time.appendChild(svgIcon('clock'));
        bubble.appendChild(time);
        row.appendChild(bubble);
        return row;
    }

    function renderPendingQueue() {
        messagesEl.querySelectorAll('.message.pending').forEach(function (row) { row.remove(); });
        readQueue().filter(function (item) { return item.room_id === state.roomId; }).forEach(function (item) {
            messagesEl.appendChild(buildPendingElement(item));
        });
        regroup();
    }

    function removeFromQueue(token) {
        writeQueue(readQueue().filter(function (item) { return item.token !== token; }));
        const row = messagesEl.querySelector('.message.pending[data-token="' + token + '"]');
        if (row) row.remove();
        updateEmptyState();
        regroup();
    }

    async function flushQueue() {
        if (flushQueue.running || state.leaving) return;
        flushQueue.running = true;
        try {
            let queue = readQueue();
            while (queue.length > 0) {
                const item = queue[0];
                const form = new FormData();
                form.append('room_id', item.room_id);
                form.append('message', item.message);
                form.append('client_token', item.token);
                if (item.reply_to) form.append('reply_to', item.reply_to);

                let result;
                try {
                    result = await api('send_message.php', { method: 'POST', body: form });
                } catch (error) {
                    setConnectionState(false);
                    return; // شبکه قطع است؛ پیام‌ها در صف می‌مانند
                }

                // خطای موقت سرور: بعداً دوباره تلاش می‌شود
                if (result.status >= 500 || result.status === 429) {
                    return;
                }

                removeFromQueue(item.token);
                if (!result.success) {
                    showToast(result.message);
                    if (item.room_id === state.roomId && input.value === '') input.value = item.message;
                }
                setConnectionState(true);
                queue = readQueue();
            }
            if (!sync.source) pollOnce();
        } finally {
            flushQueue.running = false;
        }
    }

    // ---------- ارسال و ویرایش ----------

    function submitComposer() {
        const text = input.value.trim();
        if (!text) return;
        if (state.editing) {
            submitEdit(text);
            return;
        }
        const item = { token: uuid(), room_id: state.roomId, message: text, reply_to: state.replyTo ? state.replyTo.id : null };
        const queue = readQueue();
        queue.push(item);
        writeQueue(queue);
        messagesEl.appendChild(buildPendingElement(item));
        const emptyNote = messagesEl.querySelector('.empty-room');
        if (emptyNote) emptyNote.remove();
        regroup();

        input.value = '';
        input.style.height = 'auto';
        syncComposerState();
        cancelComposerMode();
        hideMentions();
        // سرور با ثبت پیام پیش‌نویس و «در حال نوشتن» را پاک می‌کند
        clearTimeout(state.draftTimer);
        state.draftSaved = draftSignature();
        state.typingSentAt = 0;
        const sentRoom = state.rooms.find(function (room) { return room.id === state.roomId; });
        if (sentRoom) sentRoom.draft = null;
        scrollToBottom();
        flushQueue();
    }

    async function submitEdit(text) {
        const id = state.editing;
        try {
            const result = await api('edit_message.php', postForm({ message_id: id, text: text }));
            if (result.success) {
                input.value = '';
                input.style.height = 'auto';
                cancelComposerMode();
                syncComposerState();
            } else {
                showToast(result.message);
            }
        } catch (error) {
            showToast('ویرایش انجام نشد؛ اتصال را بررسی کنید.');
        }
    }

    function setComposerBar(name, text) {
        $('composerBar').hidden = false;
        $('composerBarName').textContent = name;
        $('composerBarText').textContent = text;
    }

    function cancelComposerMode() {
        const wasEditing = state.editing !== null;
        state.replyTo = null;
        state.editing = null;
        $('composerBar').hidden = true;
        if (wasEditing) {
            input.value = '';
            input.style.height = 'auto';
            syncComposerState();
        }
    }

    /** دکمه میکروفن وقتی متنی نیست، دکمه ارسال وقتی متن نوشته شده */
    function syncComposerState() {
        $('composer').classList.toggle('has-text', input.value.trim() !== '');
    }

    // ---------- منوی پیام ----------

    /**
     * @param {object} event مختصات باز شدن
     * @param {number} id
     * @param {Element|null} anchor روی لمسی منو کنار حباب پیام باز می‌شود
     */
    function showContextMenu(event, id, anchor) {
        event.preventDefault();
        event.stopPropagation();
        const msg = state.messages.get(id);
        if (!msg) return;
        hideContextMenu();
        state.selected = msg;
        const poll = msg.poll;

        // «خوانده‌شده توسط» مثل تلگرام برای پیام خودم در گروه
        const ownInGroup = msg.is_mine && state.roomType !== 'direct' && state.receipts !== null;
        const readers = ownInGroup ? state.receipts.filter(function (r) { return r.read >= msg.id; }).length : 0;
        const pollVoters = poll && !poll.anonymous && (poll.voted || poll.closed);
        $('menuInfo').hidden = !(ownInGroup || msg.reactions.length > 0 || pollVoters);
        $('menuInfoLabel').textContent = ownInGroup ? 'خوانده‌شده توسط ' + fa(readers) + ' نفر' : 'جزئیات';

        $('menuReply').hidden = state.muted;
        $('menuEdit').hidden = !msg.can_edit;
        $('menuDelete').hidden = !msg.can_delete;
        $('menuPin').hidden = !msg.can_pin;
        $('menuPinLabel').textContent = msg.is_pinned ? 'برداشتن سنجاق' : 'سنجاق';
        $('menuCopy').hidden = !msg.message || msg.message_type === 'poll';
        $('menuRetract').hidden = !(poll && poll.voted && !poll.closed);
        $('menuClosePoll').hidden = !(poll && poll.can_close);

        const row = messagesEl.querySelector('.message[data-id="' + id + '"]');
        if (row) row.classList.add('menu-target');
        contextMenu.classList.add('active');
        const width = contextMenu.offsetWidth;
        const height = contextMenu.offsetHeight;
        let left = event.clientX;
        let top = event.clientY;
        if (anchor) {
            // مثل تلگرام: زیر حباب، و اگر جا نبود بالای آن
            const rect = anchor.getBoundingClientRect();
            $('menuBackdrop').hidden = false;
            left = rect.right - width;
            top = rect.bottom + 6 + height <= window.innerHeight - 8 ? rect.bottom + 6 : rect.top - height - 6;
        }
        contextMenu.style.left = Math.max(8, Math.min(left, window.innerWidth - width - 8)) + 'px';
        contextMenu.style.top = Math.max(8, Math.min(top, window.innerHeight - height - 8)) + 'px';
    }

    function hideContextMenu() {
        contextMenu.classList.remove('active');
        $('menuBackdrop').hidden = true;
        messagesEl.querySelectorAll('.menu-target').forEach(function (row) { row.classList.remove('menu-target'); });
    }

    /** navigator.clipboard فقط روی HTTPS یا localhost وجود دارد */
    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            const area = document.createElement('textarea');
            area.value = text;
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            const copied = document.execCommand('copy');
            document.body.removeChild(area);
            if (copied) {
                resolve();
            } else {
                reject(new Error('copy failed'));
            }
        });
    }

    async function postAction(url, fields) {
        try {
            const result = await api(url, postForm(fields));
            if (!result.success) showToast(result.message);
            return result;
        } catch (error) {
            showToast('انجام نشد؛ اتصال را بررسی کنید.');
            return null;
        }
    }

    function toggleReaction(id, emoji) {
        postAction('react_message.php', { message_id: id, emoji: emoji });
    }

    // ---------- منشن ----------

    function loadMembers() {
        if (state.members === null) {
            state.members = api('room_members.php?' + roomQuery()).then(function (result) {
                return result.success ? result.data.members : [];
            }).catch(function () {
                state.members = null;
                return [];
            });
        }
        return state.members;
    }

    function currentMentionQuery() {
        const before = input.value.slice(0, input.selectionStart);
        const match = before.match(/(?:^|[^a-zA-Z0-9_])@([a-zA-Z0-9_]*)$/);
        return match ? match[1].toLowerCase() : null;
    }

    function hideMentions() {
        state.mentionMatches = [];
        $('mentionBox').hidden = true;
    }

    function renderMentions() {
        const box = $('mentionBox');
        box.textContent = '';
        state.mentionMatches.forEach(function (member, index) {
            const item = el('button', 'mention-item' + (index === state.mentionIndex ? ' active' : ''), member.name);
            item.type = 'button';
            item.appendChild(el('small', null, '@' + member.username));
            item.addEventListener('mousedown', function (event) {
                event.preventDefault();
                insertMention(member);
            });
            box.appendChild(item);
        });
        box.hidden = state.mentionMatches.length === 0;
    }

    async function updateMentions() {
        if (currentMentionQuery() === null) {
            hideMentions();
            return;
        }
        const members = await loadMembers();
        // کاربر در این فاصله ممکن است متن را عوض کرده باشد
        const query = currentMentionQuery();
        if (query === null) {
            hideMentions();
            return;
        }
        state.mentionMatches = members.filter(function (member) {
            return member.username.toLowerCase().indexOf(query) === 0 || member.name.toLowerCase().indexOf(query) !== -1;
        }).slice(0, 8);
        state.mentionIndex = 0;
        renderMentions();
    }

    function insertMention(member) {
        const position = input.selectionStart;
        const before = input.value.slice(0, position).replace(/@[a-zA-Z0-9_]*$/, '@' + member.username + ' ');
        input.value = before + input.value.slice(position);
        input.selectionStart = input.selectionEnd = before.length;
        hideMentions();
        input.focus();
    }

    // ---------- آپلود ----------

    function uploadFile(file, kind) {
        return new Promise(function (resolve) {
            if (file.size > maxFileSize) {
                showToast('حجم فایل ' + file.name + ' بیشتر از حد مجاز است.');
                resolve(false);
                return;
            }
            const form = new FormData();
            form.append('room_id', state.roomId);
            form.append('file', file, file.name);
            if (kind) form.append('kind', kind);

            const bar = $('uploadProgressBar');
            const xhr = new XMLHttpRequest();
            xhr.open('POST', 'upload_file.php');
            xhr.setRequestHeader('X-CSRF-Token', csrfToken);
            $('uploadProgress').hidden = false;
            bar.style.width = '0';
            xhr.upload.addEventListener('progress', function (event) {
                if (event.lengthComputable) bar.style.width = (event.loaded * 100 / event.total) + '%';
            });
            xhr.addEventListener('loadend', function () {
                $('uploadProgress').hidden = true;
                if (xhr.status === 401) {
                    goToLogin();
                    resolve(false);
                    return;
                }
                let data = null;
                try {
                    data = JSON.parse(xhr.responseText);
                } catch (error) {
                    data = null;
                }
                if (xhr.status === 413) {
                    showToast(data && data.message ? data.message : 'حجم فایل بیشتر از حد مجاز است.');
                } else if (!data || !data.success) {
                    showToast(data ? data.message : 'آپلود انجام نشد؛ اتصال را بررسی کنید.');
                }
                if (!sync.source) pollOnce();
                resolve(Boolean(data && data.success));
            });
            xhr.send(form);
        });
    }

    async function uploadFiles(files) {
        for (const file of Array.from(files)) {
            await uploadFile(file);
        }
        scrollToBottom();
    }

    // ---------- پیام صوتی ----------

    const recorder = { media: null, stream: null, chunks: [], timer: null, cancelled: false };

    async function toggleRecording() {
        if (recorder.media) {
            stopRecording(false);
            return;
        }
        // مرورگر میکروفن را فقط روی HTTPS یا localhost می‌دهد
        if (!navigator.mediaDevices || !window.MediaRecorder) {
            showToast('ضبط صدا فقط روی اتصال HTTPS در دسترس است.');
            return;
        }
        try {
            recorder.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (error) {
            showToast('دسترسی به میکروفن داده نشد.');
            return;
        }
        const type = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4'].find(function (candidate) {
            return MediaRecorder.isTypeSupported(candidate);
        });
        recorder.media = new MediaRecorder(recorder.stream, type ? { mimeType: type } : undefined);
        recorder.chunks = [];
        recorder.cancelled = false;
        recorder.media.addEventListener('dataavailable', function (event) {
            if (event.data.size > 0) recorder.chunks.push(event.data);
        });
        recorder.media.addEventListener('stop', function () {
            const mime = recorder.media.mimeType || 'audio/webm';
            const blob = new Blob(recorder.chunks, { type: mime });
            recorder.stream.getTracks().forEach(function (track) { track.stop(); });
            recorder.media = null;
            recorder.stream = null;
            clearTimeout(recorder.timer);
            $('voiceBtn').classList.remove('recording');
            if (!recorder.cancelled && blob.size > 0) {
                const extension = mime.indexOf('ogg') !== -1 ? 'ogg' : mime.indexOf('mp4') !== -1 ? 'm4a' : 'webm';
                uploadFile(new File([blob], 'voice.' + extension, { type: mime }), 'voice').then(scrollToBottom);
            }
        });
        recorder.media.start();
        $('voiceBtn').classList.add('recording');
        showToast('در حال ضبط؛ برای ارسال دوباره بزنید.');
        recorder.timer = setTimeout(function () { stopRecording(false); }, MAX_RECORDING_MS);
    }

    function stopRecording(cancel) {
        if (!recorder.media) return;
        recorder.cancelled = cancel;
        recorder.media.stop();
    }

    // ---------- جست‌وجو ----------

    function openSearch() {
        $('searchPanel').hidden = false;
        $('searchInput').focus();
    }

    function closeSearch() {
        $('searchPanel').hidden = true;
        $('searchInput').value = '';
        $('searchResults').textContent = '';
    }

    async function runSearch() {
        const query = $('searchInput').value.trim();
        const results = $('searchResults');
        if (query.length < 2) {
            results.textContent = '';
            return;
        }
        try {
            const result = await api('search_messages.php?' + roomQuery() + '&q=' + encodeURIComponent(query));
            if (query !== $('searchInput').value.trim()) return;
            results.textContent = '';
            if (!result.success) {
                results.appendChild(el('div', 'search-empty', result.message));
                return;
            }
            if (result.data.results.length === 0) {
                results.appendChild(el('div', 'search-empty', 'نتیجه‌ای پیدا نشد.'));
                return;
            }
            result.data.results.forEach(function (item) {
                const button = el('button', 'search-result');
                button.type = 'button';
                button.appendChild(el('div', 'search-result-meta', item.sender_name + ' · ' + listTime(item.time)));
                button.appendChild(el('div', 'search-result-text', item.text));
                button.addEventListener('click', function () { jumpToMessage(item.id); });
                results.appendChild(button);
            });
        } catch (error) {
            showToast('جست‌وجو انجام نشد.');
        }
    }

    // ---------- گفتگوی خصوصی ----------

    async function openContacts() {
        const list = $('contactList');
        list.textContent = '';
        $('contactsModal').hidden = false;
        try {
            const result = await api('contacts.php?' + roomQuery());
            if (!result.success) {
                list.appendChild(el('div', 'search-empty', result.message));
                return;
            }
            if (result.data.contacts.length === 0) {
                list.appendChild(el('div', 'search-empty', 'هم‌رومی دیگری ندارید.'));
                return;
            }
            result.data.contacts.forEach(function (contact) {
                const item = el('button', 'mention-item', contact.name);
                item.type = 'button';
                item.appendChild(el('small', null, '@' + contact.username));
                item.addEventListener('click', function () { startDirect(contact.id); });
                list.appendChild(item);
            });
        } catch (error) {
            list.appendChild(el('div', 'search-empty', 'فهرست دریافت نشد.'));
        }
    }

    async function startDirect(contactId) {
        const result = await postAction('start_direct.php', { user_id: contactId });
        if (result && result.success) {
            $('contactsModal').hidden = true;
            openRoomView();
            switchRoom(result.data.room_id, true);
        }
    }

    // ---------- لمس و کلیک روی پیام (مثل تلگرام) ----------
    //   دسکتاپ: راست‌کلیک منو، دوبار کلیک واکنش سریع
    //   لمسی: ضربه منو، دو ضربه واکنش سریع، نگه‌داشتن انتخاب، کشیدن به چپ پاسخ

    const LONG_PRESS_MS = 450;
    const DOUBLE_TAP_MS = 260;
    const SWIPE_REPLY_PX = 64;
    const QUICK_REACTION = '👍';
    let gesture = null;
    let lastPointerType = 'mouse';
    let suppressClickUntil = 0;
    let lastTap = { id: 0, time: 0, timer: null };

    function isInteractive(target) {
        return Boolean(target.closest('a, button, audio, img, input, label, textarea, .reply-preview'));
    }

    function vibrate(ms) {
        if (navigator.vibrate) {
            try { navigator.vibrate(ms); } catch (error) { /* بعضی مرورگرها اجازه نمی‌دهند */ }
        }
    }

    function pointAt(x, y) {
        return { clientX: x, clientY: y, preventDefault: function () {}, stopPropagation: function () {} };
    }

    function bindMessageGestures(row, bubble, id) {
        bubble.addEventListener('contextmenu', function (event) {
            event.preventDefault();
            event.stopPropagation();
            // روی لمسی، نگه‌داشتن خودش انتخاب را شروع کرده است
            if (lastPointerType !== 'mouse') return;
            if (state.selection.size > 0) {
                toggleSelect(id);
                return;
            }
            showContextMenu(event, id, null);
        });

        bubble.addEventListener('pointerdown', function (event) {
            if (event.button !== 0 || isInteractive(event.target)) return;
            gesture = { id: id, type: event.pointerType, x: event.clientX, y: event.clientY, dx: 0, row: row, bubble: bubble, timer: null, swiping: false, moved: false, longFired: false };
            if (event.pointerType === 'mouse') return;
            bubble.classList.add('pressing');
            gesture.timer = setTimeout(function () {
                if (!gesture || gesture.id !== id || gesture.moved) return;
                gesture.longFired = true;
                bubble.classList.remove('pressing');
                vibrate(25);
                hideContextMenu();
                if (state.selection.size > 0) {
                    toggleSelect(id);
                } else {
                    enterSelection(id);
                }
            }, LONG_PRESS_MS);
        });

        bubble.addEventListener('click', function (event) {
            if (Date.now() < suppressClickUntil) {
                event.stopPropagation();
                return;
            }
            if (isInteractive(event.target)) return;
            if (state.selection.size > 0) {
                event.stopPropagation();
                toggleSelect(id);
                return;
            }
            // دسکتاپ: کلیک ساده کاری نمی‌کند تا متن راحت انتخاب شود
            if (lastPointerType === 'mouse') return;
            event.stopPropagation();
            if (lastTap.id === id && Date.now() - lastTap.time < DOUBLE_TAP_MS) {
                clearTimeout(lastTap.timer);
                lastTap = { id: 0, time: 0, timer: null };
                quickReact(id, bubble);
                return;
            }
            clearTimeout(lastTap.timer);
            const x = event.clientX;
            const y = event.clientY;
            lastTap = {
                id: id,
                time: Date.now(),
                timer: setTimeout(function () {
                    lastTap.timer = null;
                    showContextMenu(pointAt(x, y), id, bubble);
                }, DOUBLE_TAP_MS)
            };
        });

        bubble.addEventListener('dblclick', function (event) {
            if (lastPointerType !== 'mouse' || state.selection.size > 0 || isInteractive(event.target)) return;
            if (window.getSelection) window.getSelection().removeAllRanges();
            quickReact(id, bubble);
        });

        // در حالت انتخاب، ضربه روی هر جای ردیف پیام را انتخاب یا رها می‌کند
        row.addEventListener('click', function () {
            if (state.selection.size > 0 && Date.now() >= suppressClickUntil) toggleSelect(id);
        });
    }

    document.addEventListener('pointerdown', function (event) { lastPointerType = event.pointerType || 'mouse'; }, true);

    document.addEventListener('pointermove', function (event) {
        if (!gesture || gesture.type === 'mouse') return;
        const dx = event.clientX - gesture.x;
        const dy = event.clientY - gesture.y;
        if (!gesture.moved && (Math.abs(dx) > 10 || Math.abs(dy) > 10)) {
            gesture.moved = true;
            clearTimeout(gesture.timer);
            gesture.bubble.classList.remove('pressing');
            const msg = state.messages.get(gesture.id);
            gesture.swiping = dx < 0 && Math.abs(dx) > Math.abs(dy) && state.selection.size === 0 && !state.muted && Boolean(msg);
        }
        if (gesture.swiping) {
            gesture.dx = Math.max(-96, Math.min(0, dx));
            gesture.row.style.transform = 'translateX(' + gesture.dx + 'px)';
            gesture.row.classList.toggle('swipe-ready', gesture.dx <= -SWIPE_REPLY_PX);
        }
    });

    function endGesture(cancelled) {
        if (!gesture) return;
        const current = gesture;
        gesture = null;
        clearTimeout(current.timer);
        current.bubble.classList.remove('pressing');
        if (current.swiping) {
            current.row.style.transform = '';
            current.row.classList.remove('swipe-ready');
            suppressClickUntil = Date.now() + 400;
            if (!cancelled && current.dx <= -SWIPE_REPLY_PX) {
                vibrate(15);
                const msg = state.messages.get(current.id);
                if (msg) startReply(msg);
            }
            return;
        }
        if (current.longFired) suppressClickUntil = Date.now() + 400;
    }

    document.addEventListener('pointerup', function () { endGesture(false); });
    document.addEventListener('pointercancel', function () { endGesture(true); });

    function quickReact(id, bubble) {
        toggleReaction(id, QUICK_REACTION);
        bubble.classList.remove('react-pop');
        void bubble.offsetWidth;
        bubble.classList.add('react-pop');
    }

    function startReply(msg, keepFocus) {
        state.editing = null;
        state.replyTo = msg;
        const label = msg.message_type === 'poll' ? '📊 ' + msg.message : (msg.message || msg.file_name || '');
        setComposerBar(msg.sender_name, label);
        if (!keepFocus) input.focus();
        scheduleDraftSave();
    }

    function startEdit(msg) {
        state.replyTo = null;
        state.editing = msg.id;
        setComposerBar('ویرایش پیام', msg.message);
        input.value = msg.message;
        input.dispatchEvent(new Event('input'));
        input.focus();
    }

    // ---------- انتخاب چند پیام ----------

    function selectedMessages() {
        return Array.from(state.selection).sort(function (a, b) { return a - b; })
            .map(function (id) { return state.messages.get(id); })
            .filter(Boolean);
    }

    function enterSelection(id) {
        state.selection.add(id);
        renderSelection();
    }

    function toggleSelect(id) {
        if (state.selection.has(id)) {
            state.selection.delete(id);
        } else {
            state.selection.add(id);
        }
        renderSelection();
    }

    function exitSelection() {
        if (state.selection.size === 0) return;
        state.selection.clear();
        renderSelection();
    }

    function renderSelection() {
        const on = state.selection.size > 0;
        document.body.classList.toggle('selecting', on);
        $('selectBar').hidden = !on;
        messagesEl.querySelectorAll('.message[data-id]').forEach(function (row) {
            row.classList.toggle('selected', state.selection.has(Number(row.dataset.id)));
        });
        if (!on) return;
        const messages = selectedMessages();
        $('selectCount').textContent = fa(state.selection.size) + ' پیام';
        $('selectDelete').hidden = !messages.every(function (msg) { return msg.can_delete; });
        $('selectCopy').hidden = !messages.some(function (msg) { return msg.message && msg.message_type !== 'poll'; });
    }

    function copySelection() {
        const messages = selectedMessages().filter(function (msg) { return msg.message && msg.message_type !== 'poll'; });
        const text = messages.length === 1
            ? messages[0].message
            : messages.map(function (msg) { return msg.sender_name + ': ' + msg.message; }).join('\n');
        copyText(text).then(function () {
            showToast('کپی شد');
            exitSelection();
        }).catch(function () { showToast('کپی انجام نشد'); });
    }

    async function deleteSelection() {
        const ids = Array.from(state.selection);
        if (!window.confirm(fa(ids.length) + ' پیام حذف شود؟')) return;
        const result = await postAction('delete_message.php', { message_ids: ids.join(',') });
        if (result && result.success) {
            exitSelection();
            if (!sync.source) pollOnce();
        }
    }

    // ---------- فوروارد ----------

    let forwardIds = [];

    function openForward(ids) {
        forwardIds = ids.slice().sort(function (a, b) { return a - b; });
        hideContextMenu();
        $('forwardSearch').value = '';
        renderForwardList();
        $('forwardModal').hidden = false;
        $('forwardSearch').focus();
    }

    function renderForwardList() {
        const list = $('forwardList');
        const query = $('forwardSearch').value.trim().toLowerCase();
        list.textContent = '';
        state.rooms.filter(function (room) { return query === '' || room.name.toLowerCase().indexOf(query) !== -1; }).forEach(function (room) {
            const item = el('button', 'person-row');
            item.type = 'button';
            item.appendChild(avatarNode(room.initials, room.color, room.peer && room.peer.online));
            const text = el('span', 'person-text');
            text.appendChild(el('b', null, room.name));
            text.appendChild(el('small', null, room.type === 'direct' ? 'گفتگوی خصوصی' : 'گروه'));
            item.appendChild(text);
            item.addEventListener('click', function () { forwardTo(room); });
            list.appendChild(item);
        });
        if (!list.firstChild) list.appendChild(el('div', 'search-empty', 'گفتگویی پیدا نشد.'));
    }

    async function forwardTo(room) {
        const result = await postAction('forward_messages.php', { message_ids: forwardIds.join(','), target_room_id: room.id });
        if (!result || !result.success) return;
        $('forwardModal').hidden = true;
        exitSelection();
        showToast('به «' + room.name + '» فوروارد شد');
        if (room.id === state.roomId && !sync.source) pollOnce();
    }

    // ---------- جزئیات پیام ----------

    function avatarNode(initials, color, online) {
        const avatar = el('span', 'avatar sm', initials);
        avatar.style.background = color;
        if (online) avatar.appendChild(el('span', 'online-dot'));
        return avatar;
    }

    function personRow(person, sub) {
        const row = el('div', 'person-row');
        row.appendChild(avatarNode(person.initials, person.color, person.online));
        const text = el('span', 'person-text');
        text.appendChild(el('b', null, person.name));
        if (sub) text.appendChild(el('small', null, sub));
        row.appendChild(text);
        return row;
    }

    async function openMessageInfo(id) {
        hideContextMenu();
        const body = $('messageInfoBody');
        body.textContent = '';
        body.appendChild(el('div', 'loading', 'در حال دریافت…'));
        $('messageInfoModal').hidden = false;
        try {
            const result = await api('message_info.php?' + roomQuery() + '&message_id=' + id);
            body.textContent = '';
            if (!result.success) {
                body.appendChild(el('div', 'search-empty', result.message));
                return;
            }
            const data = result.data;
            if (data.readers !== null) {
                body.appendChild(el('h3', 'info-section-title', 'خوانده‌شده توسط ' + fa(data.readers.length) + ' نفر'));
                if (data.readers.length === 0) body.appendChild(el('div', 'search-empty', 'هنوز کسی نخوانده است.'));
                data.readers.forEach(function (person) { body.appendChild(personRow(person)); });
            }
            data.reactions.forEach(function (reaction) {
                body.appendChild(el('h3', 'info-section-title', reaction.emoji + ' ' + fa(reaction.users.length)));
                reaction.users.forEach(function (person) { body.appendChild(personRow(person)); });
            });
            if (data.voters) {
                data.voters.forEach(function (option) {
                    body.appendChild(el('h3', 'info-section-title', option.text + ' — ' + fa(option.users.length) + ' رأی'));
                    option.users.forEach(function (person) { body.appendChild(personRow(person)); });
                });
            }
            if (!body.firstChild) body.appendChild(el('div', 'search-empty', 'جزئیاتی برای نمایش نیست.'));
        } catch (error) {
            body.textContent = '';
            body.appendChild(el('div', 'search-empty', 'دریافت نشد؛ اتصال را بررسی کنید.'));
        }
    }

    // ---------- نظرسنجی ----------

    function renderPoll(bubble, msg) {
        const poll = msg.poll;
        if (!poll) return;
        const box = el('div', 'poll');
        box.appendChild(el('div', 'poll-question', poll.question));
        const kind = poll.closed ? 'نظرسنجی پایان‌یافته' : (poll.anonymous ? 'نظرسنجی ناشناس' : 'نظرسنجی عمومی');
        box.appendChild(el('div', 'poll-kind', kind + (poll.multiple ? ' · چند گزینه‌ای' : '')));

        const showResults = poll.voted || poll.closed;
        const total = poll.total_voters || 0;
        if (!showResults) {
            const chosen = new Set();
            let submit = null;
            poll.options.forEach(function (option) {
                const button = el('button', 'poll-option');
                button.type = 'button';
                button.appendChild(el('span', 'poll-mark' + (poll.multiple ? ' square' : '')));
                button.appendChild(el('span', 'poll-text', option.text));
                button.addEventListener('click', function (event) {
                    event.stopPropagation();
                    if (state.selection.size > 0) return;
                    if (!poll.multiple) {
                        votePoll(msg.id, 'vote', [option.id]);
                        return;
                    }
                    if (chosen.has(option.id)) {
                        chosen.delete(option.id);
                    } else {
                        chosen.add(option.id);
                    }
                    button.classList.toggle('chosen', chosen.has(option.id));
                    submit.disabled = chosen.size === 0;
                });
                box.appendChild(button);
            });
            if (poll.multiple) {
                submit = el('button', 'btn btn-primary btn-small poll-submit', 'ثبت رأی');
                submit.type = 'button';
                submit.disabled = true;
                submit.addEventListener('click', function (event) {
                    event.stopPropagation();
                    votePoll(msg.id, 'vote', Array.from(chosen));
                });
                box.appendChild(submit);
            }
        } else {
            poll.options.forEach(function (option) {
                const percent = total > 0 ? Math.round(option.votes * 100 / total) : 0;
                const result = el('div', 'poll-result' + (option.mine ? ' mine' : ''));
                const head = el('div', 'poll-result-head');
                head.appendChild(el('span', 'poll-percent', fa(percent) + '٪'));
                head.appendChild(el('span', 'poll-text', option.text));
                if (option.mine) head.appendChild(svgIcon('check'));
                result.appendChild(head);
                const bar = el('div', 'poll-bar');
                const fill = el('span');
                fill.style.width = percent + '%';
                bar.appendChild(fill);
                result.appendChild(bar);
                box.appendChild(result);
            });
        }
        const foot = el('div', 'poll-foot');
        foot.appendChild(el('span', null, showResults ? fa(total) + ' رأی' : 'برای دیدن نتیجه رأی دهید'));
        if (showResults && !poll.anonymous) {
            const link = el('button', 'link-btn', 'مشاهده رأی‌ها');
            link.type = 'button';
            link.addEventListener('click', function (event) {
                event.stopPropagation();
                openMessageInfo(msg.id);
            });
            foot.appendChild(link);
        }
        box.appendChild(foot);
        bubble.appendChild(box);
    }

    async function votePoll(id, action, optionIds) {
        const result = await postAction('vote_poll.php', { message_id: id, action: action, option_ids: (optionIds || []).join(',') });
        if (result && result.success && result.data.message) {
            upsertMessage(result.data.message);
            regroup();
            refreshTicks();
        }
    }

    function addPollOption(value) {
        const box = $('pollOptions');
        if (box.children.length >= 10) return;
        const row = el('div', 'poll-option-edit');
        const field = el('input');
        field.type = 'text';
        field.maxLength = 100;
        field.placeholder = 'گزینه ' + fa(box.children.length + 1);
        field.value = value || '';
        const remove = el('button', 'icon-btn');
        remove.type = 'button';
        remove.setAttribute('aria-label', 'حذف گزینه');
        remove.appendChild(svgIcon('close'));
        remove.addEventListener('click', function () {
            if (box.children.length > 2) row.remove();
        });
        row.appendChild(field);
        row.appendChild(remove);
        box.appendChild(row);
        $('pollAddOption').hidden = box.children.length >= 10;
        return field;
    }

    function openPollModal() {
        $('attachMenu').hidden = true;
        if (state.muted) {
            showToast('شما در این روم ساکت شده‌اید.');
            return;
        }
        $('pollQuestion').value = '';
        $('pollOptions').textContent = '';
        addPollOption();
        addPollOption();
        $('pollAnonymous').checked = true;
        $('pollMultiple').checked = false;
        $('pollModal').hidden = false;
        $('pollQuestion').focus();
    }

    async function submitPoll(event) {
        event.preventDefault();
        const question = $('pollQuestion').value.trim();
        const options = Array.from($('pollOptions').querySelectorAll('input')).map(function (field) { return field.value.trim(); }).filter(Boolean);
        if (!question) {
            showToast('سؤال نظرسنجی را بنویسید.');
            return;
        }
        if (options.length < 2) {
            showToast('حداقل دو گزینه لازم است.');
            return;
        }
        const form = new FormData();
        form.append('room_id', state.roomId);
        form.append('question', question);
        options.forEach(function (option) { form.append('options[]', option); });
        form.append('anonymous', $('pollAnonymous').checked ? '1' : '0');
        form.append('multiple', $('pollMultiple').checked ? '1' : '0');
        $('pollSubmit').disabled = true;
        try {
            const result = await api('create_poll.php', { method: 'POST', body: form });
            if (result.success) {
                $('pollModal').hidden = true;
                if (!sync.source) pollOnce();
                scrollToBottom();
            } else {
                showToast(result.message);
            }
        } catch (error) {
            showToast('ارسال نشد؛ اتصال را بررسی کنید.');
        } finally {
            $('pollSubmit').disabled = false;
        }
    }

    // ---------- در حال نوشتن و وضعیت سربرگ ----------

    const TYPING_RESEND_MS = 3000;

    function noteTyping() {
        if (state.muted || state.editing) return;
        if (input.value.trim() === '') {
            stopTyping();
            return;
        }
        if (Date.now() - state.typingSentAt < TYPING_RESEND_MS) return;
        state.typingSentAt = Date.now();
        api('typing.php', postForm({ state: '1' })).catch(function () {});
    }

    function stopTyping(roomId) {
        if (!state.typingSentAt) return;
        state.typingSentAt = 0;
        const form = new FormData();
        form.append('room_id', roomId || state.roomId);
        form.append('state', '0');
        api('typing.php', { method: 'POST', body: form }).catch(function () {});
    }

    function currentRoom() {
        return state.rooms.find(function (room) { return room.id === state.roomId; }) || null;
    }

    function clockText(date) {
        return fa(String(date.getHours()).padStart(2, '0') + ':' + String(date.getMinutes()).padStart(2, '0'));
    }

    function lastSeenLabel(value) {
        if (!value) return 'آخرین بازدید خیلی وقت پیش';
        const date = parseServerTime(value);
        const minutes = Math.floor((Date.now() - date.getTime()) / 60000);
        if (minutes < 1) return 'آخرین بازدید لحظاتی پیش';
        if (minutes < 60) return 'آخرین بازدید ' + fa(minutes) + ' دقیقه پیش';
        const now = new Date();
        if (sameDay(date, now)) return 'آخرین بازدید امروز ساعت ' + clockText(date);
        if (sameDay(date, new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1))) return 'آخرین بازدید دیروز ساعت ' + clockText(date);
        return 'آخرین بازدید ' + dayLabel(date);
    }

    function typingText() {
        const names = state.typing.map(function (user) { return user.name; });
        if (state.roomType === 'direct') return 'در حال نوشتن';
        if (names.length === 1) return names[0] + ' در حال نوشتن';
        if (names.length === 2) return names[0] + ' و ' + names[1] + ' در حال نوشتن';
        return fa(names.length) + ' نفر در حال نوشتن';
    }

    function updateHeaderStatus() {
        const status = $('roomStatus');
        const room = currentRoom();
        const peer = room && room.peer;
        status.className = '';
        status.textContent = '';
        if (state.typing.length > 0) {
            status.className = 'typing';
            status.appendChild(el('span', null, typingText()));
            const dots = el('span', 'typing-dots');
            dots.appendChild(el('i'));
            dots.appendChild(el('i'));
            dots.appendChild(el('i'));
            status.appendChild(dots);
        } else if (state.roomType === 'direct') {
            if (peer && peer.online) {
                status.className = 'online';
                status.textContent = 'آنلاین';
            } else {
                status.textContent = peer ? lastSeenLabel(peer.last_seen) : 'گفتگوی خصوصی';
            }
        } else {
            status.textContent = fa(state.memberCount) + ' عضو، ' + fa(state.onlineCount) + ' آنلاین';
        }
        $('roomOnlineDot').hidden = !(state.roomType === 'direct' && peer && peer.online);
        $('roomMutedIcon').hidden = !(room && room.muted);
    }

    // ---------- پیش‌نویس ----------

    function draftSignature() {
        return input.value + '|' + (state.replyTo ? state.replyTo.id : '');
    }

    function scheduleDraftSave() {
        clearTimeout(state.draftTimer);
        state.draftTimer = setTimeout(function () { saveDraftNow(); }, 1200);
    }

    function saveDraftNow(roomId, beacon) {
        clearTimeout(state.draftTimer);
        // متن در حال ویرایش، پیش‌نویس نیست
        if (state.editing) return;
        const signature = draftSignature();
        if (signature === state.draftSaved) return;
        state.draftSaved = signature;
        const targetRoom = roomId || state.roomId;
        const form = new FormData();
        form.append('room_id', targetRoom);
        form.append('text', input.value);
        if (state.replyTo) form.append('reply_to', state.replyTo.id);

        const room = state.rooms.find(function (item) { return item.id === targetRoom; });
        if (room) room.draft = input.value.trim() ? input.value.trim().replace(/\s+/g, ' ').slice(0, 80) : null;

        if (beacon) {
            form.append(csrfName, csrfToken);
            navigator.sendBeacon('save_draft.php', form);
            return;
        }
        api('save_draft.php', { method: 'POST', body: form }).catch(function () { state.draftSaved = ''; });
    }

    function applyDraft(draft) {
        if (input.value.trim() !== '' || state.editing) return;
        if (!draft) {
            state.draftSaved = draftSignature();
            return;
        }
        input.value = draft.text;
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 140) + 'px';
        syncComposerState();
        if (draft.reply_to && state.messages.has(draft.reply_to)) {
            startReply(state.messages.get(draft.reply_to), true);
        }
        state.draftSaved = draftSignature();
    }

    // ---------- اعلان مرورگر ----------

    function notificationsSupported() {
        return 'Notification' in window && window.isSecureContext;
    }

    function updateNotifyButton() {
        const button = $('notifyBtn');
        if (!notificationsSupported()) {
            button.hidden = true;
            return;
        }
        const permission = Notification.permission;
        button.classList.toggle('on', permission === 'granted');
        button.replaceChildren(svgIcon(permission === 'denied' ? 'bell-off' : 'bell'));
        button.title = permission === 'granted' ? 'اعلان‌ها فعال است'
            : permission === 'denied' ? 'اعلان در تنظیمات مرورگر مسدود است' : 'فعال‌سازی اعلان‌ها';
    }

    function roomSnapshot(rooms) {
        const snapshot = {};
        rooms.forEach(function (room) {
            snapshot[room.id] = { lastId: room.last ? room.last.id : 0, mentions: room.mentions };
        });
        return snapshot;
    }

    /** فهرست تازه روم‌ها؛ پیام جدید دیگران در گفتگوی پنهان یا تب پنهان اعلان می‌شود */
    function setRooms(rooms) {
        const previous = state.notifySnapshot;
        state.notifySnapshot = roomSnapshot(rooms);
        state.rooms = rooms;
        if (!previous || !notificationsSupported() || Notification.permission !== 'granted') return;
        rooms.forEach(function (room) {
            const before = previous[room.id];
            if (!before || !room.last || room.last.mine || room.last.id <= before.lastId) return;
            if (room.id === state.roomId && !document.hidden) return;
            const mentioned = room.mentions > before.mentions;
            // گفتگوی بی‌صدا فقط برای منشن اعلان می‌دهد
            if (room.muted && !mentioned) return;
            showNotification(room);
        });
    }

    async function showNotification(room) {
        const body = (room.last.sender && room.type !== 'direct' ? room.last.sender + ': ' : '') + room.last.text;
        const options = {
            body: body,
            tag: 'room-' + room.id,
            renotify: true,
            icon: 'assets/images/icon-192.png',
            lang: 'fa',
            dir: 'rtl',
            data: { url: 'chat.php?room=' + room.id, room: room.id }
        };
        try {
            const registration = navigator.serviceWorker ? await navigator.serviceWorker.getRegistration() : null;
            if (registration) {
                await registration.showNotification(room.name, options);
                return;
            }
            const notification = new Notification(room.name, options);
            notification.onclick = function () {
                window.focus();
                openRoomView();
                if (room.id !== state.roomId) switchRoom(room.id, true);
            };
        } catch (error) {
            console.error('Notification failed:', error);
        }
    }

    // ---------- اطلاعات گفتگو و بی‌صدا کردن ----------

    const MUTE_OPTIONS = [['1h', '۱ ساعت'], ['8h', '۸ ساعت'], ['2d', '۲ روز'], ['forever', 'همیشه']];

    function closeInfo() {
        $('infoPanel').hidden = true;
    }

    async function openInfo() {
        closeSearch();
        const body = $('infoBody');
        $('infoPanel').hidden = false;
        if (!body.firstChild) body.appendChild(el('div', 'loading', 'در حال دریافت…'));
        try {
            const result = await api('room_info.php?' + roomQuery());
            if (!result.success) {
                body.replaceChildren(el('div', 'search-empty', result.message));
                return;
            }
            renderInfo(result.data);
        } catch (error) {
            body.replaceChildren(el('div', 'search-empty', 'دریافت نشد؛ اتصال را بررسی کنید.'));
        }
    }

    function renderInfo(data) {
        const body = $('infoBody');
        body.textContent = '';
        const room = currentRoom();
        const head = el('div', 'info-head');
        const avatar = el('div', 'avatar lg', room ? room.initials : '');
        if (room) avatar.style.background = room.color;
        head.appendChild(avatar);
        head.appendChild(el('h3', null, data.name));
        let status;
        if (data.type === 'direct') {
            status = data.peer ? (data.peer.online ? 'آنلاین' : lastSeenLabel(data.peer.last_seen)) : 'گفتگوی خصوصی';
        } else {
            const online = data.members.filter(function (member) { return member.online; }).length;
            status = fa(data.member_count) + ' عضو، ' + fa(online) + ' آنلاین';
        }
        head.appendChild(el('span', 'info-status' + (data.peer && data.peer.online ? ' online' : ''), status));
        if (data.type === 'direct' && data.peer) head.appendChild(el('span', 'ltr info-username', '@' + data.peer.username));
        body.appendChild(head);
        if (data.description) body.appendChild(el('p', 'info-description', data.description));

        const notify = el('section', 'info-section');
        notify.appendChild(el('h3', 'info-section-title', 'اعلان‌ها'));
        if (data.notify_muted) {
            const until = data.notify_muted_until && data.notify_muted_until.indexOf('2037') !== 0
                ? 'بی‌صدا تا ' + dayLabel(parseServerTime(data.notify_muted_until)) + ' ساعت ' + clockText(parseServerTime(data.notify_muted_until))
                : 'بی‌صدا';
            notify.appendChild(el('p', 'muted-text', until));
            const unmute = el('button', 'btn btn-secondary btn-small', 'روشن کردن اعلان');
            unmute.type = 'button';
            unmute.addEventListener('click', function () { setMute('off'); });
            notify.appendChild(unmute);
        } else {
            notify.appendChild(el('p', 'muted-text', 'روشن — بی‌صدا کردن برای:'));
            const options = el('div', 'mute-options');
            MUTE_OPTIONS.forEach(function (option) {
                const button = el('button', 'btn btn-secondary btn-small', option[1]);
                button.type = 'button';
                button.dataset.duration = option[0];
                button.addEventListener('click', function () { setMute(option[0]); });
                options.appendChild(button);
            });
            notify.appendChild(options);
        }
        body.appendChild(notify);

        if (data.type === 'group') {
            const members = el('section', 'info-section');
            members.appendChild(el('h3', 'info-section-title', 'اعضا (' + fa(data.member_count) + ')'));
            const roles = { admin: 'مدیر', moderator: 'ناظر' };
            data.members.forEach(function (member) {
                const row = personRow(member, member.online ? 'آنلاین' : lastSeenLabel(member.last_seen));
                row.classList.toggle('online', member.online);
                if (member.is_me) row.querySelector('b').appendChild(el('span', 'muted-text', ' (شما)'));
                if (roles[member.role]) row.appendChild(el('span', 'badge badge-muted', roles[member.role]));
                if (!member.is_me) {
                    row.classList.add('clickable');
                    row.tabIndex = 0;
                    row.title = 'گفتگوی خصوصی با ' + member.name;
                    row.addEventListener('click', function () {
                        closeInfo();
                        startDirect(member.id);
                    });
                }
                members.appendChild(row);
            });
            body.appendChild(members);
        }
    }

    async function setMute(duration) {
        const result = await postAction('mute_room.php', { duration: duration });
        if (result && result.success) {
            setRooms(result.data.rooms);
            renderRooms();
            showToast(result.message);
            openInfo();
        }
    }

    // ---------- اطلاعیه ادمین ----------

    function renderAnnouncements() {
        const box = $('announcements');
        box.textContent = '';
        state.announcements.forEach(function (item) {
            const banner = el('div', 'announcement ' + item.level);
            banner.appendChild(svgIcon('bell'));
            const text = el('div', 'announcement-body');
            text.appendChild(el('b', null, item.title));
            text.appendChild(el('p', null, item.body));
            banner.appendChild(text);
            const close = el('button', 'icon-btn');
            close.type = 'button';
            close.setAttribute('aria-label', 'بستن اطلاعیه');
            close.appendChild(svgIcon('close'));
            close.addEventListener('click', function () { dismissAnnouncement(item.id); });
            banner.appendChild(close);
            box.appendChild(banner);
        });
    }

    function setAnnouncements(list) {
        if (!list || JSON.stringify(list) === JSON.stringify(state.announcements)) return;
        state.announcements = list.filter(function (item) { return state.dismissed.indexOf(item.id) === -1; });
        renderAnnouncements();
    }

    function dismissAnnouncement(id) {
        state.dismissed.push(id);
        state.announcements = state.announcements.filter(function (item) { return item.id !== id; });
        renderAnnouncements();
        postAction('dismiss_announcement.php', { announcement_id: id });
    }

    // ---------- جست‌وجوی سراسری در فهرست گفتگوها ----------

    async function runGlobalSearch() {
        const query = state.roomQuery;
        if (query.length < 2) {
            state.globalResults = null;
            renderRooms();
            return;
        }
        try {
            const result = await api('search_messages.php?' + roomQuery() + '&scope=all&q=' + encodeURIComponent(query));
            if (query !== state.roomQuery) return;
            state.globalResults = result.success ? result.data.results : [];
            renderRooms();
        } catch (error) {
            state.globalResults = null;
        }
    }

    function renderGlobalResults(list) {
        if (!state.globalResults || state.roomQuery.length < 2) return;
        list.appendChild(el('div', 'list-section', 'پیام‌ها'));
        if (state.globalResults.length === 0) {
            list.appendChild(el('div', 'rooms-empty', 'پیامی پیدا نشد.'));
            return;
        }
        state.globalResults.forEach(function (item) {
            const button = el('button', 'room search-hit');
            button.type = 'button';
            const body = el('div', 'room-body');
            const top = el('div', 'room-top');
            top.appendChild(el('span', 'room-name', item.room_name || ''));
            top.appendChild(el('span', 'room-time', listTime(item.time)));
            body.appendChild(top);
            const bottom = el('div', 'room-bottom');
            const last = el('span', 'room-last');
            last.appendChild(el('b', null, item.sender_name + ': '));
            last.appendChild(document.createTextNode(item.text));
            bottom.appendChild(last);
            body.appendChild(bottom);
            button.appendChild(body);
            button.addEventListener('click', function () {
                openRoomView();
                if (item.room_id === state.roomId) {
                    jumpToMessage(item.id);
                } else {
                    switchRoom(item.room_id, true, item.id);
                }
            });
            list.appendChild(button);
        });
    }

    // ---------- رویدادها ----------

    REACTIONS.forEach(function (emoji) {
        const button = el('button', 'reaction-btn', emoji);
        button.type = 'button';
        button.addEventListener('click', function () {
            if (state.selected) toggleReaction(state.selected.id, emoji);
            hideContextMenu();
        });
        $('reactionRow').appendChild(button);
    });

    document.addEventListener('click', hideContextMenu);
    // راست‌کلیک بیرون از پیام‌ها منوی پیام را می‌بندد (روی پیام‌ها stopPropagation می‌شود)
    document.addEventListener('contextmenu', hideContextMenu);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            hideContextMenu();
            hideMentions();
            $('attachMenu').hidden = true;
            ['contactsModal', 'forwardModal', 'pollModal', 'messageInfoModal'].forEach(function (modal) { $(modal).hidden = true; });
            closeInfo();
            exitSelection();
            if (state.replyTo || state.editing) {
                cancelComposerMode();
                scheduleDraftSave();
            }
        }
    });
    $('menuBackdrop').addEventListener('click', hideContextMenu);

    $('sendBtn').addEventListener('click', submitComposer);
    $('composerBarClose').addEventListener('click', function () {
        cancelComposerMode();
        scheduleDraftSave();
    });
    $('backBtn').addEventListener('click', showRoomList);
    $('searchBtn').addEventListener('click', openSearch);

    $('roomSearch').addEventListener('input', function () {
        state.roomQuery = this.value.trim().toLowerCase();
        if (state.roomQuery.length < 2) state.globalResults = null;
        renderRooms();
        clearTimeout(runGlobalSearch.timer);
        runGlobalSearch.timer = setTimeout(runGlobalSearch, 350);
    });

    $('roomFilter').addEventListener('click', function (event) {
        const button = event.target.closest('[data-filter]');
        if (!button) return;
        state.roomFilter = button.dataset.filter;
        this.querySelectorAll('[data-filter]').forEach(function (b) { b.classList.toggle('on', b === button); });
        renderRooms();
    });
    $('searchClose').addEventListener('click', closeSearch);
    $('newChatBtn').addEventListener('click', openContacts);
    $('contactsClose').addEventListener('click', function () { $('contactsModal').hidden = true; });
    $('attachBtn').addEventListener('click', function (event) {
        event.stopPropagation();
        $('attachMenu').hidden = !$('attachMenu').hidden;
    });
    document.addEventListener('click', function (event) {
        if (!event.target.closest('#attachMenu')) $('attachMenu').hidden = true;
    });
    $('attachFile').addEventListener('click', function () {
        $('attachMenu').hidden = true;
        $('fileInput').click();
    });
    $('attachPoll').addEventListener('click', openPollModal);
    $('pollAddOption').addEventListener('click', function () {
        const field = addPollOption();
        if (field) field.focus();
    });
    $('pollForm').addEventListener('submit', submitPoll);
    $('pollClose').addEventListener('click', function () { $('pollModal').hidden = true; });
    $('forwardClose').addEventListener('click', function () { $('forwardModal').hidden = true; });
    $('forwardSearch').addEventListener('input', renderForwardList);
    $('messageInfoClose').addEventListener('click', function () { $('messageInfoModal').hidden = true; });
    $('chatInfoBtn').addEventListener('click', openInfo);
    $('infoBtn').addEventListener('click', openInfo);
    $('infoClose').addEventListener('click', closeInfo);
    $('selectClose').addEventListener('click', exitSelection);
    $('selectCopy').addEventListener('click', copySelection);
    $('selectForward').addEventListener('click', function () { openForward(Array.from(state.selection)); });
    $('selectDelete').addEventListener('click', deleteSelection);
    $('notifyBtn').addEventListener('click', function () {
        if (!notificationsSupported()) return;
        if (Notification.permission === 'default') {
            Notification.requestPermission().then(function (permission) {
                updateNotifyButton();
                showToast(permission === 'granted' ? 'اعلان‌ها فعال شد' : 'اعلان‌ها فعال نشد');
            });
        } else if (Notification.permission === 'granted') {
            showToast('اعلان‌ها فعال است؛ هر گفتگو را از «اطلاعات گفتگو» بی‌صدا کنید.');
        } else {
            showToast('اجازه اعلان در تنظیمات مرورگر بسته شده است.');
        }
    });
    $('voiceBtn').addEventListener('click', toggleRecording);

    $('pinnedBar').addEventListener('click', function () {
        if (state.pinned.length > 0) jumpToMessage(state.pinned[0].id);
    });

    $('fileInput').addEventListener('change', function () {
        uploadFiles(this.files);
        this.value = '';
    });

    $('scrollBottomBtn').addEventListener('click', function () {
        if (state.atLatest) {
            scrollToBottom();
            markReadSoon();
        } else {
            stopSync();
            loadRoom();
        }
    });

    $('menuReply').addEventListener('click', function () {
        if (state.selected) startReply(state.selected);
    });
    $('menuForward').addEventListener('click', function () {
        if (state.selected) openForward([state.selected.id]);
    });
    $('menuSelect').addEventListener('click', function () {
        if (state.selected) enterSelection(state.selected.id);
    });
    $('menuInfo').addEventListener('click', function () {
        if (state.selected) openMessageInfo(state.selected.id);
    });
    $('menuRetract').addEventListener('click', function () {
        if (state.selected) votePoll(state.selected.id, 'retract');
    });
    $('menuClosePoll').addEventListener('click', function () {
        if (state.selected && window.confirm('نظرسنجی بسته شود؟ پس از آن رأی تازه ثبت نمی‌شود.')) votePoll(state.selected.id, 'close');
    });

    $('menuCopy').addEventListener('click', function () {
        if (!state.selected) return;
        copyText(state.selected.message).then(function () {
            showToast('کپی شد');
        }).catch(function () {
            showToast('کپی انجام نشد');
        });
    });

    $('menuEdit').addEventListener('click', function () {
        if (state.selected) startEdit(state.selected);
    });

    $('menuPin').addEventListener('click', function () {
        if (state.selected) postAction('pin_message.php', { message_id: state.selected.id });
    });

    $('menuDelete').addEventListener('click', function () {
        if (state.selected && window.confirm('این پیام حذف شود؟')) {
            postAction('delete_message.php', { message_id: state.selected.id });
        }
    });

    messagesEl.addEventListener('scroll', function () {
        const atBottom = isScrolledToBottom();
        $('scrollBottomBtn').classList.toggle('visible', !atBottom || !state.atLatest);
        if (messagesEl.scrollTop < 150) loadOlder();
        if (atBottom) markReadSoon();
    });

    input.addEventListener('keydown', function (event) {
        if (state.mentionMatches.length > 0) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                state.mentionIndex = (state.mentionIndex + step + state.mentionMatches.length) % state.mentionMatches.length;
                renderMentions();
                return;
            }
            if (event.key === 'Enter' || event.key === 'Tab') {
                event.preventDefault();
                insertMention(state.mentionMatches[state.mentionIndex]);
                return;
            }
        }
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            submitComposer();
            return;
        }
        // مثل تلگرام: کلید بالا در جعبه خالی، آخرین پیام خودم را ویرایش می‌کند
        if (event.key === 'ArrowUp' && input.value === '' && !state.editing) {
            const own = Array.from(state.messages.values()).filter(function (msg) { return msg.can_edit; });
            if (own.length > 0) {
                event.preventDefault();
                startEdit(own.reduce(function (a, b) { return a.id > b.id ? a : b; }));
            }
        }
    });

    input.addEventListener('input', function () {
        this.style.height = 'auto';
        this.style.height = Math.min(this.scrollHeight, 140) + 'px';
        syncComposerState();
        updateMentions();
        noteTyping();
        if (!state.editing) scheduleDraftSave();
    });

    input.addEventListener('paste', function (event) {
        const files = event.clipboardData ? event.clipboardData.files : null;
        if (files && files.length > 0) {
            event.preventDefault();
            uploadFiles(files);
        }
    });

    $('searchInput').addEventListener('input', function () {
        clearTimeout(runSearch.timer);
        runSearch.timer = setTimeout(runSearch, 300);
    });

    // کشیدن و رها کردن فایل
    let dragDepth = 0;
    document.addEventListener('dragenter', function (event) {
        if (!event.dataTransfer || Array.from(event.dataTransfer.types).indexOf('Files') === -1) return;
        event.preventDefault();
        dragDepth++;
        $('dropOverlay').hidden = false;
    });
    document.addEventListener('dragover', function (event) { event.preventDefault(); });
    document.addEventListener('dragleave', function () {
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) $('dropOverlay').hidden = true;
    });
    document.addEventListener('drop', function (event) {
        event.preventDefault();
        dragDepth = 0;
        $('dropOverlay').hidden = true;
        if (event.dataTransfer && event.dataTransfer.files.length > 0) uploadFiles(event.dataTransfer.files);
    });

    // خروج: پیام‌های در صف و هرچه از این کاربر روی دستگاه مانده پاک می‌شود
    $('logoutForm').addEventListener('submit', function () {
        state.leaving = true;
        writeQueue([]);
    });

    window.addEventListener('online', flushQueue);
    window.addEventListener('offline', function () { setConnectionState(false); });
    window.addEventListener('popstate', function () {
        const room = Number(new URLSearchParams(location.search).get('room'));
        if (room && room !== state.roomId) switchRoom(room, false);
    });
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            markReadSoon();
            // برگشت به برنامه، به‌خصوص در موبایل که تایمرها در پس‌زمینه می‌خوابند
            updateStatus();
        }
    });
    // صفحه از حافظه بازگشت مرورگر برگشته؛ پیام «آفلاین» هنگام ترک صفحه را خنثی می‌کند
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) updateStatus();
    });

    // هنگام بستن صفحه؛ sendBeacon هدر سفارشی ندارد پس توکن در فرم می‌رود
    window.addEventListener('pagehide', function () {
        if (state.leaving) return;
        saveDraftNow(state.roomId, true);
        const form = new FormData();
        form.append(csrfName, csrfToken);
        form.append('room_id', state.roomId);
        form.append('status', 'offline');
        navigator.sendBeacon('update_status.php', form);
    });

    // ---------- راه‌اندازی ----------

    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('sw.js').catch(function (error) {
            console.error('Service worker registration failed:', error);
        });
        // کلیک روی اعلان: روم مربوط در همین صفحه باز می‌شود
        navigator.serviceWorker.addEventListener('message', function (event) {
            const room = event.data && event.data.type === 'open-room' ? Number(event.data.room) : 0;
            if (!room) return;
            openRoomView();
            if (room !== state.roomId) switchRoom(room, true);
        });
    }
    updateNotifyButton();

    history.replaceState({ room: state.roomId }, '', 'chat.php?room=' + state.roomId);
    loadRoom();
    // با تازه‌سازی صفحه، پیام «آفلاین» صفحه قبلی ممکن است بعد از باز شدن این صفحه برسد
    updateStatus();
    setInterval(updateStatus, Number(config.heartbeatMs));
    setInterval(flushQueue, 5000);
})();
