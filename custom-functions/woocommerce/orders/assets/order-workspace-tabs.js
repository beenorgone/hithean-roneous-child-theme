/* Main workspace navigation. Existing boards and tool frames stay mounted across tab switches. */
(function () {
    'use strict';
    var bar = document.getElementById('thean-ous-bar');
    var board = document.getElementById('thean-ous-board');
    var orders = document.getElementById('thean-ous-orders-panel');
    var products = document.getElementById('thean-ous-products-panel');
    var create = document.getElementById('thean-ous-create-panel');
    var qlog = document.getElementById('thean-ous-log-panel'); // 📝 Nhật ký (quick-log/boot.php): iframe trang khung ghi nhật ký
    var exports = document.getElementById('thean-ous-exports-panel');
    var sepay = document.getElementById('thean-ous-sepay-panel');
    var b2b = document.getElementById('thean-ous-b2b-panel'); // 🤝 B2B: bảng giá đại lý IVAR (trang nhúng của hub, URL ký qua AJAX)
    var ship = document.getElementById('thean-ous-ship-panel'); // 🚚 Đối soát vận chuyển (tab con: hub Tiêu chuẩn / Ahamove + Shopee nội bộ)
    var shopee = document.getElementById('thean-spx-embed'); // theanmarket: khối Xuất kho Shopee (admin-embed.php) = khu riêng
    var assistant = document.getElementById('thean-ous-assistant-panel'); // 🤖 Trợ lý AI (staff-assistant.php): khung chat gắn sẵn, không iframe
    var foot = document.getElementById('thean-workspace-foot');
    if (!bar || !board || !orders || !products || !foot) return;
    bar.parentNode.insertBefore(orders, bar.nextSibling);
    orders.appendChild(board);
    orders.parentNode.insertBefore(products, orders.nextSibling);
    if (exports) products.parentNode.insertBefore(exports, products.nextSibling);
    if (create) products.parentNode.insertBefore(create, products);
    if (qlog) products.parentNode.insertBefore(qlog, products);
    if (sepay) (exports || products).parentNode.insertBefore(sepay, (exports || products).nextSibling);
    if (ship) (sepay || exports || products).parentNode.insertBefore(ship, (sepay || exports || products).nextSibling);
    if (b2b) (ship || sepay || exports || products).parentNode.insertBefore(b2b, (ship || sepay || exports || products).nextSibling);
    if (shopee) orders.parentNode.insertBefore(shopee, orders.nextSibling);
    if (assistant) orders.parentNode.insertBefore(assistant, orders);
    foot.hidden = false;
    var current = 'orders', sepayDirty = false;
    var tools = {
        create: { panel: create, key: 'create', param: 'thean_create_tool' },
        log: { panel: qlog, key: 'log', param: 'thean_log_tool' },
        products: { panel: products, key: 'info', param: 'thean_product_tool' },
        exports: { panel: exports, key: 'export_review', param: 'thean_export_tool' },
        sepay: { panel: sepay, key: 'queue', param: 'thean_sepay_tool' },
        ship: { panel: ship, key: (ship && ship.dataset.defaultTool) || 'std', param: 'thean_ship_tool' }, // std · ahamove (hub) · shopee (chỉ site có module)
        b2b: { panel: b2b, key: 'price', param: 'thean_b2b_tool' },
        shopee: { panel: shopee, plain: true }, // không có iframe công cụ: chỉ ẩn / hiện khối
        assistant: { panel: assistant, plain: true }
    };
    function updateUrl() {
        var url = new URL(location.href);
        if (current === 'orders') url.searchParams.delete('thean_workspace');
        else url.searchParams.set('thean_workspace', current);
        Object.keys(tools).forEach(function (key) {
            if (!tools[key].param) return;
            if (key === current) url.searchParams.set(tools[key].param, tools[key].key);
            else url.searchParams.delete(tools[key].param);
        });
        history.replaceState(history.state, '', url.toString());
    }
    function loadTool(panel, reload) {
        var frame = panel.querySelector('iframe');
        if (!reload && frame.getAttribute('src')) {
            // Existing export lists refresh through their own read-only endpoint.
            // Never reload a selected upload form or replay a mutation.
            try { if (frame.contentWindow.uexeRefreshLists) frame.contentWindow.uexeRefreshLists(true); } catch (e) {}
            return;
        }
        var status = panel.querySelector('[data-product-status]');
        status.hidden = false;
        status.textContent = 'Đang tải công cụ…';
        frame.setAttribute('aria-busy', 'true');
        frame.onload = function () {
            frame.removeAttribute('aria-busy');
            status.hidden = true; // đã tải xong: ẩn dòng trạng thái
        };
        frame.onerror = function () {
            frame.removeAttribute('aria-busy');
            status.textContent = 'Không tải được công cụ. Bấm Tải lại công cụ hoặc Mở riêng.';
            status.hidden = false;
        };
        // Hàng đợi Sepay (hub): URL mang token dùng 1 lần → xin URL mới mỗi lần tải.
        if (panel.dataset.srcAction) {
            var fd = new FormData();
            fd.append('action', panel.dataset.srcAction);
            fd.append('nonce', panel.dataset.srcNonce || '');
            if (panel.dataset.srcView) fd.append('view', panel.dataset.srcView);
            var loaded = frame.onload;
            frame.onload = null; // about:blank không tính là tải xong
            frame.src = 'about:blank'; // đánh dấu đang tải: mở lại tab không xin thêm token
            fetch(panel.dataset.srcAjax, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res || !res.success) throw new Error((res && res.data && res.data.message) || 'Không mở được công cụ ở hub.');
                    frame.onload = loaded;
                    frame.src = res.data.url;
                })
                .catch(function (err) {
                    frame.removeAttribute('src'); // lần mở tab sau thử lại
                    frame.removeAttribute('aria-busy');
                    status.textContent = (err && err.message) || 'Không tải được công cụ. Bấm Tải lại.';
                    status.hidden = false;
                });
            return;
        }
        frame.src = frame.dataset.src;
    }
    function selectTool(key, workspace) {
        workspace = workspace || (current === 'exports' ? 'exports' : 'products');
        if (workspace === 'products' && (key === 'flows' || key === 'faqs' || key === 'advisor')) key = 'library';
        var config = tools[workspace];
        if (!config || !config.panel) return;
        var panel = Array.from(config.panel.querySelectorAll('[data-product-panel]')).find(function (el) { return el.dataset.productPanel === key; });
        if (!panel) return;
        config.key = key;
        config.panel.querySelectorAll('[data-product-tool]').forEach(function (button) {
            var on = button.dataset.productTool === key;
            button.setAttribute('aria-selected', String(on)); button.tabIndex = on ? 0 : -1;
        });
        config.panel.querySelectorAll('[data-product-panel]').forEach(function (el) { el.hidden = el !== panel; });
        if (current === workspace) loadTool(panel, false);
        updateUrl();
    }
    function show(key) {
        if (key !== 'orders' && (!tools[key] || !tools[key].panel)) return;
        current = key;
        orders.hidden = key !== 'orders';
        Object.keys(tools).forEach(function (name) { if (tools[name].panel) tools[name].panel.hidden = key !== name; });
        bar.classList.toggle('is-tools', key !== 'orders');
        document.body.classList.toggle('thean-tools-workspace', key !== 'orders');
        document.querySelectorAll('[data-order-workspace]').forEach(function (button) {
            var on = button.dataset.orderWorkspace === key;
            if (button.getAttribute('role') === 'tab') {
                button.setAttribute('aria-selected', String(on)); button.tabIndex = on ? 0 : -1;
            } else button.setAttribute('aria-pressed', String(on));
        });
        var suggest = document.getElementById('thean-ous-suggest');
        if (suggest && key !== 'orders') suggest.hidden = true;
        if (key !== 'orders' && !tools[key].plain) selectTool(tools[key].key, key);
        else updateUrl();
        if (key === 'orders' && sepayDirty) { // vừa xác nhận thanh toán ở tab Sepay → board đọc lại
            sepayDirty = false;
            var refresh = board.querySelector('[data-thean-ous-board-refresh]');
            if (refresh) refresh.click();
        }
        document.dispatchEvent(new CustomEvent('thean:workspace-changed', { detail: { workspace: key } }));
    }
    // Xuất kho: loại đơn Website / Shopee (chỉ site có module Shopee render nút) → ?thean_export_kind= cho mọi iframe xuất kho.
    var KIND_KEY = 'theanExportKind', exportKind = 'all';
    try { exportKind = localStorage.getItem(KIND_KEY) || 'all'; } catch (e) {}
    var kindButtons = exports ? Array.from(exports.querySelectorAll('[data-export-kind]')) : [];
    function setExportKind(kind, reload) {
        if (!kindButtons.length) return;
        if (!kindButtons.some(function (b) { return b.dataset.exportKind === kind; })) kind = 'all';
        exportKind = kind;
        try { localStorage.setItem(KIND_KEY, kind); } catch (e) {}
        kindButtons.forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.exportKind === kind)); });
        exports.querySelectorAll('[data-product-panel]').forEach(function (panel) {
            var frame = panel.querySelector('iframe'), link = panel.querySelector('a[target="_blank"]');
            var u = new URL(frame.dataset.src, location.href);
            u.searchParams.set('thean_export_kind', kind);
            frame.dataset.src = u.toString();
            if (link) link.href = u.toString();
            if (reload && frame.getAttribute('src')) frame.removeAttribute('src'); // tải lại khi mở (đang xem → tải ngay)
        });
        if (reload && current === 'exports') selectTool(tools.exports.key, 'exports');
    }
    setExportKind(exportKind, false);
    function toolWorkspace(button) {
        if (ship && ship.contains(button)) return 'ship';
        return exports && exports.contains(button) ? 'exports' : 'products';
    }
    document.addEventListener('click', function (event) {
        var kindButton = event.target.closest('[data-export-kind]');
        if (kindButton) { if (kindButton.dataset.exportKind !== exportKind) setExportKind(kindButton.dataset.exportKind, true); return; }
        var button = event.target.closest('[data-order-workspace]');
        if (button) { show(button.dataset.orderWorkspace); return; }
        button = event.target.closest('[data-product-tool]');
        if (button) { selectTool(button.dataset.productTool, toolWorkspace(button)); return; }
        button = event.target.closest('[data-product-reload]');
        if (button) loadTool(button.closest('[data-product-panel]'), true);
    });
    document.addEventListener('keydown', function (event) {
        var button = event.target.closest('[data-order-workspace][role="tab"], [data-product-tool]');
        if (!button || ['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(event.key) === -1) return;
        var buttons = Array.from(button.closest('[role="tablist"]').querySelectorAll('[role="tab"]'));
        var index = buttons.indexOf(button);
        index = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
        event.preventDefault(); buttons[index].click(); buttons[index].focus();
    });
    // 📋 Website ở footer: tổng đơn board = cộng số các tab, trừ "Thiếu chứng từ XK" (đơn đó đã nằm ở tab bước chính).
    var footCount = foot.querySelector('[data-thean-foot-count]');
    var boardTabs = board.querySelector('.thean-ous-tabs');
    function syncFootCount() {
        if (!footCount) return;
        var sum = 0, any = false;
        board.querySelectorAll('.thean-ous-tabs [data-thean-ous-tab]').forEach(function (t) {
            if (t.dataset.theanOusTab === 'proof') return;
            var n = parseInt((t.querySelector('b') || {}).textContent, 10);
            if (!isNaN(n)) { sum += n; any = true; }
        });
        footCount.textContent = String(sum);
        footCount.hidden = !any || board.hidden;
    }
    if (window.MutationObserver) {
        if (boardTabs) new MutationObserver(syncFootCount).observe(boardTabs, { subtree: true, childList: true, characterData: true });
        new MutationObserver(syncFootCount).observe(board, { attributes: true, attributeFilter: ['hidden'] });
    }
    syncFootCount();
    // Warm the creator on intent (hover / focus / touch) so the tab opens already loaded. Read-only GET, once.
    if (create) document.querySelectorAll('[data-order-workspace="create"]').forEach(function (button) {
        ['pointerenter', 'focus', 'touchstart'].forEach(function (type) {
            button.addEventListener(type, function () {
                var panel = create.querySelector('[data-product-panel]'), frame = panel && panel.querySelector('iframe');
                if (frame && !frame.getAttribute('src')) loadTool(panel, false);
            }, { once: true, passive: true });
        });
    });
    // Không hover (bàn phím, mobile bấm thẳng): tải sẵn lúc trình duyệt rảnh sau khi trang + board xong. Bỏ qua khi tiết kiệm dữ liệu.
    if (create && !(navigator.connection && navigator.connection.saveData)) {
        var warmCreate = function () {
            var idle = window.requestIdleCallback || function (fn) { return setTimeout(fn, 1); };
            setTimeout(function () {
                idle(function () {
                    var panel = create.querySelector('[data-product-panel]'), frame = panel && panel.querySelector('iframe');
                    if (frame && !frame.getAttribute('src') && document.visibilityState === 'visible') loadTool(panel, false);
                }, { timeout: 4000 });
            }, 2000);
        };
        if (document.readyState === 'complete') warmCreate();
        else window.addEventListener('load', warmCreate, { once: true });
    }
    // Widget hub trong tab Sepay báo đã xác nhận thanh toán → làm mới board khi quay lại tab Đơn hàng.
    if (sepay) window.addEventListener('message', function (event) {
        var frame = sepay.querySelector('iframe');
        if (frame && event.source === frame.contentWindow && event.data && event.data.type === 'eim:payment-confirmed' && !event.data.alreadyConfirmed) sepayDirty = true;
    });
    // Only the mounted same-origin creator can request an incremental board update.
    window.addEventListener('message', function (event) {
        var frame = create && create.querySelector('iframe');
        if (!frame || event.origin !== location.origin || event.source !== frame.contentWindow || !event.data || event.data.type !== 'thean:order-created') return;
        var id = Number(event.data.orderId);
        if (Number.isSafeInteger(id) && id > 0) document.dispatchEvent(new CustomEvent('thean:order-updated', { detail: { orderId: id } }));
    });
    window.TheanOrderWorkspace = { show: show, product: function (key) { selectTool(key, 'products'); }, exports: function (key) { selectTool(key, 'exports'); } };
    var url = new URL(location.href);
    Object.keys(tools).forEach(function (workspace) {
        var config = tools[workspace], initial = config.param ? url.searchParams.get(config.param) : null;
        if (workspace === 'products' && (initial === 'flows' || initial === 'faqs' || initial === 'advisor')) initial = 'library';
        if (config.panel && Array.from(config.panel.querySelectorAll('[data-product-tool]')).some(function (button) { return button.dataset.productTool === initial; })) config.key = initial;
    });
    var initialWorkspace = url.searchParams.get('thean_workspace');
    show(tools[initialWorkspace] && tools[initialWorkspace].panel ? initialWorkspace : 'orders');
}());

/* Mobile portal: one workspace menu, keeping the original tabs and panels mounted. */
(function () {
    'use strict';
    var tabs = document.querySelector('.thean-order-portal #thean-ous-bar > .thean-workspace-tabs');
    if (!tabs || !window.matchMedia) return;
    var pop = null;
    var more = document.createElement('button');
    more.type = 'button';
    more.className = 'thean-tabs-more';
    more.setAttribute('aria-haspopup', 'dialog');
    more.setAttribute('aria-expanded', 'false');
    more.setAttribute('aria-controls', 'thean-workspace-menu');
    var legacy = tabs.querySelector('.thean-workspace-legacy');
    tabs.insertBefore(more, legacy || null);
    var list = Array.prototype.slice.call(tabs.querySelectorAll('[role="tab"]'));
    tabs.classList.add('has-menu');
    function syncLabel() {
        var selected = list.find(function (b) { return b.getAttribute('aria-selected') === 'true'; });
        more.textContent = '☰ ' + (selected ? selected.textContent.trim() : 'Khu làm việc');
        more.setAttribute('aria-label', 'Chuyển khu làm việc: ' + (selected ? selected.textContent.trim() : 'Menu'));
    }
    syncLabel();
    document.addEventListener('thean:workspace-changed', syncLabel);
    function closeMenu() {
        if (pop && pop.open) pop.close();
        more.setAttribute('aria-expanded', 'false');
    }
    more.addEventListener('click', function () {
        if (!pop) {
            pop = document.createElement('dialog');
            pop.id = 'thean-workspace-menu';
            pop.className = 'thean-tabs-pop';
            pop.setAttribute('aria-labelledby', 'thean-workspace-menu-title');
            document.body.appendChild(pop);
            pop.addEventListener('click', function (event) { if (event.target === pop) closeMenu(); });
            pop.addEventListener('close', function () { more.setAttribute('aria-expanded', 'false'); });
            pop.addEventListener('cancel', function () { more.setAttribute('aria-expanded', 'false'); });
        }
        pop.replaceChildren();
        var box = document.createElement('div');
        box.className = 'thean-tabs-pop__box';
        var title = document.createElement('h2');
        title.id = 'thean-workspace-menu-title';
        title.textContent = 'Khu làm việc';
        box.appendChild(title);
        list.forEach(function (orig) {
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = orig.textContent;
            if (orig.getAttribute('aria-selected') === 'true') b.setAttribute('aria-current', 'page');
            b.addEventListener('click', function () { closeMenu(); orig.click(); });
            box.appendChild(b);
        });
        if (legacy) {
            var a = document.createElement('a');
            a.href = legacy.href;
            a.textContent = legacy.textContent;
            a.addEventListener('click', closeMenu);
            box.appendChild(a);
        }
        var close = document.createElement('button');
        close.type = 'button';
        close.textContent = 'Đóng ×';
        close.addEventListener('click', closeMenu);
        box.appendChild(close);
        pop.appendChild(box);
        pop.showModal();
        more.setAttribute('aria-expanded', 'true');
        (box.querySelector('[aria-current]') || box.querySelector('button')).focus();
    });
    window.matchMedia('(max-width:782px)').addEventListener('change', function (event) {
        if (!event.matches) closeMenu();
    });
}());
