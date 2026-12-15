/* 💸 Phí phát sinh đơn hủy / thu hồi hàng → trừ Anxu (site có Anxu) + phải thu cộng vào đơn sau. GIỐNG HỆT theanmarket ↔ hithean
 * (d.anxu = false ở Hithean: chỉ ghi phải thu). Xử lý: order-anxu-fee.php (AJAX thean_anxu_fee).
 * Nút `[data-thean-anxu-fee][data-order-id]` ở /quan-ly-don và bảng điều phối → đọc trước (op preview) → popup dùng chung
 * window.theanFlow.prompt (order-flow-popup.js): ô số tiền + lý do → op apply; đơn đã trừ → op revert (hoàn lại).
 * Thiếu Anxu → phần thiếu (đ) thành phải thu, tự cộng vào đơn tiếp theo của khách (order-anxu-fee.php, khối Phải thu).
 * Xong: phát `thean:order-updated` (board tự làm mới dòng); trang sửa đơn (cfg.reload) thì tải lại.
 */
(function () {
    var cfg = window.theanAnxuFeeCfg;
    if (!cfg) return;
    var busy = false;

    function post(fields) {
        var fd = new FormData();
        fd.append('action', 'thean_anxu_fee');
        fd.append('nonce', cfg.nonce);
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success) throw new Error((res && res.data && res.data.message) || 'Không lưu được.');
                return res.data || {};
            });
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }

    function fmt(n) { return Number(n || 0).toLocaleString('vi-VN'); }
    function digits(v) { return parseInt(String(v || '').replace(/\D+/g, ''), 10) || 0; }

    function toast(text, error) {
        var t = el('div', '', text);
        t.style.cssText = 'position:fixed;right:24px;bottom:24px;z-index:1000004;max-width:420px;padding:12px 16px;border-radius:8px;background:' + (error ? '#b42318' : '#087443') + ';color:#fff;font-weight:600;box-shadow:0 8px 24px rgba(15,23,42,.22)';
        document.body.appendChild(t);
        setTimeout(function () { t.remove(); }, 6000);
    }

    function finished(orderId, message) {
        if (cfg.reload) { location.reload(); return; }
        toast(message || 'Đã lưu.');
        document.dispatchEvent(new CustomEvent('thean:order-updated', { detail: { orderId: orderId, kind: 'anxu_fee' } }));
    }

    function open(orderId, d) {
        var rec = d.record;
        var head = 'Khách: ' + (d.customer || '—') + (d.anxu ? ' · Số dư: ' + fmt(d.balance) + ' Anxu (1 Anxu = ' + fmt(d.rate) + 'đ).' : '.')
            + (d.dues ? ' Đang có phải thu ' + fmt(d.dues) + 'đ chưa cộng vào đơn.' : '');
        if (rec) {
            var due = d.due || {}, dueText = '';
            if (due.amount) {
                dueText = ' Phải thu ' + fmt(due.amount) + 'đ: ' + (due.settled ? 'đã thu qua đơn #' + due.order_number + ' (' + due.settled + ').'
                    : due.order ? 'đã cộng vào đơn #' + due.order_number + ', chờ đơn đó thanh toán / hoàn thành.' : 'chưa có đơn mới — tự cộng vào đơn tiếp theo của khách.');
            }
            if (due.order) {
                window.theanFlow.prompt({
                    title: '💸 Phí phát sinh — đơn #' + orderId,
                    help: recText(rec) + dueText
                        + ' Muốn hủy thì gỡ dòng phí ở đơn #' + due.order_number + ' trước.',
                    placeholder: '', required: false, templates: [], buttons: []
                }, function () { return Promise.resolve(); });
                return;
            }
            window.theanFlow.prompt({
                title: '💸 Phí đã trừ vào Anxu — đơn #' + orderId,
                help: recText(rec) + dueText + ' ' + head
                    + (rec.points ? ' Hoàn lại sẽ cộng trả đúng ' + fmt(rec.points) + ' Anxu' + (due.amount ? ' và xóa phải thu' : '') : ' Hủy sẽ xóa phải thu')
                    + '; muốn ghi số khác thì hủy rồi ghi lại.',
                placeholder: 'Lý do hoàn lại (bắt buộc): VD nhập sai số tiền, miễn phí cho khách…',
                required: true, templates: [],
                buttons: [['revert', rec.points ? '↩️ Hoàn lại ' + fmt(rec.points) + ' Anxu' : '↩️ Hủy phải thu', 'danger']]
            }, function (note) {
                return post({ op: 'revert', order_id: orderId, reason: note }).then(function (r) { finished(orderId, r.message); });
            });
            return;
        }
        window.theanFlow.prompt({
            title: (d.anxu ? '💸 Trừ phí phát sinh vào Anxu' : '💸 Ghi phí phát sinh (phải thu)') + ' — đơn #' + orderId,
            help: 'Đơn hoàn do khách hủy / thu hồi (' + (d.return || '—') + '). ' + head
                + (d.anxu ? ' Số dư không đủ: trừ hết phần đang có, phần thiếu thành phải thu' : ' Phí thành phải thu')
                + ' và tự cộng vào đơn tiếp theo cùng SĐT / email.',
            placeholder: 'Khoản phí / lý do (bắt buộc): VD phí ship 2 chiều GHTK, phí hoàn hàng…',
            required: true, templates: [],
            buttons: [['apply', d.anxu ? '💸 Trừ Anxu' : '💸 Ghi phải thu', 'danger']]
        }, function (note) {
            var amount = digits(form().elements.anxu_fee_amount.value);
            if (!amount) return Promise.reject(new Error('Nhập số tiền phí (đ).'));
            return post({ op: 'apply', order_id: orderId, amount: amount, reason: note }).then(function (r) { finished(orderId, r.message); });
        });
        // Ô số tiền + dòng tính Anxu, chèn trên ô lý do của popup dùng chung.
        var f = form(), box = el('label', 'tp-opt'), wrap = el('span', '', 'Số tiền phí phát sinh (đ)');
        var input = el('input');
        input.type = 'text'; input.name = 'anxu_fee_amount'; input.inputMode = 'numeric'; input.placeholder = 'VD 35000';
        input.style.cssText = 'box-sizing:border-box;width:100%;margin-top:6px;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font:inherit';
        var calc = el('small', '', 'Nhập số tiền phí.');
        input.addEventListener('input', function () {
            var amount = digits(input.value), need = d.anxu && d.rate ? Math.ceil(amount / d.rate) : 0, take = Math.min(need, d.balance);
            if (amount) input.value = fmt(amount);
            // Chỉ xem trước — server tính lại (thean_anxu_fee_plan) theo số dư lúc trừ.
            var dueAmt = !d.anxu ? amount : take >= need ? 0 : Math.max(0, amount - take * d.rate);
            calc.textContent = !amount ? 'Nhập số tiền phí.'
                : (d.anxu ? 'Trừ ' + fmt(take) + ' Anxu · còn ' + fmt(d.balance - take) + ' Anxu' : 'Phí ' + fmt(amount) + 'đ')
                  + (dueAmt ? ' · phải thu ' + fmt(dueAmt) + 'đ (cộng vào đơn tiếp theo)' : '') + '.';
        });
        wrap.append(input, calc);
        box.appendChild(wrap);
        f.insertBefore(box, f.elements.note);
        input.focus();
    }

    function recText(rec) {
        return (rec.points ? 'Đã trừ ' + fmt(rec.points) + ' Anxu (phí ' + fmt(rec.amount) + 'đ)' : 'Phí phát sinh ' + fmt(rec.amount) + 'đ')
            + ' lúc ' + rec.at + ': ' + rec.reason + '.';
    }

    function form() { return document.querySelector('#thean-flow-modal form'); }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-thean-anxu-fee]');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        var orderId = String(parseInt(btn.getAttribute('data-order-id'), 10) || '');
        if (!orderId || busy || !window.theanFlow) return;
        busy = true;
        post({ op: 'preview', order_id: orderId })
            .then(function (d) {
                if (d.block && !d.record) { toast('⛔ ' + d.block, true); return; }
                open(orderId, d);
            })
            .catch(function (err) { toast('⛔ ' + (err.message || 'Không đọc được đơn.'), true); })
            .then(function () { busy = false; });
    }, true);
}());
