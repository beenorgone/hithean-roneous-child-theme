# Standalone order workspace

`/quan-ly-don/` provides the existing order board, search, quick actions, product
and export tools, plus **Tạo đơn** and **📝 Nhật ký** tabs. Theanmarket also retains its Shopee
workspace; Hithean retains its own metadata and action adapters.

## 🤖 Trợ lý AI tab

- Icon-only tab immediately left of **📋 Đơn hàng** (label "Trợ lý AI" is visually hidden but read by screen
  readers and shown in the mobile ☰ menu). It hosts the staff assistant chat inline instead of the floating button; the
  red badge counts open 📥 items + 📚 drafts for managers. Open directly with `?thean_workspace=assistant`.
  Details: [staff assistant](staff-assistant.md).

## 📝 Nhật ký tab

- The portal stylesheet sizes the log iframe to the full panel width and viewport
  height (minimum 480px). Its heading and actions wrap on narrow screens so the
  form does not fall back to the browser default 300 × 150px frame.

- `quick-log/boot.php` (required by `order-ops-step.php`, every request): settings
  (Cài đặt ERP → Xử lý đơn → 📝 Ghi nhật ký, **on by default**), the tab panel and
  the `quick_log_ai` AI feature. Visible to `manage_woocommerce` only.
- The tab iframes `/quan-ly-don/?thean_quick_log=1` (`quick-log/quick-log.php`,
  module-loader path `/quan-ly-don` + AJAX `thean_quick_log_*`): search an order with
  the board's own search syntax → text + images (✨ AI, 📋 short report) → preview →
  write an **internal order note** via `thean_order_add_flow_note()`. Nothing is sent
  to the customer or to Lark/Telegram.
- `quick-log/core/` and `quick-log/assets/` are copied from ivarvietnam
  (`php tools/quick-log-sync.php` there) — do not edit here. `boot.php`,
  `quick-log.php` and `tests/quick-log.php` are identical theanmarket → hithean.

## 🤝 B2B tab (Theanmarket)

- Read-only IVAR dealer price book (the Active book's locked version, same as the dealer portal) for reference when
  quoting B2B customers. `manage_woocommerce` only; shown when `child_theme_hub_b2b_enabled()` (theanmarket
  `payment-hub-link.php`: eim plugin on a satellite). Hithean defines no such function, so the tab never renders there.
- Same embedding as 🏦 Sepay / 🚚 Đối soát vận chuyển: `order-workspace-tabs.js` calls AJAX
  `child_theme_hub_b2b_price_url` when the tab opens or on ↻ Tải lại → `eim_embed_signed_url('bang-gia-dai-ly/doi-tac/',
  ['tab' => 'b2b_price'])` (connection shared secret, single-use token, a few minutes). IVAR serves
  `custom-functions/erp/modules/b2b/includes/partner-embed.php`: checks the token, frames only for the connection
  origin, shows the policy tabs ticked in IVAR Cài đặt B2B → "Bảng giá nhúng sang site đối tác" (default: all except
  SPECIAL), logs each view (`partner_embed_view`, IVAR /b2b/?view=portal-log). Requires eim "Cho phép nhúng" on IVAR.
- F5 inside the frame shows "Liên kết đã dùng" (single-use token): use ↻ Tải lại. Test: `node tests/order-b2b-tab.cjs`.

## Loading and access

- The existing frontend module registry loads `order-portal.php` only for the
  exact normalized `/quan-ly-don` path. It has no AJAX or shortcode loader entry.
- `order-navigation.php` is required on WooCommerce order admin requests (before
  `admin_init`), lazily at `admin_init` on other admin pages (menu links only), and
  by the portal itself. Frontend and AJAX requests load neither.
- The portal requires login and `edit_shop_orders` or `manage_woocommerce` before
  requiring any UI modules. Individual existing endpoints still check their own
  nonces, capabilities, order locks, payment and inventory rules.
- The document sends no-cache, noindex and same-origin framing headers. It renders
  an independent HTML shell and prints explicit assets/renderers without invoking
  `wp_head`, `wp_footer`, `admin_head` or `admin_footer`.
- The creator is the existing `/tao-don/?thean_order_embed=1` page, loaded only
  when its tab opens. That mode prints explicit dependencies plus the payment hub
  bridge, preserving the original form/configuration and server-side behavior.
  Its iframe stays mounted across tab switches. Nothing is saved by switching tabs.
- A successful creator save reports its order ID to the parent. The parent checks
  the exact iframe source, origin and positive integer ID before requesting the
  existing incremental row refresh. It never replays the create/save request.
- Opening directly with `?thean_workspace=create` defers the initial board read
  until the Orders tab is selected. `order_id` can open an existing order in the
  creator; the existing creator endpoint controls edit permissions.

## Layout

No page header: the workspace tabs row carries a right-aligned "Phiên bản cũ ↗" link
(`thean_order_portal_legacy_url()`, the Woo list with `thean_wc_list=1`). The search
form is `display:contents`; only `.thean-ous-bar__sticky` (search row + range filter +
suggestions) sticks on the Orders tab. Workspace tabs and the board's flow-step tabs
scroll away. JS measuring the bar uses `.thean-ous-bar__sticky` (the form has no box).

## First board page and timings

The portal pre-renders the first board page of the tab the client will open
(`?thean_board`, else the `thean_ous_tab` cookie the board JS writes with its
localStorage tab) through `thean_ous_board_payload()`, the same function the
`thean_order_usearch_board` AJAX handler uses, and prints it as
`theanOusCfg.boardInitial`. The client uses it once, only when the requested tab
and range match; otherwise it does the usual AJAX read. `?thean_workspace=create`
and any server error skip pre-rendering. `print-pxk.php` is loaded so row actions
match the admin-ajax rows. Plugins that add order actions only under `is_admin()`
would be missing from pre-rendered rows until the next refresh.

The document is buffered and sends `Server-Timing` (`wp_boot`, `board_*`,
`portal_render`, `portal_total`); compare with the board AJAX `Server-Timing`.

## Navigation and fallback

Order list menu links are rewritten on every non-AJAX admin page: the theme loader
requires `order-navigation.php` at `admin_init` (PHP_INT_MAX) and calls
`thean_order_portal_rewrite_menu()`. Never at `admin_menu`: `wp-admin/menu.php` runs
`user_can_access_admin_page()` against the menu right after it, so rewritten slugs make
WordPress deny the Woo order pages. Order screens keep native slugs and load the module
earlier for the redirect.
Existing HPOS/legacy list URLs redirect early on safe GET navigation. Board/date
and text-search parameters survive; native order statuses become `/tt` searches.
New-order and Phone Orders navigation opens the creator tab.

POSTs, AJAX, edit screens, nonce-bearing and bulk-action URLs remain in WooCommerce.
Trash/draft lists also retain the native list. Every other list link — including bookmarked
filtered views (customer, month, sort/paging, Admin Columns Pro `ac-rules` / `acp_filter`, plugin
order-type filters) — lands on the portal; filters the board can't apply are simply dropped.
`thean_wc_list=1` explicitly bypasses redirection; the "Phiên bản cũ" tab-row button links to it.
No database page or rewrite flush is required: routing uses the same path-driven
frontend module mechanism as the existing full-page tools.

## Validation and rollout

Run `php tests/order-portal.php`, the order search/workflow/HPOS/review suites, and
`node tests/order-workspace-tabs.cjs` with a current jsdom (26 was used locally).
Also run the board and incremental-row DOM tests, PHP lint and `git diff --check`.

Local DOM tests cover iframe lazy loading/preservation and rejected/accepted
cross-window messages. Local browser fixtures verify the shell layout; these
are not authenticated WordPress or live order/payment/shipping validation.

After deploying both themes, verify login/403, both legacy and HPOS navigation,
the Woo fallback, board reads and all popups on each site. Review Query Monitor
on the new document and its AJAX reads separately: the document no longer runs
the admin lifecycle, but the existing AJAX endpoints still use WordPress admin
bootstrap. Record actual server timings before claiming a production speedup.

## Sự cố đơn hàng

Nhãn, popup xử lý, bộ lọc và quy tắc chặn dùng hệ thống [Sự cố đơn hàng](order-incidents.md). Dữ liệu dùng meta đơn hiện có, không thêm bảng.

Các liên kết trong cột **Thao tác tiếp theo** mở tab mới (`target="_blank"`, `rel="noopener"`) để giữ trang quản lý đơn hiện tại. Các thao tác có handler popup vẫn được xử lý ngay trong trang.
