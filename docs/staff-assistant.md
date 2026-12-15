---
audience: dev
owner: người phụ trách kỹ thuật theme
reviewed: 2026-12-15
applies_to: [custom-functions/staff-assistant/, custom-functions/core/ai-providers.php, custom-functions/woocommerce/orders/order-ops-step.php]
---

# Trợ lý hướng dẫn nhân sự (🧭 Hỏi cách dùng)

Chat AI hướng dẫn nhân viên **cách dùng tính năng** của site, theo vai trò:

| Vai trò (khóa) | Phạm vi |
|---|---|
| 💬 CSKH (`cskh`) | Tư vấn, chat với khách: tra SP / HDSD, 📚 Thư viện tư vấn, ✨ AI tư vấn, tạo đơn hộ khách, QR chuyển khoản |
| 🚚 Giao hàng & kho vận (`logistics`) | Gọi xác nhận đơn, xác nhận thanh toán / thu COD, sự cố giao hàng, tạm giữ / hủy, hoàn hàng |
| 📦 Xử lý đơn (`order_ops`) | Trang Tiện ích admin + tab 📤 Xuất kho: soạn hàng, ảnh xuất kho, khóa HSD, nhận hàng hoàn, cuối ngày |

> **Dùng chung với The An Market.** Mọi file code của `custom-functions/staff-assistant/` (PHP, JS, CSS) và
> `tests/staff-assistant*.php|.cjs` **giống hệt** bản theanmarket — sửa ở một site thì chép sang site kia. Khác biệt
> tự nhận theo file có mặt: nguồn HDSD kho (`warehouse-guide.php`) và Xuất kho Shopee không có ở Hi The An nên bị bỏ;
> câu gợi ý / mô tả vai trò bỏ Shopee. **Riêng từng site:** `knowledge/*.md` (đường dẫn `ui_sources`, không Anxu /
> Shopee ở Hi The An — nút phí là **💸 Ghi phí phát sinh**). Ở Hi The An HDSD kho vẫn nằm trong khung 📖 của shortcode.

AI **chỉ hướng dẫn** — không đọc / sửa đơn, không thao tác thay người. Trả lời chỉ từ kho kiến thức bên dưới; không có hướng dẫn thì nói rõ và báo `covered=false` (giao diện hiện "hỏi quản lý").

## Ở đâu, nạp thế nào

- Nút nổi **🧭 Hỏi cách dùng** ở `/tien-ich-admin` (nhóm `tools`), `/tao-don` — mục `staff_assistant` trong `tpc_loader_modules()`; `staff-assistant/notify.php` ở general includes. Không thêm route.
- `/quan-ly-don`: là **tab 🤖** ngay bên trái tab 📋 Đơn hàng (không có nút nổi). `order-universal-search.php` gọi `thean_sa_render_tab_button()` / `thean_sa_render_tab_panel()` (chỉ in khi `thean_order_portal_is_route()` + có quyền); `order-workspace-tabs.js` bật / tắt khung như khu `shopee` (`plain`, không iframe); widget thấy `#thean-sa-mount` thì gắn vào đó, luôn mở. Badge đỏ trên tab = mục 📥 đang mở + câu 📚 chờ duyệt (chỉ quản lý). Mở thẳng: `?thean_workspace=assistant`.
- In ở hook `wp_print_footer_scripts` (chạy cả trang WP thường lẫn shell tự dựng của `/quan-ly-don`). JS không hiện trong iframe (tab nhúng, `?thean_order_embed=1`, `?spx_only=…`).
- Quyền: `edit_shop_orders` hoặc `manage_woocommerce` (kiểm trong module, cả lúc in và AJAX).
- AJAX `thean_staff_assistant_ask` (nonce `thean_sa`): câu hỏi ≤ 1.500 ký tự, vai trò, đường dẫn trang, ≤ 4 lượt hội thoại trước. Hạn mức mềm 12 lượt / phút / người (`THEAN_SA_RATE_PER_MIN`). Câu trả lời cache 12 giờ theo câu hỏi + vai trò + trang + lịch sử + chữ ký kho kiến thức.
- Vai trò chọn lần cuối lưu user meta `thean_sa_role`; chưa chọn thì theo trang (`thean_sa_pages()`). Hội thoại giữ ở `sessionStorage` của tab.
- Feature AI `staff_assistant_ai` (Cài đặt ERP → AI). Provider / model mặc định của Cài đặt ERP; ghim riêng bằng `THEAN_SA_AI_PROVIDER` / `THEAN_SA_AI_MODEL` (wp-config).

## Gửi kèm ảnh

- Nhân viên gửi chữ và / hoặc ≤ 4 ảnh chụp màn hình (`THEAN_SA_MAX_IMAGES`): nút 📷 (chọn / chụp trên điện thoại), dán Ctrl+V vào ô hỏi, kéo-thả vào khung. Chỉ ảnh, không chữ cũng được — câu hỏi mặc định "giải thích màn hình và hướng dẫn".
- Máy chủ kiểm bằng `theme_ai_uploaded_images()` (`core/ai-providers.php`) — **cùng một hàm với AI tạo đơn** (`order_creator_ai_uploaded_images()` gọi lại): ≤ 5MB / ảnh, MIME thật JPG/PNG/WebP/GIF. Ảnh đi qua `theme_ai_call_provider_with_documents()` ở cả lượt hỏi lại khi AI xin thêm mục.
- Ảnh **không lưu** (file tạm của PHP); cache câu trả lời tính theo `md5_file` từng ảnh. Prompt dặn AI không nhắc lại SĐT / email / địa chỉ thấy trong ảnh.

## Câu chưa trả lời được / bị báo sai → quản lý

| Loại | Khi nào | Gộp |
|---|---|---|
| `uncovered` — Chưa có hướng dẫn | AI trả `covered=false` (tự ghi, cả khi câu trả lời lấy từ cache) | Cùng vai trò + cùng câu (bỏ dấu) còn mở trong 7 ngày → tăng `hits`, không báo lại |
| `wrong` — Nhân viên báo sai | Nhân viên bấm **👎 Chưa đúng** dưới câu trả lời, ghi chú tùy chọn | Không gộp; hạn mức mềm 10 lượt / giờ / người |

- Lưu: bảng `{prefix}thean_sa_feedback` (mỗi lượt một dòng; `GET_LOCK` theo khóa gộp). Câu hỏi, câu trả lời, ghi chú bị che SĐT / email (`thean_sa_redact()`) trước khi lưu và gửi; câu có ảnh chỉ ghi "(kèm N ảnh — ảnh không lưu)". Dọn ngẫu nhiên: đã xử lý > 180 ngày, mọi mục > 365 ngày.
- Báo: mục mới → cron một lần `thean_sa_feedback_notify` (không làm chậm câu trả lời) → `child_theme_lark_notify('huong_dan', …)`. Kênh / chủ đề `huong_dan` khai ở `staff-assistant/notify.php` (general includes, bật sẵn):
  - **Có plugin Ops Notify**: chủ đề `huong_dan` → 🔔 Thông báo → chọn **nhóm Telegram** (hoặc Lark, DM…) nhận tin.
  - Không có Ops Notify: Cài đặt ERP → Lark → kênh "Trợ lý hướng dẫn — cần bổ sung" → dán webhook nhóm quản lý.
  - Gửi lỗi (kênh tắt, chưa có webhook…): lưu `notify_error` + `error_log`; quản lý thấy dòng ⚠️ trong 📥 và bấm **↻ Gửi lại**.
- Xử lý: quản lý (`manage_woocommerce`, đổi bằng filter `thean_staff_assistant_manager_cap`) thấy nút **📥 N** trên widget; link trong tin nhắn mở thẳng `/quan-ly-don/?thean_workspace=assistant&thean_sa=inbox`. Mỗi mục: câu hỏi, ghi chú nhân viên, câu trả lời của trợ lý, số lần hỏi → ghi chú xử lý → **✓ Đã xử lý** (khóa theo `status='open'`, hai người bấm cùng lúc chỉ một người thành công). Tab "Đã xử lý (30 ngày)" xem lại.
- Việc của quản lý sau khi nhận: bổ sung `knowledge/*.md` (hoặc HDSD trên giao diện) để lần sau trợ lý trả lời được, rồi đánh dấu đã xử lý.
- AJAX: `thean_staff_assistant_feedback` (nhân viên), `thean_staff_assistant_inbox`, `thean_staff_assistant_resolve` (op `resolve` | `resend`, quản lý).

## 📚 Thư viện câu trả lời — tìm trước, AI sau

- Bảng `{prefix}thean_sa_answers` (`db.php` tạo cùng bảng phản hồi, `THEAN_SA_DB_VERSION`). Một câu = một dòng, khóa `qhash` = vai trò + câu hỏi bỏ dấu (`UNIQUE`); `role` rỗng = mọi vai trò. Trạng thái `draft` (chờ duyệt) | `publish`. Câu hỏi / trả lời che SĐT / email trước khi lưu.
- **Tìm trước** (`thean_sa_library_find()`, chỉ xét câu `publish` đúng vai trò; điểm `thean_sa_library_score()` = từ chung / tổng từ khác nhau của hai câu, bỏ dấu + bỏ từ chung, cộng ít cho cụm 2 từ trùng):
  - Đang gõ (≥ 6 ký tự, chờ 350 ms): ô vàng "📚 Đã có câu trả lời" phía trên ô hỏi (`op=search`).
  - Gửi câu hỏi: điểm ≥ `THEAN_SA_LIBRARY_DIRECT` (0,8) → trả thẳng câu trong thư viện, **không gọi AI**, không tính cache; có nhãn "📚 Từ thư viện" + nút **🤖 Vẫn hỏi AI** (gửi `skip_library=1`). Điểm ≥ `THEAN_SA_LIBRARY_SIMILAR` (0,4) → hiện "Câu tương tự trong thư viện" dưới câu AI. Có ảnh → bỏ qua thư viện.
  - Mở xem một câu gợi ý → `op=use` tăng `uses` (xếp hạng, quản lý thấy câu nào hữu ích).
  - Cố ý khắt khe: khác một chi tiết then chốt ("chuyển khoản" vs "COD", "Shopee" vs "website") chỉ gợi ý, không trả thẳng — test giữ điều này.
- **Lưu**: nút **💾 Lưu vào thư viện** dưới câu AI (không có ở câu chưa có hướng dẫn / câu lấy từ thư viện). Nhân viên → `draft`; quản lý → `publish`. Nhân viên không ghi đè câu đã duyệt (409, gợi ý bấm 👎).
- **Quản lý**: nút 📚 trên widget — Chờ duyệt / Đã duyệt / Tất cả, tìm, ＋ Thêm câu, ✎ Sửa (đổi câu hỏi / trả lời / vai trò; trùng câu khác → 409), ✓ Duyệt, 🗑 Xóa (bấm 2 lần). Xử lý mục 📥 có ô "Câu trả lời đúng" → lưu thẳng vào thư viện (`origin=feedback`, ghi số thư viện vào ghi chú xử lý).
- Câu đã duyệt cũng là **nguồn kiến thức `library`** của AI (`thean_sa_source_library()`): nguồn từ DB nên khai `version` (`thean_sa_library_version()`, đổi mỗi lần lưu / sửa / xóa) thay cho `files` — chữ ký kho đổi, cache kho + cache câu AI cũ tự hết hiệu lực.
- AJAX một cửa `thean_staff_assistant_library`: `op` = `search` · `use` · `save` (nhân viên) · `list` · `update` · `delete` (quản lý).

## Mobile

- Khung phủ đúng vùng nhìn thấy: JS đọc `visualViewport` (bàn phím bật / tắt, cuộn) → biến CSS `--sa-vh` / `--sa-top`; nút nổi mở = toàn màn hình, khóa cuộn trang nền (`html.thean-sa-lock`).
- Ô nhập / ô ghi chú cỡ chữ 16px để iOS không tự phóng to khi chạm (nguyên nhân chính của "nhảy" màn hình).
- Đang gõ (`.is-typing`): ẩn hàng vai trò; mô tả vai trò + dòng chân luôn ẩn trên mobile; hàng vai trò cuộn ngang 1 dòng. Tab 🤖 khi gõ cũng chuyển sang phủ vùng nhìn thấy, rời ô nhập (chờ 250 ms để bấm Gửi / 📷 không làm khung co giữa chừng) thì về như cũ.

## Kho kiến thức — một nguồn sự thật

Mọi nguồn trả về cùng một khuôn **mục** (`knowledge.php`): `id`, `title`, `roles` (rỗng = mọi vai trò), `pages`, `keywords`, `text` (markdown), `url`.

| Nguồn (`thean_sa_sources()`) | Đọc từ | Ghi chú |
|---|---|---|
| `board` | `thean_ops_step_guide()` + `thean_ops_step_tabs()` / `_flow()` (order-ops-step.php) | Cùng chữ với modal 📖 Quy trình của board |
| `warehouse` | `thean_wh_guide_sections()` (warehouse-guide.php) | **Chỉ theanmarket** |
| `shopee` | render `thean_spx_render_guide()` (shopee-export/guide.php) → chữ | **Chỉ theanmarket** |
| `guides` | `staff-assistant/knowledge/*.md` | Chỉ viết phần **chưa có** HDSD trên giao diện |
| `library` | câu `publish` trong `{prefix}thean_sa_answers` | Làm mới theo `version` (DB), không theo file |

- Nguồn có `files` không tồn tại ở site đang chạy (HDSD kho, Xuất kho Shopee chỉ ở theanmarket) bị bỏ — file `sources.php` dùng chung với hithean.
- Kho gom một lần, cache transient `thean_sa_kb` theo chữ ký (đường dẫn + `filemtime` của `files` mỗi nguồn, kết quả `version` nếu nguồn khai, + `THEAN_SA_KB_VERSION`) — sửa file nguồn là tự làm mới.
- **Nguồn lỗi không bị nuốt**: `error_log('[staff-assistant] …')`, cache chỉ 5 phút để thử lại, và quản trị (`manage_options`) thấy dòng cảnh báo ngay dưới câu trả lời. Trùng `id` mục giữa hai nguồn = lỗi nguồn sau.
- Mỗi câu hỏi: `thean_sa_rank()` chấm điểm (từ / cụm 2 từ khớp tiêu đề, từ khóa, nội dung; cộng theo vai trò và trang đang mở) → `thean_sa_pick()` lấy ≤ 6 mục, ≤ 16.000 ký tự gửi nguyên văn + mục lục các mục còn lại. AI cần mục khác thì trả `need_section_ids` → hỏi lại 1 lượt kèm nội dung đó.

## Mở rộng

| Muốn | Làm |
|---|---|
| Thêm chủ đề / sửa hướng dẫn | Sửa hoặc thêm `knowledge/<tên>.md`. Front matter: `id`, `title`, `roles: [..]`, `pages: [..]`, `keywords: [..]`, `ui_sources: [đường dẫn tương đối custom-functions/]`. Mỗi `## ` là một mục; trong mục có thể ghi `<!-- roles: … -->`, `<!-- keywords: … -->`, `<!-- pages: … -->` để ghi đè riêng mục đó. Comment HTML khác là ghi chú cho người viết, không gửi AI |
| Thêm vai trò | Thêm vào `thean_sa_role_defs()` (nhãn, mô tả, ≥ 2 câu gợi ý) hoặc filter `thean_staff_assistant_roles`; gắn `roles: [<khóa>]` vào file kiến thức; nếu là vai trò của tab board thì sửa `thean_sa_board_tab_roles()` |
| Module khác đưa HDSD của nó vào | Filter `thean_staff_assistant_sources`: `['label', 'files' => [file chứa nội dung], 'load' => callable trả mảng mục]`. Đọc từ hàm / dữ liệu đang render HDSD trên giao diện — không chép chữ sang file khác |
| Thêm trang có nút | Thêm đường dẫn vào mục `staff_assistant` của `tpc_loader_modules()` + nhãn / vai trò mặc định qua filter `thean_staff_assistant_pages` |
| Đổi prompt / provider | `thean_sa_system_prompt()`; filter `thean_sa_ai_config` |

Quy ước file kiến thức: chữ **in đậm** CHỈ dùng cho tên nút / tab / khung đúng như trên màn hình. `php tests/staff-assistant.php` kiểm mọi chữ in đậm còn trong mã nguồn `ui_sources` của file đó — đổi tên nút mà quên sửa hướng dẫn thì test đỏ.

## Kiểm tra

- `php tests/staff-assistant.php` — hàm thuần (so khớp thư viện, che SĐT / email, khóa gộp, thẻ thông báo, bỏ dấu, chia markdown, HTML→chữ, xếp hạng, đọc JSON AI), file kiến thức (id, vai trò, nhãn in đậm, `ui_sources`), board / Shopee đọc chung một hàm với giao diện, loader + feature AI.
- `node tests/staff-assistant-ui.cjs` — widget: không hiện trong iframe, đổi vai trò, tham số gửi, ảnh (lọc loại / 5MB / số ảnh, bỏ ảnh, gửi chỉ ảnh), markdown an toàn, nguồn, lỗi máy chủ, 👎 báo sai, 📥 quản lý (mở từ link, gửi lại, đã xử lý + ghi thư viện), 📚 (gợi ý khi gõ, trả thẳng + Vẫn hỏi AI, 💾 lưu, duyệt nháp), gắn trong tab 🤖 + badge, giữ hội thoại, Escape.
- Chưa kiểm được ngoài production: gọi AI thật, hiển thị nút trên từng trang (đặc biệt chồng lên thanh sticky mobile của `/quan-ly-don`). Nghiệm thu: đăng nhập tài khoản CSKH / kho, mở từng trang, hỏi 1 câu mỗi vai trò.
- Chưa kiểm được ngoài production: tạo bảng thật (dbDelta), cron gửi, tin tới Telegram qua Ops Notify.
