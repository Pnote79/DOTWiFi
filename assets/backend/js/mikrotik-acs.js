(function () {
    'use strict';

    let activeFilter = (window.MK_ACS_CFG && window.MK_ACS_CFG.initialFilter) || 'all';
    const searchEl   = document.getElementById('q');
    const rows       = Array.from(document.querySelectorAll('.acs-row'));
    const emptyRow   = document.getElementById('emptyRow');
    const infoEl     = document.getElementById('visibleInfo');

    function applyTheme(mode) {
        const dark = mode === 'dark';
        document.body.classList.toggle('light', !dark);
        const btn = document.getElementById('btn-theme');
        if (btn) btn.textContent = dark ? '☀️ Terang' : '🌙 Gelap';
    }
    window.toggleMkTheme = function () {
        const next = document.body.classList.contains('light') ? 'dark' : 'light';
        localStorage.setItem('theme', next);
        applyTheme(next);
    };
    applyTheme(localStorage.getItem('theme') === 'dark' ? 'dark' : 'light');

    window.openWifiModal = function (id, serial, ssid) {
        document.getElementById('wfDeviceId').value = id;
        document.getElementById('wfDeviceLabel').textContent = serial || id;
        document.getElementById('wfSsid').value = ssid || '';
        document.getElementById('wfPass').value = '';
        if (typeof $ !== 'undefined' && $.fn.modal) {
            $('#wifiModal').modal('show');
        }
    };

    window.setAcsFilter = function (st) {
        activeFilter = st;
        document.querySelectorAll('[data-st]').forEach(b =>
            b.classList.toggle('active', b.dataset.st === st)
        );
        applyFilters();
    };

    function applyFilters() {
        const q = (searchEl?.value || '').trim().toLowerCase();
        let visible = 0;

        rows.forEach(row => {
            let okS = true;
            if (activeFilter === 'online')  okS = row.dataset.online === 'yes';
            if (activeFilter === 'offline') okS = row.dataset.online === 'no';
            if (activeFilter === 'lowrx')   okS = row.dataset.lowrx === 'yes';
            const okQ = !q || (row.dataset.search || '').includes(q);
            const show = okS && okQ;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyRow) emptyRow.style.display = visible === 0 ? '' : 'none';
        if (infoEl) infoEl.textContent = `Menampilkan ${visible} dari ${rows.length} perangkat`;
    }

    document.querySelectorAll('[data-st]').forEach(b =>
        b.addEventListener('click', () => window.setAcsFilter(b.dataset.st))
    );
    searchEl?.addEventListener('input', applyFilters);

    document.querySelectorAll('.act-form').forEach(form => {
        form.addEventListener('submit', e => {
            if (form.dataset.ok === '1') return;
            e.preventDefault();
            const title = form.dataset.title || 'Konfirmasi';
            const text  = form.dataset.text || 'Lanjutkan aksi ini?';
            const btn   = form.dataset.confirm || 'Ya';
            const color = form.dataset.color || '#2563eb';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title,
                    text,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: color,
                    confirmButtonText: btn,
                    cancelButtonText: 'Batal'
                }).then(r => {
                    if (r.isConfirmed) {
                        form.dataset.ok = '1';
                        form.submit();
                    }
                });
            } else if (confirm(text)) {
                form.dataset.ok = '1';
                form.submit();
            }
        });
    });

    applyFilters();
})();
