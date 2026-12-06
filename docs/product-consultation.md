# Công cụ tư vấn sản phẩm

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
  Mẫu 10 kịch bản nháp và hướng dẫn: [`docs/consultation-starter-scripts.md`](consultation-starter-scripts.md).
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
