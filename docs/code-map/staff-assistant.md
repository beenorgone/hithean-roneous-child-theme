<!-- Sinh tự động bởi tools/docs-sync.php — KHÔNG sửa tay. Sửa docblock trong code rồi chạy `php tools/docs-sync.php`. -->

# `staff-assistant`

> Trợ lý hướng dẫn nhân sự (tab 🤖 /quan-ly-don, 🧭 Hỏi cách dùng): chat AI theo vai trò, thư viện câu trả lời, báo quản lý — dùng chung với theanmarket.

7 file · ~1.800 dòng · 69 hàm (64% có docblock)

[← Mục lục bản đồ code](README.md)

## Điểm vào

| Loại | Tên | File |
|---|---|---|
| AJAX | `thean_staff_assistant_ask` | staff-assistant.php |
| AJAX | `thean_staff_assistant_feedback` | feedback.php |
| AJAX | `thean_staff_assistant_inbox` | feedback.php |
| AJAX | `thean_staff_assistant_library` | library.php |
| AJAX | `thean_staff_assistant_resolve` | feedback.php |
| cron | `thean_sa_feedback_notify` | feedback.php |

## Hook do khu này phát (điểm mở rộng)

Module khác móc vào đây để thêm hành vi — đổi tên là gãy im lặng.

| Hook | File |
|---|---|
| `thean_sa_ai_config` | staff-assistant.php |
| `thean_staff_assistant_manager_cap` | feedback.php |
| `thean_staff_assistant_pages` | staff-assistant.php |
| `thean_staff_assistant_roles` | staff-assistant.php |
| `thean_staff_assistant_sources` | sources.php |

## Hook khu này lắng nghe

`thean_sa_feedback_notify` · `wp_print_footer_scripts`

## File

### `staff-assistant/db.php`

Trợ lý hướng dẫn — bảng dữ liệu (một chỗ tạo / nâng mọi bảng của module, chỉ chạy khi dùng tới): - {prefix}thean_sa_feedback: câu chưa có hướng dẫn / bị báo sai (feedback.php) -…

| Hàm | Mô tả |
|---|---|
| `thean_sa_feedback_table()` | — |
| `thean_sa_answers_table()` | — |
| `thean_sa_db_install()` | — |

### `staff-assistant/feedback.php`

Trợ lý hướng dẫn — phản hồi cần quản lý xử lý: câu AI không trả lời được (covered=false, tự ghi) và câu nhân viên bấm 👎 Chưa đúng. Mỗi lượt một dòng ở bảng {prefix}thean_sa_feed…

| Hàm | Mô tả |
|---|---|
| `thean_sa_can_manage()` | — |
| `thean_sa_inbox_url()` | Link mở thẳng danh sách 📥 (widget đọc ?thean_sa=inbox). |
| `thean_sa_feedback_install()` | Bảng phản hồi — tạo / nâng qua thean_sa_db_install() (db.php, một chỗ cho mọi bảng của trợ lý). |
| `thean_sa_feedback_record(array $f)` | Ghi một phản hồi. $f: kind, role, page, question, answer, source_ids[], staff_note. |
| `thean_sa_feedback_get(int $id)` | — |
| `thean_sa_feedback_send(int $id)` | Gửi thông báo cho một dòng (cron hoặc nút Gửi lại). '' = đã gửi, ngược lại là lỗi (đã lưu vào dòng). |
| `thean_sa_feedback_open_count()` | — |
| `thean_sa_feedback_list(string $status, int $limit = 50)` | Danh sách cho quản lý: mục mở (mới nhất trước), hoặc đã xử lý 30 ngày gần nhất. |
| `thean_sa_feedback_guard(bool $manager)` | Kiểm nonce + quyền chung cho AJAX phản hồi. |
| `thean_sa_ajax_feedback()` | — |
| `thean_sa_ajax_inbox()` | — |
| `thean_sa_ajax_resolve()` | — |

### `staff-assistant/knowledge.php`

Trợ lý hướng dẫn nhân sự — phần THUẦN (không gọi WordPress), test bằng `php tests/staff-assistant.php`.

| Hàm | Mô tả |
|---|---|
| `thean_sa_role_defs()` | Vai trò mặc định — một chỗ khai. Thêm vai trò: thêm ở đây hoặc filter `thean_staff_assistant_roles` (staff-assistant.php), rồi gắn `roles: [<khóa>]` vào file kiến thức. |
| `thean_sa_norm(string $text)` | Chữ thường, bỏ dấu tiếng Việt, chỉ giữ a-z0-9 và khoảng trắng đơn. |
| `thean_sa_terms(string $text)` | Từ khóa của câu hỏi: từ đơn (bỏ từ chung) + cặp từ liền nhau (khớp cụm như "hoan hang", "xuat kho"). |
| `thean_sa_slug(string $text)` | Chuỗi định danh từ tiêu đề (dùng cho id mục). |
| `thean_sa_list($value)` | Danh sách trong front matter: "[a, b]" hoặc "a, b" → ['a','b']. |
| `thean_sa_parse_markdown(string $raw, string $fallback_id = 'guide')` | Đọc file kiến thức Markdown: front matter (`key: value`, danh sách `[a, b]`) + thân chia mục theo `## `. Trong một mục, dòng `<!-- roles: a, b -->` / `<!-- keywords: … -->` / `<… |
| `thean_sa_split_markdown(string $body, array $meta)` | Chia markdown theo `## ` thành mục; $meta: id, title, roles, pages, keywords, url (tuỳ chọn), source (tuỳ chọn). |
| `thean_sa_html_to_text(string $html)` | HTML hướng dẫn có sẵn trên giao diện → markdown gọn cho AI: h2 → `## `, h3/h4 → `### `, <b> → **…**, <ol> đánh số, <ul> gạch đầu dòng, hàng bảng nối bằng " \| ". Bỏ script/style/… |
| `thean_sa_dom_text(DOMNode $node)` | — |
| `thean_sa_rank(array $sections, string $question, string $role, string $page)` | Xếp hạng mục theo câu hỏi (hàm thuần). Điểm: cụm/từ khớp tiêu đề ×3, từ khóa ×3, nội dung ×1 (cụm 2 từ nhân đôi); mục khớp vai trò được cộng, mục chỉ dành cho vai trò khác bị gi… |
| `thean_sa_pick(array $sections, array $ranked, int $limit = 6, int $budget = 16000)` | Chọn mục gửi nguyên văn cho AI theo thứ hạng, dừng khi đủ $limit mục hoặc chạm ngân sách ký tự (mục đầu luôn lấy, cắt bớt nếu quá dài). Mục điểm 0 không lấy trừ khi chưa có mục… |
| `thean_sa_clean(string $text, int $max)` | Làm sạch chuỗi một dòng / nhiều dòng từ AI hoặc người dùng (không HTML). |
| `thean_sa_parse_reply(array $data, array $valid_ids)` | Đọc JSON AI trả về (hàm thuần). $valid_ids: id mục được phép trích dẫn / xin thêm. |
| `thean_sa_feedback_kinds()` | Loại phản hồi — một chỗ khai nhãn cho bảng, thông báo và giao diện. |
| `thean_sa_redact(string $text)` | Che dữ liệu cá nhân trước khi lưu / gửi đi: email → [email], SĐT Việt Nam (0… / +84… / 84…, 9–11 số, có thể có dấu cách / chấm / gạch) → [SĐT]. Nhân viên CSKH hay dán nguyên đoạ… |
| `thean_sa_feedback_hash(string $kind, string $role, string $question)` | Khóa gộp: cùng loại + vai trò + câu hỏi (bỏ dấu, chữ thường) = một mục, lần hỏi sau chỉ tăng số lần. |
| `thean_sa_feedback_card(array $row, array $roles, string $inbox_url)` | Nội dung thông báo cho quản lý (dạng child_theme_lark_notify: title, status, body, fields, url) từ một dòng phản hồi. $row: kind, role, page, question, answer, staff_note, hits,… |
| `thean_sa_library_score(string $a, string $b)` | Độ giống hai câu hỏi 0–1: từ chung / tổng từ khác nhau của cả hai câu (Jaccard, bỏ dấu, bỏ từ chung), cộng 0,03 mỗi cụm 2 từ trùng (tối đa +0,1, không quá 1). Mỗi từ chỉ có ở mộ… |
| `thean_sa_library_match(array $items, string $question, string $role, float $min = THEAN_SA_LIBRARY_SIMILAR, int…)` | Câu trong thư viện khớp câu hỏi (hàm thuần). $items: [{id, question, role ('' = mọi vai trò), status}]; chỉ xét `publish` và đúng vai trò. @return array<int,array{id:int,score:f… |

### `staff-assistant/library.php`

Trợ lý hướng dẫn — 📚 thư viện câu trả lời dùng lại (bảng {prefix}thean_sa_answers, db.php).

| Hàm | Mô tả |
|---|---|
| `thean_sa_library_version()` | — |
| `thean_sa_library_bump()` | Ghi nhận thư viện đổi: bỏ cache danh sách + đổi chữ ký kho kiến thức (cache câu trả lời AI cũ tự hết hiệu lực). |
| `thean_sa_library_hash(string $role, string $question)` | — |
| `thean_sa_library_published()` | Câu đã duyệt (dùng để so khớp + làm nguồn kiến thức). Cache transient theo phiên bản thư viện. |
| `thean_sa_library_find(string $question, string $role)` | — |
| `thean_sa_library_use(int $id)` | — |
| `thean_sa_library_get(int $id)` | — |
| `thean_sa_library_save(string $question, string $answer, string $role, string $status, string $origin = 'ai', in…)` | Lưu một câu vào thư viện. $status: publish (quản lý) \| draft (nhân viên). $origin: ai \| manager \| feedback. Câu cùng vai trò + cùng câu hỏi đã có: quản lý ghi đè; nhân viên chỉ… |
| `thean_sa_source_library()` | Nguồn kiến thức `library` (sources.php): mỗi câu đã duyệt là một mục. |
| `thean_sa_library_list(string $status, string $search, int $limit = 100)` | Danh sách cho quản lý (📚 trong 📥): status draft \| publish \| all, tìm theo chữ. |
| `thean_sa_library_draft_count()` | — |
| `thean_sa_ajax_library()` | — |

### `staff-assistant/notify.php`

Trợ lý hướng dẫn — phần nạp MỌI request (general includes, rất nhẹ): khai kênh / chủ đề `huong_dan` để hiện ở Cài đặt ERP → Lark và Ops Notify → 🔔 Thông báo (chọn nhóm Telegram…

### `staff-assistant/sources.php`

Trợ lý hướng dẫn nhân sự — nguồn kiến thức.

| Hàm | Mô tả |
|---|---|
| `thean_sa_sources()` | — |
| `thean_sa_kb_signature(?array $sources = null)` | Chữ ký nội dung mọi nguồn (đường dẫn + thời điểm sửa) — khóa cache kho kiến thức và cache câu trả lời. |
| `thean_sa_knowledge()` | Kho kiến thức đã gom: ['sections' => mục[], 'errors' => [id nguồn => lỗi], 'signature' => chuỗi]. Cache transient theo chữ ký (sửa file nào → chữ ký đổi). Nguồn lỗi KHÔNG bị bỏ… |
| `thean_sa_source_guides()` | Nguồn 1: file Markdown trong knowledge/ (front matter + mục `## `). |
| `thean_sa_board_tab_roles()` | Vai trò phụ trách từng tab board — tab không có ở đây áp cho cả hai vai trò vận hành. |
| `thean_sa_source_board()` | Nguồn 2: hướng dẫn từng tab board (thean_ops_step_guide — cùng nguồn modal 📖 Quy trình). |
| `thean_sa_source_warehouse()` | Nguồn 3: HDSD kho trên [upload_export_images_form] / [order_return_management] (thean_wh_guide_sections). |
| `thean_sa_source_shopee()` | Nguồn 4: tab HDSD ở /xuat-kho-shopee/ (render thean_spx_render_guide rồi chuyển sang chữ). |

### `staff-assistant/staff-assistant.php`

Trợ lý hướng dẫn nhân sự (🧭 Hỏi cách dùng) — chat AI hướng dẫn nhân viên dùng tính năng website theo vai trò: 💬 CSKH, 🚚 Giao hàng & kho vận, 📦 Xử lý đơn. Nút nổi ở trang nội bộ…

| Hàm | Mô tả |
|---|---|
| `thean_sa_can_use()` | — |
| `thean_sa_roles()` | Vai trò (đã qua filter). |
| `thean_sa_pages()` | Trang nội bộ: đường dẫn => [nhãn, vai trò mặc định khi người dùng chưa chọn]. |
| `thean_sa_page_path(string $path)` | Đường dẫn trang an toàn từ client: chỉ a-z0-9-/ , không đuôi '/'. |
| `thean_sa_default_role(string $page)` | Vai trò mặc định của người dùng: đã chọn lần trước → theo trang → vai trò đầu tiên. |
| `thean_sa_ai_config()` | — |
| `thean_sa_system_prompt(array $role, string $page_label)` | — |
| `thean_sa_call_ai(string $system, string $prompt, array $valid_ids, array $images = [])` | Gọi AI 1 lượt; $images = theme_ai_uploaded_images() (ảnh chụp màn hình nhân viên gửi kèm). |
| `thean_sa_build_prompt(string $question, array $history, array $picked, array $all, int $image_count = 0)` | Prompt người dùng: lịch sử ngắn + câu hỏi + mục tài liệu đầy đủ + mục lục phần còn lại. |
| `thean_sa_ajax_ask()` | — |
| `thean_sa_log_uncovered(array $out, string $question, string $role, string $page, int $image_count = 0)` | Câu AI báo chưa có hướng dẫn (covered=false) → ghi cho quản lý (feedback.php gộp câu trùng, gửi thông báo). Lỗi ghi không chặn câu trả lời của nhân viên nhưng có error_log (tron… |
| `thean_sa_print_widget()` | — |
| `thean_sa_tab_enabled()` | /quan-ly-don: trợ lý là một tab 🤖 ngay bên trái tab 📋 Đơn hàng (order-universal-search.php in nút + khung, order-workspace-tabs.js bật / tắt). Có tab thì widget gắn vào khung ta… |
| `thean_sa_render_tab_button()` | — |
| `thean_sa_render_tab_panel()` | — |

