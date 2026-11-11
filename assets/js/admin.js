/**
 * منوی پنل مدیریت در موبایل
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-nav-toggle]')) {
            document.body.classList.toggle('nav-open');
        } else if (event.target.closest('[data-nav-close]')) {
            document.body.classList.remove('nav-open');
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') document.body.classList.remove('nav-open');
    });
})();
