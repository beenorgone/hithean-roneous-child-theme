/**
 * node tests/anc-landing-ui.cjs — JS mua tại chỗ của landing (an-new-chapter.js, initBuyCards):
 * chọn vị/khối lượng đổi trạng thái + nút, làm mới kho qua anc_stock (card hết sạch xuống cuối),
 * thêm giỏ thành công / lỗi. Markup render thật bằng PHP (tests/fixtures/anc-wp-stubs.php).
 * GIỐNG HỆT hithean ↔ theanmarket (chép bằng hithean tools/anc-landing-sync.php).
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {JSDOM} = require('jsdom');

const root = path.resolve(__dirname, '..');
const script = fs.readFileSync(path.join(root, 'pages/an-new-chapter/an-new-chapter.js'), 'utf8');
const php = `
require 'tests/fixtures/anc-wp-stubs.php';
require 'custom-functions/shortcodes/shortcode-wc-product-field.php';
require 'custom-functions/shortcodes/shortcode-anc-product-cards.php';
if (is_file('custom-functions/woocommerce/products/stock-info.php')) { require 'custom-functions/woocommerce/products/stock-info.php'; }
else { function child_theme_product_stock_info(WC_Product $p): array {
    $s = !$p->is_in_stock() ? 'soldout' : ($p->backorders_require_notification() && (int) $p->get_stock_quantity() <= 0 ? 'preorder' : 'available');
    return ['state' => $s, 'class' => $s, 'label' => 'L-' . $s, 'desc' => 'D-' . $s]; } }
add_shortcode('product_nutrition_label', static fn() => '');
anc_fixture_terms('pa_vi', ['socola' => 'Sô cô la', 'vani' => 'Vani']);
anc_fixture_terms('pa_khoi-luong', ['375g' => '375g', '750g' => '750g']);
anc_fixture_product(['id' => 4, 'name' => 'Warrior Blend', 'sku' => 'SW-4', 'image' => 40, 'variations' => [
    ['attrs' => ['attribute_pa_vi' => 'socola', 'attribute_pa_khoi-luong' => '375g'], 'price' => 590000, 'stock_status' => 'outofstock'],
    ['attrs' => ['attribute_pa_vi' => 'socola', 'attribute_pa_khoi-luong' => '750g'], 'price' => 990000, 'stock_status' => 'onbackorder', 'backorders' => 'notify', 'qty' => 0],
    ['attrs' => ['attribute_pa_vi' => 'vani', 'attribute_pa_khoi-luong' => '375g'], 'price' => 590000, 'image' => 41],
]]);
anc_fixture_product(['id' => 6, 'name' => 'Lean', 'sku' => 'SW-6', 'price' => 800000]);
$html = do_shortcode('[anc_product_switcher id="sw" soldout_last="1"][anc_product_card sku="SW-4" card="wb" active="1" buy="cart"][anc_product_card sku="SW-6" card="lean" buy="cart"]<div class="tail">T</div>[/anc_product_switcher][anc_cart_fab]');
$soldout = child_theme_anc_buy_payload(wc_get_product(4));
foreach ($soldout['items'] as &$item) { $item['state'] = 'soldout'; $item['cta'] = child_theme_anc_buy_cta('soldout'); $item['label'] = 'X-soldout'; }
$soldout['soldout'] = true;
echo json_encode(['html' => $html, 'soldout' => $soldout, 'labels' => [
    'available' => child_theme_product_stock_info(new WC_Product([]))['label'],
    'preorder' => child_theme_product_stock_info(new WC_Product(['stock_status' => 'onbackorder', 'backorders' => 'notify', 'qty' => 0]))['label'],
    'soldout' => child_theme_product_stock_info(new WC_Product(['stock_status' => 'outofstock']))['label'],
]]);
`;
const fx = JSON.parse(execFileSync('php', ['-r', php], {cwd: root, encoding: 'utf8'}));
const tick = () => new Promise(resolve => setTimeout(resolve, 0));

async function setup(fetchImpl) {
    const dom = new JSDOM('<body>' + fx.html + '</body>', {runScripts: 'outside-only', url: 'https://example.test/sunwarrior-protein/'});
    const w = dom.window;
    w.matchMedia = () => ({matches: false, addEventListener() {}, addListener() {}});
    w.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
    w.scrollBy = () => {};
    w.requestAnimationFrame = cb => setTimeout(cb, 0);
    w.calls = [];
    w.fetch = (url, opts) => { w.calls.push({url: String(url), opts}); return Promise.resolve(fetchImpl(String(url), opts)); };
    w.console.warn = () => {};
    w.eval(script);
    w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
    for (let i = 0; i < 5; i++) await tick();
    return w;
}
const json = data => ({ok: true, status: 200, json: () => Promise.resolve(data)});
const stockFail = () => ({ok: false, status: 500, json: () => Promise.resolve({})});

(async () => {
    // 1. Chọn thuộc tính (làm mới kho lỗi → giữ trạng thái render sẵn).
    let w = await setup(stockFail);
    let d = w.document;
    const wb = d.querySelector('.anc-pf-panel[data-card="wb"]');
    const stock = () => wb.querySelector('[data-anc-stock]');
    const btn = () => wb.querySelector('[data-anc-add]');
    const opt = (key, value) => wb.querySelector(`[data-anc-attr="${key}"] .anc-pf-variant[data-value="${value}"]`);
    assert.equal(stock().querySelector('.anc-pf-stock__label').textContent, fx.labels.available, 'Mặc định: vani 375g còn hàng');
    assert.equal(btn().textContent, 'Thêm vào giỏ');
    assert(opt('attribute_pa_vi', 'socola').classList.contains('is-soldout'), 'Sô cô la 375g hết → nút vị gạch');
    assert(opt('attribute_pa_khoi-luong', '750g').classList.contains('is-none'), '750g không có với vani → mờ');

    opt('attribute_pa_vi', 'socola').click();
    assert.equal(stock().className, 'anc-pf-stock is-soldout');
    assert.equal(stock().querySelector('.anc-pf-stock__label').textContent, fx.labels.soldout);
    assert.equal(btn().getAttribute('aria-disabled'), 'true', 'Hết hàng → nút khoá');
    assert.equal(btn().textContent, 'Hết hàng');

    opt('attribute_pa_khoi-luong', '750g').click();
    assert.equal(stock().querySelector('.anc-pf-stock__label').textContent, fx.labels.preorder, 'Sô cô la 750g đặt trước');
    assert.equal(btn().textContent, 'Đặt trước');
    assert.equal(btn().getAttribute('data-product-id'), '402');
    assert(!btn().hasAttribute('aria-disabled'));
    assert(wb.querySelector('[data-anc-price]').textContent.includes('990.000'), 'Giá theo biến thể');

    opt('attribute_pa_vi', 'vani').click();
    assert.equal(btn().getAttribute('data-product-id'), '403', 'Vani + 750g không có → tự về vani 375g');
    assert(opt('attribute_pa_khoi-luong', '375g').classList.contains('is-active'));
    assert(wb.querySelector('.anc-gallery-main') === null || wb.querySelector('.anc-gallery-main').getAttribute('src').includes('img41'), 'Ảnh theo biến thể');

    // 2. Làm mới kho: Warrior Blend hết sạch → xuống cuối, card còn bán mở; số món trong giỏ hiện.
    w = await setup(url => url.includes('action=anc_stock')
        ? json({success: true, data: {products: {4: fx.soldout}, cart_count: 2}})
        : json({}));
    d = w.document;
    const order = [...d.querySelectorAll('.anc-pf-panels > .anc-pf-panel')].map(p => p.getAttribute('data-card'));
    assert.deepEqual(order, ['lean', 'wb'], 'Hết sạch sau làm mới → xuống cuối');
    assert.equal(d.querySelector('.anc-pf-panels').lastElementChild.className, 'tail', 'Nội dung đuôi giữ cuối');
    assert.deepEqual([...d.querySelectorAll('.anc-pf-thumbnav .anc-pf-chip')].map(c => c.getAttribute('data-card')), ['lean', 'wb']);
    assert(d.querySelector('.anc-pf-panel[data-card="lean"]').classList.contains('is-active'), 'Card còn bán được mở thay');
    assert.equal(d.querySelector('[data-anc-cart-count]').textContent, '2');
    assert(!d.querySelector('[data-anc-cart-count]').hidden);
    assert(w.calls[0].url.startsWith('https://example.test/wp-admin/admin-ajax.php?action=anc_stock&ids='), 'Gọi anc_stock qua admin-ajax');

    // 3. Thêm giỏ thành công (không jQuery) → báo trong card + làm mới số giỏ.
    w = await setup(url => url.includes('wc-ajax=add_to_cart')
        ? json({fragments: {'div.widget_shopping_cart_content': '<div class="widget_shopping_cart_content">1</div>'}, cart_hash: 'h'})
        : json({success: true, data: {products: {}, cart_count: 1}}));
    d = w.document;
    d.querySelector('.anc-pf-panel[data-card="wb"] [data-anc-add]').click();
    for (let i = 0; i < 6; i++) await tick();
    const post = w.calls.find(c => c.url.includes('wc-ajax=add_to_cart'));
    assert(post && post.opts.method === 'POST' && String(post.opts.body).includes('product_id=403'), 'POST thêm biến thể đang chọn');
    const msg = d.querySelector('.anc-pf-panel[data-card="wb"] [data-anc-buy-msg]');
    assert(!msg.hidden && msg.textContent.includes('Đã thêm'));
    assert.equal(w.calls.filter(c => c.url.includes('anc_stock')).length, 2, 'Sau khi thêm giỏ làm mới kho + số giỏ');

    // 4. Thêm giỏ lỗi → báo lỗi kèm link trang SP; nút Hết hàng không gửi gì.
    w = await setup(url => url.includes('wc-ajax=add_to_cart') ? json({error: true, product_url: 'x'}) : stockFail());
    d = w.document;
    d.querySelector('.anc-pf-panel[data-card="lean"] [data-anc-add]').click();
    for (let i = 0; i < 6; i++) await tick();
    const err = d.querySelector('.anc-pf-panel[data-card="lean"] [data-anc-buy-msg]');
    assert(!err.hidden && err.querySelector('a').getAttribute('href').includes('/san-pham/lean/'), 'Lỗi → link trang sản phẩm');
    const before = w.calls.length;
    d.querySelector('.anc-pf-panel[data-card="wb"] [data-anc-attr="attribute_pa_vi"] .anc-pf-variant[data-value="socola"]').click();
    d.querySelector('.anc-pf-panel[data-card="wb"] [data-anc-add]').click();
    await tick();
    assert.equal(w.calls.length, before, 'Biến thể hết hàng: bấm nút không gửi yêu cầu');

    console.log('PASS: anc-landing-ui');
})().catch(err => { console.error(err); process.exit(1); });
