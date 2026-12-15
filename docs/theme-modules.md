# Cấu trúc module và kiểm tra

Xem [kiến trúc](architecture.md) để tra route và cổng nạp. Xem [đối soát liên site](erp-mesh.md) khi sửa luồng kho chung.

## Nạp code

```
functions.php                 ← define HITHEAN_THEME_DIR, require bootstrap
custom-functions/bootstrap.php← CHỈ nạp file: core/* hạ tầng rồi core/module-loader.php (không viết hook ở đây)
custom-functions/core/admin.php        ← admin_enqueue_scripts: nạp file theo screen (danh sách/sửa đơn…)
custom-functions/core/module-loader.php← TOÀN BỘ logic what-loads-when
```

`module-loader.php`:
- `$general_includes` — nạp mọi request (thiếu file → `error_log` khi `WP_DEBUG`). Hook/filter mới luôn chạy → file riêng + khai ở đây.
- `tpc_loader_modules()` — mỗi module `['id', 'file', 'paths'|'path_groups'|'paths_filter', 'condition', 'shortcodes', 'ajax_actions', 'admin', 'cron_hooks']`.
  Front nạp ở `wp` khi khớp path / conditional tag / trang có shortcode (dò chuỗi, không dùng `has_shortcode`);
  AJAX nạp ở `init` priority 1 theo `ajax_actions`; `admin => true` nạp ngay khi include (không trong AJAX).
- Path group (`tpc_loader_path_groups()`): `tools` (/tien-ich, /tien-ich-admin), `compare`, `protein`, `anc_landing`.
- **Thêm AJAX action mới thì phải khai vào `ajax_actions` của module**, nếu không handler không được nạp.

## Cấu trúc `custom-functions/`

```
core/          admin, module-loader, template-router, enqueue, ai-settings + ai-providers (Cài đặt ERP → AI),
               email-overrides, upload-guard, public-file-guard, site-guards (CSP cho hub nhúng /tien-ich-admin), vn-address, theme-code-cache, company-info-settings
woocommerce/
  orders/      orders-admin (cột Thao tác + modal thao tác nhanh hithean-order-*), order-actions-column,
               order-search (filter tìm mặc định của WC), order-universal-search (ô tìm đơn sticky — xem dưới),
               order-workspace (bảng điều phối ở trang sửa đơn), edit-order-page, order-metabox (field Meta Box order_*),
               order-status, order-number, order-auto-tasks, order-tracking, warehouse-export-workflow,
               order-creator/ (trang /tao-don/), payment-hub-link, hpos-order-check, order-admin-error-solver
  checkout/    bank-accounts (TK nhận tiền: BACS + eim; hithean_payment_qr_url…), checkout-page, thank-you-page,
               shortcode-bank-transfer-confirmation, shortcode-payment-pending-confirm
  products/    product-page, product-metabox, sales-count (+ -admin), product-navigation, add-to-cart-popup,
               product-archive-footer-menu, proof-embed-cache, product-nutrition-label…
shortcodes/    order-export-confirm (+ export-bulk-web), order-shipped, order-return-manager, product-compare(-ai), product-advisor + consult-flows,
               protein-calculator, anc-product-cards, anc-new-partner-offer, company-info, google-docs/sheet…
marketing/     offers/ (ưu đãi), lucky-wheel/, popup-widget, cro-landing-agent (chạy theo lịch, không chạy ở front),
               site-footer-menu + my-offers (thanh menu đáy toàn site + "Ưu đãi của tôi" — xem dưới)
auth/          email-login (OTP), firebase-sms-login, email-issue, email-tasks
integrations/  erp-mesh-adapter (plugin mcp-site-link), eim-order-shipper (filter eim: shipper, mã VĐ, meta xuất kho), plugin-devvn-ghtk-tweaks
admin/         shortcodes-guide, blogpost-metabox, plugins-page, editor-tools/
```

Ngoài ra: `pages/` (landing tĩnh: an-new-chapter*, doi-tac-yeast-hero, uu-dai, home), `templates/`, `plans/`, `docs/`, `TIL/`.

## Khác biệt với theanmarket (đọc khi port)

| | theanmarket | hithean |
|---|---|---|
| Meta vận hành đơn | `ship_code`, `shipper`, `export_date`, `paid_date`, `bank_account_received`, `handling_status` | Tiền tố `order_`: `order_ship_code`, `order_shipper` (select **nhiều giá trị**, mã `self/ghtk/ahamove/viettel`), `order_ship_date`, `order_paid_date`, `order_bank_account_received`, `order_handling_status`, `order_export_by`. Đơn cũ còn key không tiền tố → đọc `order_*` trước rồi fallback |
| Nút thao tác nhanh danh sách đơn | `thean-order-*` | `hithean-order-*`. 4 popup (thanh toán / khách XN COD / ảnh xuất kho / xác nhận XK) **dùng chung file** `orders/order-quick-modals.php` (`.thean-quick-modal`, giống hệt 2 site — khác biệt qua `thean_qm_site()`); popup hoàn hàng vẫn riêng (`.hithean-return-modal`) |
| Hàm màn danh sách đơn | `thean_order_admin_is_list_screen()` | `hithean_order_admin_is_list_screen()` |
| QR thanh toán | `thean_payment_qr_url()` + `thean_primary_bank_account()` (payment-bank-accounts.php) | `hithean_payment_qr_url()` + `hithean_primary_bank_account()` (bank-accounts.php, luôn nạp) |
| Nạp file | Cùng cấu trúc: `core/module-loader.php` + `core/admin.php`; thêm `core/request.php` (`child_theme_is_ajax_action`) + `erp/core/erp-loader.php` (gate ERP). AJAX ngoài tpc nạp bằng `child_theme_is_ajax_action([...])`; test `tests/bootstrap-ajax.php` | `core/admin.php` + `tpc_loader_modules()` |
| Kho | Có kho, trừ tồn | Không kho; plugin `mcp-site-link` ghi nhật ký phát sinh, Theanmarket trừ tồn hộ |
| Trợ lý hướng dẫn nhân sự | `staff-assistant/` code **giống hệt** 2 site (tự bỏ nguồn HDSD kho / Shopee khi không có file); riêng `knowledge/*.md` (không Anxu / Shopee). Xem [staff-assistant.md](staff-assistant.md) |

Mã đơn hiển thị giống nhau: ID + hậu tố (`thean_change_woocommerce_order_number()` ở order-number.php).
**Popup thao tác nhanh** (`orders/order-quick-modals.php`, chép y nguyên sang theanmarket): 4 modal riêng, khung lặp lại gom ở
`thean_qm_open()` / `thean_qm_close()`; TK nhận tiền lấy từ `thean_qm_bank_accounts()` (hithean_payment_bank_accounts → eim → BACS, luôn có
"tiền mặt") — **không viết cứng số TK**. Popup "📦 Ảnh xuất kho" (nút "Ảnh XK" luôn hiện ở cột Thao tác): ảnh đã up + AI + trạng thái xác nhận
(AJAX `thean_export_images_list`, cùng tên 2 site) + up thêm (popup không đóng, tải lại ảnh) + nút "✓ Xác nhận xuất kho".
Plugin hóa đơn VAT (eim) đọc meta xuất kho qua filter `eim_export_meta_map` / `eim_order_shipper_label` ở `integrations/eim-order-shipper.php`.
Nhãn đơn vị vận chuyển: **nguồn duy nhất** `hithean_shipper_labels()` / `hithean_order_shipper_names()` (`orders/order-shipper.php`) — metabox, eim, ô tìm đơn, trang xác nhận TT đều đọc từ đây.


## Màu

- Thương hiệu: **xanh dương đậm `#0047ba`** (`--default-color-dark-blue` ở `css/custom.css`), navy `#001f3f`,
  xanh lá `#00843d`, vàng `#fbb917`.
- `admin.css` (Material) ép mọi `.wp-core-ui .button` / `.button-primary`: chữ in hoa, `margin-bottom:10px`,
  màu `--md-primary`, tất cả `!important`. Component admin riêng nên dùng class nút riêng, không gắn `.button`.

## Test

Chạy thuần PHP, không cần WordPress: `php tests/<file>.php`
- `order-universal-search.php`, `export-bulk-web.php`, `lucky-wheel-coupon-lookup.php`, `offers-test.php`, `offers-lark-notify.php`, `offers-freshness.php`, `lark-core.php`, `warehouse-export-lark.php`,
  `offers-structured-test.php`, `landing-template-test.php`.
- `my-offers.php`, `loop-offers-button.php`, `loop-rule-price.php`, `offers-order.php`, `out-of-stock-loop.php` (SP hết hàng + không đặt trước ở danh sách: xếp cuối / ẩn — Cài đặt ERP → WooCommerce, option `hithean_oos_loop_mode` + ngoại lệ theo đường dẫn trang `hithean_oos_loop_rules` (`*` = cả nhánh); shortcode `[products het_hang="an|cuoi"]` đè cả hai); UI thanh đáy / "Ưu đãi của tôi": `node tests/site-footer-menu-ui.cjs` (cần jsdom).
- Popup thao tác nhanh (order-quick-modals.php): `node tests/order-quick-modals-ui.cjs` (cần jsdom + php).
- Sản phẩm - Tư vấn: `php tests/consult-flows.php`, `node tests/consult-tools-ui.cjs` (cần jsdom), `php tests/order-product-tools.php`.
- `create-order-ai-address.php` (quy đổi địa chỉ AI tạo đơn); UI popup "Chỉnh đơn" chế độ AI: `node tests/create-order-ai-ui.cjs` (cần jsdom).
