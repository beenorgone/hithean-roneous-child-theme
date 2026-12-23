# Luồng xử lý đơn WooCommerce

Xem thêm [trang quản lý đơn](order-portal.md), [sự cố đơn hàng](order-incidents.md) và [hiệu năng board](order-board-performance.md) theo phần đang làm.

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
- GHTK: nút **🚚 GHTK** ở dòng đơn / xem nhanh / bảng điều phối mở popup với **Đăng đơn lên GHTK** và **Cập nhật trạng thái**.
  Iframe cùng origin tải lười trang sửa đơn và gọi nút gốc DevVN 2.4.4 (`.devvn_ghtk_popup_button` mở form, `.check_status_ghtk` cập nhật); đăng đơn vẫn cần kiểm tra/xác nhận form của plugin. Có liên kết mở trang sửa đơn nếu phiên đăng nhập, quyền hoặc plugin không sẵn sàng. Khi đóng sau request, phát sự kiện làm mới đúng đơn. Không đổi lịch đồng bộ hoặc mapping.
  Adapter `orders/order-ghtk-popup.php` nạp qua general loader, assets chỉ nạp trên portal/màn đơn và khi có DevVN + quyền quản lý. Portal gọi enqueue trực tiếp trước khi in assets vì trang độc lập không chạy `wp_head`/`wp_enqueue_scripts`. Giữ fallback `#step-ghtk` khi không có adapter.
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

## Đồng bộ GHTK hằng ngày

Tác vụ đối chiếu API bù webhook thiếu, mặc định tắt; cấu hình tại Cài đặt ERP → Xử lý đơn → Đồng bộ GHTK. Dùng mapping DevVN đang có, không tự nhận tiền COD hoặc xác nhận hàng hoàn về kho. Đọc [đồng bộ GHTK](ghtk-daily-sync.md) trước khi đổi worker, adapter hoặc guard webhook.

## Khóa đơn cũ (`woocommerce/orders/order-age-lock.php`, dùng chung theanmarket)

Đơn cũ = tạo **trước ngày mốc** chọn ở Cài đặt ERP → Xử lý đơn → "Khóa đơn cũ" (option `thean_order_age_lock_cutoff`; trống = hơn 365 ngày —
`thean_order_lock_cutoff_ts()`, thông báo dùng `thean_order_lock_label()`; board dùng cùng mốc). Người dùng chỉ admin (thao tác tay) đổi được trạng thái; **mọi tiến trình tự động** (cron, WP-CLI, REST — kể cả
hub eim đổi trạng thái / đối soát, Action Scheduler, request không đăng nhập như webhook) bị chặn ở `woocommerce_before_order_object_save`
và ghi chú vào đơn. `order-auto-tasks.php` không chạy dây chuyền trên đơn cũ. Tạm nới có thời hạn (1 giờ … 3 ngày) ở Cài đặt ERP →
Xử lý đơn → "Khóa đơn cũ" (option `thean_order_age_lock_relax`). Board "Tải đơn cần xử lý" luôn bỏ đơn cũ (theo mốc). Test: `php tests/order-age-lock.php`.

## Chờ thu COD trên `/quan-ly-don/`

Tab COD theo dõi song song với bước vận hành: đơn COD đã tới bước giao hàng (chờ giao VC / đang giao / đã giao / hoàn thành) chưa xác nhận thanh toán trong phạm vi bộ lọc board (giữ mốc khóa đơn cũ, ngày tạo, luồng đơn nội bộ và loại đơn gộp Shopee). Meta `_thean_ops_cod` lưu nhóm `cod_fast` (COD chưa xác nhận thanh toán, đồng thời có trạng thái Đang giao nhanh / Đã giao / Hoàn thành — trừ GHTK/Viettel đã giao / hoàn thành; trống đơn vị giao hoặc nhãn giao nhanh không tự đủ điều kiện) và `cod_delivered` (GHTK / Viettel đã giao / hoàn thành, nằm dưới nhóm giao nhanh). GHTK / Viettel chưa giao xong bị loại khỏi tab COD. Hoàn thành không tự coi là xác nhận thu COD; vẫn đọc audit thanh toán / ngày nhận + tài khoản nhận tiền và trạng thái thanh toán. Hủy / Thất bại / Hoàn tiền / đơn kế toán không vào hàng đợi thu. Loại đơn còn chờ xác nhận, lấy hàng hoặc kiểm tra xuất kho; nhãn giao nhanh / chọn đơn vị giao không đủ để vào tab. Version bước 14 tính lại cả COD hoàn thành trong mốc khóa, không giới hạn theo tuổi chứng từ xuất kho. Test: `php tests/order-workflow-routing.php`, `python3 tests/order-universal-search-ranges.py`, `node tests/order-universal-search-row-updates.cjs`.

## ☁️ Dời ảnh đơn cũ sang Drive (`woocommerce/orders/order-image-archive.php`, dùng chung 2 site)

- Ảnh chứng từ đơn (tiền tố `order-export-image-`, `xuat-kho-lo-`, `order-return-`, `spx-`; danh mục ở
  `THEAN_ARCHIVE_KINDS`) cũ hơn N ngày (mặc định 30) → plugin Storage Link chép lên
  `<thư mục>/<site>/<loại>/<YYYY-MM>/<mã đơn>_<tên>`. Cron `thean_image_archive_tick` (lịch `thean_10min`), **chỉ 0h–6h**,
  ≤ 20 ảnh / lượt; tải lên, thử lại, so checksum do hàng đợi của plugin lo.
- Xong việc: so lại SHA-256 → ghi meta attachment (`_thean_archive_state`, `_thean_archive`, `_thean_archive_bytes`) →
  đổi URL trong `warehouse_export_images` / `issue_report_images` / `issue_result_images` sang `/?thean_archived_image=<id>`
  → xoá file gốc và bản phụ (thumbnail, WebP/AVIF, backup + dòng DB của EWWW; `sizes` trong metadata về rỗng).
  Ảnh đã dời trước bản này: chạy `thean_archive_purge_derived()` cho từng ảnh `archived` một lần. Checksum lệch / việc lỗi hẳn → `failed`, giữ file, hiện ở màn cài đặt.
- Xem ảnh đã dời: `wp_get_attachment_url()` trả URL proxy; chỉ người có `manage_woocommerce`, lấy từ Drive (bản tạm 24 giờ).
  AI kiểm ảnh (xuất kho, Shopee) đọc ảnh qua `thean_archive_local_path()` / `thean_archive_url_to_id()`: ảnh đã dời →
  bản tạm tải từ Drive (24 giờ, kiểm SHA-256), nên vẫn kiểm được đơn cũ.
- **Mặc định tắt.** Cài đặt ERP → Xử lý đơn → ☁️ Dời ảnh đơn cũ sang Drive: bật, tài khoản, thư mục, số ngày, Chạy thử 5 ảnh,
  Thử lại ảnh lỗi, số ảnh / dung lượng đã giải phóng. Test: `php tests/order-image-archive.php` (giữ byte 2 site).

## Sự cố đơn hàng dùng chung

`woocommerce/orders/order-issues.php` + `assets/order-issues.{js,css}` **GIỐNG HỆT Hithean ↔ Theanmarket**; nạp mọi request qua general loader (AJAX `thean_order_issues`, cron, guard). Một sự cố mới/một meta `_thean_issue_{id}`, không thêm bảng; sự cố giao hàng dùng adapter nguồn cũ. Registry trong code mở rộng loại phát hiện/cảnh báo/chặn; bộ lọc Sự cố dùng chỉ mục meta có thể dựng lại. Đơn gần nhau ≤24h cùng tài khoản/SĐT/email cần kiểm tra từng đơn trước thao tác thực hiện đơn; chứng từ kế toán, hủy/thất bại/hoàn tiền và đơn gộp Shopee bị loại. Hai cảnh báo "7 ngày chưa giao xong" và "7 ngày GHTK chưa giao xong" chỉ cảnh báo; GHTK tính từ ngày bắt đầu Đang giao đã lưu, không đoán từ ngày tạo vận đơn. Tab Sự cố chia nhóm theo sự cố chính, ưu tiên đang chặn; mỗi đơn hiện một lần. Đọc [docs/order-incidents.md](order-incidents.md) trước khi đổi quy tắc. Test: `php tests/order-issues.php`, `node tests/order-issues-ui.cjs`, `php tests/run.php`.

## Sự cố giao hàng & mẫu ghi chú

- **Luồng ngoại lệ Đơn nội bộ** (tab `internal` của board, nhóm 'side' — order-ops-step.php / order-universal-search.php, GIỐNG HỆT hithean ↔ theanmarket): đơn nội bộ (cờ `_eim_internal` / domain email nội bộ ở Cài đặt ERP → Xử lý đơn) KHÔNG còn bị loại khỏi board mà chỉ hiện ở tab "Đơn nội bộ" (mọi bước, nút thao tác theo bước thật, gợi ý "🏢 Nội bộ · …"); tab luồng khách loại chúng bằng `thean_ops_internal_sql($t)` trong `thean_ous_board_tab_sql()`, tab nội bộ chọn bằng `thean_ops_internal_sql($t, false)`. `thean_ops_step_compute()` trả thêm `internal`; đơn gộp Shopee vẫn ngoài board. Nút **🙅 Không phải nội bộ** (`order-internal-flow.php`, popup kind `notinternal` ở order-flow-popup.js → task `not_internal_preview` / `not_internal` của thean_order_workspace): tick chọn ✉️ bỏ email nội bộ khỏi billing (thay email nhập tay / email thật của khách gắn) và 👤 tạo / gắn tài khoản khách theo SĐT (billing → shipping, 0/84/+84) rồi email thật — bỏ qua tài khoản nhân viên / email nội bộ, không có thì tạo khách role customer (email thật hoặc `84SĐT@sms.<domain>`); luôn gỡ `_eim_internal` + ghi `_thean_not_internal`=1 → `thean_order_is_internal()`, SQL board và eim (filter `eim_is_internal_order`) coi là đơn khách.
- **Trang Tạo đơn — danh tính đơn** (`order_creator_guard_operator_identity()` + filter `woocommerce_checkout_customer_id` ở create-order-for-customer.php, cả 2 site): khách vãng lai không mạo danh nên `create_order()` từng gán đơn cho nhân viên đang thao tác → lần sửa sau điền email nhân viên vào đơn. Nay ép customer_id = khách đích (`order_creator_state()['customer_id']`), email người mua trùng email nhân viên (khi đơn không phải của chính nhân viên đó) → thay bằng email khách / để trống + ghi chú đơn. Khách vãng lai: tính giỏ dưới user 0 (`wp_set_current_user(0)`), không dưới role nhân viên — giá theo role / rule ưu đãi theo vai trò không áp nhầm. **Quà Woo Discount Rules khi nạp lại đơn**: `order_creator_load_order` BỎ dòng quà WDR tự thêm (BOGO mua X tặng X/Y — `order_creator_order_item_is_wdr_gift()`: cờ `_oc_auto_gift` ghi lúc lưu, khóa meta wdr+free, hoặc dòng 0đ có meta wdr) — nạp đơn = dựng lại giỏ khách chọn, rule tự thêm quà lại 1 lần; snapshot gắn `auto_gift` → UI hiện dòng 🎁 chỉ đọc, không gửi lên; `populate_cart` bỏ item `auto_gift`. Không để quà thành hàng mua (rule tặng chồng mỗi lần lưu). Tương tự **giảm giá WDR**: phí âm WDR (cờ `_oc_auto_fee` ghi lúc lưu khi phí không khớp phí tay `state['fees']`, đơn cũ: phí âm trùng tiêu đề / nhãn rule — `order_creator_wdr_labels()`) và coupon ảo WDR (không có coupon thật + trùng nhãn rule; mã thật đã xóa như Anxu vẫn giữ) KHÔNG nạp lại vào phí / mã → rule tự áp lại 1 lần (`auto_discounts` trả về UI).
- **Bảng điều phối (order-workspace.php) có đủ nút của dòng đơn /quan-ly-don** (GIỐNG HỆT hithean ↔ theanmarket): box 🖨️ Chứng từ & tiện ích thêm 🧾 Xem hóa đơn (`thean_ous_invoice_url`, tab mới), 📝 Ghi chú đơn (popup `note`), thao tác danh sách đơn còn thiếu (`thean_ow_extra_actions()` — action `woocommerce_admin_order_actions` trừ loại đã có bước / box riêng, so đuôi slug: VD YC hoàn tiền, tra vận đơn) và 🔁 Đổi trạng thái tùy ý (task `any_status`, chỉ `thean_can_change_any_status()`); box Xuất kho có ⏭️ Bỏ qua thiếu chứng từ (popup `skipproof`, chỉ admin); box Khách hàng có 🙅 Không phải nội bộ khi đơn nội bộ. Box Chứng từ nạp lười order-universal-search.php (trang sửa legacy / AJAX render không nạp). Thêm nút mới ở dòng đơn /quan-ly-don → thêm cả vào bảng điều phối.
- **Sự cố giao hàng + mẫu ghi chú** (`woocommerce/orders/order-flow-notes.php`, nạp từ order-ops-step.php — GIỐNG HỆT hithean ↔ theanmarket): đơn bước Chờ giao VC / Đang giao gắn cờ `_thean_delivery_issue` (nút ⚠️ Báo sự cố, BẮT BUỘC ghi chú) → bước `issue`, tab "Sự cố" / nhóm "Sự cố giao hàng" (nhóm ngoại lệ); ✅ Xử lý xong sự cố gỡ cờ, tự gỡ khi đơn Đã giao / Hoàn thành / Hủy / Thất bại / Hoàn tiền. Popup thao tác (`assets/order-flow-popup.js`) hiện chip mẫu ghi chú theo kind từ option `thean_flow_note_templates` (Cài đặt ERP → Xử lý đơn → "Mẫu ghi chú thao tác", 1 mẫu/dòng, ≤ 500 ký tự/mẫu, dạng `Tiêu đề :: Nội dung` — chip chỉ hiện tiêu đề, bấm chèn nội dung; không có `::` thì chip hiện ≤ 40 ký tự đầu + "…"; tách ở `thean_flow_note_template_split()`, cfg popup nhận `[{label, text}]`). Mẫu mặc định thêm về sau khai ở `thean_flow_note_templates_additions()` (rev → kind → mẫu): site đã lưu option được chèn một lần (`thean_flow_note_templates_rev`), xóa ở trang cài đặt thì không quay lại. Mẫu cùng nội dung (kể cả bản chưa có tiêu đề) được thay tại chỗ, không thêm bản trùng. Rev 1–2: mẫu gửi khách "Hủy vận đơn, phí hoàn tính đơn sau" (phí giao/hoàn tính vào khoản phải trả đơn sau). Nút 📝 Ghi chú (nội bộ / gửi khách) ở mọi dòng đơn ô tìm / board / `/quan-ly-don` → task `add_note`; sự cố → task `delivery_issue` (AJAX thean_order_workspace). Test: `php tests/order-flow-notes.php`. Tab "Sự cố" (đỏ), "Thiếu chứng từ XK" (cam), "Chờ thu COD" (vàng đậm) trên board có viền + chữ nổi bật (CSS theo `[data-thean-ous-tab="issue|proof|cod"]`).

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

## Tab 🏦 Sepay ở `/quan-ly-don`

`thean_order_portal_render_sepay_tab()` (order-portal.php, giống hệt bản theanmarket; chỉ khi có plugin eim + `manage_woocommerce`):
iframe widget hub mở bằng tab `sepay_all` = Hàng đợi Sepay hiện đủ mọi giao dịch, không lọc theo site (cần eim ≥ 0.16.96 ở hub). URL mang token
dùng 1 lần → `order-workspace-tabs.js` gọi AJAX `child_theme_hub_sepay_url` (payment-hub-link.php) lúc mở tab / "↻ Tải lại"; widget báo
`eim:payment-confirmed` → quay lại tab Đơn hàng thì board tự làm mới.

## Board tab Hoàn hàng ở `/quan-ly-don`

Khung `[order_return_management]` (shortcodes/shortcode-order-return-manager.php) ngay dưới danh sách đơn hoàn:
`thean_order_portal_render_returns_panel()` (order-portal.php, giống hệt bản theanmarket), iframe công cụ `?thean_order_tool=returns`
(`thean_order_return_tools()` ở order-product-tools.php); chỉ `manage_woocommerce`, iframe tải lần đầu mở tab; xử lý hoàn trong khung → board tự Làm mới.

## 💸 Phí phát sinh đơn hủy / thu hồi → phải thu khách

`woocommerce/orders/order-anxu-fee.php` + `assets/order-anxu-fee.js` + `tests/order-anxu-fee.php` — **GIỐNG HỆT theanmarket** (sửa thì chép
cả 2 site; tài liệu đầy đủ ở `docs/order-workflow.md` của theanmarket). Hithean không có Anxu (`thean_anxu_fee_enabled()` = false) nên chỉ
ghi phải thu: đơn hoàn do khách hủy / thu hồi / không nhận (`return_status` Cần thu hồi / Chờ hoàn (Thu hồi | Hủy | Không giao được), hoặc
đã nhận hàng hoàn mà đơn Hủy / Thất bại) + có SĐT hoặc email → nút **💸 Ghi phí phát sinh** ở `/quan-ly-don` (Thao tác tiếp theo, Xem
nhanh nhóm Hoàn) và box ↩️ Hoàn hàng. Nhập số tiền + lý do → đơn gốc lưu `_thean_anxu_due` (đ) + khóa SĐT `_thean_anxu_due_phone`
(0xxxxxxxxx) / email `_thean_anxu_due_email`; không cần tài khoản. Đơn tiếp theo trùng SĐT HOẶC email (checkout / Trang Tạo đơn) tự có
dòng phí "Phí phát sinh chưa thu — đơn #…"; lưu đơn (không phải nháp) → gắn `_thean_anxu_due_order`; đơn sau đã thanh toán
(`thean_ow_payment_state`) hoặc Hoàn thành → tất toán, loại khỏi phải thu. Đơn sau Hủy / Thất bại / Hoàn tiền / xóa hoặc gỡ dòng phí → mở
lại. Trang Tạo đơn (`order-creator/create-order-for-customer.php`): `state['editing_order_id']`, SĐT / email người đặt vào `WC()->customer`,
dòng phí khi sửa đơn bắn `woocommerce_checkout_create_order_fee_item`. AJAX `thean_anxu_fee` (nạp mọi request). Test: `php tests/order-anxu-fee.php`.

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

### Mẫu xác nhận đơn đặt trước

Mẫu **Xác nhận đơn đặt trước** nằm trong 📝 Ghi chú → Gửi khách (email) tại `/quan-ly-don`. Nội dung xác nhận đã tiếp nhận đơn và kho sẽ thông tin khi hàng sẵn sàng xử lý. Rev 3 bổ sung một lần vào cài đặt đã lưu, giữ các mẫu riêng; sau khi xóa mẫu trong cài đặt, mẫu không tự xuất hiện lại. Code và kiểm thử mẫu ghi chú đồng bộ giữa Theanmarket và Hithean.
