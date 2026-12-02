/**
 * Cảnh báo HSD ở bảng điều phối đơn (order-expiry-guard.php) — GIỐNG HỆT theanmarket ↔ hithean.
 * Khung #thean-expiry-guard[data-locked="1"] → khóa mờ nút in phiếu GHTK / Nhanh, PXK, Đăng GHTK và khung GHTK của plugin.
 * Máy chủ cũng chặn (tạo vận đơn GHTK + in phiếu) — khóa ở đây chỉ để nhân viên thấy ngay việc cần làm.
 */
(function () {
    'use strict';
    var LOCK_SEL = '#thean-order-workspace .tow-print a, [data-thean-ghtk], a[href*="action=inhoadon_ghtk"], a[href*="page=wc_print_pxk"]';
    var MSG = '🔒 Tích xác nhận HSD ở khung "Hạn sử dụng cần kiểm tra" trước khi đăng GHTK / in vận đơn.';

    function box() { return document.getElementById('thean-expiry-guard'); }
    function locked() { var b = box(); return !!b && b.getAttribute('data-locked') === '1'; }

    function ghtkBox() {
        return Array.prototype.find.call(document.querySelectorAll('#poststuff .postbox'), function (b) {
            var head = b.querySelector('.hndle, .postbox-header h2');
            return head && /GHTK|giao h[aà]ng ti[eế]t ki[eệ]m/i.test(head.textContent);
        }) || null;
    }

    function apply() {
        var on = locked();
        document.querySelectorAll(LOCK_SEL).forEach(function (el) {
            el.classList.toggle('texp-locked', on);
            if (on) { el.setAttribute('aria-disabled', 'true'); el.setAttribute('title', MSG); }
            else if (el.getAttribute('title') === MSG) { el.removeAttribute('aria-disabled'); el.removeAttribute('title'); }
        });
        var g = ghtkBox();
        if (!g) return;
        g.classList.toggle('texp-locked-box', on);
        var cover = g.querySelector(':scope > .texp-cover');
        if (on && !cover) {
            cover = document.createElement('div');
            cover.className = 'texp-cover';
            var p = document.createElement('p');
            p.textContent = MSG;
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'button button-primary';
            btn.setAttribute('data-texp-goto', '');
            btn.textContent = 'Tới khung xác nhận HSD';
            cover.appendChild(p);
            cover.appendChild(btn);
            g.appendChild(cover);
        } else if (!on && cover) {
            cover.remove();
        }
    }

    function goBox() {
        var b = box();
        if (!b) return;
        b.scrollIntoView({ behavior: 'smooth', block: 'center' });
        b.classList.add('texp--flash');
        setTimeout(function () { b.classList.remove('texp--flash'); }, 1600);
    }

    // Bắt ở pha capture: chặn trước handler mở khung GHTK của order-workspace.js và trước khi mở tab in.
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-texp-goto]')) { e.preventDefault(); goBox(); return; }
        if (locked() && e.target.closest('.texp-locked')) {
            e.preventDefault();
            e.stopPropagation();
            goBox();
        }
    }, true);

    function post(data) {
        var b = box();
        var fd = new FormData();
        fd.append('action', 'thean_expiry_guard');
        fd.append('nonce', b.getAttribute('data-nonce'));
        fd.append('order_id', b.getAttribute('data-order'));
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        b.classList.add('is-busy');
        return fetch(b.getAttribute('data-ajax'), { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { throw new Error('Phản hồi không hợp lệ (HTTP ' + r.status + ')'); }); })
            .then(function (json) {
                if (!json || !json.success) throw new Error((json && json.data && json.data.message) || 'Thao tác thất bại.');
                var tpl = document.createElement('template');
                tpl.innerHTML = (json.data.html || '').trim();
                var fresh = tpl.content.firstElementChild;
                if (fresh) box().replaceWith(fresh); else box().remove();
                apply();
            })
            .catch(function (err) {
                var cur = box();
                if (!cur) return;
                cur.classList.remove('is-busy');
                var msg = cur.querySelector('.texp__error') || document.createElement('p');
                msg.className = 'texp__error';
                msg.textContent = '⚠️ ' + err.message;
                cur.appendChild(msg);
            });
    }

    document.addEventListener('change', function (e) {
        var chk = e.target.closest('[data-texp-ack]');
        if (!chk || !box() || !box().contains(chk)) return;
        post({ op: chk.checked ? 'ack' : 'unack', key: chk.getAttribute('data-texp-ack') });
    });
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-texp-handled]');
        if (!btn || !box() || !box().contains(btn)) return;
        e.preventDefault();
        btn.disabled = true;
        post({ op: 'handled', key: btn.getAttribute('data-texp-handled') });
    });

    // Bảng điều phối render lại qua AJAX (task render) → áp lại khóa cho nút mới.
    var timer = 0;
    function schedule() { clearTimeout(timer); timer = setTimeout(apply, 50); }
    function start() {
        apply();
        var ws = document.getElementById('thean-order-workspace');
        if (ws && window.MutationObserver) new MutationObserver(schedule).observe(ws, { childList: true, subtree: true });
        if (location.hash === '#thean-expiry-guard') setTimeout(goBox, 300);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
