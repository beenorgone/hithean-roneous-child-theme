<?php
/**
 * Giả lập tối thiểu WordPress + WooCommerce để render thật [anc_product_switcher] / [anc_product_card]
 * ngoài WordPress — dùng cho tests/anc-product-cards.php và bản preview landing (theanmarket tools/landing-preview.php).
 * GIỐNG HỆT hithean ↔ theanmarket (chép bằng hithean tools/anc-landing-sync.php).
 *
 * Khai SP:   anc_fixture_product([...])  — xem khoá mặc định trong WC_Product::__construct().
 * Biến thể:  'type' => 'variation', 'parent' => id cha, 'attrs' => ['attribute_pa_vi' => 'socola'].
 */

if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
if (!defined('OBJECT')) define('OBJECT', 'OBJECT');

$GLOBALS['anc_fx'] = ['products' => [], 'terms' => [], 'shortcodes' => [], 'actions' => [], 'can_edit' => false, 'images' => [], 'site' => 'https://example.test'];

/* ---------- Shortcode engine (theo wp-includes/shortcodes.php) ---------- */
function add_shortcode($tag, $cb) { $GLOBALS['anc_fx']['shortcodes'][$tag] = $cb; }
function shortcode_exists($tag) { return isset($GLOBALS['anc_fx']['shortcodes'][$tag]); }
function get_shortcode_regex($tagnames = null) {
    $tagnames = $tagnames ?: array_keys($GLOBALS['anc_fx']['shortcodes']);
    $tagregexp = implode('|', array_map('preg_quote', $tagnames));
    return '\\[(\\[?)(' . $tagregexp . ')(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
}
function shortcode_parse_atts($text) {
    $atts = [];
    $pattern = '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*\'([^\']*)\'(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|\'([^\']*)\'(?:\s|$)|(\S+)(?:\s|$)/';
    $text = preg_replace("/[\x{00a0}\x{200b}]+/u", ' ', (string) $text);
    if (preg_match_all($pattern, $text, $match, PREG_SET_ORDER)) {
        foreach ($match as $m) {
            if (!empty($m[1])) $atts[strtolower($m[1])] = stripcslashes($m[2]);
            elseif (!empty($m[3])) $atts[strtolower($m[3])] = stripcslashes($m[4]);
            elseif (!empty($m[5])) $atts[strtolower($m[5])] = stripcslashes($m[6]);
            elseif (isset($m[7]) && $m[7] !== '') $atts[] = stripcslashes($m[7]);
            elseif (isset($m[8]) && $m[8] !== '') $atts[] = stripcslashes($m[8]);
            elseif (isset($m[9])) $atts[] = stripcslashes($m[9]);
        }
    } else {
        $atts = ltrim($text);
    }
    return $atts;
}
function shortcode_atts($pairs, $atts, $shortcode = '') {
    $atts = (array) $atts; $out = [];
    foreach ($pairs as $name => $default) $out[$name] = array_key_exists($name, $atts) ? $atts[$name] : $default;
    return $out;
}
function do_shortcode($content) {
    if (strpos((string) $content, '[') === false || !$GLOBALS['anc_fx']['shortcodes']) return (string) $content;
    return preg_replace_callback('/' . get_shortcode_regex() . '/', static function ($m) {
        if ($m[1] === '[' && $m[6] === ']') return substr($m[0], 1, -1);
        $atts = shortcode_parse_atts($m[3]);
        $cb = $GLOBALS['anc_fx']['shortcodes'][$m[2]];
        return $m[1] . call_user_func($cb, is_array($atts) ? $atts : [], $m[5] ?? null, $m[2]) . $m[6];
    }, (string) $content);
}

/* ---------- WP helpers ---------- */
function add_action(...$a) { $GLOBALS['anc_fx']['actions'][] = $a; }
function add_filter(...$a) { $GLOBALS['anc_fx']['actions'][] = $a; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw($s) { return (string) $s; }
function wp_kses_post($s) { return (string) $s; }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
function sanitize_title($s) { return trim(preg_replace('/[^a-z0-9_-]+/', '-', strtolower((string) $s)), '-'); }
function sanitize_html_class($s) { return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $s); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function absint($n) { return abs((int) $n); }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function admin_url($p = '') { return $GLOBALS['anc_fx']['site'] . '/wp-admin/' . $p; }
function current_user_can($cap) { return $GLOBALS['anc_fx']['can_edit']; }
function get_permalink($id) {
    $p = $GLOBALS['anc_fx']['products'][$id] ?? null;
    if ($p instanceof WC_Product_Variation) {
        return get_permalink($p->get_parent_id()) . '?' . http_build_query(array_filter($p->get_variation_attributes()));
    }
    return $GLOBALS['anc_fx']['site'] . '/san-pham/' . ($p ? $p->slug : 'x' . $id) . '/';
}
function get_page_by_path($slug, $o = null, $type = 'page') {
    foreach ($GLOBALS['anc_fx']['products'] as $p) if ($p->slug === $slug) return (object) ['ID' => $p->get_id()];
    return null;
}
function wp_get_attachment_image_url($id, $size = 'full') { return $GLOBALS['anc_fx']['images'][$id] ?? ($id ? 'https://placehold.co/600x600?text=img' . (int) $id : false); }
function wp_get_attachment_url($id) { return wp_get_attachment_image_url($id); }
function has_term($term, $tax, $id) { return false; }
function taxonomy_exists($t) { return strpos((string) $t, 'pa_') === 0; }
function wc_get_product_terms($id, $tax, $args = []) { return $GLOBALS['anc_fx']['terms'][$tax] ?? []; }
function wc_variation_attribute_name($name) { return 'attribute_' . sanitize_title($name); }
function wc_attribute_label($name, $product = null) {
    return ['pa_vi' => 'Vị', 'pa_huong-vi' => 'Hương vị', 'pa_khoi-luong' => 'Khối lượng'][$name] ?? $name;
}
function wc_price($n) { return '<span class="woocommerce-Price-amount amount"><bdi>' . number_format((float) $n, 0, ',', '.') . '&nbsp;<span class="woocommerce-Price-currencySymbol">₫</span></bdi></span>'; }
function wc_get_cart_url() { return $GLOBALS['anc_fx']['site'] . '/gio-hang/'; }
function wc_get_product($id) { return $GLOBALS['anc_fx']['products'][(int) $id] ?? false; }
function wc_get_product_id_by_sku($sku) {
    foreach ($GLOBALS['anc_fx']['products'] as $p) if ($p->sku !== '' && $p->sku === $sku) return $p->get_id();
    return 0;
}

/** Khai thuộc tính taxonomy: anc_fixture_terms('pa_vi', ['socola' => 'Sô cô la', ...]) (giữ thứ tự). */
function anc_fixture_terms(string $tax, array $terms): void {
    $GLOBALS['anc_fx']['terms'][$tax] = array_map(static fn($slug, $name) => (object) ['slug' => $slug, 'name' => $name], array_keys($terms), $terms);
}

class WC_Product {
    public $data;
    public $slug;
    public $sku;
    public function __construct(array $d) {
        $this->data = $d + [
            'id' => 0, 'type' => 'simple', 'name' => '', 'slug' => '', 'sku' => '', 'price' => 0, 'regular' => 0, 'sale' => 0,
            'stock_status' => 'instock', 'backorders' => 'no', 'qty' => null, 'manage' => false, 'image' => 0, 'gallery' => [],
            'status' => 'publish', 'visible' => true, 'parent' => 0, 'attrs' => [], 'children' => [], 'variation_attributes' => [],
        ];
        $this->slug = $this->data['slug'] ?: sanitize_title($this->data['name']);
        $this->sku = (string) $this->data['sku'];
    }
    public function get_id() { return (int) $this->data['id']; }
    public function get_name() { return $this->data['name']; }
    public function get_sku() { return $this->sku; }
    public function get_type() { return $this->data['type']; }
    public function is_type($t) { return in_array($this->data['type'], (array) $t, true); }
    public function get_status() { return $this->data['status']; }
    public function get_post_password() { return ''; }
    public function get_image_id() { return (int) $this->data['image']; }
    public function get_gallery_image_ids() { return $this->data['gallery']; }
    public function get_price() { return $this->data['price']; }
    public function get_regular_price() { return $this->data['regular'] ?: $this->data['price']; }
    public function get_sale_price() { return $this->data['sale']; }
    public function is_on_sale() { return $this->data['sale'] > 0 && $this->data['sale'] < $this->get_regular_price(); }
    public function get_stock_status() { return $this->data['stock_status']; }
    public function get_backorders() { return $this->data['backorders']; }
    public function managing_stock() { return (bool) $this->data['manage']; }
    public function get_stock_quantity() { return $this->data['qty']; }
    public function backorders_allowed() { return in_array($this->data['backorders'], ['yes', 'notify'], true); }
    public function backorders_require_notification() { return $this->data['backorders'] === 'notify'; }
    /** Như Woo: instock + onbackorder đều là "in stock". */
    public function is_in_stock() { return $this->data['stock_status'] !== 'outofstock'; }
    public function get_children() { return $this->data['children']; }
    public function get_variation_attributes() { return $this->data['variation_attributes']; }
    public function get_parent_id() { return (int) $this->data['parent']; }
}
class WC_Product_Variation extends WC_Product {
    public function variation_is_visible() { return (bool) $this->data['visible']; }
    public function get_variation_attributes() { return $this->data['attrs']; }
    public function get_image_id() { return (int) ($this->data['image'] ?: wc_get_product($this->data['parent'])->get_image_id()); }
}

/** Khai 1 SP. SP biến thể: truyền 'variations' => [[attrs, price, stock_status, backorders, image?], ...]. */
function anc_fixture_product(array $d): WC_Product {
    $variations = $d['variations'] ?? [];
    unset($d['variations']);
    if ($variations) {
        $d['type'] = 'variable';
        $d['children'] = [];
        $attr_values = [];
        foreach ($variations as $i => $v) {
            $vid = $d['id'] * 100 + $i + 1;
            $d['children'][] = $vid;
            foreach ($v['attrs'] as $key => $value) $attr_values[substr($key, 10)][$value] = true;
            $GLOBALS['anc_fx']['products'][$vid] = new WC_Product_Variation($v + ['id' => $vid, 'type' => 'variation', 'parent' => $d['id'], 'name' => $d['name']]);
        }
        $d['variation_attributes'] = array_map('array_keys', $attr_values);
        $prices = array_map(static fn($v) => $v['price'] ?? 0, $variations);
        $d['price'] = $d['price'] ?? min($prices);
        $sold = !array_filter($variations, static fn($v) => ($v['stock_status'] ?? 'instock') !== 'outofstock');
        $d['stock_status'] = $sold ? 'outofstock' : 'instock';
    }
    $product = new WC_Product($d);
    return $GLOBALS['anc_fx']['products'][$product->get_id()] = $product;
}
