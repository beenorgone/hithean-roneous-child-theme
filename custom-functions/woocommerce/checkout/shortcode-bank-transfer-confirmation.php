<?php
if (!defined('ABSPATH')) exit;

/**
 * Shortcode: [order_paid_confirmation]
 * Purpose: Admin/Manager tool for searching orders and confirming bank transfers.
 */
add_shortcode('order_paid_confirmation', 'order_paid_confirmation_shortcode');
function order_paid_confirmation_shortcode()
{
    if (!current_user_can('manage_woocommerce')) {
        return '';
    }

    ob_start();
    render_order_paid_confirmation_ui();
    render_order_paid_confirmation_script();
    return ob_get_clean();
}

function render_order_paid_confirmation_ui()
{ ?>
    <div class="order-paid-confirmation btc-ui">
        <div class="btc-panel">
            <h2>Xác nhận thanh toán đơn hàng</h2>
            <p>Tìm đơn hàng, xem kết quả dạng bảng và chỉ mở popup khi bấm vào các nút thao tác.</p>
        </div>

        <div class="btc-panel btc-search-panel">
            <p><input type="text" id="order_search" placeholder="Nhập mã đơn (nhiều mã: cách nhau bằng dấu phẩy hoặc khoảng trắng)"></p>
            <div class="btc-actions-row">
                <button type="button" id="btn_search_order" class="button--small button--green">Tìm kiếm</button>
                <button type="button" id="clear_results_btn" class="button--small button--red">Xóa kết quả</button>
            </div>
        </div>

        <div id="btc_notice" class="btc-notice" aria-live="polite"></div>
        <div id="order_results" class="btc-panel" style="display:none;"></div>
    </div>

    <div id="btc_payment_modal" class="btc-modal" hidden>
        <div class="btc-modal__backdrop" data-modal-close="1"></div>
        <div class="btc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="btc_modal_title">
            <button type="button" class="btc-modal__close" data-modal-close="1" aria-label="Đóng">&times;</button>
            <h3 id="btc_modal_title">Xác nhận thanh toán</h3>
            <div class="btc-modal__summary">
                <label>Thông tin đơn hàng</label>
                <textarea id="selected_order_info" rows="3" readonly></textarea>
            </div>

            <div class="btc-form-grid">
                <div>
                    <label>Tài khoản nhận</label>
                    <select id="bank_account">
                        <?php foreach (hithean_payment_bank_accounts() as $bank_label) : ?>
                            <option value="<?php echo esc_attr($bank_label); ?>"><?php echo esc_html($bank_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Ngày nhận CK</label>
                    <input type="date" id="paid_date">
                </div>

                <div>
                    <label>Số tiền nhận</label>
                    <input type="number" id="amount_received" min="0" step="1000">
                </div>

                <div>
                    <label>Người chuyển khoản</label>
                    <select id="payer">
                        <option value="customer">Khách hàng</option>
                        <option value="shipper">Shipper TT COD</option>
                        <option value="self">Nhân viên TT COD</option>
                    </select>
                </div>

                <div id="cod_note_section" class="btc-form-span" style="display:none;">
                    <label>Ghi chú</label>
                    <textarea id="cod_note"></textarea>
                </div>
            </div>

            <div class="btc-actions-row">
                <button type="button" class="button--small button--white" data-modal-close="1">Hủy</button>
                <button class="button--small button button--green" type="button" id="btn_confirm_payment">Xác nhận</button>
            </div>
        </div>
    </div>

    <div id="btc_sms_modal" class="btc-modal" hidden>
        <div class="btc-modal__backdrop" data-sms-modal-close="1"></div>
        <div class="btc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="btc_sms_modal_title">
            <button type="button" class="btc-modal__close" data-sms-modal-close="1" aria-label="Đóng">&times;</button>
            <h3 id="btc_sms_modal_title">Gửi SMS xác nhận thanh toán</h3>
            <div class="btc-modal__summary">
                <label>Thông tin đơn hàng</label>
                <textarea id="sms_order_info" rows="3" readonly></textarea>
            </div>
            <div class="btc-form-grid">
                <div class="btc-form-span">
                    <label>Số điện thoại khách hàng</label>
                    <input type="text" id="sms_customer_phone" class="btc-copy-field" readonly title="Bấm để copy số điện thoại">
                </div>
                <div class="btc-form-span">
                    <p><strong>BƯỚC 1:</strong> Copy số điện thoại khách hàng.</p>
                    <p><strong>BƯỚC 2:</strong> Bấm mở Google Messages.</p>
                    <p><strong>BƯỚC 3:</strong> Copy một trong các nội dung SMS bên dưới để gửi.</p>
                </div>
                <div class="btc-form-span">
                    <a class="button--black" href="https://messages.google.com/web/conversations/new" target="_blank" rel="noopener noreferrer">Mở Google Messages</a>
                </div>
                <div class="btc-form-span">
                    <label>Nội dung SMS: Đã nhận CK</label>
                    <textarea id="sms_template_paid" class="btc-copy-field" rows="3" readonly title="Bấm để copy nội dung SMS"></textarea>
                </div>
                <div class="btc-form-span">
                    <label>Nội dung SMS: Thu hồi SMS</label>
                    <textarea id="sms_template_recall" class="btc-copy-field" rows="3" readonly title="Bấm để copy nội dung SMS"></textarea>
                </div>
            </div>
        </div>
    </div>

    <div id="btc_preview_modal" class="btc-modal" hidden>
        <div class="btc-modal__backdrop" data-preview-close="1"></div>
        <div class="btc-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="btc_preview_title">
            <button type="button" class="btc-modal__close" data-preview-close="1" aria-label="Đóng">&times;</button>
            <h3 id="btc_preview_title">Xác nhận cập nhật thanh toán</h3>
            <div id="btc_preview_body" class="btc-preview"></div>
            <div class="btc-actions-row">
                <button type="button" class="button--small button--white" data-preview-close="1">Quay lại</button>
                <button type="button" class="button--small button--green" id="btn_preview_confirm">Xác nhận cập nhật</button>
            </div>
        </div>
    </div>
<?php
}

function render_order_paid_confirmation_script()
{
    $config = [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'searchNonce' => wp_create_nonce('search_order_ajax_nonce'),
        'confirmNonce' => wp_create_nonce('confirm_order_payment_nonce'),
    ];
?>
    <style>
        .btc-ui { display: grid; gap: 10px; font-size: 12px; line-height: 1.35; }
        .btc-panel, .btc-notice { background: #fff; border: 1px solid #d6dee7; border-radius: 8px; padding: 10px 12px; }
        .btc-panel h2, .btc-panel p { margin: 0; }
        .btc-panel p + p { margin-top: 8px; }
        .btc-search-panel { display: grid; gap: 8px; }
        .btc-search-panel input,
        .btc-modal textarea,
        .btc-modal input,
        .btc-modal select { width: 100% !important; border: 1px solid #c9d3df; border-radius: 6px; padding: 6px 8px; background: #fff; font-size: 12px; line-height: 1.3; }
        .btc-actions-row { display: flex; gap: 6px; flex-wrap: wrap; }
        .btc-notice { display: none; }
        .btc-notice.is-visible { display: block; }
        .btc-notice.is-success { border-color: #b8ddc7; background: #edf8f1; color: #1f6b3a; }
        .btc-notice.is-error { border-color: #efc0c0; background: #fff2f2; color: #9c2f2f; }
        .btc-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .btc-table { width: 100%; min-width: 860px; border-collapse: collapse; table-layout: auto; }
        .btc-table th, .btc-table td { padding: 7px 8px; border-bottom: 1px solid #e5ebf1; vertical-align: top; text-align: left; font-size: 12px; line-height: 1.35; }
        .btc-table th { background: #f6f8fb; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; color: #5b6470; }
        .btc-table tr:hover td { background: #fbfcfe; }
        .btc-table ul { margin: 0; padding-left: 14px; }
        .btc-table li { margin: 0 0 2px; }
        .btc-table__muted { display: block; margin-top: 2px; color: #5b6470; font-size: 12px; line-height: 1.3; }
        .btc-result-summary { display: flex; flex-wrap: wrap; gap: 6px 14px; margin: 8px 0; padding: 8px 10px; border: 1px solid #d6dee7; border-radius: 6px; background: #f6f8fb; font-size: 12px; line-height: 1.35; }
        .btc-result-summary strong { color: #111827; }
        .btc-bulk-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 8px 0; }
        .btc-table__actions { display: flex; gap: 5px; flex-wrap: wrap; }
        .btc-select-cell { width: 34px; text-align: center; }
        .btc-ui input.btc-row-select, .btc-ui input#btc_select_all { width: auto; min-width: 0; }
        .btc-copy-field { cursor: copy; }
        .btc-modal[hidden] { display: none; }
        .btc-modal { position: fixed; inset: 0; z-index: 9999; display: flex; align-items: center; justify-content: center; padding: 16px; }
        .btc-modal__backdrop { position: absolute; inset: 0; background: rgba(17, 24, 39, .55); }
        .btc-modal__dialog { position: relative; width: min(680px, calc(100vw - 32px)); max-height: calc(100vh - 32px); overflow: auto; margin: 0; background: #fff; border-radius: 8px; padding: 16px; box-shadow: 0 18px 60px rgba(0,0,0,.22); font-size: 12px; line-height: 1.35; }
        .btc-modal__close { position: absolute; top: 10px; right: 12px; border: 0; background: transparent; font-size: 30px; line-height: 1; cursor: pointer; }
        .btc-modal__summary, .btc-modal__dialog h3 { margin-bottom: 10px; }
        .btc-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 10px; }
        .btc-form-span { grid-column: 1 / -1; }
        .btc-ui .button--small, .btc-ui .button--green, .btc-ui .button--white, .btc-ui .button--red, .btc-modal .button--small, .btc-modal .button--green, .btc-modal .button--white { min-height: 30px; padding: 5px 9px; font-size: 12px; line-height: 1.2; border-radius: 6px; }
        body.btc-modal-open { overflow: hidden; }
        #btc_preview_modal { z-index: 10000; }
        .btc-preview { font-size: 12px; }
        .btc-preview__lead { margin: 0 0 8px; font-weight: 600; color: #111827; }
        .btc-preview__list { margin: 0 0 10px; display: grid; gap: 0; border: 1px solid #e5ebf1; border-radius: 8px; overflow: hidden; }
        .btc-preview__row { display: grid; grid-template-columns: 140px 1fr; gap: 8px; padding: 7px 10px; border-bottom: 1px solid #eef2f6; }
        .btc-preview__row:last-child { border-bottom: 0; }
        .btc-preview__row:nth-child(odd) { background: #f9fbfd; }
        .btc-preview__row dt { margin: 0; color: #5b6470; font-weight: 600; }
        .btc-preview__row dd { margin: 0; color: #111827; overflow-wrap: anywhere; }
        .btc-preview__note { margin: 0; color: #5b6470; font-size: 11px; line-height: 1.4; }
        @media (max-width: 767px) {
            .btc-table-wrap { overflow-x: visible; }
            .btc-table,
            .btc-table thead,
            .btc-table tbody,
            .btc-table tr,
            .btc-table th,
            .btc-table td { display: block; width: 100%; }
            .btc-table { min-width: 0; border-collapse: separate; border-spacing: 0; }
            .btc-table thead { display: none; }
            .btc-table tbody { display: grid; gap: 12px; }
            .btc-table tr { border: 1px solid #d6dee7; border-radius: 14px; background: #fff; overflow: hidden; }
            .btc-table td { border-bottom: 1px solid #e5ebf1; padding: 12px 14px; }
            .btc-table td:last-child { border-bottom: 0; }
            .btc-table td::before { content: attr(data-label); display: block; margin-bottom: 6px; font-size: 12px; text-transform: uppercase; color: #5b6470; letter-spacing: .03em; }
            .btc-table__actions { flex-direction: column; }
            .btc-table__actions > * { width: 100%; text-align: center; }
            .btc-form-grid { grid-template-columns: 1fr; }
            .btc-preview__row { grid-template-columns: 1fr; gap: 2px; }
            .btc-modal { padding: 10px; }
            .btc-modal__dialog { width: calc(100vw - 20px); padding: 18px; }
        }
    </style>
    <script>
        var btcConfig = <?php echo wp_json_encode($config); ?>;
        document.addEventListener('DOMContentLoaded', function() {
            var state = { selectedOrderId: '', selectedOrderIds: [], lastSearch: '' };
            var noticeEl = document.getElementById('btc_notice');
            var resultsEl = document.getElementById('order_results');
            var modalEl = document.getElementById('btc_payment_modal');
            var smsModalEl = document.getElementById('btc_sms_modal');
            var summaryEl = document.getElementById('selected_order_info');
            var smsSummaryEl = document.getElementById('sms_order_info');
            var smsPhoneEl = document.getElementById('sms_customer_phone');
            var smsPaidTemplateEl = document.getElementById('sms_template_paid');
            var smsRecallTemplateEl = document.getElementById('sms_template_recall');
            var payerEl = document.getElementById('payer');
            var codNoteSection = document.getElementById('cod_note_section');
            var confirmBtn = document.getElementById('btn_confirm_payment');
            var searchBtn = document.getElementById('btn_search_order');
            var searchInput = document.getElementById('order_search');
            var previewModalEl = document.getElementById('btc_preview_modal');
            var previewConfirmBtn = document.getElementById('btn_preview_confirm');
            var pendingPayment = null;

            function escapeHtml(value) {
                var div = document.createElement('div');
                div.textContent = value == null ? '' : String(value);
                return div.innerHTML;
            }

            function showNotice(message, type) {
                noticeEl.textContent = message || '';
                noticeEl.className = 'btc-notice is-visible ' + (type === 'success' ? 'is-success' : 'is-error');
            }

            function clearNotice() {
                noticeEl.textContent = '';
                noticeEl.className = 'btc-notice';
            }

            function setButtonLoading(button, isLoading, loadingText, idleText) {
                if (!button) return;
                button.disabled = !!isLoading;
                button.textContent = isLoading ? loadingText : idleText;
            }

            function copyText(value) {
                if (!value) {
                    showNotice('Không có nội dung để copy.', 'error');
                    return;
                }

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(value).then(function() {
                        showNotice('Đã copy nội dung.', 'success');
                    }).catch(function() {
                        showNotice('Không thể copy tự động. Vui lòng thử lại.', 'error');
                    });
                    return;
                }

                var tempInput = document.createElement('textarea');
                tempInput.value = value;
                document.body.appendChild(tempInput);
                tempInput.select();

                try {
                    document.execCommand('copy');
                    showNotice('Đã copy nội dung.', 'success');
                } catch (error) {
                    showNotice('Không thể copy tự động. Vui lòng thử lại.', 'error');
                }

                document.body.removeChild(tempInput);
            }

            function toggleCodNote() {
                codNoteSection.style.display = (payerEl.value === 'shipper' || payerEl.value === 'self') ? 'block' : 'none';
                if (codNoteSection.style.display === 'none') {
                    document.getElementById('cod_note').value = '';
                }
            }

            function openModal(buttonEl) {
                state.selectedOrderId = buttonEl.getAttribute('data-order-id') || '';
                state.selectedOrderIds = state.selectedOrderId ? [state.selectedOrderId] : [];
                summaryEl.value = buttonEl.getAttribute('data-order-basic-info') || '';
                document.getElementById('amount_received').value = buttonEl.getAttribute('data-order-total-raw') || '';
                document.getElementById('paid_date').value = new Date().toISOString().split('T')[0];
                document.getElementById('bank_account').selectedIndex = 0;
                payerEl.value = 'customer';
                document.getElementById('cod_note').value = '';
                toggleCodNote();
                modalEl.hidden = false;
                document.body.classList.add('btc-modal-open');
            }

            function closeModal() {
                state.selectedOrderId = '';
                state.selectedOrderIds = [];
                modalEl.hidden = true;
                document.body.classList.remove('btc-modal-open');
            }

            function selectedOrderIds() {
                return Array.prototype.slice.call(resultsEl.querySelectorAll('.btc-row-select:checked')).map(function(input) { return input.value; }).filter(Boolean);
            }

            function updateBulkState() {
                var ids = selectedOrderIds();
                var bulkBtn = document.getElementById('btc_bulk_confirm');
                var countEl = document.getElementById('btc_bulk_count');
                var selectAll = document.getElementById('btc_select_all');
                var allBoxes = Array.prototype.slice.call(resultsEl.querySelectorAll('.btc-row-select'));

                if (bulkBtn) bulkBtn.disabled = ids.length === 0;
                if (countEl) countEl.textContent = ids.length ? ids.length + ' đơn đã chọn' : 'Chưa chọn đơn';
                if (selectAll) {
                    selectAll.checked = allBoxes.length > 0 && ids.length === allBoxes.length;
                    selectAll.indeterminate = ids.length > 0 && ids.length < allBoxes.length;
                }
            }

            function openBulkModal(buttonEl) {
                var ids = selectedOrderIds();
                if (!ids.length) {
                    showNotice('Vui lòng chọn ít nhất một đơn.', 'error');
                    return;
                }

                state.selectedOrderId = ids[0] || '';
                state.selectedOrderIds = ids;
                summaryEl.value = 'Xác nhận ' + ids.length + ' đơn: #' + ids.join(', #');
                document.getElementById('amount_received').value = '';
                document.getElementById('paid_date').value = new Date().toISOString().split('T')[0];
                document.getElementById('bank_account').selectedIndex = 0;
                payerEl.value = 'customer';
                document.getElementById('cod_note').value = '';
                toggleCodNote();
                modalEl.hidden = false;
                document.body.classList.add('btc-modal-open');
            }

            function openSmsModal(buttonEl) {
                var phone = buttonEl.getAttribute('data-sms-phone') || '';
                var paidTemplate = buttonEl.getAttribute('data-sms-paid') || '';
                var recallTemplate = buttonEl.getAttribute('data-sms-recall') || '';

                if (window.matchMedia('(max-width: 767px)').matches) {
                    if (!phone || !paidTemplate) {
                        showNotice('Không có đủ thông tin để gửi SMS.', 'error');
                        return;
                    }
                    window.location.href = 'sms:' + phone + '?body=' + encodeURIComponent(paidTemplate);
                    return;
                }

                smsSummaryEl.value = buttonEl.getAttribute('data-order-basic-info') || '';
                smsPhoneEl.value = phone;
                smsPaidTemplateEl.value = paidTemplate;
                smsRecallTemplateEl.value = recallTemplate;
                smsModalEl.hidden = false;
                document.body.classList.add('btc-modal-open');
            }

            function closeSmsModal() {
                smsModalEl.hidden = true;
                document.body.classList.remove('btc-modal-open');
            }

            function renderResults(html) {
                resultsEl.innerHTML = html || '';
                resultsEl.style.display = html ? 'block' : 'none';
                state.selectedOrderId = '';
                state.selectedOrderIds = [];
                updateBulkState();
            }

            function searchOrder(keepNotice) {
                var searchKey = searchInput.value.trim();
                if (!searchKey) {
                    showNotice('Vui lòng nhập mã đơn hàng hoặc số điện thoại!', 'error');
                    return;
                }

                if (!keepNotice) {
                    clearNotice();
                }

                state.lastSearch = searchKey;
                setButtonLoading(searchBtn, true, 'Đang tìm...', 'Tìm kiếm');

                jQuery.post(btcConfig.ajaxUrl, {
                    action: 'search_order_ajax',
                    search: searchKey,
                    nonce: btcConfig.searchNonce
                }, function(response) {
                    if (response && response.success && response.data) {
                        renderResults(response.data.html || '');
                        if (!keepNotice) {
                            showNotice(response.data.message || 'Đã tải kết quả tìm kiếm.', 'success');
                        }
                    } else {
                        renderResults('');
                        showNotice(response && response.data && response.data.message ? response.data.message : 'Không tìm thấy đơn hàng.', 'error');
                    }
                }).fail(function() {
                    renderResults('');
                    showNotice('Yêu cầu tìm kiếm thất bại. Vui lòng thử lại.', 'error');
                }).always(function() {
                    setButtonLoading(searchBtn, false, 'Đang tìm...', 'Tìm kiếm');
                });
            }

            function buildConfirmPreviewHtml(ids, bankAccount, paidDate, amountReceived, payer, codNote) {
                var payerLabels = {
                    customer: 'Khách hàng',
                    shipper: 'Shipper TT COD',
                    self: 'Nhân viên TT COD'
                };
                var amountText = amountReceived ? amountReceived : 'Để trống → hiểu là đã thanh toán 100% (lấy tổng đơn hiện tại)';
                var rows = [
                    ['Số đơn cập nhật', ids.length + ' đơn'],
                    ['Mã đơn', '#' + ids.join(', #')],
                    ['Tài khoản nhận', bankAccount],
                    ['Ngày nhận CK', paidDate],
                    ['Số tiền nhận', amountText],
                    ['Người thanh toán', payerLabels[payer] || payer]
                ];
                if (payer === 'shipper' || payer === 'self') {
                    rows.push(['Ghi chú COD', codNote || 'Không có']);
                }

                var html = '<p class="btc-preview__lead">Vui lòng kiểm tra thông tin sẽ được cập nhật:</p><dl class="btc-preview__list">';
                rows.forEach(function(row) {
                    html += '<div class="btc-preview__row"><dt>' + escapeHtml(row[0]) + '</dt><dd>' + escapeHtml(row[1]) + '</dd></div>';
                });
                html += '</dl><p class="btc-preview__note">Hệ thống sẽ lưu nhật ký xác nhận kèm người thực hiện và cập nhật trạng thái đơn theo quy tắc thanh toán.</p>';
                return html;
            }

            function confirmPayment() {
                var bankAccount = document.getElementById('bank_account').value;
                var paidDate = document.getElementById('paid_date').value;
                var amountReceived = document.getElementById('amount_received').value;
                var payer = payerEl.value;
                var codNote = document.getElementById('cod_note').value;

                var ids = state.selectedOrderIds && state.selectedOrderIds.length ? state.selectedOrderIds : (state.selectedOrderId ? [state.selectedOrderId] : []);
                if (!ids.length || !paidDate || !bankAccount) {
                    showNotice('Vui lòng nhập đầy đủ thông tin!', 'error');
                    return;
                }

                pendingPayment = {
                    ids: ids,
                    orderId: state.selectedOrderId,
                    bankAccount: bankAccount,
                    paidDate: paidDate,
                    amountReceived: amountReceived,
                    payer: payer,
                    codNote: codNote
                };

                document.getElementById('btc_preview_body').innerHTML = buildConfirmPreviewHtml(ids, bankAccount, paidDate, amountReceived, payer, codNote);
                previewModalEl.hidden = false;
                document.body.classList.add('btc-modal-open');
            }

            function closePreview() {
                previewModalEl.hidden = true;
                // Giữ form modal mở bên dưới để người dùng quay lại chỉnh nếu cần.
            }

            function runConfirmPayment() {
                if (!pendingPayment) {
                    return;
                }

                var p = pendingPayment;
                clearNotice();
                setButtonLoading(previewConfirmBtn, true, 'Đang xác nhận...', 'Xác nhận cập nhật');

                jQuery.post(btcConfig.ajaxUrl, {
                    action: 'confirm_order_payment',
                    order_id: p.orderId,
                    order_ids: p.ids.join(','),
                    bank_account: p.bankAccount,
                    paid_date: p.paidDate,
                    amount_received: p.amountReceived,
                    payer: p.payer,
                    cod_note: p.codNote,
                    nonce: btcConfig.confirmNonce
                }, function(response) {
                    if (response && response.success && response.data) {
                        closePreview();
                        closeModal();
                        showNotice(response.data.message || 'Đã cập nhật đơn hàng.', 'success');
                        if (state.lastSearch) {
                            searchOrder(true);
                        }
                    } else {
                        closePreview();
                        showNotice(response && response.data && response.data.message ? response.data.message : 'Không thể cập nhật đơn hàng.', 'error');
                    }
                }).fail(function() {
                    closePreview();
                    showNotice('Yêu cầu xác nhận thất bại. Vui lòng thử lại.', 'error');
                }).always(function() {
                    setButtonLoading(previewConfirmBtn, false, 'Đang xác nhận...', 'Xác nhận cập nhật');
                    pendingPayment = null;
                });
            }

            searchBtn.addEventListener('click', function() { searchOrder(false); });
            searchInput.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    searchOrder(false);
                }
            });
            document.getElementById('clear_results_btn').addEventListener('click', function() {
                searchInput.value = '';
                renderResults('');
                closeModal();
                clearNotice();
                state.lastSearch = '';
            });
            confirmBtn.addEventListener('click', confirmPayment);
            previewConfirmBtn.addEventListener('click', runConfirmPayment);
            payerEl.addEventListener('change', toggleCodNote);
            resultsEl.addEventListener('click', function(e) {
                var confirmButton = e.target.closest('[data-open-confirm-modal="1"]');
                var smsButton = e.target.closest('[data-open-sms-modal="1"]');
                var selectAll = e.target.closest('#btc_select_all');
                var rowSelect = e.target.closest('.btc-row-select');
                var bulkButton = e.target.closest('#btc_bulk_confirm');

                if (selectAll) {
                    Array.prototype.forEach.call(resultsEl.querySelectorAll('.btc-row-select'), function(input) { input.checked = selectAll.checked; });
                    updateBulkState();
                    return;
                }
                if (rowSelect) {
                    updateBulkState();
                    return;
                }
                if (bulkButton) {
                    openBulkModal(bulkButton);
                    return;
                }
                if (confirmButton) {
                    openModal(confirmButton);
                }
                if (smsButton) {
                    openSmsModal(smsButton);
                }
            });
            Array.prototype.forEach.call(document.querySelectorAll('[data-modal-close="1"]'), function(el) {
                el.addEventListener('click', closeModal);
            });
            Array.prototype.forEach.call(document.querySelectorAll('[data-sms-modal-close="1"]'), function(el) {
                el.addEventListener('click', closeSmsModal);
            });
            Array.prototype.forEach.call(document.querySelectorAll('[data-preview-close="1"]'), function(el) {
                el.addEventListener('click', closePreview);
            });
            Array.prototype.forEach.call(document.querySelectorAll('.btc-copy-field'), function(el) {
                el.addEventListener('click', function() {
                    this.focus();
                    this.select();
                    copyText(this.value);
                });
            });
            document.addEventListener('keydown', function(e) {
                if (e.key !== 'Escape') {
                    return;
                }
                if (!previewModalEl.hidden) {
                    closePreview();
                    return;
                }
                if (!modalEl.hidden) {
                    closeModal();
                }
                if (!smsModalEl.hidden) {
                    closeSmsModal();
                }
            });
        });
    </script>
<?php
}

add_action('wp_ajax_search_order_ajax', 'handle_search_order_ajax');

function parse_order_search_tokens($raw_search)
{
    if (!is_string($raw_search) || $raw_search === '') {
        return [];
    }

    $parts = preg_split('/[\s,]+/', $raw_search, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts)) {
        return [];
    }

    return array_values(array_unique(array_map('trim', $parts)));
}

function normalize_order_search_code($token)
{
    $code = strtoupper(trim((string) $token));
    $code = str_replace('#', '', $code);

    if (strpos($code, 'P0') === 0 || strpos($code, 'P1') === 0) {
        $code = substr($code, 2);
    }

    return preg_replace('/\D+/', '', $code);
}

function resolve_order_from_search_code($token)
{
    $normalized = normalize_order_search_code($token);
    if ($normalized === '') {
        return null;
    }

    $attempts = [$normalized];
    if (strlen($normalized) > 2) {
        $attempts[] = substr($normalized, 0, -2);
    }

    foreach ($attempts as $candidate) {
        if ($candidate === '' || !is_numeric($candidate)) continue;

        $order = wc_get_order((int) $candidate);
        if ($order) return $order;
    }

    return null;
}

function handle_search_order_ajax()
{
    check_ajax_referer('search_order_ajax_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => 'Bạn không có quyền thực hiện thao tác này.'], 403);
    }

    $search = sanitize_text_field($_POST['search'] ?? '');
    if (empty($search)) {
        wp_send_json_error(['message' => 'Vui lòng nhập mã đơn hàng.'], 400);
    }

    $tokens = parse_order_search_tokens($search);
    if (empty($tokens)) {
        wp_send_json_error(['message' => 'Không tìm thấy đơn hàng.'], 404);
    }

    $orders = [];
    $seen_order_ids = [];

    foreach ($tokens as $token) {
        $order = resolve_order_from_search_code($token);
        if (!$order) continue;

        $order_id = $order->get_id();
        if (isset($seen_order_ids[$order_id])) continue;

        $seen_order_ids[$order_id] = true;
        $orders[] = $order;
    }

    if (empty($orders)) {
        wp_send_json_error(['message' => 'Không tìm thấy đơn hàng.'], 404);
    }

    ob_start();
    render_order_search_result($orders);
    $html = ob_get_clean();

    wp_send_json_success([
        'html' => $html,
        'message' => sprintf('Đã tìm thấy %d đơn hàng.', count($orders)),
    ]);
}

function render_order_search_result($orders)
{
    $result_total = 0.0;
    foreach ($orders as $order) {
        if ($order instanceof WC_Order) {
            $result_total += (float) $order->get_total();
        }
    }

    echo '<div><h3>Đơn hàng tìm được</h3><p>Chọn đúng đơn hàng rồi bấm "Xác nhận thanh toán" hoặc "Gửi SMS" để thao tác.</p></div>';
    echo '<div class="btc-result-summary"><span>Số đơn: <strong>' . esc_html((string) count($orders)) . '</strong></span><span>Tổng số tiền: <strong>' . wp_kses_post(wc_price($result_total)) . '</strong></span></div>';
    echo '<div class="btc-bulk-actions"><button type="button" id="btc_bulk_confirm" class="button--small button--green" disabled>Xác nhận đã chọn</button><span id="btc_bulk_count" class="btc-table__muted">Chưa chọn đơn</span></div>';
    echo '<div class="btc-table-wrap"><table class="btc-table"><thead><tr>';
    echo '<th class="btc-select-cell"><input type="checkbox" id="btc_select_all" aria-label="Chọn tất cả đơn"></th><th>Mã đơn</th><th>Khách hàng</th><th>Đơn hàng</th><th>Trạng thái</th><th>Sản phẩm</th><th>Thao tác</th>';
    echo '</tr></thead><tbody>';
    foreach ($orders as $order) render_single_order_info($order);
    echo '</tbody></table></div>';
}

function render_single_order_info($order)
{
    $order_id = $order->get_id();
    $billing_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    $order_total = wc_price($order->get_total());
    $order_date = wc_format_datetime($order->get_date_created());
    $payment_method = $order->get_payment_method_title();
    $billing_phone = $order->get_billing_phone();
    $order_status = wc_get_order_status_name($order->get_status());
    $handling_status = get_post_meta($order_id, 'order_handling_status', true) ?: '';
    $paid_date = $order->get_meta('order_paid_date');
    $bank_account = $order->get_meta('order_bank_account_received');
    $new_order_id = function_exists('change_order_number') ? change_order_number($order_id) : $order_id;
    $sms_paid = "The An da nhan duoc thanh toan don $new_order_id. Don hang se som duoc giao toi ban. Cam on ban da tin mua An (Tin nhan tu dong)";
    $sms_recall = "The An xin phep thu hoi tin nhan loi. Rat xin loi vi da lam phien ban (Tin nhan tu dong)";
    $basic_info = sprintf(
        'Đơn #%d | Khách: %s | SĐT: %s | Tổng: %s | Trạng thái: %s',
        (int) $order_id,
        trim($billing_name),
        trim($billing_phone),
        wp_strip_all_tags($order_total),
        trim($order_status)
    );

    echo '<tr>';
    echo '<td class="btc-select-cell" data-label="Chọn"><input type="checkbox" class="btc-row-select" value="' . intval($order_id) . '" aria-label="Chọn đơn #' . intval($order_id) . '"></td>';
    echo '<td data-label="Mã đơn"><strong>#' . intval($order_id) . '</strong><br><a href="' . esc_url(thean_order_edit_url((int) $order_id)) . '" target="_blank">✏️ Chỉnh sửa đơn hàng</a></td>';
    echo '<td data-label="Khách hàng">' . esc_html($billing_name) . '<span class="btc-table__muted">' . esc_html($billing_phone) . '</span></td>';
    echo '<td data-label="Đơn hàng"><strong>' . $order_total . '</strong><span class="btc-table__muted">' . esc_html($order_date) . '</span><span class="btc-table__muted">' . esc_html($payment_method) . '</span>';
    if ($paid_date || $bank_account) {
        echo '<small class="btc-table__muted">';
        if ($paid_date) {
            echo 'Ngày nhận: ' . esc_html($paid_date);
        }
        if ($paid_date && $bank_account) {
            echo ' | ';
        }
        if ($bank_account) {
            echo 'TK nhận: ' . esc_html($bank_account);
        }
        echo '</small>';
    }
    $payment_audit = btc_get_payment_confirmation_audit($order);
    if (!empty($payment_audit)) {
        $audit_name = $payment_audit['confirmed_name'] ?? ('User #' . ($payment_audit['confirmed_by'] ?? ''));
        $audit_time = $payment_audit['confirmed_at'] ?? '';
        echo '<small class="btc-table__muted">Xác nhận bởi: ' . esc_html(trim($audit_name . ($audit_time ? ' | ' . $audit_time : ''))) . '</small>';
    }
    echo '</td>';
    echo '<td data-label="Trạng thái">' . esc_html($order_status) . '<span class="btc-table__muted">' . esc_html(is_array($handling_status) ? implode(', ', $handling_status) : $handling_status) . '</span></td>';
    echo '<td data-label="Sản phẩm"><ul>';
    foreach ($order->get_items() as $item) {
        echo '<li>' . esc_html($item->get_name()) . ' x ' . intval($item->get_quantity()) . '</li>';
    }
    echo '</ul></td>';
    echo '<td data-label="Thao tác"><div class="btc-table__actions">';
    echo '<button type="button" class="button--small button--green" data-open-confirm-modal="1" data-order-id="' . intval($order_id) . '" data-order-total-raw="' . esc_attr(wc_format_decimal($order->get_total(), 0)) . '" data-order-basic-info="' . esc_attr($basic_info) . '">Xác nhận TT</button>';
    echo '<button type="button" class="button--small button--white" data-open-sms-modal="1" data-order-basic-info="' . esc_attr($basic_info) . '" data-sms-phone="' . esc_attr($billing_phone) . '" data-sms-paid="' . esc_attr($sms_paid) . '" data-sms-recall="' . esc_attr($sms_recall) . '">Gửi SMS</button>';
    echo '</div></td>';
    echo '</tr>';
}

function render_sms_buttons($order)
{
    $phone = $order->get_billing_phone();
    $order_id = $order->get_id();
    $new_order_id = function_exists('change_order_number') ? change_order_number($order_id) : $order_id;

    $sms_templates = [
        'Đã nhận CK' => "The An da nhan duoc thanh toan don $new_order_id. Don hang se som duoc giao toi ban. Cam on ban da tin mua An (Tin nhan tu dong)",
        'Thu hồi SMS' => "The An xin phep thu hoi tin nhan loi. Rat xin loi vi da lam phien ban (Tin nhan tu dong)"
    ];

    echo '<h3>Gửi SMS</h3>';
    if (wp_is_mobile()) {
        echo '<div class="info-box" style="padding-left: 20px;"><div class="info-box__button-group">';
        foreach ($sms_templates as $type => $content) {
            $class = ($type === 'Đã nhận CK') ? 'info-box__btn--yellow button--green' : 'info-box__btn--black button--white';
            echo '<a style="margin-bottom: 20px;" class="info-box__btn ' . $class . '" href="sms:' . esc_attr($phone) . '?body=' . rawurlencode($content) . '">' . ucfirst($type) . '</a> ';
        }
        echo '</div></div>';
    } else {
        echo '<div style="margin-bottom: 20px;"><strong>BƯỚC 1: Copy SĐT</strong><br>' . esc_html($phone) . '</div>';
        echo '<p><strong>BƯỚC 2: Gửi qua Google Messages</strong></p>';
        echo '<div style="padding-left: 20px;"><a class="button--black" href="https://messages.google.com/web/conversations/new" target="_blank">Mở Google Messages</a></div>';
        echo '<div class="info-box"><p><strong>BƯỚC 3: Copy nội dung SMS</strong></p><p style="padding-left: 20px;">';
        foreach ($sms_templates as $type => $content) {
            echo '<span><b>' . ucfirst($type) . ':</b> <textarea readonly rows="1" style="width:100%;">' . esc_html($content) . '</textarea></span><br>';
        }
        echo '</p></div>';
    }
}

add_action('wp_ajax_confirm_order_payment', 'handle_confirm_order_payment');
function handle_confirm_order_payment()
{
    check_ajax_referer('confirm_order_payment_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => 'Bạn không có quyền thực hiện thao tác này.'], 403);
    }

    $order_ids = btc_parse_order_ids($_POST['order_ids'] ?? ($_POST['order_id'] ?? ''));
    $bank_account = sanitize_text_field($_POST['bank_account']);
    $paid_date = sanitize_text_field($_POST['paid_date']);
    $amount_received = floatval($_POST['amount_received']);
    $payer = sanitize_text_field($_POST['payer']);
    $cod_note = sanitize_textarea_field($_POST['cod_note']);

    if (empty($order_ids)) {
        wp_send_json_error(['message' => 'Chưa chọn đơn hàng.'], 400);
    }

    btc_eim_payment_gate($order_ids, (string) $payer, (string) $bank_account, (string) $paid_date, (float) $amount_received, (string) $cod_note);

    // Không còn "bỏ trống số tiền = thu đủ" / "1 số tiền cho cả lô".
    if ($amount_received <= 0) {
        wp_send_json_error(['message' => 'Nhập số tiền thực nhận.'], 400);
    }
    if (count($order_ids) > 1) {
        wp_send_json_error(['message' => 'Mỗi đơn có số tiền riêng — xác nhận từng đơn một.'], 400);
    }

    $confirmed = 0;
    $last_order = null;
    $updated_orders = [];
    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            continue;
        }

        process_order_payment($order, $bank_account, $paid_date, $amount_received, $payer, $cod_note);
        $last_order = wc_get_order($order_id) ?: $order;
        $updated_orders[] = [
            'order_id'     => $last_order->get_id(),
            'status'       => $last_order->get_status(),
            'status_label' => wc_get_order_status_name($last_order->get_status()),
        ];
        $confirmed++;
    }

    if ($confirmed === 0 || !$last_order) {
        wp_send_json_error(['message' => 'Không có đơn hợp lệ để xác nhận.'], 404);
    }

    wp_send_json_success([
        'message' => sprintf('Đã cập nhật %d đơn hàng. Bank: %s | Date: %s', $confirmed, esc_html($last_order->get_meta('order_bank_account_received')), esc_html($last_order->get_meta('order_paid_date'))),
        'orders'  => $updated_orders,
    ]);
}

/**
 * URL công cụ "Xác nhận thanh toán" của plugin eim ở hub, mã đơn điền sẵn
 * (?pc_site=&pc_ref=). Đơn khách CK chỉ xác nhận ở hub — nơi có danh sách giao
 * dịch Sepay để gắn (mỗi giao dịch dùng một lần).
 */
function btc_eim_hub_payment_url(array $order_ids): string
{
    if (function_exists('eim_app_base')) {
        $base = home_url('/' . eim_app_base() . '/'); // site này chính là hub
    } else {
        $base = defined('IVAR_EIM_HUB_URL') ? (string) IVAR_EIM_HUB_URL : 'https://ivarvietnam.com/hoadon/';
    }
    $base = (string) apply_filters('child_theme_eim_hub_payment_url', $base);
    return add_query_arg([
        'pc_site' => function_exists('eim_site_code') ? eim_site_code() : '',
        'pc_ref'  => implode(',', array_map('intval', $order_ids)),
    ], $base);
}

/**
 * Một cửa ghi: khi plugin eim bật, mọi xác nhận từ các form của theme đi qua
 * engine eim (bắt buộc số tiền, nhật ký chỉ ghi thêm, gắn giao dịch ngân hàng).
 *  - Khách CK → không xác nhận ở đây, trả `eim_url` để mở công cụ ở hub.
 *  - Shipper / nhân viên nộp COD → từng đơn một, số tiền bắt buộc.
 * Plugin eim chưa bật → trả về, chạy luồng cũ (cũng đã bắt buộc số tiền).
 */
function btc_eim_payment_gate(array $order_ids, string $payer, string $bank_account, string $paid_date, float $amount, string $note, ?callable $order_ok = null): void
{
    if (!function_exists('eim_payment_confirm_one')) {
        return;
    }
    $url = btc_eim_hub_payment_url($order_ids);
    // Chỉ shipper/nhân viên nộp COD được xác nhận ở đây; mọi giá trị khác (kể cả rỗng) = khách CK.
    if (!in_array($payer, ['shipper', 'self'], true)) {
        wp_send_json_error([
            'message' => 'Đơn khách chuyển khoản xác nhận ở công cụ Xác nhận thanh toán (hub) để gắn giao dịch ngân hàng. Mở: ' . $url,
            'eim_url' => $url,
        ], 409);
    }
    if (count($order_ids) > 1) {
        wp_send_json_error([
            'message' => 'Mỗi đơn COD có số tiền riêng — xác nhận từng đơn, hoặc dùng công cụ Xác nhận thanh toán (hub): ' . $url,
            'eim_url' => $url,
        ], 400);
    }
    if ($amount <= 0) {
        wp_send_json_error(['message' => 'Nhập số tiền thực nhận.'], 400);
    }
    $order = wc_get_order((int) $order_ids[0]);
    if (!$order) {
        wp_send_json_error(['message' => 'Không tìm thấy đơn hàng.'], 404);
    }
    if ($order_ok && ($why = $order_ok($order)) !== '') {
        wp_send_json_error(['message' => $why], 403);
    }
    $res = eim_payment_confirm_one('', $order->get_id(), [
        'payer'           => $payer,
        'bank_account'    => $bank_account,
        'paid_date'       => $paid_date,
        'amount_received' => $amount,
        'note'            => $note,
    ]);
    if (is_wp_error($res)) {
        wp_send_json_error(['message' => $res->get_error_message()], 422);
    }
    wp_send_json_success([
        'message' => '✓ Đã xác nhận thanh toán. ' . implode(' · ', (array) ($res['messages'] ?? [])),
        'orders'  => [[
            'order_id'     => $order->get_id(),
            'status'       => (string) ($res['status'] ?? ''),
            'status_label' => (string) ($res['status_label'] ?? ''),
        ]],
    ]);
}

function btc_parse_order_ids($raw): array
{
    if (is_array($raw)) {
        $parts = $raw;
    } else {
        $parts = preg_split('/[\s,]+/', (string) wp_unslash($raw), -1, PREG_SPLIT_NO_EMPTY);
    }

    $ids = array_map('absint', is_array($parts) ? $parts : []);
    $ids = array_filter($ids);
    return array_values(array_unique($ids));
}

function process_order_payment($order, $bank_account, $paid_date, $amount_received, $payer, $cod_note)
{
    $order_id = $order->get_id();
    $order_total = $order->get_total();
    // Không nhập số tiền → hiểu là đã thanh toán 100%, lấy tổng đơn tại thời điểm xác nhận.
    if ($amount_received <= 0) {
        $amount_received = (float) $order_total;
    }
    $original_method = $order->get_payment_method();
    $current_status = $order->get_status();
    $is_full_payment = !($amount_received > 0 && $amount_received < $order_total);
    $confirmation_type = 'bank_transfer';

    if ($payer === 'shipper') {
        $confirmation_type = 'cod_shipper';
    } elseif ($payer === 'self') {
        $confirmation_type = 'cod_staff';
    }

    if (in_array($payer, ['shipper', 'self'])) {
        if (!empty($cod_note)) {
            $order->add_order_note("💰 {$payer} đã thanh toán tiền COD: {$cod_note}");
        }
        // Đơn COD đang Giao nhanh hoặc Đã giao → Hoàn thành khi xác nhận thanh toán.
        if ($original_method === 'cod' && $is_full_payment && in_array($current_status, ['local-shipping', 'delivered'], true)) {
            $order->add_order_note("💰 Đơn COD ({$current_status}) đã thanh toán đủ, đơn hàng được đánh dấu là Hoàn thành.");
            $order->update_status('completed');
        } elseif ($payer === 'self' && $is_full_payment) {
            $order->add_order_note("💰 Nhân viên đã thanh toán COD, đơn hàng được đánh dấu là Hoàn thành.");
            $order->update_status('completed');
        }
    } elseif ($payer === 'customer') {
        if ($original_method === 'cod') {
            $order->set_payment_method('bacs');
            $order->set_payment_method_title('Chuyển khoản ngân hàng');
            $order->add_order_note("🔄 Phương thức thanh toán đã được đổi từ COD sang Chuyển khoản ngân hàng.");
        }

        if (!empty($paid_date)) thean_order_meta_set((int) $order_id, 'order_paid_date', $paid_date);
        if (!empty($bank_account)) thean_order_meta_set((int) $order_id, 'order_bank_account_received', $bank_account);

        if ($current_status === 'completed') {
            $order->add_order_note("✅ Đã xác nhận thanh toán. Đơn đã Hoàn thành nên giữ nguyên trạng thái hiện tại.");
        } elseif ($original_method === 'bacs' && in_array($current_status, ['shipping', 'local-shipping'], true)) {
            // Đơn BACS đang giao hàng / giao nhanh → chỉ ghi nhận thanh toán, giữ nguyên trạng thái.
            $order->add_order_note("✅ Đã xác nhận thanh toán. Đơn đang giao nên giữ nguyên trạng thái hiện tại.");
        } elseif ($amount_received > 0 && $amount_received < $order_total) {
            $order->update_status('partial-paid', "⚠️ Đã nhận {$amount_received} đ (Thanh toán một phần)");
        } else {
            $order->update_status('paid', "✅ Đã nhận đủ tiền, đơn hàng được đánh dấu là Đã CK.");
            if (function_exists('wc_reduce_stock_levels')) wc_reduce_stock_levels($order_id);
        }
    }

    btc_record_payment_confirmation_audit($order, $confirmation_type, (float) $amount_received, $payer, $bank_account, $paid_date, $cod_note);
    $order->save();
}

function btc_get_payment_confirmation_audit($order)
{
    if (!$order instanceof WC_Order) {
        return [];
    }

    $raw = $order->get_meta('_order_payment_confirmation_audit');
    if (!is_string($raw) || $raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function btc_record_payment_confirmation_audit($order, $type, $amount, $payer, $bank_account, $paid_date, $note)
{
    if (!$order instanceof WC_Order) {
        return;
    }

    $user = wp_get_current_user();
    $display_name = $user && $user->ID ? ($user->display_name ?: $user->user_login) : 'Unknown user';
    $confirmed_at = current_time('mysql');
    $audit = [
        'type' => (string) $type,
        'confirmed_by' => $user ? (int) $user->ID : 0,
        'confirmed_name' => $display_name,
        'confirmed_at' => $confirmed_at,
        'amount' => (float) $amount,
        'payer' => (string) $payer,
        'bank_account' => (string) $bank_account,
        'paid_date' => (string) $paid_date,
        'note' => (string) $note,
    ];

    // Qua thean_order_meta_set: update_post_meta bỏ dấu "\\" → JSON có dấu ngoặc kép bị hỏng.
    thean_order_meta_set($order->get_id(), '_order_payment_confirmation_audit', wp_json_encode($audit, JSON_UNESCAPED_UNICODE));
    $note_parts = [
        sprintf('Thanh toán đã được xác nhận bởi %s lúc %s.', $display_name, $confirmed_at),
        'Loại: ' . $type,
        'Số tiền: ' . wp_strip_all_tags(wc_price((float) $amount)),
    ];
    if ((string) $note !== '') {
        $note_parts[] = 'Ghi chú: ' . $note;
    }
    $order->add_order_note(implode(' | ', $note_parts));
}
