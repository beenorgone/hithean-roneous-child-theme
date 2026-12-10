<?php
if (!defined('ABSPATH')) exit;

/*
 * Shortcodes for AN New Chapter product panels.
 *
 * [anc_product_switcher] renders the section + switcher shell and generates
 * the sticky product-image menu from nested [anc_product_card] shortcodes.
 * [anc_product_card] renders one .anc-pf-panel compatible with an-new-chapter.js.
 * qc_widget / legal_widget default to auto. Set either to off, or to
 * shortcode:registered_tag for a product-aware registered shortcode override.
 *
 * Mua tại chỗ (mặc định tắt — hithean giữ nguyên hành vi cũ):
 *   [anc_product_card buy="cart"]          khối trạng thái kho + nút Thêm vào giỏ / Đặt trước / Hết hàng;
 *                                          SP biến thể thì chọn thuộc tính (vị, khối lượng…) ngay trên card.
 *   [anc_product_switcher soldout_last="1"] SP hết sạch xuống cuối menu ảnh + panel, không là card mở đầu.
 * buy="cart" cần site khai child_theme_product_stock_info() (chữ trạng thái của trang sản phẩm);
 * site không khai thì card quay về CTA link như cũ. [anc_cart_fab] = nút giỏ nổi cho landing trang trắng.
 * AJAX anc_stock (chỉ đọc) làm mới trạng thái kho sau khi trang bị cache.
 *
 * GIỐNG HỆT hithean ↔ theanmarket: bản gốc ở hithean, chép bằng `php tools/anc-landing-sync.php`.
 */

add_shortcode('anc_product_switcher', 'child_theme_anc_product_switcher_shortcode');
add_shortcode('anc_product_card', 'child_theme_anc_product_card_shortcode');
add_shortcode('anc_cart_fab', 'child_theme_anc_cart_fab_shortcode');
add_action('wp_ajax_anc_stock', 'child_theme_anc_stock_ajax');
add_action('wp_ajax_nopriv_anc_stock', 'child_theme_anc_stock_ajax');

function child_theme_anc_bool($value, bool $default = false): bool
{
    if ($value === '' || $value === null) {
        return $default;
    }

    if (is_bool($value)) {
        return $value;
    }

    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
}

function child_theme_anc_resolve_product(array $atts): ?WC_Product
{
    if (function_exists('child_theme_wc_product_field_resolve_product')) {
        return child_theme_wc_product_field_resolve_product($atts);
    }

    if (!function_exists('wc_get_product')) {
        return null;
    }

    if (!empty($atts['id'])) {
        $product = wc_get_product((int) $atts['id']);
        return $product instanceof WC_Product ? $product : null;
    }

    if (!empty($atts['sku']) && function_exists('wc_get_product_id_by_sku')) {
        $id = wc_get_product_id_by_sku((string) $atts['sku']);
        $product = $id ? wc_get_product($id) : null;
        return $product instanceof WC_Product ? $product : null;
    }

    if (!empty($atts['slug'])) {
        $post = get_page_by_path((string) $atts['slug'], OBJECT, 'product');
        $product = $post ? wc_get_product($post->ID) : null;
        return $product instanceof WC_Product ? $product : null;
    }

    return null;
}

function child_theme_anc_parse_list($value): array
{
    $value = trim((string) $value);
    if ($value === '') {
        return [];
    }

    // Raw JSON arrays contain closing brackets, which are fragile inside WP shortcode attrs.
    // Keep JSON fallback for programmatic use, but prefer pipe-delimited text in page HTML.
    if ($value[0] === '[') {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map(static function ($item): string {
                return is_scalar($item) ? trim((string) $item) : '';
            }, $decoded), static fn($item): bool => $item !== ''));
        }
    }

    $items = preg_split('/\s*\|\s*/', $value);
    if (!is_array($items)) {
        return [];
    }

    return array_values(array_filter(array_map('trim', $items), static fn($item): bool => $item !== ''));
}

function child_theme_anc_sanitize_css_color($value): string
{
    $value = trim((string) $value);
    if ($value === '' || preg_match('/[;{}]/', $value)) {
        return '';
    }

    if (preg_match('/^(var\(--[a-z0-9_-]+\)|#[0-9a-f]{3,8}|rgba?\([0-9.,%\s]+\)|[a-z]+)$/i', $value)) {
        return $value;
    }

    return '';
}

function child_theme_anc_card_meta_from_atts(array $atts): array
{
    $card = sanitize_key($atts['card'] ?? '');
    if ($card === '') {
        $card = sanitize_key($atts['slug'] ?? ('product-' . absint($atts['id'] ?? 0)));
    }

    $label = trim((string) ($atts['label'] ?? ''));
    if ($label === '') {
        $label = $card;
    }

    return [
        'card'   => $card,
        'label'  => sanitize_text_field($label),
        'active' => child_theme_anc_bool($atts['active'] ?? '', false),
    ];
}

function child_theme_anc_extract_card_metas(string $content, bool $with_missing = false): array
{
    $missing = [];
    if ($content === '' || strpos($content, '[anc_product_card') === false) {
        return [];
    }

    $regex = get_shortcode_regex(['anc_product_card']);
    if (!preg_match_all('/' . $regex . '/s', $content, $matches, PREG_SET_ORDER)) {
        return [];
    }

    $cards = [];
    foreach ($matches as $match) {
        $atts = shortcode_parse_atts($match[3] ?? '');
        if (!is_array($atts)) {
            continue;
        }

        $meta = child_theme_anc_card_meta_from_atts($atts);
        if ($meta['card'] === '') {
            continue;
        }

        $meta['raw'] = $match[0];
        $product = child_theme_anc_resolve_product($atts);
        if (!$product instanceof WC_Product) {
            // Giữ chỗ để chế độ soldout_last vẫn in thông báo "không tìm thấy" cho người sửa trang.
            $meta['missing'] = true;
            $missing[] = $meta;
            continue;
        }

        $meta['name']    = $product->get_name();
        $meta['image']   = (string) wp_get_attachment_image_url((int) $product->get_image_id(), 'woocommerce_thumbnail');
        $meta['soldout'] = child_theme_anc_product_is_soldout($product);
        $meta['atts']    = $atts;
        $cards[] = $meta;
    }

    if ($cards && !array_filter($cards, static fn($card) => !empty($card['active']))) {
        $cards[0]['active'] = true;
    }

    return $with_missing ? array_merge($cards, $missing) : $cards;
}

/**
 * Đưa card hết sạch xuống cuối (giữ thứ tự biên tập trong từng nhóm). Card hết sạch
 * không được là card mở đầu: chuyển "active" sang card còn bán đầu tiên nếu có.
 */
function child_theme_anc_sort_soldout_last(array $cards): array
{
    $selling = array_values(array_filter($cards, static fn($card) => empty($card['soldout'])));
    $soldout = array_values(array_filter($cards, static fn($card) => !empty($card['soldout'])));
    $sorted  = array_merge($selling, $soldout);

    $active = array_values(array_filter($sorted, static fn($card) => !empty($card['active'])));
    if ($selling && (!$active || !empty($active[0]['soldout']))) {
        foreach ($sorted as $i => $card) {
            $sorted[$i]['active'] = $i === 0;
        }
    }

    return $sorted;
}

/**
 * Menu ảnh sản phẩm (sticky khi cuộn trong section) — thay cho chips tên.
 * Nút giữ class/data-card như chip cũ để an-new-chapter.js dùng chung logic chọn card.
 */
function child_theme_anc_render_thumbnav(array $cards, string $aria_label): string
{
    if (count($cards) < 2) {
        return '';
    }

    $html = '<div class="anc-pf-thumbnav" role="tablist" aria-label="' . esc_attr($aria_label) . '">';

    foreach ($cards as $card) {
        $active = !empty($card['active']);
        $label = $card['name'] !== '' ? $card['name'] : $card['label'];
        $html .= '<button type="button" class="anc-pf-chip anc-pf-thumbnav-item' . ($active ? ' is-active' : '') . (!empty($card['soldout']) ? ' is-soldout' : '') . '" role="tab" aria-selected="' . ($active ? 'true' : 'false') . '" data-card="' . esc_attr($card['card']) . '" aria-label="' . esc_attr($label) . '" title="' . esc_attr($label) . '">';
        if ($card['image'] !== '') {
            $html .= '<img src="' . esc_url($card['image']) . '" alt="" width="64" height="64" loading="lazy" decoding="async" />';
        }
        // Tên ngắn (label như chip cũ): cạnh ảnh trên desktop, dưới ảnh trên mobile.
        $html .= '<span class="anc-pf-thumbnav-label">' . esc_html($card['label']) . '</span>';
        $html .= '</button>';
    }

    return $html . '</div>';
}

function child_theme_anc_product_switcher_shortcode($atts, $content = ''): string
{
    $atts = shortcode_atts([
        'id'           => '',
        'eyebrow'      => '',
        'title'        => '',
        'subtitle'     => '',
        'story'        => '',
        'aria_label'   => 'Chọn sản phẩm',
        'class'        => '',
        'fade_in'      => '1',
        'soldout_last' => '0',
    ], $atts, 'anc_product_switcher');

    $soldout_last = child_theme_anc_bool($atts['soldout_last'], false);
    $all = child_theme_anc_extract_card_metas((string) $content, $soldout_last);
    $cards = array_values(array_filter($all, static fn($card) => empty($card['missing'])));
    if ($soldout_last) {
        $cards = child_theme_anc_sort_soldout_last($cards);
        $panels_html = child_theme_anc_render_sorted_panels($cards, $all, (string) $content);
    } else {
        $panels_html = do_shortcode((string) $content);
    }
    $switcher_classes = trim('anc-pf-switcher ' . (child_theme_anc_bool($atts['fade_in'], true) ? 'anc-fade-in ' : '') . sanitize_html_class((string) $atts['class']));

    ob_start();
    ?>
    <section<?php echo $atts['id'] !== '' ? ' id="' . esc_attr(sanitize_html_class((string) $atts['id'])) . '"' : ''; ?>>
        <div class="<?php echo esc_attr($switcher_classes); ?>" data-product-switcher<?php echo $soldout_last ? ' data-soldout-last' : ''; ?>>
            <?php if ($atts['eyebrow'] !== '') : ?>
                <p class="anc-section-eyebrow"><?php echo esc_html($atts['eyebrow']); ?></p>
            <?php endif; ?>
            <?php if ($atts['title'] !== '') : ?>
                <h2 class="anc-section-title"><?php echo esc_html($atts['title']); ?></h2>
            <?php endif; ?>
            <?php if ($atts['subtitle'] !== '') : ?>
                <p class="anc-section-subtitle"><?php echo wp_kses_post($atts['subtitle']); ?></p>
            <?php endif; ?>
            <?php if ($atts['story'] !== '') : ?>
                <p class="anc-organic-story"><?php echo wp_kses_post($atts['story']); ?></p>
            <?php endif; ?>

            <?php echo child_theme_anc_render_thumbnav($cards, (string) $atts['aria_label']); ?>

            <div class="anc-pf-panels">
                <?php echo $panels_html; ?>
            </div>
        </div>
    </section>
    <?php
    return (string) ob_get_clean();
}

/**
 * Panel theo thứ tự đã sắp (soldout_last): từng card render riêng với "active" đã chốt,
 * sau đó card không tìm thấy SP (thông báo cho người sửa trang), rồi phần nội dung còn lại
 * của switcher (khối cập nhật, ghi chú…) giữ nguyên vị trí cuối như bản thường.
 */
function child_theme_anc_render_sorted_panels(array $cards, array $all, string $content): string
{
    $html = '';
    foreach ($cards as $card) {
        $html .= child_theme_anc_product_card_shortcode(array_merge($card['atts'], ['active' => !empty($card['active']) ? '1' : '0']));
    }
    foreach ($all as $card) {
        if (!empty($card['missing'])) {
            $html .= do_shortcode($card['raw']);
        }
    }
    $rest = $content;
    foreach ($all as $card) {
        $rest = str_replace($card['raw'], '', $rest);
    }

    return $html . do_shortcode($rest);
}

function child_theme_anc_product_cta_text(WC_Product $product, string $stock_status): string
{
    if ($stock_status === 'coming_soon') {
        return 'Sắp ra mắt';
    }

    // Chỉ sản phẩm gắn tag NEW mới hiện "Mới ra mắt" (kể cả khi còn hàng).
    if (has_term('new', 'product_tag', $product->get_id())) {
        return 'Mới ra mắt';
    }

    if ($stock_status === 'out_of_stock') {
        return 'Hết hàng — Xem chi tiết';
    }

    if ($stock_status === 'in_stock') {
        return 'Xem & Mua ngay';
    }

    if ($product->is_in_stock()) {
        return 'Xem & Mua ngay';
    }

    return 'Hết hàng — Xem chi tiết';
}

function child_theme_anc_product_price_html(WC_Product $product): string
{
    if (function_exists('child_theme_wc_product_field_price_block_html')) {
        return child_theme_wc_product_field_price_block_html($product);
    }

    return '<span class="anc-price-sale">' . wp_kses_post(wc_price((float) $product->get_price())) . '</span>';
}

/**
 * Per-card proof options: auto (product's IVAR meta/cache), off, or
 * shortcode:registered_tag. Custom shortcodes receive product_id and sku.
 * The site's existing proof visibility setting remains the outer access gate.
 */
function child_theme_anc_product_proof_markup(WC_Product $product, array $atts): array
{
    if (!function_exists('hithean_pcn_can_view_proof_embeds')
        || !hithean_pcn_can_view_proof_embeds()) {
        return [];
    }

    $modes = [];
    $needs_auto = false;
    foreach (['qc', 'legal'] as $kind) {
        $value = trim((string) ($atts[$kind . '_widget'] ?? 'auto'));
        $modes[$kind] = $value === '' ? 'auto' : $value;
        $needs_auto = $needs_auto || $modes[$kind] === 'auto';
    }

    $auto = $needs_auto && function_exists('hithean_proof_cache_markup')
        ? hithean_proof_cache_markup($product->get_id())
        : [];
    $out = [];
    foreach ($modes as $kind => $mode) {
        if ($mode === 'auto') {
            $markup = $auto[$kind] ?? '';
        } elseif (preg_match('/^shortcode:([A-Za-z][A-Za-z0-9_-]{0,63})$/', $mode, $match)
            && shortcode_exists($match[1])) {
            $shortcode = '[' . $match[1]
                . ' product_id="' . $product->get_id() . '"'
                . ' sku="' . esc_attr($product->get_sku()) . '"]';
            $markup = do_shortcode($shortcode);
        } else {
            // "off" and invalid values both fail closed.
            $markup = '';
        }
        if (is_string($markup) && trim($markup) !== '') {
            $out[$kind] = $markup;
        }
    }

    return $out;
}

function child_theme_anc_product_gallery_html(WC_Product $product): string
{
    if (function_exists('child_theme_wc_product_field_gallery_html')) {
        return child_theme_wc_product_field_gallery_html($product);
    }

    return '';
}

function child_theme_anc_product_card_shortcode($atts): string
{
    $atts = shortcode_atts([
        'id'              => '',
        'sku'             => '',
        'slug'            => '',
        'card'            => '',
        'label'           => '',
        'active'          => '0',
        'bg'              => '',
        'accent'          => '',
        'badge'           => '',
        'intro'           => '',
        'pills_json'      => '',
        'pills'           => '',
        'highlights_json' => '',
        'highlights'      => '',
        'cta_text'        => '',
        'cta_url'         => '',
        'cta_suffix'      => ' →',
        'show_cta'        => '1',
        'secondary_cta_text'  => '',
        'secondary_cta_url'   => '',
        'secondary_cta_class' => 'button--light-blue anc-b2b-product-cta',
        'note'            => '',
        'stock_status'    => 'auto',
        'show_gallery'    => '1',
        'show_nutrition'  => '1',
        'qc_widget'       => 'auto',
        'legal_widget'    => 'auto',
        'show_price'      => '1',
        'show_calc'       => '0',
        'calc_text'       => 'Chọn sản phẩm protein/đạm phù hợp chế độ ăn - tập luyện của bạn',
        'calc_button'     => 'Bắt đầu →',
        'calc_modal'      => 'modal-calculator',
        'buy'             => 'link',
    ], $atts, 'anc_product_card');

    $product = child_theme_anc_resolve_product($atts);
    if (!$product instanceof WC_Product) {
        return child_theme_anc_missing_product_notice($atts);
    }

    $meta = child_theme_anc_card_meta_from_atts($atts);
    $payload = $atts['buy'] === 'cart' && child_theme_anc_buy_enabled()
        ? child_theme_anc_buy_payload($product)
        : null;
    $active = !empty($meta['active']);
    $stock_status = strtolower((string) $atts['stock_status']);
    if (!in_array($stock_status, ['auto', 'in_stock', 'out_of_stock', 'coming_soon'], true)) {
        $stock_status = 'auto';
    }

    $cta_text = trim((string) $atts['cta_text']);
    if ($cta_text === '') {
        $cta_text = child_theme_anc_product_cta_text($product, $stock_status);
    }

    $cta_url = trim((string) $atts['cta_url']);
    if ($cta_url === '') {
        $cta_url = (string) get_permalink($product->get_id());
    }

    $pills = child_theme_anc_parse_list($atts['pills'] !== '' ? $atts['pills'] : $atts['pills_json']);
    $highlights = child_theme_anc_parse_list($atts['highlights'] !== '' ? $atts['highlights'] : $atts['highlights_json']);
    $accent = child_theme_anc_sanitize_css_color($atts['accent']);
    $style = $accent !== '' ? '--card-accent: ' . $accent . ';' : '';
    $proof_widgets = child_theme_anc_product_proof_markup($product, $atts);

    ob_start();
    ?>
    <div class="anc-pf anc-pf-panel<?php echo $active ? ' is-active' : ''; ?><?php echo $payload && $payload['soldout'] ? ' is-soldout' : ''; ?>" data-card="<?php echo esc_attr($meta['card']); ?>" role="tabpanel" data-section-bg="<?php echo esc_url((string) $atts['bg']); ?>"<?php echo $active ? '' : ' hidden'; ?><?php echo $style !== '' ? ' style="' . esc_attr($style) . '"' : ''; ?><?php echo $payload ? ' data-anc-buy data-product-id="' . absint($product->get_id()) . '" data-anc-ajax="' . esc_url(admin_url('admin-ajax.php')) . '"' : ''; ?>>
        <div class="anc-pf-visual">
            <?php if (child_theme_anc_bool($atts['show_gallery'], true)) : ?>
                <?php echo child_theme_anc_product_gallery_html($product); ?>
            <?php endif; ?>
            <?php if ($proof_widgets) : ?>
                <div class="anc-pf-proof" role="group" aria-label="Kiểm nghiệm và hồ sơ pháp lý sản phẩm">
                    <?php foreach (['qc', 'legal'] as $kind) : ?>
                        <?php if (!empty($proof_widgets[$kind])) : ?>
                            <div class="anc-pf-proof__widget anc-pf-proof__widget--<?php echo esc_attr($kind); ?><?php echo trim((string) $atts[$kind . '_widget']) === 'auto' || trim((string) $atts[$kind . '_widget']) === '' ? ' anc-pf-proof__widget--auto' : ''; ?>"><?php echo $proof_widgets[$kind]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- allowlisted IVAR cache or a registered shortcode. ?></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (child_theme_anc_bool($atts['show_nutrition'], true)) : ?>
                <div class="anc-pf-controls">
                    <?php echo do_shortcode('[product_nutrition_label product_id="' . absint($product->get_id()) . '"]'); ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="anc-pf-details">
            <?php if ($atts['badge'] !== '') : ?>
                <span class="anc-pf-badge"><?php echo wp_kses_post($atts['badge']); ?></span>
            <?php endif; ?>
            <h3 class="anc-pf-name"><a href="<?php echo esc_url((string) get_permalink($product->get_id())); ?>"><?php echo esc_html($product->get_name()); ?></a></h3>
            <?php if ($pills) : ?>
                <div class="anc-pf-pills">
                    <?php foreach ($pills as $pill) : ?>
                        <span class="anc-stat-pill"><?php echo wp_kses_post($pill); ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($atts['intro'] !== '') : ?>
                <p class="anc-pf-intro"><?php echo wp_kses_post($atts['intro']); ?></p>
            <?php endif; ?>
            <?php if ($highlights) : ?>
                <ul class="anc-product-highlights">
                    <?php foreach ($highlights as $highlight) : ?>
                        <li><?php echo wp_kses_post($highlight); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($payload) : ?>
                <?php echo child_theme_anc_buy_block_html($payload, child_theme_anc_bool($atts['show_price'], true)); ?>
            <?php elseif (child_theme_anc_bool($atts['show_price'], true)) : ?>
                <div class="anc-product-price"><?php echo child_theme_anc_product_price_html($product); ?></div>
            <?php endif; ?>
            <?php if (!$payload && child_theme_anc_bool($atts['show_cta'], true)) : ?>
                <a href="<?php echo esc_url($cta_url); ?>" class="button--dark-blue anc-pf-cta"><?php echo esc_html($cta_text . (string) $atts['cta_suffix']); ?></a>
            <?php endif; ?>
            <?php if ($atts['secondary_cta_text'] !== '') : ?>
                <a href="<?php echo esc_url((string) $atts['secondary_cta_url']); ?>" class="<?php echo esc_attr((string) $atts['secondary_cta_class']); ?>"><?php echo esc_html($atts['secondary_cta_text']); ?></a>
            <?php endif; ?>
            <?php if ($atts['note'] !== '') : ?>
                <div class="anc-b2b-product-note"><?php echo wp_kses_post($atts['note']); ?></div>
            <?php endif; ?>
            <?php if (child_theme_anc_bool($atts['show_calc'], false)) : ?>
                <div class="anc-pf-calc">
                    <span class="anc-pf-calc-text"><?php echo wp_kses_post($atts['calc_text']); ?></span>
                    <button type="button" class="button--light-blue anc-pf-calc-btn" data-modal-open="<?php echo esc_attr(sanitize_key((string) $atts['calc_modal'])); ?>"><?php echo esc_html($atts['calc_button']); ?></button>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
}

/* =====================================================================
 * Mua tại chỗ: trạng thái kho + chọn biến thể + thêm giỏ (buy="cart")
 * ===================================================================== */

/** Site có khai chữ trạng thái kho (trang sản phẩm) thì mới bật mua tại chỗ. */
function child_theme_anc_buy_enabled(): bool
{
    return function_exists('child_theme_product_stock_info');
}

/** Card trỏ tới SP không tồn tại: người sửa trang thấy thông báo, khách không thấy gì. */
function child_theme_anc_missing_product_notice(array $atts): string
{
    if (!function_exists('current_user_can') || !current_user_can('edit_products')) {
        return '';
    }
    $ref = [];
    foreach (['id', 'sku', 'slug'] as $key) {
        if (!empty($atts[$key])) {
            $ref[] = $key . '=' . $atts[$key];
        }
    }

    return '<div class="anc-pf-missing" role="note">⚠️ [anc_product_card] không tìm thấy sản phẩm ('
        . esc_html($ref ? implode(', ', $ref) : 'thiếu id/sku/slug')
        . '). Chỉ người sửa trang thấy dòng này.</div>';
}

/** Chữ nút theo trạng thái — một chỗ cho cả HTML render sẵn và JS đổi biến thể. */
function child_theme_anc_buy_cta(string $state): string
{
    return ['available' => 'Thêm vào giỏ', 'preorder' => 'Đặt trước'][$state] ?? 'Hết hàng';
}

/** Biến thể đang bán công khai (giống luật oos-notice: ẩn / chưa publish thì bỏ). */
function child_theme_anc_visible_variations(WC_Product $product): array
{
    $out = [];
    foreach ($product->get_children() as $child_id) {
        $variation = wc_get_product($child_id);
        if (!$variation instanceof WC_Product_Variation
            || $variation->get_status() !== 'publish'
            || !$variation->variation_is_visible()) {
            continue;
        }
        $out[] = $variation;
    }

    return $out;
}

/**
 * Thuộc tính biến thể của SP cha theo thứ tự hiển thị của Woo: [{key,label,options:[{value,label}]}].
 * Chỉ giữ giá trị có ở biến thể đang hiện ($items); biến thể "bất kỳ" ('') thì giữ mọi giá trị.
 */
function child_theme_anc_variation_attributes(WC_Product $product, array $items): array
{
    $groups = [];
    foreach ($product->get_variation_attributes() as $name => $values) {
        $key = wc_variation_attribute_name($name);
        $used = array_map(static fn($item) => (string) ($item['attrs'][$key] ?? ''), $items);
        $values = array_values(array_filter(array_map('strval', (array) $values), static fn($v) => $v !== ''
            && (in_array($v, $used, true) || in_array('', $used, true))));
        $options = [];
        if (taxonomy_exists($name)) {
            foreach (wc_get_product_terms($product->get_id(), $name, ['fields' => 'all']) as $term) {
                if (in_array($term->slug, $values, true)) {
                    $options[] = ['value' => $term->slug, 'label' => $term->name];
                }
            }
        } else {
            foreach ($values as $value) {
                $options[] = ['value' => $value, 'label' => $value];
            }
        }
        if ($options) {
            $groups[] = [
                'key'     => $key,
                'label'   => wc_attribute_label($name, $product),
                'options' => $options,
            ];
        }
    }

    return $groups;
}

/** Một dòng mua được (SP đơn hoặc 1 biến thể): trạng thái, chữ, giá, ảnh, link. */
function child_theme_anc_buy_item(WC_Product $item): array
{
    $info = child_theme_product_stock_info($item);
    $image_id = (int) $item->get_image_id();

    return [
        'id'    => $item->get_id(),
        'attrs' => $item instanceof WC_Product_Variation ? $item->get_variation_attributes() : [],
        'state' => $info['state'],
        'label' => $info['label'],
        'desc'  => $info['desc'],
        'cta'   => child_theme_anc_buy_cta($info['state']),
        'price' => child_theme_anc_product_price_html($item),
        'image' => $image_id ? (string) wp_get_attachment_image_url($image_id, 'woocommerce_single') : '',
        'url'   => (string) get_permalink($item->get_id()),
    ];
}

/**
 * Dữ liệu mua của 1 card — dùng chung cho HTML render sẵn và AJAX anc_stock (một nguồn).
 * soldout = mọi dòng mua đều Hết hàng (hoặc SP biến thể không còn biến thể công khai).
 */
function child_theme_anc_buy_payload(WC_Product $product): array
{
    static $cache = [];
    $id = $product->get_id();
    if (isset($cache[$id])) {
        return $cache[$id];
    }

    $variable = $product->is_type('variable');
    $items = [];
    if ($variable) {
        foreach (child_theme_anc_visible_variations($product) as $variation) {
            $items[] = child_theme_anc_buy_item($variation);
        }
    } else {
        $items[] = child_theme_anc_buy_item($product);
    }

    $selected = 0;
    foreach (['available', 'preorder'] as $want) {
        foreach ($items as $item) {
            if ($item['state'] === $want) {
                $selected = $item['id'];
                break 2;
            }
        }
    }
    if (!$selected && $items) {
        $selected = $items[0]['id'];
    }

    return $cache[$id] = [
        'id'       => $id,
        'type'     => $variable ? 'variable' : 'simple',
        'url'      => (string) get_permalink($id),
        'attrs'    => $variable ? child_theme_anc_variation_attributes($product, $items) : [],
        'items'    => $items,
        'selected' => $selected,
        'soldout'  => !array_filter($items, static fn($item) => $item['state'] !== 'soldout'),
    ];
}

/** Hết sạch? Dùng cho soldout_last. Site không bật mua tại chỗ thì theo cờ còn hàng của Woo. */
function child_theme_anc_product_is_soldout(WC_Product $product): bool
{
    return child_theme_anc_buy_enabled()
        ? child_theme_anc_buy_payload($product)['soldout']
        : !$product->is_in_stock();
}

/** Khối mua: chọn thuộc tính → trạng thái → giá → nút. JS (an-new-chapter.js) đọc payload JSON kèm theo. */
function child_theme_anc_buy_block_html(array $payload, bool $show_price): string
{
    $current = null;
    foreach ($payload['items'] as $item) {
        if ($item['id'] === $payload['selected']) {
            $current = $item;
        }
    }
    $state = $current['state'] ?? 'soldout';
    $url = $current['url'] ?? $payload['url'];

    ob_start();
    ?>
    <div class="anc-pf-buy" data-anc-buy-block>
        <?php foreach ($payload['attrs'] as $group) : ?>
            <div class="anc-pf-variant-group" data-anc-attr="<?php echo esc_attr($group['key']); ?>">
                <span class="anc-pf-variant-label"><?php echo esc_html($group['label']); ?></span>
                <div class="anc-pf-variant-options" role="group" aria-label="<?php echo esc_attr($group['label']); ?>">
                    <?php foreach ($group['options'] as $option) :
                        $on = isset($current['attrs'][$group['key']]) && $current['attrs'][$group['key']] === $option['value'];
                    ?>
                        <button type="button" class="anc-pf-variant<?php echo $on ? ' is-active' : ''; ?>" data-value="<?php echo esc_attr($option['value']); ?>" aria-pressed="<?php echo $on ? 'true' : 'false'; ?>"><?php echo esc_html($option['label']); ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <div class="anc-pf-stock is-<?php echo esc_attr($state); ?>" data-anc-stock role="status" aria-live="polite">
            <strong class="anc-pf-stock__label"><?php echo esc_html($current['label'] ?? ''); ?></strong>
            <span class="anc-pf-stock__desc"><?php echo esc_html($current['desc'] ?? ''); ?></span>
        </div>
        <?php if ($show_price) : ?>
            <div class="anc-product-price" data-anc-price><?php echo $current['price'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_price markup. ?></div>
        <?php endif; ?>
        <a href="<?php echo esc_url($url); ?>" class="button--dark-blue anc-pf-cta anc-pf-buy-btn is-<?php echo esc_attr($state); ?>" data-anc-add data-product-id="<?php echo absint($payload['selected']); ?>"<?php echo $state === 'soldout' ? ' aria-disabled="true"' : ''; ?>><?php echo esc_html(child_theme_anc_buy_cta($state)); ?></a>
        <p class="anc-pf-buy-msg" data-anc-buy-msg hidden></p>
        <a class="anc-pf-buy-detail" href="<?php echo esc_url($payload['url']); ?>" data-anc-detail>Xem chi tiết sản phẩm →</a>
        <script type="application/json" data-anc-payload><?php echo wp_json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?></script>
    </div>
    <?php
    return (string) ob_get_clean();
}

/** Nút giỏ nổi cho landing trang trắng (không có header). Số lượng do JS điền từ AJAX anc_stock. */
function child_theme_anc_cart_fab_shortcode(): string
{
    if (!function_exists('wc_get_cart_url')) {
        return '';
    }

    return '<a class="anc-cart-fab" href="' . esc_url(wc_get_cart_url()) . '" data-anc-cart-fab aria-label="Giỏ hàng">'
        . '<span aria-hidden="true">🛒</span><span class="anc-cart-fab__text">Giỏ hàng</span>'
        . '<span class="anc-cart-fab__count" data-anc-cart-count hidden>0</span></a>';
}

/**
 * AJAX chỉ đọc (khách + đăng nhập): ?action=anc_stock&ids=1,2 → payload mới của từng card + số món trong giỏ.
 * Trang landing bị cache, nên JS gọi lúc tải trang và sau khi thêm giỏ. Không nhận SP riêng tư / nháp.
 */
function child_theme_anc_stock_ajax(): void
{
    nocache_headers();
    if (!child_theme_anc_buy_enabled() || !function_exists('wc_get_product')) {
        wp_send_json_error(['message' => 'unavailable'], 404);
    }

    $raw = isset($_GET['ids']) ? sanitize_text_field(wp_unslash((string) $_GET['ids'])) : '';
    $ids = array_slice(array_unique(array_filter(array_map('absint', explode(',', $raw)))), 0, 30);
    $products = [];
    foreach ($ids as $id) {
        $product = wc_get_product($id);
        if ($product instanceof WC_Product && $product->get_status() === 'publish' && $product->get_post_password() === '') {
            $products[$id] = child_theme_anc_buy_payload($product);
        }
    }

    $count = function_exists('WC') && WC()->cart ? (int) WC()->cart->get_cart_contents_count() : 0;
    wp_send_json_success(['products' => $products, 'cart_count' => $count]);
}
