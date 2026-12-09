/**
 * assets/backend/js/panel.js
 * Shared backend shell helpers (sidebar toggle, real-time clock, logout).
 */
(function (w, d) {
    'use strict';

    d.addEventListener('DOMContentLoaded', function () {
        var toggleBtn = d.getElementById('sidebarToggle');
        var sidebar   = d.getElementById('sidebar-wrapper');
        var mainEl    = d.getElementById('main-content');

        if (toggleBtn && sidebar && mainEl) {
            toggleBtn.addEventListener('click', function (e) {
                e.preventDefault();
                sidebar.classList.toggle('active');
                mainEl.classList.toggle('shift');
            });
        }

        var timeEl = d.getElementById('timeDiv');
        if (timeEl) {
            var updateClock = function () {
                var now = new Date();
                timeEl.textContent = now.toLocaleDateString('id-ID', {
                    timeZone: 'Asia/Jakarta',
                    weekday: 'long',
                    year: 'numeric',
                    month: 'long',
                    day: 'numeric',
                    hour: '2-digit',
                    minute: '2-digit'
                }) + ' WIB';
            };
            updateClock();
            w.setInterval(updateClock, 15000);
        }
    });

    w.logOut = function () {
        var logoutUrl = w.DOIT_LOGOUT_URL || '/simple/logout';
        if (typeof w.Swal !== 'undefined') {
            var isLight = d.body.classList.contains('light');
            w.Swal.fire({
                title: 'Yakin ingin keluar?',
                text: 'Sesi Anda akan diakhiri.',
                icon: 'warning',
                background: isLight ? '#ffffff' : '#161b22',
                color: isLight ? '#0f172a' : '#c9d1d9',
                showCancelButton: true,
                confirmButtonColor: '#e11d48',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Logout',
                cancelButtonText: 'Batal'
            }).then(function (res) {
                if (res.isConfirmed) {
                    w.location.href = logoutUrl;
                }
            });
        } else if (w.confirm('Yakin ingin keluar?')) {
            w.location.href = logoutUrl;
        }
    };
})(window, document);
