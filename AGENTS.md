<!-- Bản chép của CLAUDE.md, sinh bởi tools/docs-sync.php — sửa CLAUDE.md, đừng sửa file này. -->

# Hi The An — Roneous Child Theme

<!-- CODING-STANDARDS:BEGIN — sinh bởi tools/coding-standards-sync.php (repo ivarvietnam-wr-nitro-child-theme), không sửa tay -->
> **BẮT BUỘC với mọi agent (Claude, Codex, subagent, người mới):** trước khi viết code **hoặc** thiết kế / đề xuất
> phương án, đọc chuẩn code chung [`docs/coding-standards.md`](docs/coding-standards.md) — tối thiểu dòng "Đọc nhanh",
> hai nguyên tắc bao trùm (**một sự thật, một chỗ**; **sai lầm không kêu**) và mục ứng với việc đang làm (dữ liệu / bảng
> → mục 1–2 + checklist 2.9). Phương án hay commit đi ngược chuẩn phải nêu rõ luật nào và vì sao.

@docs/coding-standards.md
<!-- CODING-STANDARDS:END -->

WordPress child theme (parent: `roneous`) cho hithean.com — cửa hàng bán sản phẩm do IVAR sản xuất
(An New Chapter, Yeast Hero…). **Không có kho riêng**: đơn được xuất từ kho Theanmarket (kho dùng chung),
xem `docs/erp-mesh.md`. Nhiều module được port qua lại với theme theanmarket
(`../theanmarket-wr-nitro-child-theme`) — khi port, xem mục "Khác biệt với theanmarket".

> `AGENTS.md` là bản chép của file này, sinh bởi `tools/docs-sync.php` — **sửa CLAUDE.md, đừng sửa AGENTS.md**.

## Đọc gì, khi nào

| Cần | Đọc |
|---|---|
| **Chuẩn code chung mọi repo** (một sự thật một chỗ, database, test, git) — đọc trước khi sửa code | [`docs/coding-standards.md`](docs/coding-standards.md) (bản đồng bộ, không sửa ở đây) |
| Request đi đâu, tpc_loader, **bảng route**, tầng, module, thêm tính năng ở đâu | [`docs/architecture.md`](docs/architecture.md) |
| Tìm hàm / AJAX / hook / shortcode / cron của một khu | [`docs/code-map/`](docs/code-map/README.md) (sinh tự động) |
| Mục lục docs + cơ chế tự cập nhật | [`docs/README.md`](docs/README.md) |

Tài liệu tự đồng bộ với code (cùng cơ chế theanmarket / ivarvietnam): bật hook một lần mỗi bản clone
`git config core.hooksPath .githooks`; kiểm `php tools/docs-sync.php --check`. Thêm route mới → thêm dòng vào bảng
`<!-- ROUTES -->` ở `docs/architecture.md` (máy kiểm, thiếu là chặn commit).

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

Mã đơn hiển thị giống nhau: ID + hậu tố (`thean_change_woocommerce_order_number()` ở order-number.php).
**Popup thao tác nhanh** (`orders/order-quick-modals.php`, chép y nguyên sang theanmarket): 4 modal riêng, khung lặp lại gom ở
`thean_qm_open()` / `thean_qm_close()`; TK nhận tiền lấy từ `thean_qm_bank_accounts()` (hithean_payment_bank_accounts → eim → BACS, luôn có
"tiền mặt") — **không viết cứng số TK**. Popup "📦 Ảnh xuất kho" (nút "Ảnh XK" luôn hiện ở cột Thao tác): ảnh đã up + AI + trạng thái xác nhận
(AJAX `thean_export_images_list`, cùng tên 2 site) + up thêm (popup không đóng, tải lại ảnh) + nút "✓ Xác nhận xuất kho".
Plugin hóa đơn VAT (eim) đọc meta xuất kho qua filter `eim_export_meta_map` / `eim_order_shipper_label` ở `integrations/eim-order-shipper.php`.
Nhãn đơn vị vận chuyển: **nguồn duy nhất** `hithean_shipper_labels()` / `hithean_order_shipper_names()` (`orders/order-shipper.php`) — metabox, eim, ô tìm đơn, trang xác nhận TT đều đọc từ đây.

## Thanh menu đáy toàn site & ưu đãi

- `marketing/site-footer-menu.php` (module `site_footer_menu`, điều kiện `tpc_cond_site_footer_menu()`): Trang chủ · Sản phẩm ·
  **Giỏ hàng (giữa, mở popup giỏ add-to-cart-popup)** · Nhận ưu đãi · Ưu đãi của tôi. "Nhận ưu đãi" mở popup "Ưu đãi tiêu biểu"
  (khung `.hithean-offers-dialog` dùng chung với popup trang SP, AJAX `hithean_sfm_featured` → `hithean_sfm_featured_cards()`:
  1 thẻ / chương trình, nhiều SP trước) + thẻ vòng quay tĩnh + nút "Xem toàn bộ ưu đãi" → /uu-dai/; nút nổi vòng quay bị ẩn
  (body `sfm-wheel-in-offers`) như trang SP. Ở trang chủ, /shop + mọi trang **trừ** trang SP, danh mục (đã có thanh `apfm`),
  giỏ / thanh toán / cảm ơn, landing `anc_landing`, /tao-don, /tien-ich-admin. /uu-dai/ chỉ in panel (nút ở nav trang).
  JS tự bỏ thanh khi trang có thanh đáy khác (`.anc-sticky-menu`, `#apfm-root`, `.pcn`, `.ho-modebar`).
- "Ưu đãi của tôi" (`marketing/my-offers.php`): mã vòng quay (cùng hash định danh lucky-wheel) + coupon giới hạn email, còn hạn / còn lượt.
  Đăng nhập (user, email, billing, SĐT login SMS) hoặc mã vòng quay của phiên → hiện mã đầy đủ + Sao chép / Dùng cho giỏ.
  Khách tự nhập email/SĐT (kèm tài khoản gắn với nó) → **mã bị che**; email → "Gửi mã về email", SĐT → đăng nhập SMS.
  Liên hệ đã tra nhớ theo phiên (cookie `hithean_mo` → transient) + tài khoản (user meta `hithean_my_offers_contacts`).
  Nội dung tải AJAX khi mở (trang có thể cache; nonce lấy từ phản hồi load). Đăng nhập từ panel → trang tài khoản `?hmo_return=` →
  quay lại trang cũ `#uu-dai-cua-toi` (tự mở panel). Thêm action AJAX → khai cả ở module-loader lẫn (nếu cần state vòng quay)
  `thean_lw_is_feature_ajax_request()`.
- **Thẻ ưu đãi dùng chung** `.hithean-offer-card` + khung popup `.hithean-offers-dialog` (`marketing/assets/offer-card.css`, handle `hithean-offer-card`; PHP
  `hithean_offer_card_html()` ở `offers/offer-card.php`): popup "Ưu đãi đang áp dụng" trang SP (product-purchase.js), /uu-dai/ chế độ
  "Theo sản phẩm" (`hithean_offer_cards_from_rows()` — chip / ảnh / bậc giá / thứ tự khớp popup) và panel "Ưu đãi của tôi". Sửa kiểu thẻ ở 1 chỗ. Màu theo loại: lớp `.is-tone-{addon|tiers|shipping|discount|wheel|coupon|other}` (PHP: `tone` → `group` → `kind`; JS trang SP: `card.tone || card.kind`).
  Link `…/san-pham/x/#uu-dai` mở sẵn popup ưu đãi ở trang SP.
- **Thứ tự chương trình ưu đãi** (`marketing/offers/order.php`, nguồn duy nhất): nhóm discount → tiers → gift (add-on / quà tặng) → wheel → other →
  shipping là **mặc định** (giảm giá trước, quà tặng tiếp, free ship cuối); admin đổi ở Ưu đãi sản phẩm → Cấu hình & xuất bản → "Thứ tự hiển thị
  chương trình ưu đãi" (↑ ↓, option `hithean_offers_settings()['order']`, `hithean_offers_order()`). Áp cho `hithean_offer_cards_from_rows()` (popup
  danh sách SP, /uu-dai/ chế độ SP), /uu-dai/ chế độ chương trình (còn hàng → **ghim** → nhóm), "Ưu đãi tiêu biểu" (nhóm → số SP), popup trang SP
  (`config.offerOrder` → `sortCards()` ở product-purchase.js). Dòng snapshot → nhóm: `hithean_offers_row_group()`. Test: `php tests/offers-order.php`.
- **Nút ưu đãi trên thẻ SP ở danh sách** (`marketing/offers/loop-button.php` + `marketing/assets/loop-offers.{css,js}`, nạp mọi request): mỗi SP 1 nút
  `[data-hlo]`, vị trí chọn ở Ưu đãi sản phẩm → Cấu hình & xuất bản (a = nhãn góc ảnh, b = dải dưới giá, c = nhãn cạnh giá;
  `hithean_offers_settings()['loop_button']` máy tính — **mặc định c**, `['loop_button_mobile']` điện thoại ≤767px — **mặc định b**; 2 vị trí khác nhau
  thì in cả hai nút, CSS ẩn theo bề rộng `.hlo-d` / `.hlo-m` vì trang cache). Bấm → lấy phản hồi gọn từ URL SP `?hithean_offer_fragment=1` (hook `template_redirect` trong product-purchase.php, chỉ dựng summary qua hook Woo/plugin; không dựng gallery/header/footer). Tải trước khi có tương tác với nút, tối đa 2 lượt đồng thời; cache bộ nhớ 1 phút, tối đa 20 SP. Tương thích HTML/cache cũ qua JSON `hithean-product-offers-config` hoặc biến cấu hình nhúng, dùng chung bộ dựng `marketing/assets/product-offers.js` với trang chi tiết. Không thực thi script của trang tải về. Nút mua chuyển tới SP và giữ số lượng đã chọn; không tự gửi form tách rời. Endpoint cũ AJAX `hithean_loop_offers` (khai ở module `site_footer_menu` để có
  `hithean_sfm_featured_cards()`): ưu đãi của SP từ snapshot, SP chưa có ưu đãi riêng → ưu đãi tiêu biểu. Chỉ hiện khi snapshot công khai
  (`hithean_loop_offers_enabled()`); khi hiện thì khung vàng `product-addon-promo` không in nữa. Test: `php tests/loop-offers-button.php`.
  **Điều kiện tồn kho dùng chung** `hithean_offers_product_available()` (`offers/availability.php`): còn hàng HOẶC cho đặt trước thì hiện; hết hàng không đặt trước thì ẩn ở nút danh mục, popup SP, `/uu-dai/` cả 2 chế độ và ưu đãi tiêu biểu. Feed snapshot kiểm tồn kho thực tế, không tin cờ cũ; endpoint kiểm lại và trình duyệt gỡ nút cache cũ khi SP không còn đủ điều kiện.
  Dải b: lề 10px (điện thoại 5px), tối đa 400px, căn giữa; chữ "Ưu đãi" là `.hlo__label` riêng, không co / không cắt — chỉ phần nội dung `.hlo__text` bị cắt "…".
- **Giá ưu đãi trên thẻ SP ở danh sách** (`products/product-list-page.php` → `hithean_loop_rule_price_html()`, filter `woocommerce_get_price_html` @9999,
  chỉ trong lúc in giá của thẻ — cờ `$GLOBALS['hithean_loop_price_scope']` bật / tắt quanh `woocommerce_after_shop_loop_item_title`): SP thuộc rule
  Discount Rules giảm **ngay từ 1 sản phẩm** hiện giá gốc gạch + giá ưu đãi như Sale thông thường (SP biến thể: khoảng giá). Giá do plugin tính
  (cùng đường trang chi tiết: `hithean_product_purchase_rule_price()` — nạp lazy product-purchase.php); rule theo giỏ hàng / quà tặng / BOGO giữ nguyên
  giá. Cùng dữ liệu (`hithean_loop_rule_price_data()`): in nhãn Sale `span.onsale` trên ảnh (`hithean_loop_rule_sale_flash()` — cùng kiểu nhãn NEW, SP đang
  Sale thông thường thì WooCommerce tự in) + thêm lớp `sale` cho thẻ (`woocommerce_post_class`, để nhãn NEW xếp dưới nhãn Sale; không áp cho SP chính của
  trang chi tiết). Không đổi `is_on_sale()`. Test: `php tests/loop-rule-price.php`.
- **Thông báo Lark khi /uu-dai/ đổi chương trình** (`marketing/offers/lark-notify.php`): nghe `update_option_hithean_offers_snapshot`
  (mọi đường đổi snapshot: duyệt / loại / ghim, quét tuần, mốc hết hạn, khôi phục snapshot) → cron `hithean_offers_lark_flush` sau 5 phút,
  so tóm tắt theo chương trình (`hithean_offers_lark_programs()` / `_diff()` / `_message()` — hàm thuần) với mốc đã báo (option
  `hithean_offers_lark_state`) → 1 tin "post": mới / thay đổi (nội dung, thời gian, SP thêm-bỏ) / ngừng (hết hạn, gỡ). Lần bật đầu chỉ ghi mốc;
  lỗi gửi giữ mốc, thử lại ≤3 lần. Gửi qua kênh Lark **`uu_dai` — nhóm riêng**, không dùng nhóm kho (Cài đặt ERP → Lark; cùng tab có
  @Tất cả = option `hithean_offers_lark_settings.mention_all` + gửi thử danh sách). Test: `php tests/offers-lark-notify.php`.
- **Giữ dữ liệu ưu đãi mới** (`marketing/offers/freshness.php`): mỗi dòng snapshot chỉ "đang áp dụng" `HITHEAN_OFFERS_FRESHNESS` (8 ngày) sau lần quét —
  quá hạn là /uu-dai/, "Nhận ưu đãi", nút danh mục, thanh đầu trang **cùng trống** (sự cố 19/11/2026: tắt "Tự đồng bộ mỗi tuần" → trang trống).
  Khi hiển thị công khai, cron `hithean_offers_freshness` (2 lần/ngày, có cả khi tắt lịch tuần) tự quét lại khi lần thành công
  (`hithean_offers_last_success`) cũ ≥ 6 ngày; còn ≤ 1 ngày / đã quá hạn mà chưa mới → báo Lark kênh `uu_dai` (≤ 1 tin / 20 giờ) + cảnh báo đỏ ở trang
  quản trị. Hàm thuần `hithean_offers_freshness_state()`. Test: `php tests/offers-freshness.php`.
- **Thanh ưu đãi đầu trang** (`marketing/offers/topbar.php` + `marketing/assets/offers-topbar.{css,js}`, nạp mọi request): thanh dính trên cùng, in ở
  `do_action('hithean_site_topbar')` trong `header.php` (landing template riêng tự không có), ẩn ở thanh toán / cảm ơn / `/uu-dai/`. Bật + soạn nội dung ở
  Ưu đãi sản phẩm → Cấu hình & xuất bản (`hithean_offers_settings()` `topbar`, `topbar_text` — mỗi dòng 1 thông điệp, `Nội dung | link`, ≤6 dòng xoay vòng 5s —
  `topbar_button`, `topbar_color` = blue (#0047ba) | red (hồng đỏ #e0245e) | custom + `topbar_bg` mã hex — chữ tự trắng / navy theo độ sáng nền,
  `hithean_offers_topbar_fg()`); đổi → `rocket_clean_domain()`. Nút "Xem chi tiết" mở popup `#hpt-dialog` (khung `.hithean-offers-dialog`, AJAX
  `hithean_offers_topbar`, chỉ đọc): 1 thẻ / chương trình + CTA "Xem sản phẩm" tới trang SP (nhiều SP → danh sách SP). `#uu-dai-chuong-trinh` mở sẵn popup.
  Ẩn nút CTA theo thiết bị (`topbar_hide_button` = mobile | desktop | both, CSS `.hpt--cta-*` vì trang cache) → ở thiết bị đó thông điệp không link là nút mở popup.
  Nút VI / EN dạng fixed góc trên-phải (language-switcher.css) dời xuống `calc(--hpt-h + 8px)` khi `html[data-hpt-on]`.
  Gom chương trình dùng chung với "Ưu đãi tiêu biểu": `hithean_offers_programs()` / `hithean_offers_program_scope()` (`offers/programs.php`). Thanh
  không đặt chiều cao, padding trên dưới `--hpt-pad` 5px máy tính / 10px mobile; `--hpt-h` do JS đo (inline ngay sau thanh + ResizeObserver) → body chừa chỗ + `nav.fixed` của Roneous đẩy xuống khi `html[data-hpt-on]` (cộng chiều cao toolbar WordPress khi đăng nhập, dùng chung `--hpt-admin-h`); khách bấm × → ẩn trong phiên (sessionStorage `hpt-off` = khóa nội dung).
  Test: `php tests/offers-structured-test.php`, `node tests/offers-topbar-ui.cjs`.
- /uu-dai/: vừa vào hỏi nhanh (dialog `data-ho-ask`) xem theo sản phẩm hay chương trình; bỏ qua khi URL có `?xem=san-pham|chuong-trinh`
  hoặc đã chọn trong phiên (sessionStorage `ho-mode`).

## Báo hàng và ngừng kinh doanh

`woocommerce/products/stock-notify.php` (module `stock_notify`: trang SP / admin / AJAX / cron): SP hết hàng không cho đặt trước hiện nút desktop trong khu mua hàng + sticky mobile, cùng mở form email/SĐT; email báo tự động khi `instock`, SĐT vào hàng đợi nhân sự. WooCommerce → **Đăng ký báo hàng** chọn danh mục/tag/taxonomy ngừng kinh doanh (OR, danh mục con chọn riêng); nhóm này hiện chữ nhỏ “Ngừng kinh doanh sản phẩm này”, không nhận form. Nơi nhận chọn Database (bảng UNIQUE tạo khi có đăng ký đầu tiên, cron giới hạn lô, giữ 180 ngày) hoặc Google Sheets chỉ định qua Apps Script (không lưu liên hệ local, không cron/email; xử lý ngoài sau). Có thêm **Database + backup Sheets**: ghi local trước, cron backup có retry/revision, tự đưa dữ liệu còn hạn vào hàng đợi và hiện trạng thái backup; schema v2 mở rộng cùng bảng. Mẫu receiver: `tools/stock-notify-google-sheets.gs`. Đọc [docs/stock-notifications.md](docs/stock-notifications.md) trước khi sửa; test `php tests/stock-notify.php`, `node tests/stock-notify-ui.cjs`.

## Hồ sơ khoa học (`woocommerce/products/research/`, phương án `plans/science-research-library.md`)

- Nhân sự dán link (YouTube / DOI / tạp chí / báo / link Google Scholar) ở **Sản phẩm → Hồ sơ khoa học** (bảng Kanban 6 cột:
  Mới dán → Cần bổ sung → Bản nháp AI → Chờ duyệt → Đã đăng → Lưu trữ) → `hithean_research_ingest()` (**mọi đường nhập đi qua đây**)
  bóc metadata (Crossref, Europe PMC, thẻ `citation_*` / JSON-LD, YouTube oEmbed + Data API khi có `YOUTUBE_API_KEY`) → AI soạn tóm tắt
  VI/EN (feature `research_summary_ai`, chỉ vào `summary_draft`) → `manage_woocommerce` duyệt & đăng (sao sang `summary_public`).
  **Không scrape Scholar**; thiếu nội dung gốc (< 300 ký tự, không PDF) → "Cần bổ sung", AI không chạy. `edit_products` soạn / gửi duyệt.
- Bảng `{prefix}hithean_research` (url_hash UNIQUE chống trùng) + `{prefix}hithean_research_links` (product / product_cat / page ×
  include / pin / exclude). **Một hàm quyết định trang nào hiện gì**: `hithean_research_resolve()` (thuần) — SP nhận ghim + gắn riêng +
  gắn từ mọi danh mục (kể cả cha) − ẩn ở SP; ≤ 12 thẻ. Ghim / ẩn ở metabox "Hồ sơ khoa học" của SP. **Một hàm dựng thẻ**:
  `hithean_research_card_html()` (popup, slider, xem trước admin). Disclaimer: `hithean_research_disclaimer()` (nguyên văn đã chốt).
- Trang khách (module `research_public`): nút "Hồ sơ khoa học liên quan" ở `hithean_before_product_chat_ctas` (12) + slider ở
  `woocommerce_after_single_product_summary` (15); danh mục: dưới mô tả + sau lưới SP; landing: `[hithean_research layout="both|button|slider"]`.
  In sẵn HTML (WP Rocket cache được), tóm tắt trong `<template translate="no">`, video chỉ tải iframe youtube-nocookie khi bấm ▶.
  Ghi / đăng / gắn → `hithean_research_purge()` xoá cache các trang liên quan (danh mục → cả SP trong đó ≤ 200).
- Test: `php tests/research-core.php`, `php tests/research-extract.php`, `php tests/research-loader.php`,
  `node tests/research-ui.cjs`, `node tests/research-admin-ui.cjs` (cần jsdom + php).

## Lark (`core/lark.php` — GIỐNG HỆT hithean ↔ theanmarket, sửa thì chép sang cả 2 site, kèm `tests/lark-core.php`)

Mọi thông báo Lark đi qua **kênh đặt tên**: tính năng khai `child_theme_lark_register_channel('kho', [label, description, fallback])`
rồi gửi `child_theme_lark_send($key, $payload)` / `_text()` / `_notify()` (thẻ cùng dạng `erp_lark_notify()` của ivar: title, body, status, url,
actions, fields) — **không tự giữ webhook, không tự `wp_remote_post` sang Lark**. Kênh hiện có: `kho` (xuất kho — `warehouse-export-lark.php`), `uu_dai` (ưu đãi /uu-dai/, nhóm riêng), `cro` (báo cáo CRO landing).

- Cấu hình ở option `erp_lark_settings['channels']` = [{key, label, type webhook|chat_id, value, active}] — **cùng định dạng bộ Lark ERP
  của ivarvietnam** (`erp/integrations/lark/`): chép bộ đó sang (nâng cấp lên Lark App) là đọc được ngay; kênh `chat_id` tự gửi qua
  `erp_lark_api_post()` khi bộ đó có mặt.
- Kiểm webhook chặt (`child_theme_lark_sanitize_webhook()`), không theo redirect, HTTP 200 kèm mã lỗi Lark = lỗi, nhật ký
  `child_theme_lark_log` không chứa URL. Kênh có `fallback` để trống webhook thì dùng webhook kênh dự phòng.
- Cài đặt: **Cài đặt ERP → tab Lark** (`child_theme_lark_settings_tab()`): bật / webhook / gửi thử / lần gửi gần nhất từng kênh; ô riêng của
  tính năng qua hook `child_theme_lark_settings_fields` + `child_theme_lark_settings_save`; bật kênh → `child_theme_lark_channel_enabled`.
- Webhook riêng cũ của từng tính năng tự chuyển sang kênh 1 lần (`child_theme_lark_migrate()`, cờ `child_theme_lark_migrated`).
- **Chỉ nạp ở wp-admin (gồm admin-ajax / admin-post) + trang ERP / công cụ nội bộ** — `child_theme_lark_should_preload()` ở
  `core/module-loader.php`; trang khách KHÔNG nạp. Loader có sẵn 2 hàm nhẹ: `child_theme_lark_register_channel()` (khai kênh lúc include,
  không cần core) và `child_theme_lark_load()` — code tính năng chạy được ngoài admin (cron, REST, form trang công cụ) **gọi
  `child_theme_lark_load()` trước khi dùng hàm Lark** (đặt trong hàm settings / send của tính năng). Không gọi hàm Lark từ hook chạy mọi
  request (`init`, `wp`…) — đặt lịch / kiểm trạng thái kênh ở `admin_init`. Test tính năng dùng shim như loader và kiểm include không kéo core.


## Khóa đơn cũ (`woocommerce/orders/order-age-lock.php`, dùng chung theanmarket)

Đơn cũ = tạo **trước ngày mốc** chọn ở Cài đặt ERP → Xử lý đơn → "Khóa đơn cũ" (option `thean_order_age_lock_cutoff`; trống = hơn 365 ngày —
`thean_order_lock_cutoff_ts()`, thông báo dùng `thean_order_lock_label()`; board dùng cùng mốc). Người dùng chỉ admin (thao tác tay) đổi được trạng thái; **mọi tiến trình tự động** (cron, WP-CLI, REST — kể cả
hub eim đổi trạng thái / đối soát, Action Scheduler, request không đăng nhập như webhook) bị chặn ở `woocommerce_before_order_object_save`
và ghi chú vào đơn. `order-auto-tasks.php` không chạy dây chuyền trên đơn cũ. Tạm nới có thời hạn (1 giờ … 3 ngày) ở Cài đặt ERP →
Xử lý đơn → "Khóa đơn cũ" (option `thean_order_age_lock_relax`). Board "Tải đơn cần xử lý" luôn bỏ đơn cũ (theo mốc). Test: `php tests/order-age-lock.php`.

## Sự cố đơn hàng dùng chung

`woocommerce/orders/order-issues.php` + `assets/order-issues.{js,css}` **GIỐNG HỆT Hithean ↔ Theanmarket**; nạp mọi request qua general loader (AJAX `thean_order_issues`, cron, guard). Một sự cố mới/một meta `_thean_issue_{id}`, không thêm bảng; sự cố giao hàng dùng adapter nguồn cũ. Registry trong code mở rộng loại phát hiện/cảnh báo/chặn; bộ lọc Sự cố dùng chỉ mục meta có thể dựng lại. Đơn gần nhau ≤24h cùng tài khoản/SĐT/email cần kiểm tra từng đơn trước thao tác thực hiện đơn; chứng từ kế toán, hủy/thất bại/hoàn tiền và đơn gộp Shopee bị loại. Hai cảnh báo "7 ngày chưa giao xong" và "7 ngày GHTK chưa giao xong" chỉ cảnh báo; GHTK tính từ ngày bắt đầu Đang giao đã lưu, không đoán từ ngày tạo vận đơn. Tab Sự cố chia nhóm theo sự cố chính, ưu tiên đang chặn; mỗi đơn hiện một lần. Đọc [docs/order-incidents.md](docs/order-incidents.md) trước khi đổi quy tắc. Test: `php tests/order-issues.php`, `node tests/order-issues-ui.cjs`, `php tests/run.php`.

## Hàng cận date / thiếu HSD trong đơn

`woocommerce/orders/order-expiry-guard.php` + `assets/order-expiry-guard.{js,css}` **GIỐNG HỆT Theanmarket ↔ Hithean** (test parity
`tests/order-expiry-guard.php`); nạp mọi request qua general loader (AJAX `thean_expiry_guard`, cron, guard GHTK / in phiếu).
HSD đọc từ meta `product_expiry_date` / `product_expiry_date_variation` (biến thể dùng HSD của chính nó như SP đơn, trống = chưa có HSD): còn < 90 ngày đỏ (gồm đã hết hạn),
< 120 vàng, trống / không đọc được = "chưa có HSD — kiểm bao bì". Bảng điều phối đơn (`thean_expiry_workspace_box()` dưới "Việc tiếp theo")
hiện khung + ô tích từng SP (thiếu HSD: "Đã kiểm HSD thực tế trên bao bì"; cận date: "Đã xác nhận với khách"), lưu meta đơn `_thean_expiry_ack`
(HSD trên bản ghi đổi → phải tích lại). Chưa tích đủ → khóa mờ nút in phiếu GHTK / Nhanh, PXK, Đăng GHTK, khung GHTK của plugin; máy chủ
chặn tạo vận đơn (`devvn_ghtk_create_order_products`) và in phiếu (`wp_ajax_inhoadon_ghtk` priority 0, mọi nút in) — cùng hàm
`thean_expiry_blockers()`. Chỉ áp cho đơn chưa giao đi / chưa đóng, không áp đơn gộp Shopee.
Báo Lark kênh `han_dung` (trống webhook = nhóm kho; theme không có Telegram): cron `thean_expiry_order_check` 60s sau khi tạo đơn, 1 lần / đơn;
nhắc 9:00 mỗi ngày (`thean_expiry_digest`) theo SP + HSD (meta SP `_thean_expiry_alert` + cờ `_thean_expiry_alert_open`) tới khi
shop manager / admin bấm "Đã kiểm kê & dán nhãn" trong khung — HSD đổi (lô mới) thì nhắc lại từ đầu.
Bật/tắt + ngưỡng: Cài đặt ERP → Xử lý đơn (option `thean_expiry_guard`); chưa lưu = `THEAN_EXPIRY_GUARD_DEFAULT` ở `core/module-loader.php`
(**Theanmarket bật, Hithean tạm tắt**). Test: `php tests/order-expiry-guard.php`.

## Chặn hoàn thành / đã giao khi chưa xác nhận thanh toán

`woocommerce/orders/order-payment-status-guard.php` (nạp mọi request) chặn **thao tác thủ công** sang `completed` / `delivered`
nếu chưa có xác nhận thanh toán theo `thean_ow_payment_state(..., true)`; Administrator (`manage_options`) được miễn.
Đọc trạng thái gốc trước khi đổi: đích `completed` không được tự coi là bằng chứng thanh toán; thanh toán một phần chưa đủ.
Chặn tại `woocommerce_before_order_object_save`, phục hồi trạng thái / ngày thanh toán / ngày hoàn thành và hủy transition trước khi báo lỗi.
Board / bảng điều phối kiểm tra trước để trả lỗi rõ ràng; trang tạo/sửa đơn giữ quyền người thao tác khi mạo danh khách.
Modal hướng dẫn nhân sự kiểm tra tiền nhận → Xác nhận thanh toán → đổi trạng thái; form truyền thống hiện modal sau chuyển trang.
Cron / REST / webhook giữ luồng tự động hiện có. Test: `php tests/order-payment-status-guard.php`.

## Màu

- Thương hiệu: **xanh dương đậm `#0047ba`** (`--default-color-dark-blue` ở `css/custom.css`), navy `#001f3f`,
  xanh lá `#00843d`, vàng `#fbb917`.
- `admin.css` (Material) ép mọi `.wp-core-ui .button` / `.button-primary`: chữ in hoa, `margin-bottom:10px`,
  màu `--md-primary`, tất cả `!important`. Component admin riêng nên dùng class nút riêng, không gắn `.button`.

## Chờ thu COD trên `/quan-ly-don/`

Tab COD theo dõi song song với bước vận hành: đơn COD đã tới bước giao hàng (chờ giao VC / đang giao / đã giao / hoàn thành) chưa xác nhận thanh toán trong phạm vi bộ lọc board (giữ mốc khóa đơn cũ, ngày tạo, luồng đơn nội bộ và loại đơn gộp Shopee). Meta `_thean_ops_cod` lưu nhóm `cod_fast` (COD chưa xác nhận thanh toán, đồng thời có trạng thái Đang giao nhanh / Đã giao / Hoàn thành — trừ GHTK/Viettel đã giao / hoàn thành; trống đơn vị giao hoặc nhãn giao nhanh không tự đủ điều kiện) và `cod_delivered` (GHTK / Viettel đã giao / hoàn thành, nằm dưới nhóm giao nhanh). GHTK / Viettel chưa giao xong bị loại khỏi tab COD. Hoàn thành không tự coi là xác nhận thu COD; vẫn đọc audit thanh toán / ngày nhận + tài khoản nhận tiền và trạng thái thanh toán. Hủy / Thất bại / Hoàn tiền / đơn kế toán không vào hàng đợi thu. Loại đơn còn chờ xác nhận, lấy hàng hoặc kiểm tra xuất kho; nhãn giao nhanh / chọn đơn vị giao không đủ để vào tab. Version bước 14 tính lại cả COD hoàn thành trong mốc khóa, không giới hạn theo tuổi chứng từ xuất kho. Test: `php tests/order-workflow-routing.php`, `python3 tests/order-universal-search-ranges.py`, `node tests/order-universal-search-row-updates.cjs`.

## Ô tìm đơn (`woocommerce/orders/order-universal-search.php`)

- **Bảng danh sách của Woo tắt mặc định** (`order-list-lazy.php`, nạp sớm ở đầu `core/admin.php` vì WC truy vấn danh sách
  trước `admin_enqueue_scripts`): không chạy truy vấn đơn (legacy `posts_pre_query`, HPOS `woocommerce_hpos_pre_query`).
  Menu ⋯ trên thanh tìm → "⤓ Tải danh sách Woo" mở lại với `?thean_wc_list=1` (JS gắn tiếp vào phân trang / tab / sắp xếp), không nhớ cho lần sau.
  Ẩn với **mọi user**, kể cả khi URL có `?s=`, lọc khách / tháng hay kết quả thao tác hàng loạt — chỉ hiện khi có `?thean_wc_list=1`.
  Board "Tải đơn cần xử lý" tự tải khi mở trang (`boardAutoload` trong `thean_ous_ui_config()`), trừ lúc đang mở bảng Woo.
  **Thứ tự vận hành board**: `thean_ops_step_flow()` (order-ops-step.php) — 'main' đánh số 1→6 + mũi tên, 'side' = ngoại lệ
  (Sự cố / Thiếu CT XK / Hoàn / Đặt trước / Đơn nội bộ) sau vạch tách; cùng nguồn cho select mobile + sơ đồ bấm được ở 📖 Quy trình. Thêm tab → thêm vào đây.
  **Link thẳng tới tab**: `?thean_board=<tab>` (key của `thean_ops_step_tabs()`: confirm, payment, picking, export, delivery,
  shipping, cod, proof, return, preorder) luôn mở board ở tab đó; URL trên thanh địa chỉ đi theo tab đang xem (`history.replaceState`),
  nút "🔗 Link tab" sao chép link. PHP: `thean_ops_board_url($tab)` (order-ops-step.php, nạp mọi request).
  Cùng file: nút "Thêm đơn hàng" của danh sách trỏ sang `/tao-don/` (tab mới) khi có module tạo đơn (`thean_order_creator_url()`).

Port từ theanmarket. Thanh tìm sticky ở danh sách đơn admin, **thay ô tìm mặc định** (ẩn `p.search-box`).
- UI nạp qua `core/admin.php`; AJAX `thean_order_usearch`, `thean_order_usearch_preview`, `thean_order_usearch_alerts`
  khai ở module `order_universal_search` trong module-loader.
- Gõ tự do (≥3 ký tự): ID / mã đơn, tên, SĐT, email, địa chỉ, tên SP, mã vận đơn. Lệnh lọc kết hợp (AND), có dropdown gợi ý:
  `/tt` trạng thái (lặp lại = OR, gõ không dấu được), `/nhom` nhóm trạng thái (`thean_ous_status_groups()`, gộp OR với /tt), `/sdt` (≥4 số), `/id`, `/sp`, `/kh`, `/vd`, `/email`.
- HPOS (`wc_orders`, `wc_order_addresses`, `wc_orders_meta`) + legacy (`postmeta`, `_billing/_shipping_address_index`).
  Mỗi nguồn lấy ≤1000 ứng viên, giao các tập, lọc cuối theo loại đơn/trạng thái, giữ ≤500 ID.
- Nút "Trạng thái ▾" cạnh Ngày tạo: chọn nhóm / từng trạng thái → ghép `/nhom` + `/tt` vào truy vấn (ô tìm trống = liệt kê đơn theo trạng thái).
- Kết quả phân trang số 10/20/50 đơn/trang (`THEAN_OUS_PER_PAGE_OPTIONS`, nhớ ở localStorage; board vẫn "Xem thêm"), mỗi trang chỉ cắt từ danh sách ID đã cache (transient 3 phút, khóa theo truy vấn + version cache
  `orders` của WC) — không chạy lại LIKE.
- Bảng 4 cột; mobile dạng thẻ. Nút theo nhóm màu: Xem (Xem nhanh / Chỉnh → `/tao-don/?order_id=` / Chi tiết),
  Thanh toán, Kho, Hoàn, Khác. Nút thao tác nhanh giữ class `.wc-action-button-hithean-order-*` để dùng modal của orders-admin.php.
- Vị trí sticky tính bằng JS theo `#wpadminbar` + `.woocommerce-layout__header` (header WC Admin cố định, render muộn).
- "Ẩn thông báo": ô tích trong menu ⋯ của thanh tìm (chấm vàng trên nút ⋯ khi đang ẩn) ẩn mọi `.notice` / `.update-nag` ở danh sách đơn, **mặc định bật cho mọi user**; bỏ tích lưu `'0'` vào user meta
  `thean_ous_alerts_off` (nhớ cho phiên sau, mọi thiết bị); class `thean-ous-alerts-off` gắn ở `admin_body_class` để không chớp.
- CSS/JS: `orders/assets/order-universal-search.{css,js}` — **giống hệt bản theanmarket**, sửa thì chép sang cả 2 site;
  khác biệt truyền qua `window.theanOusCfg` (`thean_ous_ui_config()`, vd `blockingModals`). Màu: biến `--ous-*` đầu file CSS.
- Board "📋 Tải đơn cần xử lý" — hiện ngay trên trang dưới thanh tìm, không phải modal (AJAX `thean_order_usearch_board`): tab Xác nhận COD / Chờ thanh toán / Lấy hàng / Xuất kho / Chờ giao /
  Đang giao / Thu COD / Hoàn hàng. Bước của mỗi đơn **lưu sẵn ở meta `_thean_ops_step`** (`woocommerce/orders/order-ops-step.php`,
  nạp mọi request): tính bằng `thean_ow_flow()` (order-workspace.php — cùng logic bảng điều phối) khi đơn được lưu / meta liên quan
  bị ghi thẳng (`*_post_meta` lẫn `*_order_meta` — `save_meta_data()` trên HPOS chỉ phát hook sau; luồng cũ ghi `update_post_meta`
  → `thean_ops_order_cache_bust()` bỏ đơn khỏi OrderCache (Redis) để lần đọc sau kéo post meta sang HPOS — sync on read).
  Meta lưu **bước thật** cả với đơn nội bộ / đơn cũ (`thean_ops_step_compute($order, false)`); board lọc đơn cũ + tách đơn nội bộ sang tab "Đơn nội bộ" bằng SQL theo cài đặt hiện tại.
  Tab "Thiếu chứng từ XK" lọc thêm ngày tạo ≤ `THEAN_OPS_PROOF_DAYS` bằng SQL (`thean_ous_proof_since_sql()`); cron 10 phút quét 50 đơn mở, và 10 đơn đang hiện trên board luôn được tính lại (tự sửa). Board chỉ đếm (GROUP BY)
  + phân trang SQL. Mở board / Làm mới / sau thao tác: tải sẵn 5 đơn đầu của **mọi tab** trong 1 request (`all=1`, `THEAN_OUS_BOARD_FIRST`); tab đang xem tự tải thêm cho đủ 20
  (`THEAN_OUS_BOARD_MORE`) → đổi tab
  lấy từ bộ nhớ đệm (1 phút, `BOARD_TTL`); lượt tự sửa làm đơn đổi tab thì server lấy lại danh sách trong cùng request, không gọi server; "Xem thêm" trong tab tải tiếp 20 đơn theo `offset` / `limit`. Đơn nội bộ → tab ngoại lệ riêng (không loại). Loại khỏi luồng: Hủy / Thất bại / Hoàn tiền / Hoàn thành / Chưa ghi nhận / Đã ghi nhận
  (`thean_ops_excluded_statuses()`), đơn gộp Shopee, **đơn nội bộ** (cờ `_eim_internal`; lọc theo domain email ở Cài đặt ERP → Xử lý đơn → "Đơn nội bộ"
  **bật mặc định** — tắt bằng ô tích = option `thean_internal_domains_off` = '1', `thean_internal_domains_enabled()`; khớp **đúng** domain:
  khai `thean.com` thì `a@hn.thean.com` vẫn vào board, muốn loại subdomain phải khai riêng; danh sách domain ở
  option `thean_internal_email_domains`, trống = dùng danh sách của eim) — board lọc thẳng bằng SQL
  nên đổi domain có hiệu lực ngay; đơn đóng còn hoàn dở vẫn vào tab Hoàn hàng.
  **Đổi luồng vận hành → tăng `THEAN_OPS_STEP_VERSION`** để mọi đơn mở được tính lại.
- Nút "🧹 Xoá cache" (thanh tìm, AJAX `thean_order_usearch_flush` — khai ở module-loader): xoá cache trình duyệt, đổi version cache
  `orders` của WC (bỏ danh sách ID khớp + HTML xem nhanh), tính lại bước 50 đơn mở / lượt (≤ `THEAN_OUS_FLUSH_MAX` = 2000 đơn mới nhất).
- Dòng kết quả có nhãn "📍 bước flow" (`thean_ous_step_badge()`: bước tính trực tiếp, lý do ngoài board — nội bộ / đơn cũ / đã đóng / gộp Shopee)
  + cảnh báo "⚠ Board đang xếp: …" khi meta `_thean_ops_step` lệch; trên board chỉ hiện khi lệch.
- "Ẩn thanh admin + menu trái" (menu ⋯): ẩn `#wpadminbar` + `#adminmenumain` ở danh sách đơn, **mặc định bật**; bỏ tích lưu `'0'` vào user meta
  `thean_ous_chrome_off` (AJAX `thean_order_usearch_alerts` với `what=chrome`), class `thean-ous-chrome-off` ở `admin_body_class`.
  Popup Thao tác / Xem nhanh / Hóa đơn có z-index trên `#wpadminbar` (99999) để không bị che đầu.
- Mobile (≤782px): board có thanh ‹ [chọn bước ▾] › trên dải tab (‹ › nhảy tab kề có đơn); mỗi đơn chỉ hiện nút "⚡ Thao tác"
  (ô `td.thean-ous__c-mact`, cột Thao tác tiếp theo + Thao tác ẩn) → popup `#thean-ous-acts` 2 nhóm: "Thao tác tiếp theo" (bản sao cột
  tiếp theo) và "Tổng quan" (`<template data-thean-ous-acts-all>` = `thean_ous_render_actions($order, false)`). Nút trong popup dùng
  chung handler toàn trang (modal thao tác nhanh, popup luồng, VAT…).
- Tab "Thiếu chứng từ XK" lọc theo **cờ** `_thean_ops_proof` (không theo bước): đơn **Đang giao** thiếu chứng từ nằm ở cả tab
  "Đang giao" (bước chính, để theo dõi — không về "Lấy hàng") lẫn "Thiếu chứng từ XK"; đơn Đã giao / Giao 1 phần / Hoàn thành tạo trong `THEAN_OPS_PROOF_DAYS` (60) ngày mà thiếu ảnh xuất kho
  hoặc xác nhận xuất kho (`thean_ops_missing_proof()`, ưu tiên trên mọi bước khác). Nút "⏭️ Bỏ qua" (đơn lẻ + hàng loạt) → meta
  `_thean_export_proof_skip`, task `export_proof_skip` (`thean_ow_skip_export_proof()`) — **chỉ Administrator** (`thean_can_skip_export_proof()`).
- "🔁 Đổi trạng thái" tùy ý (từng đơn + hàng loạt): chỉ người được chỉ định ở Cài đặt ERP → Xử lý đơn → "Quyền đổi trạng thái tùy ý"
  (option `thean_status_change_users`; trống = mọi Administrator) — `thean_can_change_any_status()`, server kiểm tra lại.
- GHTK (phương án A): bước Chờ giao có "🚚 Đăng GHTK" (board → trang sửa đơn `#step-ghtk`; bảng điều phối: nút trong box Giao hàng)
  → order-workspace.js mở + cuộn tới khung GHTK của plugin devvn-woo-ghtk (tìm postbox theo tiêu đề, không phụ thuộc mã plugin).
- Đơn đặt trước: trạng thái `pre-order` (đăng ký ở order-status.php, cùng slug theanmarket) có tab "Đặt trước". Nút
  "Chuyển sang đặt trước" (popup ghi chú bắt buộc — `assets/order-flow-popup.js`, dùng chung) ở bảng điều phối, cột Thao tác, ô tìm,
  board → task `order_flow` flow `preorder` (ghi `_thean_preorder_note`). "Tiếp tục" từ Đặt trước → gắn `_thean_preorder_confirm`,
  đơn vào tab "Xác nhận khách" (đổi tên từ "Xác nhận COD") tới khi ghi nhận "Khách đã xác nhận giao" (task `preorder_confirm`).
- Dòng kết quả / board: cột **"Thao tác tiếp theo"** (gợi ý + nút đúng bước — `thean_ous_next_actions()`, so đuôi slug action nên
  chạy cả `hithean-order-*`; bước chưa có thao tác nhanh → mở trang sửa đơn `#step-<bước>`) và nút Tạm giữ / Tiếp tục / Hủy (popup lý do,
  `assets/order-flow-popup.js` → `thean_ow_apply_flow()` của order-workspace.php). Ô chọn từng đơn + chọn tất cả → thanh thao tác
  hàng loạt (Tạm giữ / Tiếp tục / Đặt trước / Hủy / Đổi trạng thái — AJAX `thean_order_usearch_bulk`, ≤50 đơn / lần).
- "🧾 Nhập VAT" (`order-vat-request.php` + `assets/order-vat-request.js`, nạp mọi request; nút ở cột Thao tác, xem nhanh, box Khách hàng
  của bảng điều phối): **bắt buộc up ảnh chụp tin nhắn thực tế của khách** (≤5, meta `_thean_vat_proof_ids`) rồi mới nhập MST / công ty /
  địa chỉ / email — "🤖 Bóc tách bằng AI" (feature `order_vat_ai_extract`). Lưu meta eim `_eim_buyer_*` (chốt tay) + `_eim_vat_request`
  {at, by, proof, note}; eim gửi kèm khi hub đồng bộ (`eim_order_vat_request`) và hub tự đưa vào "VAT chờ khớp"
  (`eim_pending_vat_from_site_request`). Đơn đã vào lô / đã xuất HĐ thì khóa.
- "🧾 Xem hóa đơn" (cột Thao tác + xem nhanh): popup iframe dùng bản xem trước hóa đơn của trang Tạo đơn (AJAX
  `order_creator_invoice_preview`, `WC_Email_Customer_Invoice`), có Xuất JPG / Copy ảnh (gửi chat) / In / Mở tab mới; chỉ hiện khi có module tạo đơn.
  Bộ xuất ảnh dùng chung với `/tao-don/`: `orders/assets/invoice-image-export.js` (GIỐNG HỆT hai site), html2canvas nạp lười khi mở hóa đơn. Test: `node tests/invoice-image-export.cjs`.
- Tải: 10 đơn/trang đọc gộp 1 lần `wc_get_orders(['post__in' => …])`; HTML xem nhanh cache Redis (`wp_cache`, nhóm
  `thean_ous`) 2 phút; mỗi user ≤4 lượt tìm thật (không trúng cache) / 30s, lượt thứ 5 khóa 2 phút (HTTP 429, `retry_after`).

## Sự cố giao hàng & mẫu ghi chú

- **Luồng ngoại lệ Đơn nội bộ** (tab `internal` của board, nhóm 'side' — order-ops-step.php / order-universal-search.php, GIỐNG HỆT hithean ↔ theanmarket): đơn nội bộ (cờ `_eim_internal` / domain email nội bộ ở Cài đặt ERP → Xử lý đơn) KHÔNG còn bị loại khỏi board mà chỉ hiện ở tab "Đơn nội bộ" (mọi bước, nút thao tác theo bước thật, gợi ý "🏢 Nội bộ · …"); tab luồng khách loại chúng bằng `thean_ops_internal_sql($t)` trong `thean_ous_board_tab_sql()`, tab nội bộ chọn bằng `thean_ops_internal_sql($t, false)`. `thean_ops_step_compute()` trả thêm `internal`; đơn gộp Shopee vẫn ngoài board. Nút **🙅 Không phải nội bộ** (`order-internal-flow.php`, popup kind `notinternal` ở order-flow-popup.js → task `not_internal_preview` / `not_internal` của thean_order_workspace): tick chọn ✉️ bỏ email nội bộ khỏi billing (thay email nhập tay / email thật của khách gắn) và 👤 tạo / gắn tài khoản khách theo SĐT (billing → shipping, 0/84/+84) rồi email thật — bỏ qua tài khoản nhân viên / email nội bộ, không có thì tạo khách role customer (email thật hoặc `84SĐT@sms.<domain>`); luôn gỡ `_eim_internal` + ghi `_thean_not_internal`=1 → `thean_order_is_internal()`, SQL board và eim (filter `eim_is_internal_order`) coi là đơn khách.
- **Trang Tạo đơn — danh tính đơn** (`order_creator_guard_operator_identity()` + filter `woocommerce_checkout_customer_id` ở create-order-for-customer.php, cả 2 site): khách vãng lai không mạo danh nên `create_order()` từng gán đơn cho nhân viên đang thao tác → lần sửa sau điền email nhân viên vào đơn. Nay ép customer_id = khách đích (`order_creator_state()['customer_id']`), email người mua trùng email nhân viên (khi đơn không phải của chính nhân viên đó) → thay bằng email khách / để trống + ghi chú đơn. Khách vãng lai: tính giỏ dưới user 0 (`wp_set_current_user(0)`), không dưới role nhân viên — giá theo role / rule ưu đãi theo vai trò không áp nhầm. **Quà Woo Discount Rules khi nạp lại đơn**: `order_creator_load_order` BỎ dòng quà WDR tự thêm (BOGO mua X tặng X/Y — `order_creator_order_item_is_wdr_gift()`: cờ `_oc_auto_gift` ghi lúc lưu, khóa meta wdr+free, hoặc dòng 0đ có meta wdr) — nạp đơn = dựng lại giỏ khách chọn, rule tự thêm quà lại 1 lần; snapshot gắn `auto_gift` → UI hiện dòng 🎁 chỉ đọc, không gửi lên; `populate_cart` bỏ item `auto_gift`. Không để quà thành hàng mua (rule tặng chồng mỗi lần lưu). Tương tự **giảm giá WDR**: phí âm WDR (cờ `_oc_auto_fee` ghi lúc lưu khi phí không khớp phí tay `state['fees']`, đơn cũ: phí âm trùng tiêu đề / nhãn rule — `order_creator_wdr_labels()`) và coupon ảo WDR (không có coupon thật + trùng nhãn rule; mã thật đã xóa như Anxu vẫn giữ) KHÔNG nạp lại vào phí / mã → rule tự áp lại 1 lần (`auto_discounts` trả về UI).
- **Bảng điều phối (order-workspace.php) có đủ nút của dòng đơn /quan-ly-don** (GIỐNG HỆT hithean ↔ theanmarket): box 🖨️ Chứng từ & tiện ích thêm 🧾 Xem hóa đơn (`thean_ous_invoice_url`, tab mới), 📝 Ghi chú đơn (popup `note`), thao tác danh sách đơn còn thiếu (`thean_ow_extra_actions()` — action `woocommerce_admin_order_actions` trừ loại đã có bước / box riêng, so đuôi slug: VD YC hoàn tiền, tra vận đơn) và 🔁 Đổi trạng thái tùy ý (task `any_status`, chỉ `thean_can_change_any_status()`); box Xuất kho có ⏭️ Bỏ qua thiếu chứng từ (popup `skipproof`, chỉ admin); box Khách hàng có 🙅 Không phải nội bộ khi đơn nội bộ. Box Chứng từ nạp lười order-universal-search.php (trang sửa legacy / AJAX render không nạp). Thêm nút mới ở dòng đơn /quan-ly-don → thêm cả vào bảng điều phối.
- **Sự cố giao hàng + mẫu ghi chú** (`woocommerce/orders/order-flow-notes.php`, nạp từ order-ops-step.php — GIỐNG HỆT hithean ↔ theanmarket): đơn bước Chờ giao VC / Đang giao gắn cờ `_thean_delivery_issue` (nút ⚠️ Báo sự cố, BẮT BUỘC ghi chú) → bước `issue`, tab "Sự cố" / nhóm "Sự cố giao hàng" (nhóm ngoại lệ); ✅ Xử lý xong sự cố gỡ cờ, tự gỡ khi đơn Đã giao / Hoàn thành / Hủy / Thất bại / Hoàn tiền. Popup thao tác (`assets/order-flow-popup.js`) hiện chip mẫu ghi chú theo kind từ option `thean_flow_note_templates` (Cài đặt ERP → Xử lý đơn → "Mẫu ghi chú thao tác", 1 mẫu/dòng). Nút 📝 Ghi chú (nội bộ / gửi khách) ở mọi dòng đơn ô tìm / board / `/quan-ly-don` → task `add_note`; sự cố → task `delivery_issue` (AJAX thean_order_workspace). Test: `php tests/order-flow-notes.php`. Tab "Sự cố" (đỏ), "Thiếu chứng từ XK" (cam), "Chờ thu COD" (vàng đậm) trên board có viền + chữ nổi bật (CSS theo `[data-thean-ous-tab="issue|proof|cod"]`).

## Test

Chạy thuần PHP, không cần WordPress: `php tests/<file>.php`
- `order-universal-search.php`, `export-bulk-web.php`, `lucky-wheel-coupon-lookup.php`, `offers-test.php`, `offers-lark-notify.php`, `offers-freshness.php`, `lark-core.php`, `warehouse-export-lark.php`,
  `offers-structured-test.php`, `landing-template-test.php`.
- `my-offers.php`, `loop-offers-button.php`, `loop-rule-price.php`, `offers-order.php`, `out-of-stock-loop.php` (SP hết hàng + không đặt trước ở danh sách: xếp cuối / ẩn — Cài đặt ERP → WooCommerce, option `hithean_oos_loop_mode` + ngoại lệ theo đường dẫn trang `hithean_oos_loop_rules` (`*` = cả nhánh); shortcode `[products het_hang="an|cuoi"]` đè cả hai); UI thanh đáy / "Ưu đãi của tôi": `node tests/site-footer-menu-ui.cjs` (cần jsdom).
- Popup thao tác nhanh (order-quick-modals.php): `node tests/order-quick-modals-ui.cjs` (cần jsdom + php).
- Sản phẩm - Tư vấn: `php tests/consult-flows.php`, `node tests/consult-tools-ui.cjs` (cần jsdom), `php tests/order-product-tools.php`.
- `create-order-ai-address.php` (quy đổi địa chỉ AI tạo đơn); UI popup "Chỉnh đơn" chế độ AI: `node tests/create-order-ai-ui.cjs` (cần jsdom).

## Quy ước

- Commit & push thẳng `main` (như theanmarket).
- Comment / commit message bằng tiếng Việt, kiểu `feat(orders): …`, `fix(…)`.
- `custom-functions/firebase_credentials.json` không commit (.gitignore).

## Tab Sản phẩm - Tư vấn

Registry `thean_order_product_tools()` có 4 mục: Tra thông tin → **📚 Thư viện tư vấn** (`library`) → So sánh → Protein.
**✨ AI tư vấn nằm TRONG Thư viện**: `[consult_library]` render 2 tab con 📚 Thư viện / ✨ AI tư vấn (`hcl_shortcode` gọi
`hpa_shortcode()`; `assets/consult-views.js`, nhớ tab ở sessionStorage, nút **✨ Hỏi AI** chuyển tab + điền nội dung đang tìm).
Link cũ `flows` / `faqs` → `library`; `advisor` → `library` + `?hcl_view=ai` (mở sẵn tab AI). Shortcode `[product_advisor_ai]` và AJAX cũ
vẫn chạy riêng được. CSS + consult-modal.js in 1 lần qua `hcf_base_assets()`. Cùng trang nên AI ↔ Thư viện báo nhau bằng sự kiện
`hcf:library-updated` (detail.source = ai|library, bỏ qua sự kiện của chính mình) ngoài `storage` cho iframe khác.
GIỐNG HỆT theanmarket (khác đường dẫn `shortcodes/` và tiền tố AJAX `hithean_`).

- `[consult_library]` ở `shortcodes/consult-library.php`: một danh sách/tìm kiếm/nhóm, lọc Tất cả / Hỏi đáp nhanh / Kịch bản,
  một form chung (hỏi đáp = 1 câu trả lời; kịch bản = nhiều bước), xuất/nhập chung qua gói `thean-consult-bundle`.
  Mẫu 10 kịch bản nháp và hướng dẫn: [`docs/consultation-starter-scripts.md`](docs/consultation-starter-scripts.md).
- **Mô hình chung, không di chuyển/xóa dữ liệu cũ**: `hcl_normalize()` / `hcl_items()` đọc hai kho hiện tại,
  khóa `faq-N` / `flow-N` không trùng. Lưu/xóa qua adapter giữ nguyên option `hithean_consult_flows`,
  `hithean_consult_faqs` và các lịch sử `*_history` (≤50). Không sao chép sang kho thứ ba; đọc không ghi dữ liệu.
  Hỏi đáp bổ sung `group`, `status`, `note`; dữ liệu cũ mặc định publish. Legacy editor không làm mất các trường mới khi bỏ trống payload.
- Quyền giữ nguyên: nhân viên `edit_shop_orders` xem/copy nội dung publish và thêm hỏi đáp mới;
  `manage_woocommerce` quản lý kịch bản, sửa/xóa mọi loại, xem/duyệt nháp, nhập/xuất. Không đổi loại bản ghi đã lưu.
  Nội dung nháp ở cả hai loại không vào AI hoặc gợi ý. Sửa/xóa lưu lịch sử; số lượt dùng và nguồn FAQ giữ nguyên.
- AI dùng `hcl_ai_sources()` và `hithean_library_suggest`; một nút **Lưu vào thư viện** cho chọn Hỏi đáp / Kịch bản
  (quản lý lưu nháp để duyệt). Cache câu trả lời có dấu vết nội dung thư viện để cập nhật sau khi sửa/duyệt.
  `product_advisor_ai` ở Cài đặt ERP → AI; provider qua `core/ai-providers.php`, không tự gửi khách.
- AJAX `hithean_library_list/save/delete/suggest/copy` khai trong module loader. Thư viện và AI thông báo cập nhật giữa
  các iframe qua sự kiện storage chỉ chứa version, không chứa nội dung khách. Có bản nháp đang sửa thì hoãn làm mới.
- Biến câu mẫu: `{ten}`, `{sp:SKU:title|link|gia|ton_kho}` (ton_kho: còn hàng / đặt trước không thông báo → rỗng, hết hàng → TẠM HẾT HÀNG, đặt trước có thông báo → SẮP VỀ THÊM), `{nhom:slug:title|link}` (product_tag),
  `{danh_muc:slug:title|link}` (product_cat), `{thuong_hieu:slug:title|link}`.
  `consult-variables.php` tra dữ liệu công khai, tối đa 60 biến/lượt; xem trước/copy và AI dùng dữ liệu từng site.
  Copy tra lại dữ liệu, chặn khi biến sai/thiếu. Gói xuất giữ token, không đóng băng giá/link của site nguồn.
- Mobile ≤760px: form mở bằng CTA trong native dialog qua `consult-modal.js`; đóng/Escape giữ bản nháp,
  lưu thành công đóng popup, lỗi hiện trong popup, chuyển desktop trả chính form về trang.
- Kiểm tra: `php tests/consult-library.php`, `node tests/consult-library-ui.cjs`, `php tests/consult-flows.php`,
  `php tests/consult-variables.php`, `node tests/consult-tools-ui.cjs`, `node tests/consult-mobile.cjs`,
  `node tests/consult-variables-ui.cjs`, `php tests/order-product-tools.php`, `node tests/order-workspace-tabs.cjs`.

## Tab 🏦 Sepay ở `/quan-ly-don`

`thean_order_portal_render_sepay_tab()` (order-portal.php, giống hệt bản theanmarket; chỉ khi có plugin eim + `manage_woocommerce`):
iframe widget hub mở bằng tab `sepay_all` = Hàng đợi Sepay hiện đủ mọi giao dịch, không lọc theo site (cần eim ≥ 0.16.96 ở hub). URL mang token
dùng 1 lần → `order-workspace-tabs.js` gọi AJAX `child_theme_hub_sepay_url` (payment-hub-link.php) lúc mở tab / "↻ Tải lại"; widget báo
`eim:payment-confirmed` → quay lại tab Đơn hàng thì board tự làm mới.

## Board tab Hoàn hàng ở `/quan-ly-don`

Khung `[order_return_management]` (shortcodes/shortcode-order-return-manager.php) ngay dưới danh sách đơn hoàn:
`thean_order_portal_render_returns_panel()` (order-portal.php, giống hệt bản theanmarket), iframe công cụ `?thean_order_tool=returns`
(`thean_order_return_tools()` ở order-product-tools.php); chỉ `manage_woocommerce`, iframe tải lần đầu mở tab; xử lý hoàn trong khung → board tự Làm mới.

## Đơn chưa upload ảnh trong form xuất kho

`[upload_export_images_form]` có danh sách **Đơn chưa upload ảnh**, mặc định **30 ngày qua** theo ngày tạo;
chọn 60/90 ngày và trạng thái, 20 đơn/trang. Không gồm Hủy/Thất bại/Hoàn tiền/đơn nháp hoặc đơn gộp Shopee
(`_spx_date`). Nút Upload ảnh điền sẵn ID vào form đơn website; không đổi đơn khi đang chọn ảnh cho đơn khác.
Sau upload thành công, danh sách làm mới và giữ bộ lọc. Helper dùng chung `orders/order-export-missing-images.php`,
CSS/JS `orders/assets/export-missing-images.*`; AJAX `thean_export_missing_images` khai trong module export của loader,
kiểm nonce + `manage_woocommerce` + `upload_files`. SQL giới hạn cửa sổ 90 ngày, lấy 21 ID trước phân trang;
HPOS kiểm cả meta chính và legacy fallback để không báo thiếu ảnh cũ. Không đổi trạng thái hay xác nhận xuất kho.
Kiểm tra: `php tests/export-missing-images.php`, `node tests/export-missing-images.cjs`.

## Tìm khách khi tạo đơn

`order_creator_prefer_customers_with_orders()` dùng chung cho tìm khách thủ công và AI: nhiều tài khoản khớp mà có tài khoản có đơn thì chỉ giữ tài khoản có đơn; tất cả chưa có đơn thì giữ nguyên. AI lọc trước giới hạn 5 tài khoản. Đọc lịch sử qua WooCommerce API, dùng chung cache trong request với phương thức thanh toán mặc định (kể cả kết quả không có đơn). Test: `php tests/create-order-customer-matches.php`.
