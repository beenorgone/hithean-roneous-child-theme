# Công cụ storefront, ưu đãi và Lark

## Thanh menu đáy toàn site & ưu đãi

- **Lucky Wheel** (`marketing/lucky-wheel/ui.php`, `lucky-wheel.{css,js}`): kim SVG cố định ở trên; nền bánh xe chia đúng số ưu đãi
  đang bật, nhãn chọn màu tương phản theo ô. Khách bấm **“Bấm vào một ưu đãi bạn muốn nhận”** → mở hướng dẫn tạo mã,
  nhập Email hoặc số điện thoại → **Nhận mã ưu đãi**. Hết 3 lượt vẫn cần bấm chọn ưu đãi mới mở form.
  Đã quay nhưng chưa có mã: nút ×, nền ngoài, Escape và “Tắt vòng quay” cùng hiện cảnh báo; khách tiếp tục nhận mã
  hoặc chọn “Đóng, nhận mã sau” (giữ kết quả hiện có). Chưa quay / đã có mã thì đóng trực tiếp.
  Sau khi sửa asset chạy `node custom-functions/marketing/lucky-wheel/build-assets.js`. Test: `node tests/lucky-wheel-ui.cjs`
  (HTML PHP thật, phản hồi AJAX giả lập, kiểm cả JS nguồn và bản minify; không tạo coupon thật).
  Phần thưởng (Rewards JSON): `max_value` với `percent` = giảm tối đa — khi % × giỏ vượt trần, coupon tính như
  `fixed_cart` = trần (`thean_lw_capped_percent_override`, file gốc `lucky-wheel.php`, chạy cả khi tạo đơn hộ).
  `product_ids` (percent/fixed_cart) = mã chỉ áp cho sản phẩm đó. Test: `php tests/lucky-wheel-rewards.php`.
  **Mã test** (trang Lucky Wheel → khung "Mã test"): chọn phần thưởng (kể cả đang tắt) → mã `LW-TEST-…` dựng bằng
  `thean_lw_build_reward_coupon()` — cùng hàm với mã khách nhận, dùng 1 lần, hết hạn 2 giờ, meta `_thean_lw_test`;
  không gắn liên hệ nên không hiện ở Ưu đãi của tôi / tạo đơn hộ / Sheets. Đơn đặt bằng mã test là đơn thật — hủy sau khi thử.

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

## Chat trên trang sản phẩm

Nút “Chat với The An” hiện logo Facebook/Zalo, mở dialog “Chọn kênh của nhãn hàng:” với hai nút Facebook và Zalo OA. Markup/link ở `woocommerce/single-product/add-to-cart/product-ctas.php`; hành vi và styling ở `product-purchase.{js,css}`, dùng khung `.hithean-offers-dialog`. Đóng bằng ×, Escape hoặc nền ngoài; trả focus về nút chat.

## Báo hàng và ngừng kinh doanh

`woocommerce/products/stock-notify.php` (module `stock_notify`: trang SP / admin / AJAX / cron): SP hết hàng không cho đặt trước hiện nút desktop trong khu mua hàng + sticky mobile, cùng mở form email/SĐT; email báo tự động khi `instock`, SĐT vào hàng đợi nhân sự. WooCommerce → **Đăng ký báo hàng** chọn danh mục/tag/taxonomy ngừng kinh doanh (OR, danh mục con chọn riêng); nhóm này hiện chữ nhỏ “Ngừng kinh doanh sản phẩm này”, không nhận form. Nơi nhận chọn Database (bảng UNIQUE tạo khi có đăng ký đầu tiên, cron giới hạn lô, giữ 180 ngày) hoặc Google Sheets chỉ định qua Apps Script (không lưu liên hệ local, không cron/email; xử lý ngoài sau). Có thêm **Database + backup Sheets**: ghi local trước, cron backup có retry/revision, tự đưa dữ liệu còn hạn vào hàng đợi và hiện trạng thái backup; schema v2 mở rộng cùng bảng. Mẫu receiver: `tools/stock-notify-google-sheets.gs`. Đọc [docs/stock-notifications.md](stock-notifications.md) trước khi sửa; test `php tests/stock-notify.php`, `node tests/stock-notify-ui.cjs`.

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
