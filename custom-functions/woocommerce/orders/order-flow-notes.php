<?php
if (!defined('ABSPATH')) exit;

/**
 * Ghi chú khi thao tác trên đơn + sự cố giao hàng. Nạp từ order-ops-step.php (mọi request — bước board cần đọc cờ sự cố).
 *
 * 1. Mẫu ghi chú gợi ý (bấm để chèn) cho popup thao tác luồng đơn (assets/order-flow-popup.js): option
 *    `thean_flow_note_templates` = [kind => string[]], sửa ở Cài đặt ERP → Xử lý đơn → "Mẫu ghi chú thao tác".
 *    Mỗi mẫu 1 dòng, dạng "Tiêu đề :: Nội dung" (chip hiện tiêu đề, bấm chèn nội dung) hoặc chỉ "Nội dung" (chip hiện đoạn đầu).
 *    Option chưa có → mẫu mặc định; đã lưu (kể cả để trống 1 loại) → dùng đúng giá trị đã lưu.
 * 2. Sự cố giao hàng: cờ `_thean_delivery_issue` = '1' (+ _note / _at / _by). Đơn đang ở bước Chờ giao VC / Đang giao mà có cờ
 *    → bước 'issue' (tab "Sự cố", nhóm "Sự cố giao hàng", thean_ops_step_compute). Gắn cờ BẮT BUỘC ghi chú; gỡ cờ khi xử lý xong
 *    (ghi chú không bắt buộc) hoặc tự gỡ khi đơn chuyển Đã giao / Hoàn thành / Hủy / Thất bại / Hoàn tiền.
 * 3. Tạo ghi chú đơn (nội bộ / gửi khách email / gửi khách SMS) từ ô tìm đơn, board ở danh sách đơn và /quan-ly-don (nút 📝 Ghi chú).
 *    SMS: chỉ tới SĐT người đặt, qua Messaging Hub (mkh_send_manual) → cổng SMS Ops Notify; theme không giữ hàng đợi tin.
 *    Luật: plans/messaging-architecture.md + plans/order-sms-notify.md (repo ivarvietnam).
 * AJAX: task `delivery_issue` + `add_note` + `sms_preview` của thean_order_workspace (order-workspace.php).
 */

const THEAN_DELIVERY_ISSUE_META = '_thean_delivery_issue';
const THEAN_FLOW_NOTE_MAX_LEN = 500; // ký tự / mẫu (mẫu gửi khách qua email có thể dài)

/** Loại thao tác có ô ghi chú (khóa = kind của order-flow-popup.js) => nhãn ở trang cài đặt. */
function thean_flow_note_kinds(): array
{
    return [
        'note'          => '📝 Tạo ghi chú đơn',
        'note_sms'      => '📱 Tin SMS gửi khách (viết không dấu)',
        'issue'         => '⚠️ Báo sự cố giao hàng',
        'issue_resolve' => '✅ Xử lý xong sự cố giao hàng',
        'hold'          => '⏸️ Tạm giữ đơn',
        'resume'        => '▶️ Tiếp tục xử lý',
        'cancel'        => '✖️ Hủy đơn',
        'preorder'      => '📅 Chuyển sang đặt trước',
        'confirm'       => '📞 Xác nhận giao đơn đặt trước',
        'skipproof'     => '⏭️ Bỏ qua thiếu ảnh xuất kho',
    ];
}

/** Mẫu gửi khách (email) khi The An hủy / ngừng giao vận đơn. Dạng "Tiêu đề :: Nội dung" (xem thean_flow_note_template_split). */
const THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT = 'Hủy vận đơn, phí hoàn tính đơn sau :: The An đã hủy đơn ngừng giao hàng với vận đơn của bạn. LƯU Ý: Với các đơn hàng phát sinh hoàn hủy không do lỗi của The An và đơn vị vận chuyển, phí giao hàng, hoàn hàng phát sinh sẽ tính thành khoản phải trả của khách hàng cho đơn tiếp theo.';

/** Mẫu email xác nhận đã tiếp nhận đơn đặt trước, chưa sẵn sàng xử lý. */
const THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED = 'Xác nhận đơn đặt trước :: The An đã xác nhận đơn đặt trước sản phẩm sắp về thêm của bạn. Kho vận hành sẽ chủ động thông tin đến bạn khi hàng sẵn sàng để xử lý đơn.';

/**
 * Mẫu mặc định thêm sau khi site đã lưu option: rev => [kind => string[]].
 * Option đã lưu thì không đọc mặc định nữa, nên mẫu mới được chèn MỘT LẦN vào option (rev lưu ở
 * `thean_flow_note_templates_rev`). Sau đó người dùng xóa ở trang cài đặt thì mẫu không quay lại.
 */
function thean_flow_note_templates_additions(): array
{
    return [
        1 => ['note' => [THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT]],
        2 => ['note' => [THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT]], // thêm tiêu đề cho mẫu rev 1 (thay tại chỗ theo nội dung)
        3 => ['note' => [THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED]],
    ];
}

/** Chèn mẫu của các rev chưa áp vào giá trị đã lưu. Hàm thuần: trả [giá trị mới, rev mới]. */
function thean_flow_note_templates_apply_additions(array $saved, int $rev): array
{
    $additions = thean_flow_note_templates_additions();
    foreach ($additions as $r => $by_kind) {
        if ($r <= $rev) {
            continue;
        }
        foreach ($by_kind as $kind => $list) {
            $cur = array_values(array_key_exists($kind, $saved) ? (array) $saved[$kind] : (thean_flow_note_templates_defaults()[$kind] ?? []));
            foreach ($list as $line) {
                // Cùng nội dung (kể cả bản chưa có tiêu đề) → thay tại chỗ, không thêm bản trùng.
                $body = thean_flow_note_template_split($line)['text'];
                $at   = null;
                foreach ($cur as $i => $old) {
                    if (thean_flow_note_template_split((string) $old)['text'] === $body) {
                        $at = $i;
                        break;
                    }
                }
                if ($at === null) {
                    $cur[] = $line;
                } else {
                    $cur[$at] = $line;
                }
            }
            $saved[$kind] = array_slice(array_values($cur), 0, 20);
        }
    }
    return [$saved, max($rev, ...array_keys($additions))];
}

function thean_flow_note_templates_defaults(): array
{
    return [
        'note'          => ['Đã gọi khách, chờ phản hồi.', 'Đã nhắn Zalo cho khách.', 'Cần theo dõi lại trong ca sau.', 'Khách yêu cầu giao giờ hành chính.', THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT, THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED],
        'note_sms'      => ['Shop da goi ban nhung chua lien lac duoc, vui long goi lai giup shop.', 'Don hang cua ban da duoc giao cho don vi van chuyen.', 'Shop can xac nhan lai dia chi giao hang, vui long goi lai giup shop.'],
        'issue'         => ['Không liên lạc được khách.', 'Khách hẹn giao lại.', 'Sai / thiếu địa chỉ giao.', 'Khách từ chối nhận hàng.', 'Hàng hư hỏng / móp khi giao.', 'ĐVVC giao chậm / thất lạc hàng.'],
        'issue_resolve' => ['Đã liên lạc được khách, giao lại.', 'Đã cập nhật địa chỉ, giao lại.', 'Khách đã nhận hàng.', 'Chuyển sang hoàn hàng.'],
        'hold'          => ['Khách đổi sản phẩm.', 'Sai địa chỉ, chờ khách xác nhận.', 'Chờ hàng về.'],
        'resume'        => ['Khách đã xác nhận.', 'Hàng đã về.'],
        'cancel'        => ['Khách hủy đơn.', 'Trùng đơn.', 'Không liên lạc được khách.', 'Hết hàng.'],
        'preorder'      => ['Chờ hàng về.', 'Khách hẹn giao sau.'],
        'confirm'       => ['Đã gọi, khách nghe máy.', 'Đã nhắn Zalo, chờ khách trả lời.'],
        'skipproof'     => ['Đơn giao thẳng từ NCC.', 'Ảnh lưu ở nơi khác.'],
    ];
}

/**
 * Một dòng mẫu → ['label' => chữ trên chip, 'text' => nội dung chèn vào ô ghi chú]. Hàm thuần.
 * "Tiêu đề :: Nội dung" → label = tiêu đề; không có "::" (hoặc một bên trống) → label = đoạn đầu nội dung (≤ 40 ký tự + "…").
 */
function thean_flow_note_template_split(string $line): array
{
    $line  = trim($line);
    $parts = explode('::', $line, 2);
    $label = count($parts) === 2 ? trim($parts[0]) : '';
    $text  = count($parts) === 2 ? trim($parts[1]) : $line;
    if ($text === '') {
        [$label, $text] = ['', $label !== '' ? $label : $line];
    }
    if ($label === '') {
        $len   = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        $label = $len > 40 ? rtrim(function_exists('mb_substr') ? mb_substr($text, 0, 40) : substr($text, 0, 40)) . '…' : $text;
    }
    return ['label' => $label, 'text' => $text];
}

/** Mẫu cho popup (theanFlowCfg.templates): [kind => [['label', 'text'], …]]. */
function thean_flow_note_templates_for_popup(): array
{
    return array_map(static function (array $list): array {
        return array_map('thean_flow_note_template_split', $list);
    }, thean_flow_note_templates());
}

/** Tách mẫu: 1 mẫu / dòng, bỏ trùng + dòng trống, ≤ 20 mẫu, ≤ THEAN_FLOW_NOTE_MAX_LEN ký tự. Hàm thuần. */
function thean_flow_note_parse_lines(string $raw): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
        $line = trim(preg_replace('/\s+/u', ' ', $line));
        if ($line !== '') {
            $out[] = function_exists('mb_substr') ? mb_substr($line, 0, THEAN_FLOW_NOTE_MAX_LEN) : substr($line, 0, THEAN_FLOW_NOTE_MAX_LEN);
        }
    }
    return array_slice(array_values(array_unique($out)), 0, 20);
}

/** @return array<string, string[]> mẫu theo kind (mọi kind của thean_flow_note_kinds đều có khóa). */
function thean_flow_note_templates(): array
{
    $saved    = get_option('thean_flow_note_templates', null);
    $defaults = thean_flow_note_templates_defaults();
    if (is_array($saved)) {
        $rev = (int) get_option('thean_flow_note_templates_rev', 0);
        [$merged, $new_rev] = thean_flow_note_templates_apply_additions($saved, $rev);
        if ($new_rev !== $rev) {
            update_option('thean_flow_note_templates', $merged, false);
            update_option('thean_flow_note_templates_rev', $new_rev, false);
            $saved = $merged;
        }
    }
    $out      = [];
    foreach (array_keys(thean_flow_note_kinds()) as $kind) {
        $list = is_array($saved) && array_key_exists($kind, $saved) ? (array) $saved[$kind] : ($defaults[$kind] ?? []);
        $out[$kind] = array_values(array_filter(array_map('strval', $list), 'strlen'));
    }
    return $out;
}

/** Mục "Mẫu ghi chú thao tác" ở Cài đặt ERP → Xử lý đơn (gọi từ thean_order_ops_settings_section). */
function thean_flow_note_templates_settings_section(): void
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $saved = false;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['thean_flow_notes_nonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['thean_flow_notes_nonce'])), 'thean_flow_notes_save')) {
        $raw = isset($_POST['thean_flow_note_templates']) && is_array($_POST['thean_flow_note_templates']) ? wp_unslash($_POST['thean_flow_note_templates']) : [];
        $value = [];
        foreach (array_keys(thean_flow_note_kinds()) as $kind) {
            $value[$kind] = thean_flow_note_parse_lines(sanitize_textarea_field((string) ($raw[$kind] ?? '')));
        }
        if (!empty($_POST['thean_flow_notes_reset'])) {
            delete_option('thean_flow_note_templates');
        } else {
            update_option('thean_flow_note_templates', $value, false);
        }
        update_option('thean_flow_note_templates_rev', max(array_keys(thean_flow_note_templates_additions())), false);
        $saved = true;
    }
    $templates = thean_flow_note_templates();
    ?>
    <?php if ($saved) : ?><div class="notice notice-success is-dismissible"><p>✅ Đã lưu mẫu ghi chú thao tác.</p></div><?php endif; ?>
    <form method="post">
        <?php wp_nonce_field('thean_flow_notes_save', 'thean_flow_notes_nonce'); ?>
        <h2>Mẫu ghi chú thao tác</h2>
        <p class="description">Nội dung gợi ý hiện dưới ô ghi chú của popup thao tác đơn (ô tìm đơn, board, /quan-ly-don, trang sửa đơn) — bấm để chèn,
            sửa thêm được trước khi lưu. <strong>Mỗi dòng 1 mẫu</strong> (tối đa 20), dạng <code>Tiêu đề :: Nội dung</code> — chip chỉ hiện tiêu đề, bấm chèn nội dung;
            không có <code>::</code> thì chip hiện đoạn đầu nội dung. Để trống = không gợi ý cho thao tác đó.</p>
        <table class="form-table" role="presentation"><tbody>
            <?php foreach (thean_flow_note_kinds() as $kind => $label) : ?>
                <tr>
                    <th scope="row"><label for="thean-flow-note-<?php echo esc_attr($kind); ?>"><?php echo esc_html($label); ?></label></th>
                    <td><textarea class="large-text" rows="4" style="max-width:600px" id="thean-flow-note-<?php echo esc_attr($kind); ?>" name="thean_flow_note_templates[<?php echo esc_attr($kind); ?>]"><?php echo esc_textarea(implode("\n", $templates[$kind] ?? [])); ?></textarea></td>
                </tr>
            <?php endforeach; ?>
        </tbody></table>
        <p><label><input type="checkbox" name="thean_flow_notes_reset" value="1"> Khôi phục mẫu mặc định (bỏ qua nội dung đang sửa)</label></p>
        <?php submit_button('Lưu mẫu ghi chú'); ?>
    </form>
    <?php
}

/* ---------- Sự cố giao hàng ---------- */

/** ['on' => bool, 'note' => string, 'at' => int, 'by' => string] */
function thean_delivery_issue(WC_Order $order): array
{
    $by = (int) $order->get_meta(THEAN_DELIVERY_ISSUE_META . '_by');
    $user = $by ? get_userdata($by) : null;
    return [
        'on'   => (string) $order->get_meta(THEAN_DELIVERY_ISSUE_META) === '1',
        'note' => (string) $order->get_meta(THEAN_DELIVERY_ISSUE_META . '_note'),
        'at'   => (int) $order->get_meta(THEAN_DELIVERY_ISSUE_META . '_at'),
        'by'   => $user ? $user->display_name : '',
    ];
}

/** Bước board được tách sang "Sự cố giao hàng" khi có cờ (luồng giao hàng). */
function thean_delivery_issue_steps(): array
{
    return ['delivery', 'shipping'];
}

/** Trạng thái tự gỡ cờ sự cố (giao xong / đóng đơn). */
function thean_delivery_issue_clear_statuses(): array
{
    return ['delivered', 'completed', 'cancelled', 'failed', 'refunded'];
}

/**
 * Gắn / cập nhật (op flag) hoặc gỡ (op resolve) cờ sự cố. Gắn cờ bắt buộc ghi chú; chỉ đơn đang ở luồng giao hàng
 * (Chờ giao VC / Đang giao / đã có sự cố). Trả [ok, message].
 */
function thean_delivery_issue_apply(WC_Order $order, string $op, string $note): array
{
    $note  = trim($note);
    $issue = thean_delivery_issue($order);
    if ($op === 'flag') {
        if ($note === '') return [false, 'Nhập ghi chú sự cố trước.'];
        if (!$issue['on']) {
            $step = function_exists('thean_ops_step_compute') ? (string) thean_ops_step_compute($order, false)['step'] : '';
            if (!in_array($step, thean_delivery_issue_steps(), true)) {
                return [false, 'Chỉ báo sự cố cho đơn đang ở bước Chờ giao VC / Đang giao.'];
            }
        }
        $order->update_meta_data(THEAN_DELIVERY_ISSUE_META, '1');
        $order->update_meta_data(THEAN_DELIVERY_ISSUE_META . '_note', $note);
        $order->update_meta_data(THEAN_DELIVERY_ISSUE_META . '_at', (string) time());
        $order->update_meta_data(THEAN_DELIVERY_ISSUE_META . '_by', (string) get_current_user_id());
        $order->add_order_note(($issue['on'] ? '⚠️ Cập nhật sự cố giao hàng: ' : '⚠️ Sự cố giao hàng: ') . $note, false, true);
        $order->save();
        return [true, $issue['on'] ? 'Đã cập nhật sự cố giao hàng.' : 'Đã chuyển đơn sang Sự cố giao hàng.'];
    }
    if ($op === 'resolve') {
        if (!$issue['on']) return [false, 'Đơn không có sự cố giao hàng.'];
        thean_delivery_issue_clear($order);
        $order->add_order_note('✅ Đã xử lý sự cố giao hàng' . ($note !== '' ? ': ' . $note : '.'), false, true);
        $order->save();
        return [true, 'Đã gỡ sự cố — đơn quay lại luồng giao hàng.'];
    }
    return [false, 'Thao tác không hợp lệ.'];
}

function thean_delivery_issue_clear(WC_Order $order): void
{
    foreach (['', '_note', '_at', '_by'] as $suffix) {
        $order->delete_meta_data(THEAN_DELIVERY_ISSUE_META . $suffix);
    }
}

add_action('woocommerce_order_status_changed', function ($order_id, $from, $to, $order = null) {
    if (!in_array($to, thean_delivery_issue_clear_statuses(), true)) return;
    $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
    if (!$order instanceof WC_Order || (string) $order->get_meta(THEAN_DELIVERY_ISSUE_META) !== '1') return;
    thean_delivery_issue_clear($order);
    $order->add_order_note('✅ Tự gỡ cờ sự cố giao hàng (đơn chuyển ' . wc_get_order_status_name($to) . ').', false, false);
    $order->save();
}, 20, 4);

/* ---------- Tạo ghi chú đơn ---------- */

// Messaging Hub hỏi theme đơn có phải nội bộ không (luật nội bộ là của site).
add_filter('mkh_order_is_internal', static function ($internal, $order) {
    return $internal || ($order instanceof WC_Order && function_exists('thean_order_is_internal') && thean_order_is_internal($order));
}, 10, 2);

/** Site có cho gửi SMS từ ghi chú đơn không (Messaging Hub bật + có cổng) — để popup hiện lựa chọn. */
function thean_order_sms_site_enabled(): bool
{
    return function_exists('mkh_sms_settings') && !empty(mkh_sms_settings()['manual_enabled'])
        && function_exists('mkh_sms_gateway_ready') && mkh_sms_gateway_ready();
}

/**
 * Xem trước SMS (task sms_preview): điều kiện đơn + nội dung cuối sau bỏ dấu/tiền tố, cảnh báo của cổng.
 * $night = người gửi tick "cho gửi ban đêm" (Messaging Hub đổi loại tin sang order_urgent — Ops Notify gửi cả giờ yên lặng).
 * @return array {ok, reason?, phone?, text?, length?, segments?, warnings[], quiet_hold, quiet_window}
 */
function thean_order_sms_preview(WC_Order $order, string $text, string $dedupe, bool $night = false): array
{
    if (!function_exists('mkh_send_manual')) return ['ok' => false, 'reason' => 'Chưa cài Messaging Hub.', 'warnings' => []];
    // Luật B2B một chỗ: order_is_b2b() ở order-customer-segment.php. Thiếu hàm thì chặn (không đoán là bán lẻ).
    if (!function_exists('order_is_b2b')) return ['ok' => false, 'reason' => 'Thiếu order_is_b2b() (order-customer-segment.php) — không xác định được khách B2B.', 'warnings' => []];
    $el = mkh_sms_manual_eligibility($order, order_is_b2b($order));
    if (!$el['ok']) return ['ok' => false, 'reason' => $el['reason'], 'warnings' => []];
    if (trim($text) === '') return ['ok' => true, 'phone' => $el['phone'], 'text' => '', 'length' => 0, 'segments' => 0, 'warnings' => []];
    $r = mkh_send_manual($order, $text, ['dedupe' => $dedupe, 'dry_run' => true, 'b2b' => false, 'night' => $night]);
    if (is_wp_error($r)) return ['ok' => false, 'reason' => $r->get_error_message(), 'phone' => $el['phone'], 'warnings' => []];
    return ['ok' => true, 'phone' => $r['phone'], 'text' => $r['text'], 'length' => strlen($r['text']), 'segments' => (int) $r['segments'], 'warnings' => (array) $r['warnings'],
        'quiet_hold' => !empty($r['quiet_hold']), 'quiet_window' => (string) ($r['quiet_window'] ?? '')];
}

/**
 * Thêm ghi chú đơn: $type private (nội bộ) | customer (gửi email cho khách) | sms (SMS tới SĐT người đặt qua Messaging Hub;
 * $dedupe chống bấm 2 lần; $night = tick "cho gửi ban đêm", không tick thì tin chờ hết giờ yên lặng). Trả [ok, message].
 */
function thean_order_add_flow_note(WC_Order $order, string $note, string $type, string $dedupe = '', bool $night = false): array
{
    $note = trim($note);
    if ($note === '') return [false, 'Nhập nội dung ghi chú.'];
    if ($type === 'sms') {
        if (!function_exists('mkh_send_manual')) return [false, 'Chưa cài Messaging Hub — không gửi được SMS.'];
        if (!function_exists('order_is_b2b')) return [false, 'Thiếu order_is_b2b() (order-customer-segment.php) — không xác định được khách B2B.'];
        // Messaging Hub ghi sổ + ghi chú nội bộ "📱 SMS chờ gửi…" và sau đó "📨 Đã gửi" / "⚠️ không gửi được".
        $r = mkh_send_manual($order, $note, ['dedupe' => $dedupe, 'b2b' => order_is_b2b($order), 'night' => $night]);
        if (is_wp_error($r)) return [false, $r->get_error_message()];
        $order->save();
        $msg = !empty($r['existing']) ? 'Tin này đã được gửi trước đó.' : 'Đã xếp SMS tới ' . $r['phone'] . ' — chờ máy gửi.';
        return [true, trim($msg . ' ' . implode(' ', (array) $r['warnings']))];
    }
    $customer = $type === 'customer';
    $order->add_order_note($note, $customer, true);
    // add_order_note không lưu đơn → chạm đơn để board / xem nhanh đọc lại (đổi version cache orders).
    $order->save();
    return [true, $customer ? 'Đã gửi ghi chú cho khách.' : 'Đã thêm ghi chú nội bộ.'];
}

/** Nút 📝 Ghi chú (popup kind note). */
function thean_order_note_button(WC_Order $order): string
{
    if (!current_user_can('manage_woocommerce')) return '';
    return '<button type="button" class="thean-ous-btn thean-ous-btn--flow" data-thean-flow="note" data-order-id="' . esc_attr($order->get_id()) . '">📝 Ghi chú</button>';
}

/** Nút Báo sự cố / Xử lý xong sự cố theo bước board. */
function thean_delivery_issue_buttons(WC_Order $order, string $step): array
{
    if (!current_user_can('manage_woocommerce')) return [];
    $id = ' data-order-id="' . esc_attr($order->get_id()) . '"';
    if ($step === 'issue') {
        return [
            '<button type="button" class="thean-ous-btn thean-ous-btn--primary" data-thean-flow="issue_resolve"' . $id . '>✅ Xử lý xong sự cố</button>',
            '<button type="button" class="thean-ous-btn thean-ous-btn--flow" data-thean-flow="issue"' . $id . '>⚠️ Cập nhật sự cố</button>',
        ];
    }
    if (in_array($step, thean_delivery_issue_steps(), true)) {
        return ['<button type="button" class="thean-ous-btn thean-ous-btn--danger" data-thean-flow="issue"' . $id . '>⚠️ Báo sự cố</button>'];
    }
    return [];
}
