<?php
if (!defined('ABSPATH')) exit;

/*---------------------------------------*\
  REMOVE RELATED PRODUCTS SECTION
\*---------------------------------------*/
remove_action('woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20);

/*---------------------------------------*\
  SALE PRICE DATE NOTICE
\*---------------------------------------*/

add_filter('woocommerce_get_price_html', 'hithean_append_sale_price_date_notice_to_price_html', 20, 2);

function hithean_append_sale_price_date_notice_to_price_html($price_html, $product)
{
    if (!is_product() || !$product instanceof WC_Product || !$product->is_on_sale()) {
        return $price_html;
    }

    $queried_product_id = (int) get_queried_object_id();
    if ($queried_product_id <= 0) {
        return $price_html;
    }

    $product_id = (int) $product->get_id();
    $parent_id  = (int) $product->get_parent_id();
    if ($product_id !== $queried_product_id && $parent_id !== $queried_product_id) {
        return $price_html;
    }

    $date_range = hithean_get_sale_price_date_range($product);
    $notice     = hithean_format_sale_price_date_notice($date_range['from'], $date_range['to']);

    return $price_html . '<span class="hithean-sale-price-date-notice">' . esc_html($notice) . '</span>';
}

function hithean_get_sale_price_date_range(WC_Product $product): array
{
    $from = hithean_wc_datetime_to_timestamp($product->get_date_on_sale_from());
    $to   = hithean_wc_datetime_to_timestamp($product->get_date_on_sale_to());

    if (($from || $to) || !$product->is_type('variable')) {
        return [
            'from' => $from,
            'to'   => $to,
        ];
    }

    $variation_ids = $product->get_children();
    foreach ($variation_ids as $variation_id) {
        $variation = wc_get_product($variation_id);
        if (!$variation instanceof WC_Product || !$variation->is_on_sale()) {
            continue;
        }

        $variation_from = hithean_wc_datetime_to_timestamp($variation->get_date_on_sale_from());
        $variation_to   = hithean_wc_datetime_to_timestamp($variation->get_date_on_sale_to());

        if ($variation_from && (!$from || $variation_from < $from)) {
            $from = $variation_from;
        }
        if ($variation_to && (!$to || $variation_to > $to)) {
            $to = $variation_to;
        }
    }

    return [
        'from' => $from,
        'to'   => $to,
    ];
}

function hithean_wc_datetime_to_timestamp($datetime): int
{
    return $datetime instanceof WC_DateTime ? $datetime->getTimestamp() : 0;
}

function hithean_format_sale_price_date_notice(int $from, int $to): string
{
    $date_format = get_option('date_format') ?: 'd/m/Y';

    if ($from && $to) {
        return sprintf('Áp dụng đến hết %s', wp_date($date_format, $to));
    }

    if ($from) {
        return sprintf('Áp dụng từ %s', wp_date($date_format, $from));
    }

    if ($to) {
        return sprintf('Áp dụng đến hết %s', wp_date($date_format, $to));
    }

    return 'Đang áp dụng giá sale';
}

add_action('wp_head', 'hithean_onsale_badge_position_css');

function hithean_onsale_badge_position_css()
{
    if (!is_product()) {
        return;
    }
    ?>
    <style>
        .single-product .woocommerce-product-gallery span.onsale {
            right: 46px;
        }
    </style>
    <?php
}

add_action('wp_head', 'hithean_sale_price_date_notice_css');

function hithean_sale_price_date_notice_css()
{
    if (!is_product()) {
        return;
    }
    ?>
    <style>
        .woocommerce div.product p.price .hithean-sale-price-date-notice,
        .woocommerce div.product span.price .hithean-sale-price-date-notice {
            display: flex;
            align-items: center;
            width: fit-content;
            margin: 8px 0 0;
            padding: 6px 10px;
            border-radius: 4px;
            background: #fff7ed;
            color: #9a3412 !important;
            font-size: 14px !important;
            font-weight: 500 !important;
            line-height: 1.4;
        }

        @media (max-width: 768px) {
            .woocommerce div.product p.price .hithean-sale-price-date-notice,
            .woocommerce div.product span.price .hithean-sale-price-date-notice {
                text-align: center;
                margin-right: auto;
                margin-left: auto;
                font-style: italic;
            }
        }
    </style>
    <?php
}


/* PRODUCT PAGE TABS BUILDING */

// Generate a slug from a string
function generate_slug($string)
{
    return sanitize_title($string);
}

// Navigator meta (Product Content Navigator) đọc kèm khi build tab từ CPT product-tab.
function hithean_pcn_tab_nav_meta_fields(int $post_id): array
{
    return [
        'pcn_nav_show'  => (bool) get_post_meta($post_id, 'product_tab_show_in_navigator', true),
        'pcn_nav_label' => sanitize_text_field((string) get_post_meta($post_id, 'product_tab_navigator_label', true)),
        'pcn_nav_icon'  => (string) get_post_meta($post_id, 'product_tab_navigator_icon', true) ?: 'default',
    ];
}

add_filter('woocommerce_product_tabs', 'add_custom_product_tabs');

function add_custom_product_tabs($tabs)
{
    global $product;

    // Add global tabs
    $global_tabs = get_posts([
        'post_type'      => 'product-tab',
        'meta_key'       => 'product_tab_global_tab',
        'meta_value'     => 1,
        'posts_per_page' => -1,
    ]);

    foreach ($global_tabs as $global_tab) {
        $slug = generate_slug($global_tab->post_title);
        $tabs[$slug] = array_merge([
            'id'       => 'tab-' . $slug,
            'title'    => $global_tab->post_title,
            'callback' => 'display_product_tab_content',
            'priority' => (int) get_post_meta($global_tab->ID, 'product_tab_priority', true),
            'content'  => $global_tab->post_content,
        ], hithean_pcn_tab_nav_meta_fields($global_tab->ID));
    }

    // Add tabs based on taxonomies
    $taxonomies = ['product_cat', 'product_tag'];
    foreach ($taxonomies as $taxonomy) {
        $terms = wp_get_post_terms($product->get_id(), $taxonomy, ['fields' => 'ids']);

        if (!empty($terms)) {
            $assigned_tabs = new WP_Query([
                'post_type'      => 'product-tab',
                'tax_query'      => [
                    [
                        'taxonomy' => $taxonomy,
                        'field'    => 'term_id',
                        'terms'    => $terms,
                        'operator' => 'IN',
                        'include_children' => false, // Ensure exact match only
                    ],
                ],
                'posts_per_page' => -1,
            ]);

            if ($assigned_tabs->have_posts()) {
                while ($assigned_tabs->have_posts()) {
                    $assigned_tabs->the_post();
                    $slug = generate_slug(get_the_title());
                    $tabs[$slug] = array_merge([
                        'id'       => 'tab-' . $slug,
                        'title'    => get_the_title(),
                        'callback' => 'display_product_tab_content',
                        'priority' => (int) get_post_meta(get_the_ID(), 'product_tab_priority', true),
                        'content'  => get_the_content(),
                    ], hithean_pcn_tab_nav_meta_fields(get_the_ID()));
                }
                wp_reset_postdata();
            }
        }
    }

    // Tabs for specific products

    function get_product_assigned_tabs($product_id)
    {
        $meta_query = [
            [
                'key'     => 'product_tab_products',
                'value'   => $product_id,
                'compare' => 'LIKE',
            ],
        ];

        return new WP_Query([
            'post_type'      => 'product-tab',
            'meta_query'     => $meta_query,
            'posts_per_page' => -1,
        ]);
    }
    $product_id = $product->get_id();
    $product_assigned_tabs = get_product_assigned_tabs($product_id);

    if ($product_assigned_tabs->have_posts()) {
        while ($product_assigned_tabs->have_posts()) {
            $product_assigned_tabs->the_post();
            $slug = generate_slug(get_the_title());
            $tabs[$slug] = array_merge([
                'id'       => 'tab-' . $slug,
                'title'    => get_the_title(),
                'callback' => 'display_product_tab_content',
                'priority' => (int) get_post_meta(get_the_ID(), 'product_tab_priority', true),
                'content'  => get_the_content(),
            ], hithean_pcn_tab_nav_meta_fields(get_the_ID()));
        }
        wp_reset_postdata();
    }


    // Add custom field tabs
    // Define your custom fields, tab titles, and their priorities
    $custom_fields = array(
        'product_info_faq' => array('title' => 'Câu hỏi thường gặp', 'priority' => 20),
        'product_info_hdsd' => array('title' => 'Hướng dẫn sử dụng', 'priority' => 15),
        'product_info_thanh_phan' => array('title' => 'Thành phần', 'priority' => 10),
        'product_info_ho_so_phap_ly' => array('title' => 'Hồ sơ sản phẩm', 'priority' => 30),
    );

    foreach ($custom_fields as $field_key => $info) {
        $field_value = get_post_meta($product->get_id(), $field_key, true);

        // This legacy field also accepts the IVAR embed snippet. Do not run a
        // second copy of a script inside the old product tab (or display a
        // malformed script there); the mobile proof dialog owns that UI.
        if ($field_key === 'product_info_ho_so_phap_ly'
            && preg_match('~(?:<|&lt;)\s*(?:script|iframe)\b~i', (string) $field_value)) {
            continue;
        }

        if (!empty($field_value)) {
            $slug = generate_slug($info['title']);
            $tabs[$slug] = array(
                'id'       => 'tab-' . $slug,
                'title'    => $info['title'],
                'meta_key' => $field_key,
                'callback' => 'display_custom_product_field_tab_content',
                'priority' => $info['priority'],
            );
        }
    }

    // Add tabs based on thuong-hieu or products assigned to the tab
    $terms_thuong_hieu = wp_get_post_terms($product->get_id(), 'thuong-hieu', ['fields' => 'ids']);

    $meta_query = ['relation' => 'OR'];
    if (!empty($terms_thuong_hieu)) {
        $meta_query[] = [
            'key'     => 'product_tab_thuong_hieu',
            'value'   => $terms_thuong_hieu,
            'compare' => 'IN',
        ];
    }
    $meta_query[] = [
        'key'     => 'product_tab_products',
        'value'   => '"' . $product->get_id() . '"',
        'compare' => 'LIKE',
    ];

    $assigned_tabs_custom = new WP_Query([
        'post_type'      => 'product-tab',
        'meta_query'     => $meta_query,
        'posts_per_page' => -1,
    ]);

    if ($assigned_tabs_custom->have_posts()) {
        while ($assigned_tabs_custom->have_posts()) {
            $assigned_tabs_custom->the_post();
            $slug = generate_slug(get_the_title());
            $tabs[$slug] = array_merge([
                'id'       => 'tab-' . $slug,
                'title'    => get_the_title(),
                'callback' => 'display_product_tab_content',
                'priority' => (int) get_post_meta(get_the_ID(), 'product_tab_priority', true),
                'content'  => get_the_content(),
            ], hithean_pcn_tab_nav_meta_fields(get_the_ID()));
        }
        wp_reset_postdata();
    }

    // Add Thương hiệu tab
    $thuong_hieu_term = wp_get_post_terms($product->get_id(), 'thuong-hieu');
    if (!is_wp_error($thuong_hieu_term) && !empty($thuong_hieu_term)) {
        $thuong_hieu_description = term_description($thuong_hieu_term[0]->term_id, 'thuong-hieu');
        if (!empty($thuong_hieu_description)) {
            $tabs['thuong-hieu'] = array(
                'id'       => 'tab-thuong-hieu',
                'title'    => 'Thương hiệu',
                'callback' => 'display_thuong_hieu_tab_content',
                'priority' => 35,
            );
        }
    }

    /*
    // Check if there are any points of sale linked to the product
    if (has_points_of_sale($product->get_id(), 'offline')) {
        $tabs['diem_ban_gan_ban'] = [
            'title'    => __('Điểm bán gần bạn', 'hithean.com'),
            'priority' => 42,
            'callback' => 'diem_ban_gan_ban_tab_content',
        ];
    }

    if (has_points_of_sale($product->get_id(), 'ecommerce')) {
        $tabs['mua_hang_online'] = [
            'title'    => __('Mua hàng online', 'hithean.com'),
            'priority' => 41,
            'callback' => 'mua_hang_online_tab_content',
        ];
    }
*/

    if (isset($tabs['description'])) {
        $tabs['description']['priority'] = 1;
    }

    return $tabs;
}

function display_custom_product_field_tab_content($key, $tab)
{
    global $product;
    $meta_key = isset($tab['meta_key']) ? $tab['meta_key'] : $key;
    $field_value = get_post_meta($product->get_id(), $meta_key, true);
    if (!empty($field_value)) {
        echo '<div class="tab-content">' . wpautop(do_shortcode($field_value)) . '</div>';  // Process shortcodes and format text
    }
}


function display_product_tab_content($key, $tab)
{
    echo '<div class="tab-content">' . wpautop(do_shortcode($tab['content'])) . '</div>';
}

function display_thuong_hieu_tab_content()
{
    global $product;
    $thuong_hieu_term = wp_get_post_terms($product->get_id(), 'thuong-hieu');
    if (!is_wp_error($thuong_hieu_term) && !empty($thuong_hieu_term)) {
        $thuong_hieu_description = term_description($thuong_hieu_term[0]->term_id, 'thuong-hieu');
        echo '<div class="tab-content">' . wpautop(do_shortcode($thuong_hieu_description)) . '</div>';  // Process shortcodes and format text
    }
}

/*---------------------------------------*\
  STICKY ADD TO CART BAR (MOBILE)
\*---------------------------------------*/

add_action('wp_footer', 'hithean_sticky_atc_js');

function hithean_sticky_atc_js()
{
    if (!is_singular('product')) {
        return;
    }

    $product = wc_get_product((int) get_queried_object_id());
    if (hithean_stock_notify_state($product) !== '') {
        hithean_stock_notify_render($product);
        return;
    }
    if (!$product instanceof WC_Product || !$product->is_type(['simple', 'variable']) || !$product->is_purchasable() || !$product->is_in_stock()) {
        return;
    }

    $max      = $product->get_max_purchase_quantity();
    $max_attr = $max > 0 ? $max : 9999;
    $btn_text = esc_html($product->single_add_to_cart_text());
    ?>
    <div class="woocommerce sticky-atc-bar" aria-label="Thêm vào giỏ hàng">
        <div class="quantity sticky-atc-bar__qty">
            <input class="input-text qty text sticky-atc-bar__qty-input" type="number" inputmode="numeric" aria-label="<?php esc_attr_e('Số lượng sản phẩm', 'hithean.com'); ?>" step="1" value="1" min="1" max="<?php echo esc_attr($max_attr); ?>" />
        </div>
        <button class="single_add_to_cart_button button alt sticky-atc-bar__btn" type="button"><span><?php echo $btn_text; ?></span><small data-purchase-sticky-subtotal></small></button>
    </div>
    <?php // Quantity/validation synchronization is in assets/product-purchase.js. ?>
    <?php
}

/*---------------------------------------*\
  NÚT "MUA TẠI SHOPEE" — ECOM BUY BUTTON + MODAL
\*---------------------------------------*/

function hithean_ecom_get_channels(int $product_id): array
{
    $csv = trim((string) get_post_meta($product_id, 'product_ecom_channels_csv', true));
    if ($csv === '') return [];

    $channels = [];
    foreach (preg_split('/\R/', $csv) as $line) {
        $line = trim($line);
        if ($line === '') continue;

        $row = str_getcsv($line);
        if (count($row) < 4) continue;

        $store_name = sanitize_text_field(trim((string) $row[0]));
        $link       = esc_url_raw(trim((string) $row[3]));
        $scheme     = strtolower((string) wp_parse_url($link, PHP_URL_SCHEME));

        if ($store_name === '' || $link === '' || !in_array($scheme, ['http', 'https'], true)) continue;

        $platform = strtolower(trim((string) $row[2]));

        $channels[] = [
            'store_name' => $store_name,
            'short_desc' => sanitize_text_field(trim((string) $row[1])),
            'platform'   => in_array($platform, ['shopee', 'tiktok'], true) ? $platform : 'shopee',
            'link'       => $link,
        ];
    }

    return $channels;
}

function hithean_ecom_button_should_show(int $product_id): bool
{
    $rules = get_option('hithean_ecom_button_rules', []);

    if (empty($rules['enabled'])) {
        return false;
    }

    $product_ids = array_map('intval', $rules['product_ids'] ?? []);
    if (in_array($product_id, $product_ids, true)) {
        return true;
    }

    $categories = array_map('intval', $rules['categories'] ?? []);
    if ($categories && has_term($categories, 'product_cat', $product_id)) {
        return true;
    }

    $tags = array_map('intval', $rules['tags'] ?? []);
    if ($tags && has_term($tags, 'product_tag', $product_id)) {
        return true;
    }

    $keywords = $rules['keywords'] ?? [];
    if ($keywords) {
        $title = mb_strtolower(get_the_title($product_id));
        foreach ($keywords as $keyword) {
            $keyword = mb_strtolower(trim((string) $keyword));
            if ($keyword !== '' && mb_strpos($title, $keyword) !== false) {
                return true;
            }
        }
    }

    return false;
}

add_action('hithean_after_product_chat_cta', 'hithean_render_ecom_buy_button');

function hithean_render_ecom_buy_button()
{
    global $product;

    if (!$product instanceof WC_Product) {
        return;
    }

    $product_id = $product->get_id();
    $channels   = hithean_ecom_get_channels($product_id);

    if (empty($channels) || !hithean_ecom_button_should_show($product_id)) {
        return;
    }

    $modal_id = 'ecom-buy-modal-' . $product_id;
    ?>
    <style>
    .button--shopee-buy {
        width: 235px;
        max-width: 100%;
        background: #ee4d2d;
        border: 2px solid #ee4d2d;
        color: #fff !important;
    }
    .button--shopee-buy:hover {
        background: #d8431f;
        border-color: #d8431f;
        color: #fff !important;
    }
    .ecom-buy-modal {
        position: fixed;
        inset: 0;
        z-index: 100000;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .ecom-buy-modal[hidden] { display: none; }
    .ecom-buy-modal__backdrop {
        position: absolute;
        inset: 0;
        background: rgba(0, 0, 0, .55);
    }
    .ecom-buy-modal__panel {
        position: relative;
        background: #fff;
        border-radius: 8px;
        padding: 24px;
        width: 90%;
        max-width: 420px;
        max-height: 80vh;
        overflow: auto;
    }
    .ecom-buy-modal__close {
        position: absolute;
        top: 8px;
        right: 12px;
        background: none;
        border: none;
        font-size: 24px;
        line-height: 1;
        cursor: pointer;
    }
    .ecom-buy-modal__title {
        margin: 0 0 4px;
    }
    .ecom-buy-modal__desc {
        margin: 0 0 16px;
        font-size: 13px;
        color: #666;
    }
    .ecom-buy-card {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 12px 0;
        border-top: 1px solid #eee;
    }
    .ecom-buy-card:first-child { border-top: none; }
    .ecom-buy-card__store {
        margin: 0;
        font-weight: 600;
    }
    .ecom-buy-card__desc {
        margin: 4px 0 0;
        font-size: 13px;
        color: #666;
    }
    .ecom-buy-card__cta {
        flex-shrink: 0;
        display: inline-block;
        padding: 8px 16px;
        border-radius: 4px;
        color: #fff !important;
        text-decoration: none;
        font-weight: 600;
        white-space: nowrap;
    }
    .ecom-buy-card__cta--shopee {
        background: #ee4d2d;
    }
    .ecom-buy-card__cta--tiktok {
        background: #000;
        box-shadow: inset 3px 0 0 #fe2c55, inset -3px 0 0 #25f4ee;
    }
    </style>

    <button type="button" class="button--shopee-buy ecom-buy-trigger" data-ecom-modal="#<?php echo esc_attr($modal_id); ?>">
        <?php esc_html_e('Mua tại Shopee', 'hithean.com'); ?>
        <?php do_action('hithean_ecom_buy_button_inner', $product_id); ?>
    </button>

    <div id="<?php echo esc_attr($modal_id); ?>" class="ecom-buy-modal" hidden>
        <div class="ecom-buy-modal__backdrop"></div>
        <div class="ecom-buy-modal__panel">
            <button type="button" class="ecom-buy-modal__close" aria-label="<?php esc_attr_e('Đóng', 'hithean.com'); ?>">&times;</button>
            <h3 class="ecom-buy-modal__title"><?php esc_html_e('Chọn kênh mua hàng', 'hithean.com'); ?></h3>
            <?php
            $modal_desc = trim((string) get_post_meta($product_id, 'product_ecom_modal_desc', true));
            if ($modal_desc === '') {
                $modal_desc = hithean_ecom_modal_default_desc();
            }
            ?>
            <p class="ecom-buy-modal__desc"><?php echo esc_html($modal_desc); ?></p>
            <?php do_action('hithean_ecom_modal_after_desc', $product_id); ?>
            <?php foreach ($channels as $channel):
                $platform = in_array($channel['platform'] ?? '', ['shopee', 'tiktok'], true) ? $channel['platform'] : 'shopee';
                ?>
                <div class="ecom-buy-card">
                    <div class="ecom-buy-card__info">
                        <p class="ecom-buy-card__store"><?php echo esc_html($channel['store_name']); ?></p>
                        <?php if (!empty($channel['short_desc'])): ?>
                            <p class="ecom-buy-card__desc"><?php echo esc_html($channel['short_desc']); ?></p>
                        <?php endif; ?>
                        <?php do_action('hithean_ecom_card_after_info', $channel, $product_id); ?>
                    </div>
                    <a href="<?php echo esc_url($channel['link']); ?>" target="_blank" rel="noopener" class="ecom-buy-card__cta ecom-buy-card__cta--<?php echo esc_attr($platform); ?>">
                        <?php esc_html_e('Mua ngay', 'hithean.com'); ?>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}

add_action('wp_footer', 'hithean_ecom_buy_modal_js');

function hithean_ecom_buy_modal_js()
{
    if (!is_singular('product')) {
        return;
    }
    ?>
    <script>
    jQuery(function($) {
        $('.ecom-buy-trigger').on('click', function() {
            var $modal = $($(this).data('ecom-modal'));
            if ($modal.length) $modal.removeAttr('hidden');
        });

        $('.ecom-buy-modal__backdrop, .ecom-buy-modal__close').on('click', function() {
            $(this).closest('.ecom-buy-modal').attr('hidden', 'hidden');
        });

        $(document).on('keyup', function(e) {
            if (e.key === 'Escape') {
                $('.ecom-buy-modal').attr('hidden', 'hidden');
            }
        });
    });
    </script>
    <?php
}

/*---------------------------------------*\
  NÚT KIỂM NGHIỆM / HỒ SƠ PHÁP LÝ (mã nhúng IVAR)
  Nằm ngay trên nút "Xem bảng dinh dưỡng", sau nút Thêm vào giỏ (mobile: sau khối
  freeship, nút Thêm vào giỏ trong trang bị ẩn vì đã có sticky bar):
  Kiểm nghiệm → Hồ sơ pháp lý → Xem bảng dinh dưỡng → Chat.
  Mục "Hồ sơ & kiểm nghiệm" trong thanh sticky desktop và menu Chi tiết SP
  (product-navigation.php) chạy bản script riêng trong popup; cả hai theo cùng
  cài đặt hithean_pcn_can_view_proof_embeds().
  Module này nạp trên 'wp' (PHP_INT_MAX - 1), sau snippet remove_action của trang
  hướng dẫn Nutrition Label — nút dinh dưỡng đã bị gỡ thì giữ nguyên là gỡ.
\*---------------------------------------*/

$hithean_trust_ctas_with_nutrition = remove_action('hithean_before_product_chat_ctas', 'hithean_render_product_nutrition_label', 10);
add_action('hithean_before_product_chat_ctas', static function () use ($hithean_trust_ctas_with_nutrition): void {
    hithean_render_product_trust_ctas($hithean_trust_ctas_with_nutrition);
}, 10, 0);

function hithean_render_product_trust_ctas(bool $with_nutrition): void
{
    global $product;

    $product_id = $product instanceof WC_Product ? $product->get_id() : (int) get_queried_object_id();
    $proof_scripts = hithean_pcn_can_view_proof_embeds() ? hithean_proof_cache_markup($product_id) : [];

    if (!$proof_scripts) {
        if ($with_nutrition) {
            hithean_render_product_nutrition_label();
        }
        return;
    }
    ?>
    <?php
    // Thanh gộp mở popup "Hồ sơ & kiểm nghiệm" của product-navigation (data-pcn-proof-toggle: product-navigation.js
    // gắn sự kiện + chỉ hiện khi có hồ sơ). Popup chỉ in ở wp_footer khi menu có ≥2 mục — lúc render summary chưa
    // biết (tab chưa build; KHÔNG gọi hithean_pcn_get_items() ở đây: nó cache kết quả rỗng và làm mất cả menu).
    // Nên in cả thanh lẫn 2 widget; CSS :has(#pcn-proof-dialog) chọn hiện cái nào, JS gỡ phần thừa.
    $labels = array_values(array_filter([
        !empty($proof_scripts['qc']) ? 'Kiểm nghiệm độc lập' : '',
        !empty($proof_scripts['legal']) ? 'Hồ sơ công bố' : '',
    ]));
    ?>
    <div class="product-trust-ctas">
        <button type="button" class="hithean-offers-trigger hithean-trust-trigger" data-pcn-proof-toggle data-pcn-proof-entry hidden aria-haspopup="dialog" aria-controls="pcn-proof-dialog">
            <span class="hithean-offers-trigger__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2.5 4 5.5v6c0 5 3.4 8.9 8 10 4.6-1.1 8-5 8-10v-6l-8-3Z"/><path d="m8.5 12 2.5 2.5 4.5-5"/></svg></span>
            <span class="hithean-offers-trigger__text"><strong>Hồ sơ pháp lý &amp; Kiểm nghiệm chất lượng</strong><small><?php echo esc_html(implode(' · ', $labels)); ?></small></span>
            <span class="hithean-offers-trigger__more" aria-hidden="true">Xem ›</span>
        </button>
        <?php foreach (['qc', 'legal'] as $kind) : if (empty($proof_scripts[$kind])) continue; ?>
            <div class="product-trust-ctas__embed product-trust-ctas__embed--<?php echo esc_attr($kind); ?>"><?php echo $proof_scripts[$kind]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IVAR HTML fetched from the allowlisted host, or the rebuilt script. ?></div>
        <?php endforeach; ?>
        <?php if ($with_nutrition) hithean_render_product_nutrition_label(); ?>
    </div>
    <style>
        .product-trust-ctas { display: flex; flex-direction: column; gap: 10px; margin: 10px 0; }
        .product-trust-ctas .product-nutrition-label { margin: 0 !important; }
        .product-trust-ctas__embed { display: flex; justify-content: center; min-width: 0; }
        /* IVAR scripts gỡ host khi không có hồ sơ công khai: không chừa khoảng trống. */
        .product-trust-ctas__embed:not(:has(.ivar-qc-widget-host, .ivar-legal-host)) { display: none; }
        /* Badge IVAR nằm trong shadow DOM (max-width: 100%): giới hạn qua host.
           !important vì qc-embed.js đặt max-width inline cho host. */
        .product-trust-ctas .ivar-qc-widget-host { max-width: min(400px, 100%) !important; }
        @media (min-width: 769px) { .product-trust-ctas__embed { justify-content: flex-start; } }
        body:has(#pcn-proof-dialog) .product-trust-ctas__embed { display: none !important; }
        body:not(:has(#pcn-proof-dialog)) .product-trust-ctas .hithean-trust-trigger { display: none !important; }
    </style>
    <?php
}

// Unset tabs
function unset_tabs($tabs)
{
    unset($tabs['reviews']);               // Remove the reviews tab
    unset($tabs['additional_information']);   // Remove the additional information tab

    return $tabs;
}
add_filter('woocommerce_product_tabs', 'unset_tabs', 98);
