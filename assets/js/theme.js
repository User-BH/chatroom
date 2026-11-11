/**
 * تم روشن و تیره
 * پیش از نمایش صفحه اجرا می‌شود تا صفحه با تم اشتباه چشمک نزند.
 * انتخاب کاربر فقط در همین مرورگر نگه داشته می‌شود؛ پیش‌فرض، تم سیستم است.
 */
(function () {
    'use strict';

    const KEY = 'chatroom-theme';
    const MODES = ['system', 'light', 'dark'];
    const LABELS = { system: 'تم: مطابق سیستم', light: 'تم: روشن', dark: 'تم: تیره' };
    const root = document.documentElement;

    function read() {
        try {
            const value = localStorage.getItem(KEY);
            return MODES.indexOf(value) !== -1 ? value : 'system';
        } catch (error) {
            return 'system';
        }
    }

    function apply(mode) {
        root.setAttribute('data-theme-mode', mode);
        if (mode === 'system') {
            root.removeAttribute('data-theme');
        } else {
            root.setAttribute('data-theme', mode);
        }
        document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
            button.title = LABELS[mode];
            button.setAttribute('aria-label', LABELS[mode]);
        });
    }

    let mode = read();
    apply(mode);

    document.addEventListener('DOMContentLoaded', function () { apply(mode); });
    document.addEventListener('click', function (event) {
        if (!event.target.closest('[data-theme-toggle]')) return;
        mode = MODES[(MODES.indexOf(mode) + 1) % MODES.length];
        try {
            localStorage.setItem(KEY, mode);
        } catch (error) {
            // بدون حافظه مرورگر فقط برای همین صفحه اعمال می‌شود
        }
        apply(mode);
    });
})();
