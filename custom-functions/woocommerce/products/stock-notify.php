<?php
/** Back-in-stock subscriptions: UTC timestamps, unique contacts, bounded jobs, 180-day retention. */
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/stock-notify-storage.php';
require_once __DIR__ . '/stock-notify-backup.php';

// v2 adds durable backup state to the existing subscription owner; no second contact table.
const HITHEAN_STOCK_NOTIFY_SCHEMA = '2';

add_action('wp_ajax_hithean_stock_notify', 'hithean_stock_notify_ajax');
add_action('wp_ajax_nopriv_hithean_stock_notify', 'hithean_stock_notify_ajax');
add_action('hithean_stock_notify_tick', 'hithean_stock_notify_tick');
add_action('admin_menu', 'hithean_stock_notify_menu');

/** Resolve the single stock CTA state, with configurable product taxonomy retirement rules. */
function hithean_stock_notify_state($product): string
{
    if (!$product instanceof WC_Product || $product->get_status() !== 'publish'
        || !$product->is_type(['simple', 'variable', 'variation'])
        || $product->is_in_stock() || $product->backorders_allowed()) return '';
    if (hithean_stock_notify_discontinued($product)) return 'discontinued';
    return 'outofstock';
}

/** Match a product or variation parent against the one saved set of retirement rules. */
function hithean_stock_notify_discontinued(WC_Product $product): bool
{
    $id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
    foreach ((array) get_option('hithean_stock_discontinued_terms', []) as $taxonomy => $terms) {
        if (isset(hithean_stock_notify_taxonomies()[$taxonomy]) && $terms && has_term(array_map('intval', (array) $terms), $taxonomy, $id)) return true;
    }
    return false;
}

/** Return whether restock subscriptions are allowed for this product. */
function hithean_stock_notify_needed($product): bool
{
    return hithean_stock_notify_state($product) === 'outofstock';
}

/** List actual product taxonomies suitable for merchandising rules, excluding Woo internals. */
function hithean_stock_notify_taxonomies(): array
{
    static $taxonomies;
    if ($taxonomies === null) {
        $taxonomies = array_filter(get_object_taxonomies('product', 'objects'), static function ($taxonomy): bool {
            return $taxonomy->show_ui && !in_array($taxonomy->name, ['product_type', 'product_visibility'], true);
        });
    }
    return $taxonomies;
}

/** Install on the first local subscription, never for Sheets or ordinary page views. */
function hithean_stock_notify_install(): void
{
    if (!hithean_stock_notify_uses_database()) return;
    static $done = false;
    if ($done) return;
    $done = true;
    if (get_option('hithean_stock_notify_schema') === HITHEAN_STOCK_NOTIFY_SCHEMA) return;
    global $wpdb;
    $lock = 'hsn_schema_' . md5($wpdb->prefix);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) return;
    try {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'hithean_stock_notify';
        dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        product_id bigint unsigned NOT NULL,
        contact varchar(190) NOT NULL,
        channel varchar(10) NOT NULL,
        state varchar(12) NOT NULL DEFAULT 'waiting',
        attempts tinyint unsigned NOT NULL DEFAULT 0,
        updated_at datetime NOT NULL,
        expires_at datetime NOT NULL,
        checked_at datetime NOT NULL,
        backup_revision bigint unsigned NOT NULL DEFAULT 1,
        backup_state varchar(10) NOT NULL DEFAULT 'pending',
        backup_target char(64) NOT NULL DEFAULT '',
        backup_attempts smallint unsigned NOT NULL DEFAULT 0,
        backup_next_at datetime NOT NULL DEFAULT '2000-01-01 00:00:00',
        backup_error varchar(32) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        UNIQUE KEY subscription (product_id,channel,contact),
        KEY queue (state,checked_at,id),
        KEY retention (expires_at),
        KEY backup_queue (backup_state,backup_next_at,id),
        KEY backup_target (backup_target,id)
        ) " . $wpdb->get_charset_collate() . ';');
        $columns = $wpdb->get_col("SHOW COLUMNS FROM $table");
        $keys = $wpdb->get_results("SHOW INDEX FROM $table WHERE Key_name='subscription'");
        $unique = [];
        foreach ((array) $keys as $key) if ((int) $key->Non_unique === 0) $unique[(int) $key->Seq_in_index] = $key->Column_name;
        ksort($unique);
        $required = ['id', 'product_id', 'channel', 'contact', 'state', 'attempts', 'updated_at', 'expires_at', 'checked_at', 'backup_revision', 'backup_state', 'backup_target', 'backup_attempts', 'backup_next_at', 'backup_error'];
        if (is_array($columns) && !array_diff($required, $columns) && array_values($unique) === ['product_id', 'channel', 'contact']) {
            update_option('hithean_stock_notify_schema', HITHEAN_STOCK_NOTIFY_SCHEMA, false);
        } else {
            error_log('Stock notify schema or unique key is incomplete: ' . $wpdb->last_error);
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

/** Normalize a single email or Vietnamese phone; reject malformed contacts. */
function hithean_stock_notify_contact(string $value): array
{
    $value = trim($value);
    if (strlen($value) > 190) return [];
    if (is_email($value)) return ['email', strtolower($value)];
    $phone = preg_replace('/[\s.()\-]/u', '', $value);
    $phone = preg_replace('/^(?:\+84|84)/', '0', $phone);
    return preg_match('/^0[35789][0-9]{8}$/D', $phone) ? ['phone', $phone] : [];
}

/** Issue fresh form tokens outside page cache; validate and upsert subscriptions on POST. */
function hithean_stock_notify_ajax(): void
{
    nocache_headers();
    $id = absint($_REQUEST['product_id'] ?? 0);
    $product = wc_get_product($id);
    if (!hithean_stock_notify_needed($product) || post_password_required($id)) {
        wp_send_json_error(['message' => 'Sản phẩm đã có thể đặt mua hoặc không còn nhận đăng ký. Vui lòng tải lại trang.'], 409);
    }
    $storage = hithean_stock_notify_storage();
    if (!hithean_stock_notify_storage_ready($storage)) {
        wp_send_json_error(['message' => 'Chức năng đăng ký đang được chuẩn bị. Vui lòng thử lại sau.'], 503);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_send_json_success(['nonce' => wp_create_nonce('hithean_stock_notify'), 'help' => hithean_stock_notify_help()]);
    }
    if (!check_ajax_referer('hithean_stock_notify', 'nonce', false)) {
        wp_send_json_error(['message' => 'Phiên đăng ký đã hết hạn. Vui lòng đóng và mở lại form.'], 403);
    }
    $raw = $_POST['contact'] ?? '';
    $contact = is_string($raw) ? hithean_stock_notify_contact(wp_unslash($raw)) : [];
    if (!$contact || !empty($_POST['website']) || empty($_POST['consent'])) {
        wp_send_json_error(['message' => 'Nhập email hoặc SĐT Việt Nam hợp lệ và đồng ý nhận thông báo.'], 400);
    }
    // Soft per-IP quota; only salted hashes enter the disposable cache, never raw IP/contact.
    $key = 'hsn_' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), wp_salt('nonce'));
    $count = (int) get_transient($key);
    if ($count >= 5) wp_send_json_error(['message' => 'Bạn đã gửi nhiều lần. Vui lòng thử lại sau một giờ.'], 429);
    set_transient($key, $count + 1, HOUR_IN_SECONDS);
    if ($storage['mode'] === 'sheets') {
        $sent = hithean_stock_notify_send_to_sheets($product, $contact, $storage);
        if (is_wp_error($sent)) wp_send_json_error(['message' => $sent->get_error_message()], 503);
        wp_send_json_success(['message' => 'Đã đăng ký. Chúng tôi sẽ liên hệ qua email hoặc SĐT khi sản phẩm có hàng trở lại.']);
    }
    hithean_stock_notify_install();
    if (get_option('hithean_stock_notify_schema') !== HITHEAN_STOCK_NOTIFY_SCHEMA) wp_send_json_error(['message' => 'Chưa chuẩn bị được nơi lưu đăng ký. Vui lòng thử lại.'], 503);
    global $wpdb;
    $result = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->prefix}hithean_stock_notify (product_id,channel,contact,state,updated_at,expires_at,checked_at) VALUES (%d,%s,%s,'waiting',%s,%s,'2000-01-01 00:00:00')
         ON DUPLICATE KEY UPDATE state='waiting', attempts=0, updated_at=VALUES(updated_at), expires_at=VALUES(expires_at), backup_revision=backup_revision+1, backup_state='pending', backup_attempts=0, backup_next_at='2000-01-01 00:00:00', backup_error=''",
        $id, $contact[0], $contact[1], gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() + 180 * DAY_IN_SECONDS)
    ));
    if ($result === false) {
        error_log('Stock notify write failed: ' . $wpdb->last_error);
        wp_send_json_error(['message' => 'Chưa lưu được đăng ký. Vui lòng thử lại.'], 503);
    }
    hithean_stock_notify_schedule();
    hithean_stock_notify_backup_schedule();
    wp_send_json_success(['message' => $contact[0] === 'email'
        ? 'Đã đăng ký. Chúng tôi sẽ gửi email khi sản phẩm có hàng trở lại.'
        : 'Đã đăng ký. Nhân sự sẽ liên hệ qua SĐT khi sản phẩm có hàng trở lại.']);
}

/** Poll pending subscriptions so stock updates from REST, imports and admin share one delivery path. */
function hithean_stock_notify_schedule(): void
{
    if (!hithean_stock_notify_uses_database() || !get_option('hithean_stock_notify_schema')) return;
    $next = wp_next_scheduled('hithean_stock_notify_tick');
    if ($next && $next <= time() + 300) return;
    if ($next) wp_unschedule_event($next, 'hithean_stock_notify_tick');
    wp_schedule_single_event(time() + 300, 'hithean_stock_notify_tick');
}

/** Process at most 50 subscriptions, prevent overlapping sends, and prune in bounded batches. */
function hithean_stock_notify_tick(): void
{
    if (!hithean_stock_notify_uses_database() || !get_option('hithean_stock_notify_schema')) return;
    hithean_stock_notify_install();
    if (get_option('hithean_stock_notify_schema') !== HITHEAN_STOCK_NOTIFY_SCHEMA) return;
    global $wpdb;
    $table = $wpdb->prefix . 'hithean_stock_notify';
    $lock = 'hsn_' . md5($table);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) return;
    try {
        if ($wpdb->query($wpdb->prepare("DELETE FROM $table WHERE expires_at < %s LIMIT 500", gmdate('Y-m-d H:i:s'))) === false) {
            error_log('Stock notify retention failed: ' . $wpdb->last_error);
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE state='waiting' AND expires_at >= %s ORDER BY checked_at,id LIMIT 50", gmdate('Y-m-d H:i:s')));
        if ($rows === null) {
            error_log('Stock notify queue read failed: ' . $wpdb->last_error);
            hithean_stock_notify_schedule();
            return;
        }
        foreach ($rows as $row) {
            if ($wpdb->update($table, ['checked_at' => gmdate('Y-m-d H:i:s')], ['id' => $row->id]) === false) {
                error_log('Stock notify queue check failed: ' . $wpdb->last_error);
                continue;
            }
            $product = wc_get_product($row->product_id);
            if (!$product || $product->get_status() !== 'publish' || $product->get_stock_status() !== 'instock' || !$product->is_purchasable() || post_password_required($row->product_id)) continue;
            // Retirement rules apply even after stock returns: never promise a restock for retired ranges.
            if (hithean_stock_notify_discontinued($product)) continue;
            $state = 'ready'; // Phone contacts remain visible until a staff member completes contact.
            $attempts = (int) $row->attempts;
            if ($row->channel === 'email') {
                $sent = wp_mail($row->contact, 'Sản phẩm bạn quan tâm đã có hàng',
                    $product->get_name() . " đã có hàng trở lại.\n\nXem sản phẩm: " . get_permalink($row->product_id)
                    . "\n\nBạn nhận email này vì đã đăng ký báo hàng cho sản phẩm. Đây là thông báo một lần.");
                $attempts++;
                $state = $sent ? 'sent' : ($attempts >= 3 ? 'failed' : 'waiting');
            }
            if ($wpdb->update($table, ['state' => $state, 'attempts' => $attempts, 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $row->id]) === false) {
                error_log('Stock notify queue update failed: ' . $wpdb->last_error);
            } else {
                hithean_stock_notify_backup_dirty((int) $row->id);
            }
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    if ($wpdb->get_var("SELECT id FROM $table WHERE state='waiting' LIMIT 1")) {
        hithean_stock_notify_schedule();
    } else {
        // Keep retention running even after all notifications have been processed.
        if (!wp_next_scheduled('hithean_stock_notify_tick')) wp_schedule_single_event(time() + DAY_IN_SECONDS, 'hithean_stock_notify_tick');
    }
}

/** Add a private WooCommerce work queue; contacts never enter public APIs. */
function hithean_stock_notify_menu(): void
{
    add_submenu_page('woocommerce', 'Đăng ký báo hàng', 'Đăng ký báo hàng', 'manage_woocommerce', 'hithean-stock-notify', 'hithean_stock_notify_admin');
}

/** Render paged states and the next staff action for phone notifications or email failures. */
function hithean_stock_notify_admin(): void
{
    if (!current_user_can('manage_woocommerce')) return;
    global $wpdb;
    $table = $wpdb->prefix . 'hithean_stock_notify';
    echo '<div class="wrap"><h1>Đăng ký báo hàng</h1></div>';
    hithean_stock_notify_storage_settings();
    hithean_stock_notify_settings();
    if (!hithean_stock_notify_uses_database()) {
        echo '<div class="wrap"><h2>Đăng ký được xử lý bên ngoài</h2><p>Xem danh sách và thực hiện thông báo trong Google Sheets đã chỉ định. Site không lưu danh sách ở chế độ này.</p></div>';
        return;
    }
    if (!get_option('hithean_stock_notify_schema')) {
        echo '<div class="wrap"><p>Chưa có đăng ký local. Bảng chỉ được tạo khi nhận đăng ký Database đầu tiên.</p></div>';
        return;
    }
    hithean_stock_notify_install();
    if (get_option('hithean_stock_notify_schema') !== HITHEAN_STOCK_NOTIFY_SCHEMA) { echo '<p>Chưa cập nhật được bảng đăng ký.</p>'; return; }
    if (isset($_POST['done'])) {
        check_admin_referer('hithean_stock_notify_done');
        if ($wpdb->query($wpdb->prepare("UPDATE $table SET state='sent', updated_at=%s, backup_revision=backup_revision+1, backup_state='pending', backup_attempts=0, backup_next_at='2000-01-01 00:00:00', backup_error='' WHERE id=%d AND state IN ('ready','failed')", gmdate('Y-m-d H:i:s'), absint($_POST['done']))) === false) {
            error_log('Stock notify staff action failed: ' . $wpdb->last_error);
            echo '<div class="notice notice-error"><p>Chưa lưu được xác nhận liên hệ. Vui lòng thử lại.</p></div>';
        }
    }
    hithean_stock_notify_backup_schedule();
    $page = max(1, absint($_GET['paged'] ?? 1));
    $views = ['' => 'Tất cả', 'waiting' => 'Chờ hàng về', 'ready' => 'Cần liên hệ SĐT', 'failed' => 'Email lỗi', 'sent' => 'Đã thông báo'];
    $requested_view = isset($_GET['view']) && is_string($_GET['view']) ? $_GET['view'] : '';
    $view = isset($views[$requested_view]) ? $requested_view : '';
    echo '<div class="wrap"><p>';
    foreach ($views as $value => $label) echo '<a style="margin-right:16px" href="' . esc_url(add_query_arg(['view' => $value, 'paged' => 1])) . '"' . ($view === $value ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
    echo '</p></div>';
    $where = $view !== '' ? $wpdb->prepare(' WHERE state=%s', $view) : '';
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table$where ORDER BY id DESC LIMIT 51 OFFSET %d", ($page - 1) * 50));
    if ($rows === null) {
        error_log('Stock notify admin read failed: ' . $wpdb->last_error);
        echo '<div class="notice notice-error"><p>Không tải được danh sách. Vui lòng thử lại.</p></div>';
        return;
    }
    $more = count($rows) > 50;
    $backup_settings = hithean_stock_notify_storage();
    $show_backup = $backup_settings['mode'] === 'database_sheets';
    $labels = ['waiting' => 'Chờ hàng về', 'ready' => 'Cần liên hệ SĐT', 'sent' => 'Đã thông báo', 'failed' => 'Email lỗi — cần liên hệ'];
    echo '<div class="wrap"><h2>Danh sách đăng ký</h2><p>Email tự gửi khi có hàng (tối đa 3 lần thử). SĐT: nhân sự liên hệ rồi đánh dấu hoàn tất. Đăng ký tự xóa sau 180 ngày.</p><table class="widefat striped"><tr><th>Sản phẩm</th><th>Liên hệ</th><th>Trạng thái / việc tiếp theo</th></tr>';
    if (!$rows) echo '<tr><td colspan="3">Chưa có đăng ký trong nhóm này.</td></tr>';
    foreach (array_slice($rows, 0, 50) as $row) {
        echo '<tr><td><a href="' . esc_url(get_permalink($row->product_id)) . '">' . esc_html(get_the_title($row->product_id)) . '</a></td><td>' . esc_html($row->contact) . '</td><td>' . esc_html($labels[$row->state] ?? $row->state);
        if (in_array($row->state, ['ready', 'failed'], true)) {
            echo '<form method="post">'; wp_nonce_field('hithean_stock_notify_done');
            echo '<button class="button" name="done" value="' . esc_attr($row->id) . '">Đã liên hệ</button></form>';
        }
        if ($show_backup) {
            $backed_up = ($row->backup_target ?? '') === hithean_stock_notify_backup_target($backup_settings) && ($row->backup_state ?? '') === 'synced';
            echo '<p><small>Backup Sheets: ' . esc_html($backed_up ? 'Đã backup' : ((int) ($row->backup_attempts ?? 0) > 0 ? 'Lỗi kết nối — sẽ thử lại' : 'Chờ backup')) . '</small></p>';
        }
        echo '</td></tr>';
    }
    echo '</table>';
    if ($page > 1) echo '<a href="' . esc_url(add_query_arg('paged', $page - 1)) . '">← Trước</a> ';
    if ($more) echo '<a href="' . esc_url(add_query_arg('paged', $page + 1)) . '">Sau →</a>';
    echo '</div>';
}

/** Render a cache-safe CTA and accessible dialog using the existing product popup shell. */
function hithean_stock_notify_render(WC_Product $product): void
{
    if (hithean_stock_notify_state($product) === 'discontinued') {
        echo '<div class="woocommerce sticky-atc-bar" data-stock-notify-bar><div class="sticky-atc-bar__btn hsn-discontinued" role="status"><span>Ngừng kinh doanh sản phẩm này</span></div></div>';
        return;
    }

    ?>
    <div class="woocommerce sticky-atc-bar" data-stock-notify-bar>
        <button class="button alt sticky-atc-bar__btn" type="button" data-stock-notify-open aria-haspopup="dialog" aria-controls="hithean-stock-dialog"><span>Tạm Hết Hàng</span><small>Đăng ký nhận thông báo khi có hàng</small></button>
    </div>
    <dialog id="hithean-stock-dialog" class="hithean-offers-dialog hsn-dialog" aria-labelledby="hsn-title" data-product-id="<?php echo esc_attr($product->get_id()); ?>" data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
        <button class="hsn-close" type="button" aria-label="Đóng">×</button>
        <h2 id="hsn-title">Nhận thông báo khi có hàng</h2>
        <p><?php echo esc_html($product->get_name()); ?></p>
        <form class="hsn-form">
            <label for="hsn-contact">Email hoặc số điện thoại</label>
            <input id="hsn-contact" name="contact" type="text" autocomplete="email" maxlength="190" placeholder="Email hoặc SĐT của bạn" required>
            <label class="hsn-consent"><input type="checkbox" name="consent" required> Tôi đồng ý được liên hệ khi sản phẩm có hàng trở lại.</label>
            <div class="hsn-trap" aria-hidden="true"><input name="website" type="text" tabindex="-1" autocomplete="off"></div>
            <p class="hsn-help"><?php echo esc_html(hithean_stock_notify_help()); ?></p>
            <button class="hsn-submit" type="submit" disabled>Đăng ký báo hàng</button>
        </form>
        <p class="hsn-status" role="status" aria-live="polite"></p>
    </dialog>
    <?php
}

/** Save and render OR rules for existing product tags, categories and custom taxonomies. */
function hithean_stock_notify_settings(): void
{
    if (!current_user_can('manage_woocommerce')) return;
    $taxonomies = hithean_stock_notify_taxonomies();
    if (isset($_POST['hsn_save_rules'])) {
        check_admin_referer('hithean_stock_notify_rules');
        $rules = [];
        foreach ($taxonomies as $taxonomy => $object) {
            $submitted = isset($_POST['hsn_terms']) && is_array($_POST['hsn_terms']) ? $_POST['hsn_terms'] : [];
            $raw = $submitted[$taxonomy] ?? [];
            $ids = is_array($raw) ? array_slice(array_unique(array_filter(array_map('absint', $raw))), 0, 500) : [];
            if (!$ids) continue;
            $valid = get_terms(['taxonomy' => $taxonomy, 'include' => $ids, 'hide_empty' => false, 'fields' => 'ids', 'number' => 500]);
            if (is_wp_error($valid)) {
                echo '<div class="notice notice-error"><p>Không lưu được cấu hình taxonomy. Vui lòng thử lại.</p></div>';
                return;
            }
            if ($valid) $rules[$taxonomy] = array_map('intval', $valid);
        }
        update_option('hithean_stock_discontinued_terms', $rules, false);
        if (function_exists('rocket_clean_domain')) rocket_clean_domain();
        echo '<div class="notice notice-success"><p>Đã lưu cấu hình ngừng kinh doanh.</p></div>';
    }
    $rules = (array) get_option('hithean_stock_discontinued_terms', []);
    echo '<div class="wrap"><h2>Sản phẩm ngừng kinh doanh</h2><p>Khi hết hàng và không cho đặt trước, sản phẩm thuộc <strong>bất kỳ</strong> nhóm đã chọn sẽ hiện “Ngừng kinh doanh sản phẩm này” (chữ nhỏ), không mở form báo hàng. Sản phẩm còn hàng vẫn giữ luồng mua hiện tại. Danh mục con được chọn riêng.</p><form method="post">';
    wp_nonce_field('hithean_stock_notify_rules');
    foreach ($taxonomies as $taxonomy => $object) {
        $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 500]);
        if (is_wp_error($terms) || !$terms) continue;
        $selected = array_map('intval', (array) ($rules[$taxonomy] ?? []));
        // Keep saved terms outside the first page visible so saving another taxonomy cannot erase them.
        if ($selected) {
            $extra = get_terms(['taxonomy' => $taxonomy, 'include' => $selected, 'hide_empty' => false, 'number' => 500]);
            if (!is_wp_error($extra)) {
                $indexed = [];
                foreach (array_merge($terms, $extra) as $term) $indexed[$term->term_id] = $term;
                $terms = array_values($indexed);
            }
        }
        echo '<details style="margin:12px 0"><summary>' . esc_html($object->label) . ' (' . count($selected) . ' đã chọn)</summary><p><label for="hsn-' . esc_attr($taxonomy) . '">Chọn nhóm ngừng kinh doanh — giữ Ctrl/Cmd để chọn nhiều hoặc bỏ chọn</label></p><select style="min-width:280px;max-width:100%" size="6" multiple id="hsn-' . esc_attr($taxonomy) . '" name="hsn_terms[' . esc_attr($taxonomy) . '][]">';
        foreach ($terms as $term) {
            echo '<option value="' . esc_attr($term->term_id) . '"' . selected(in_array((int) $term->term_id, $selected, true), true, false) . '>' . esc_html($term->name) . '</option>';
        }
        echo '</select><p class="description">Hiện tối đa 500 nhóm đầu và các nhóm đã lưu.</p></details>';
    }
    echo '<button class="button button-primary" name="hsn_save_rules" value="1">Lưu nhóm ngừng kinh doanh</button></form></div>';
}
