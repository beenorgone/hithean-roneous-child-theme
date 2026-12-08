/* ERP settings compatibility: retain original controls and AJAX handlers, including dynamic panels. */
(function () {
    'use strict';
    var root = document.querySelector('.erp-settings-shell');
    if (!root) return;
    var pickers = new WeakMap();
    var pending = false;

    function syncTabs(nav) {
        var links = Array.from(nav.querySelectorAll('a'));
        if (links.length < 2) return;
        var picker = pickers.get(nav);
        if (!picker) {
            picker = document.createElement('select');
            picker.className = 'erp-settings-tab-picker';
            picker.setAttribute('aria-label', nav.getAttribute('aria-label') || 'Chọn nhóm cài đặt');
            nav.before(picker);
            nav.classList.add('erp-settings-mobile-tabs');
            pickers.set(nav, picker);
            picker.addEventListener('change', function () {
                var target = nav.querySelectorAll('a')[Number(picker.value)];
                syncTabs(nav);
                if (target) target.click();
            });
        }
        links.forEach(function (link, index) {
            var option = picker.options[index];
            if (!option) { option = document.createElement('option'); option.value = String(index); picker.appendChild(option); }
            var label = link.textContent.trim();
            if (option.textContent !== label) option.textContent = label;
            var active = link.matches('.nav-tab-active,.is-active,[aria-current="page"]');
            if (option.selected !== active) option.selected = active;
        });
        while (picker.options.length > links.length) picker.remove(picker.options.length - 1);
    }

    function enhance() {
        pending = false;
        root.querySelectorAll('.button,.mkh-btn').forEach(function (button) {
            if (!button.classList.contains('erp-btn')) button.classList.add('erp-btn');
        });
        root.querySelectorAll('table.widefat,table.mkh-table,table.erp-table').forEach(function (table) {
            if (table.classList.contains('form-table')) return;
            if (!table.classList.contains('erp-table')) table.classList.add('erp-table');
            if (table.parentElement.classList.contains('erp-settings-table-scroll')) return;
            var scroll = document.createElement('div');
            scroll.className = 'erp-settings-table-scroll';
            scroll.tabIndex = 0;
            scroll.setAttribute('role', 'region');
            scroll.setAttribute('aria-label', table.getAttribute('aria-label') || 'Bảng dữ liệu');
            table.before(scroll);
            scroll.appendChild(table);
        });
        root.querySelectorAll('.nav-tab-wrapper,.mkh-tabs').forEach(syncTabs);
    }

    enhance();
    new MutationObserver(function () {
        if (pending) return;
        pending = true;
        requestAnimationFrame(enhance);
    }).observe(root, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'aria-current'] });
}());
