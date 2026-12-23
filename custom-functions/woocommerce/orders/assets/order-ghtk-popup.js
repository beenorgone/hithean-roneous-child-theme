/* Dùng nguyên form, nonce và handler DevVN trong iframe cùng origin. */
(function () {
    'use strict';
    let dialog, frame, message, title, fallback, close, trigger, timer, orderId, busy = 0, touched = false;
    function init() {
        if (dialog) return;
        dialog = document.createElement('dialog');
        dialog.className = 'thean-ghtk-dialog';
        dialog.setAttribute('aria-labelledby', 'thean-ghtk-title');
        dialog.innerHTML = '<header><h2 id="thean-ghtk-title"></h2><button type="button" data-close aria-label="Đóng">✕</button></header><div class="thean-ghtk-body"><div class="thean-ghtk-choices"><button type="button" data-op="create">Đăng đơn lên GHTK</button><button type="button" data-op="status">Cập nhật trạng thái</button></div><p role="status" aria-live="polite"></p><iframe title="Thao tác GHTK của đơn" hidden></iframe></div><footer><a target="_blank" rel="noopener">Mở trang sửa đơn ↗</a><span>Kết quả do plugin GHTK hiển thị trong khung.</span></footer>';
        document.body.append(dialog);
        frame = dialog.querySelector('iframe');
        message = dialog.querySelector('[role="status"]');
        title = dialog.querySelector('h2');
        fallback = dialog.querySelector('a');
        close = dialog.querySelector('[data-close]');
        close.addEventListener('click', () => { if (!busy) dialog.close(); });
        dialog.addEventListener('cancel', e => { if (busy) e.preventDefault(); });
        dialog.addEventListener('close', () => {
            clearTimeout(timer);
            frame.onload = null;
            frame.src = 'about:blank';
            if (touched) document.dispatchEvent(new CustomEvent('thean:order-updated', {detail: {orderId, synced: true}}));
            if (trigger && trigger.isConnected) trigger.focus();
        });
        dialog.querySelectorAll('[data-op]').forEach(button => button.addEventListener('click', () => load(button.dataset.op)));
    }
    function setBusy(value) {
        busy = value;
        close.disabled = !!busy;
        dialog.querySelectorAll('[data-op]').forEach(button => { button.disabled = !!busy; });
    }
    function fail(text) {
        clearTimeout(timer);
        message.textContent = text + ' Bạn có thể mở trang sửa đơn bằng liên kết bên dưới.';
        setBusy(0);
    }
    function load(op) {
        setBusy(1);
        frame.hidden = true;
        message.textContent = 'Đang tải GHTK…';
        timer = setTimeout(() => {
            frame.onload = null;
            frame.src = 'about:blank';
            fail('Tải quá lâu. Chọn lại thao tác để thử lại.');
        }, 30000);
        frame.onload = () => {
            clearTimeout(timer);
            try {
                const doc = frame.contentDocument;
                // DevVN 2.4.4: nút này chỉ mở form (ghtk_creat_order_ajax là tên AJAX, không phải class); .dang_order_ghtk trong form mới gửi đơn.
                const selector = op === 'create' ? '.devvn_ghtk_popup_button' : '.check_status_ghtk';
                const action = doc.querySelector(selector);
                const anyAction = action || doc.querySelector('.devvn_ghtk_action_box, .devvn_ghtk_popup_button, .check_status_ghtk');
                const box = anyAction && (anyAction.closest('.devvn_ghtk_action_box') || anyAction.closest('.postbox') || anyAction.parentElement);
                if (!box) { fail('Không tìm thấy khung GHTK. Kiểm tra đăng nhập, quyền sửa đơn và plugin.'); return; }
                for (let ancestor = box; ancestor && ancestor !== doc.body; ancestor = ancestor.parentElement) {
                    ancestor.hidden = false;
                    ancestor.classList.remove('closed', 'hide-if-js');
                    if (frame.contentWindow.getComputedStyle(ancestor).display === 'none') ancestor.style.display = 'block';
                }
                box.classList.remove('closed', 'hide-if-js');
                box.hidden = false;
                box.style.display = 'block';
                box.classList.add('thean-ghtk-native');
                // Không đặt z-index cho .mfp-*: CSS plugin đặt cả nền và form 9999999 !important; hạ riêng form thì nền tối che form.
                const style = doc.createElement('style');
                style.textContent = 'body{margin:0!important;min-width:0!important}body *{visibility:hidden!important}.thean-ghtk-native,.thean-ghtk-native *,.mfp-wrap,.mfp-wrap *,.mfp-bg,.ui-datepicker,.ui-datepicker *,dialog[open],dialog[open] *{visibility:visible!important}.thean-ghtk-native{position:fixed!important;inset:12px!important;width:auto!important;height:auto!important;overflow:auto!important;margin:0!important;background:white;z-index:100}.ui-datepicker{z-index:10000000!important}';
                doc.head.append(style);
                frame.hidden = false;
                setBusy(0);
                if (!action) {
                    message.textContent = op === 'create' ? 'Plugin không cho đăng mới ở trạng thái hiện tại. Kiểm tra vận đơn bên dưới.' : 'Chưa có nút cập nhật trạng thái. Hãy kiểm tra hoặc đăng vận đơn trước.';
                    return;
                }
                const jq = frame.contentWindow.jQuery;
                if (!jq) { fail('Plugin chưa sẵn sàng.'); return; }
                // Không ngắt request ghi đang chạy khi đóng popup hay chọn thao tác khác.
                let pending = 0;
                jq(doc).on('ajaxSend.theanGhtk', () => { pending++; touched = true; setBusy(pending); });
                jq(doc).on('ajaxComplete.theanGhtk', () => { pending = Math.max(0, pending - 1); setBusy(pending); });
                message.textContent = op === 'create' ? 'Kiểm tra thông tin trong form GHTK rồi xác nhận đăng đơn.' : 'Đang cập nhật; kết quả hiển thị trong khung GHTK.';
                action.click();
            } catch (error) {
                fail('Không mở được GHTK trong popup.');
            }
        };
        frame.src = fallback.href;
    }
    document.addEventListener('click', e => {
        const button = e.target.closest('[data-ghtk-order]');
        if (!button) return;
        e.preventDefault();
        e.stopPropagation();
        const url = new URL(button.dataset.ghtkUrl, location.href);
        if (url.origin !== location.origin) return;
        init();
        trigger = button;
        orderId = Number(button.dataset.ghtkOrder);
        touched = false;
        setBusy(0);
        fallback.href = url.href;
        title.textContent = 'GHTK · Đơn #' + orderId;
        message.textContent = 'Chọn thao tác. Đăng đơn cần kiểm tra và xác nhận thông tin vận chuyển.';
        frame.hidden = true;
        frame.onload = null;
        dialog.showModal();
    }, true);
})();
