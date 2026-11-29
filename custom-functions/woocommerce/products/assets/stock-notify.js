(function () {
    'use strict';
    function init() {
        var dialog = document.getElementById('hithean-stock-dialog');
        var bar = document.querySelector('[data-stock-notify-bar]');
        if (!bar) return;
        var summary = document.querySelector('.product-single .summary');
        document.body.classList.add('hithean-purchase-has-sticky');
        function measure() {
            var height = Math.ceil(bar.getBoundingClientRect().height);
            if (height) document.body.style.setProperty('--purchase-bottom-space', (height + 8) + 'px');
        }
        function placeBar() {
            if (window.innerWidth >= 768 && summary) {
                if (bar.parentNode !== summary) {
                    var anchor = summary.querySelector(':scope > .stock, :scope > form.cart') || summary.querySelector(':scope > .price');
                    if (anchor) anchor.insertAdjacentElement('afterend', bar);
                    else summary.appendChild(bar);
                }
            } else if (bar.parentNode !== document.body) document.body.appendChild(bar);
            measure();
        }
        placeBar();
        if ('ResizeObserver' in window) new ResizeObserver(measure).observe(bar);
        window.addEventListener('resize', placeBar, { passive: true });
        if (!dialog) return;
        document.body.appendChild(dialog);
        var form = dialog.querySelector('form');
        var submit = form.querySelector('[type="submit"]');
        var status = dialog.querySelector('.hsn-status');
        var launcher = bar.querySelector('button');
        var nonce = '';
        var loading = false;
        async function request(method, values) {
            var params = new URLSearchParams(values || {});
            params.set('action', 'hithean_stock_notify');
            params.set('product_id', dialog.dataset.productId);
            var response = await fetch(dialog.dataset.ajaxUrl + (method === 'GET' ? '?' + params.toString() : ''), {
                method: method, credentials: 'same-origin', cache: 'no-store',
                body: method === 'POST' ? params : undefined
            });
            var json = await response.json();
            if (!json.success) throw new Error(json.data && json.data.message || 'Chưa gửi được đăng ký. Vui lòng thử lại.');
            return json.data;
        }
        launcher.addEventListener('click', async function () {
            dialog.showModal();
            if (form.hidden) return;
            if (loading) return;
            loading = true;
            submit.disabled = true;
            status.textContent = 'Đang chuẩn bị form…';
            try {
                var data = await request('GET');
                nonce = data.nonce;
                if (data.help) dialog.querySelector('.hsn-help').textContent = data.help;
                submit.disabled = false;
                status.textContent = '';
            } catch (error) { status.textContent = error.message || 'Không kết nối được. Vui lòng đóng và mở lại form.'; }
            finally { loading = false; }
        });
        dialog.querySelector('.hsn-close').addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) {
            var rect = dialog.getBoundingClientRect();
            if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
        } });
        dialog.addEventListener('close', function () { launcher.focus(); });
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (loading || !nonce || !form.reportValidity()) return;
            loading = true;
            submit.disabled = true;
            status.textContent = 'Đang đăng ký…';
            form.setAttribute('aria-busy', 'true');
            try {
                var values = Object.fromEntries(new FormData(form));
                values.nonce = nonce;
                var data = await request('POST', values);
                status.textContent = data.message;
                form.hidden = true;
            } catch (error) { status.textContent = error.message || 'Không kết nối được. Vui lòng thử lại.'; }
            finally { loading = false; submit.disabled = false; form.setAttribute('aria-busy', 'false'); }
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
