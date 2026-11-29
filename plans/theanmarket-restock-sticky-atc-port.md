# Port báo hàng và sticky ATC từ Hithean sang Theanmarket

Ngày khảo sát: 2026-11-30. Nguồn: Hithean `main`, tính năng gốc commit `31af9d2` + bản bổ sung desktop đi kèm kế hoạch này. Đích: Theanmarket `main`. **Đây là kế hoạch, chưa port code, tạo bảng, cấu hình Google hay deploy Theanmarket.**

Plan chi tiết riêng cho báo hàng và backup: [theanmarket-restock-notifications-port.md](theanmarket-restock-notifications-port.md).

## Kết quả cần đạt

| Tình trạng sản phẩm | Desktop | Mobile | Việc tiếp theo |
|---|---|---|---|
| Còn hàng, simple | Giữ form mua gốc | Sticky số lượng + ATC | Gửi qua form gốc đúng một lần, mở popup giỏ đang có |
| Còn hàng, variable chưa chọn đủ | Giữ lựa chọn gốc | “Chọn tùy chọn” | Mở form mua nhanh hiện có; không tự thêm biến thể |
| Variable chọn hợp lệ | Giữ form gốc | Sticky đồng bộ quantity / min / max / disabled | Bấm đúng nút submit gốc |
| Cho đặt trước | Giữ quy tắc mua / thông báo đặt trước của site | Giữ luồng đặt trước | Không tự chuyển thành hết hàng / ngừng kinh doanh |
| Hết hàng, không đặt trước | Nút trong khu mua hàng | Nút trên sticky | Mở cùng một form đăng ký báo hàng |
| Thuộc nhóm ngừng kinh doanh + hết hàng không đặt trước | Thông báo 12px | Thông báo 12px trên sticky | Không nhận đăng ký |
| Grouped / external / catalog mode | Giữ template gốc | Không ép vào sticky ATC chuẩn | Giữ luồng riêng |

Cả luồng báo hàng giữ ba chế độ: Database; chỉ Google Sheets; Database + backup Sheets. Trạng thái quản trị gồm chờ hàng, cần liên hệ SĐT, email lỗi, đã thông báo và chờ/đã/lỗi backup.

## Các khác biệt đã kiểm tra trong mã nguồn

| Khu vực | Hithean | Theanmarket / tác động khi port |
|---|---|---|
| Theme / DOM | Roneous; `.product-single > .product .summary` | Nitro; `woocommerce/content-single-product.php` và form trong `#b-product-action`, `form.variations_form.cart`; adapter phải lấy đúng form, không dùng selector Hithean nguyên xi |
| Vị trí form | Mua + báo hàng do các module sản phẩm quản lý | `products/product-summary.php` chuyển giá về priority 6, ATC về priority 7; hook báo hàng phải đặt đúng khu này |
| Sticky cũ | `product-page.php::hithean_sticky_atc_js()` + `product-purchase.{css,js}` | `woocommerce/single-product/add-to-cart/simple.php` có `$sticky = ...['wc_detail_mobile_sticky_cart']`, bọc `.p-action-sticky` theo `wp_is_mobile()`; có catalog mode. Đây là đường hiện có trong code, chưa xác minh giá trị option/live render |
| Biến thể | Purchase JS đồng bộ quantity/validation | `add-to-cart/variable.php` dùng `.single_variation_wrap`, Woo variation hooks và include `oos-notice.php`; không giả định có form khi tất cả biến thể hết hàng |
| Mua nhanh | Thanh điều hướng và sticky Hithean | `js/product-navigation.js::openModal()` di chuyển **form thật** vào modal, `restoreForm()` trả lại; phải giữ tham chiếu form sống qua cả hai vị trí |
| Gửi giỏ | Hithean có module popup riêng | `products/add-to-cart-popup.php` đã port và tắt đường AJAX Nitro trùng; sticky chỉ kích hoạt nút gốc, không thêm endpoint hoặc bind một submit khác |
| Nút nổi / tầng | `.pcn-mobile`, measured bottom space | `.thean-product-navigator`, `.floating-add-to-cart`, `.p-action-sticky`, Lucky Wheel; `updateBottomOffset()` đang đo chúng, cần đo thêm bar mới. Modal mua z-index 1005 nên không chép z-index 9999 của Hithean |
| Loader | `tpc_loader_modules` có condition/admin/cron hooks | Theanmarket `tpc_loader_modules()` thiên về path/AJAX; sản phẩm nạp ở `load_custom_woocommerce_pages_functions()` @wp, wrapper `child_theme_require_files()`; không chép cấu hình condition/admin/cron rồi coi như đã nạp |
| Thông báo hết hàng | State helper phân biệt backorder | `add-to-cart/oos-notice.php` có `thean_should_show_single_oos_notice()` / `thean_is_backorder_only_product()`, cố ý hiện nội dung cho backorder-only; giữ nội dung này, không lấy boolean đó làm điều kiện đăng ký báo hàng |

Working tree Theanmarket đang có thay đổi Shopee follow-up và docs tương ứng. Khi triển khai sau, kiểm lại trạng thái/HEAD, dùng các path của feature, giữ nguyên phần Shopee đang làm; không reset/stash toàn cây.

## Phạm vi dùng chung và adapter

Nguồn nghiệp vụ là ba file `custom-functions/woocommerce/products/stock-notify{,-storage,-backup}.php` (file chính, adapter lưu và worker backup) cùng `assets/stock-notify.js`, `tools/stock-notify-google-sheets.gs` và các test `stock-notify*`. Renderer hiện nằm trong file chính. Không sao chép toàn bộ product-page / product-purchase hoặc thay layout Nitro.

Trước port, tách seam dùng chung từ Hithean, giữ hành vi và identifiers của dữ liệu Hithean hiện có:

- Core dùng chung sở hữu một luật tồn kho/ngừng kinh doanh, contact validation, schema v2, các luồng ghi, queue, backup/revision và receiver. Một cấu hình site nhỏ cung cấp tên bảng/option/action, nhãn và asset handles.
- Hithean giữ nguyên bảng/option/action cũ, không đổi tên hay di chuyển dữ liệu chỉ để làm đẹp prefix. Theanmarket dùng bảng/option riêng dưới `$wpdb->prefix`, không đọc DB Hithean và không dùng chung term ID.
- Tách CSS báo hàng/dialog khỏi dependency `hithean-product-purchase` / offers: dùng class component chung, màu/font đọc từ biến của từng site. Không kéo pricing quote, ưu đãi, gallery, research hoặc layout Hithean sang Nitro.
- Sticky ATC là module presentation riêng (`products/product-sticky-atc.php` + `assets/product-sticky-atc.{css,js}`), dùng Woo form gốc và adapter DOM mỗi site. Không cần endpoint ATC mới, không tự tính lại giá/rule; chỉ hiện subtotal nếu có dữ liệu đã được Woo/plugin xác nhận.
- Khai danh sách file chung, nguồn Hithean và đích Theanmarket trong công cụ đồng bộ dự kiến `tools/product-purchase-sync.php`; có chế độ `--check` và test so byte/hash. Các adapter loader/theme nằm ngoài danh sách sync. Không duy trì hai bản core bằng cách sửa chép tay rồi để lệch.

## Thứ tự triển khai

1. **Tách shared core ở Hithean:** thêm adapter, tách CSS và phần sticky tối thiểu; chạy lại test để chứng minh giữ nguyên ba mode, schema v2, identifiers, min/max/variation và popup giỏ. Không chạy migration đổi bảng Hithean.
2. **Port báo hàng sang Theanmarket:** khai preload nhẹ đúng frontend sản phẩm, admin không-AJAX, AJAX khách/đăng nhập và hai hook cron. Dùng wrapper loader sẵn có; thêm test bootstrap và cron riêng. Gắn CTA desktop vào khu ATC và renderer mobile vào bar của bước 3.
3. **Port sticky mobile:** render theo CSS breakpoint, bỏ bọc sticky theo `wp_is_mobile()` trong phạm vi đã thay thế để HTML cache dùng được cho cả desktop/mobile. Chỉ một bar; không xóa toàn bộ option Nitro. Chưa xác định đủ form/loại SP/capability/catalog mode thì giữ luồng gốc, không ẩn ATC gốc.
4. **Đồng bộ form:** mirror quantity input và constraints; chặn khi Woo disabled/variation chưa hợp lệ; dùng `found_variation`, `reset_data`, `hide_variation`, input/change/loading. Khi chưa chọn đủ, mở modal lựa chọn hiện có. Khi modal mua mở, ẩn/vô hiệu hóa bar để khách dùng form đó; đóng modal trả nguyên form và state, không clone hoặc bind submit lần hai.
5. **Sắp lớp và khoảng cách:** dùng `ResizeObserver` đo bar, cộng safe-area; cập nhật `--thean-product-navigator-bottom` theo chiều cao thật, tránh navigator/Lucky Wheel/chat/footer. Bar thấp hơn modal mua, popup giỏ, dropdown navigation và dialog báo hàng. Desktop chỉ bổ sung CTA hết hàng, ATC đang bán giữ nguyên.
6. **Cấu hình / rollout sau:** mặc định Database; chỉ tạo bảng khi ghi đăng ký local đầu tiên. Sheets và backup để tắt/chưa kết nối cho tới khi cấu hình riêng site. Chọn lại các term ngừng kinh doanh trên Theanmarket, không chép ID từ Hithean. Chọn tab backup riêng, không tự xuất liên hệ cũ của site khác. Kiểm WordPress/MySQL/mail/cron thực rồi mới bật public và xóa cache đúng trang.

## Đối chiếu chuẩn

Không có ngoại lệ dự kiến. Luật 1: một core và một owner dữ liệu; luật 2: lỗi lưu/gửi hiện rõ, test regression; mục 3: đường nạp thật theo loader từng site; mục 6: nonce, capability, escaping, không lộ PII/secret ra frontend; mục 7: stage path cụ thể, không chạm việc Shopee; mục 8: docs và code-map đi cùng code.

Checklist 2.9 cho phần dữ liệu:

1. Dùng owner đăng ký được port từ core, không thêm bảng thứ hai chứa cùng contact.
2. Không lưu hàng đợi/PII trong option; option chỉ cấu hình, hash giới hạn ở transient.
3. UNIQUE tự nhiên cho đăng ký, advisory locks cho worker/schema, revision+target guard cho ACK.
4. Backup đọc dòng nguồn, không thêm bản sao local; Sheets là bản sao ngoài theo lựa chọn được bật rõ ràng.
5. Migration v2 idempotent, giữ dữ liệu cũ; backfill tối đa 100 dòng/lượt, không trên request khách.
6. Giữ index queue/retention/backup, gửi tối đa 50 notification và 5 backup/lượt, giới hạn thời gian gửi.
7. Chỉ dùng API Woo/form/plugin công khai, không truy cập bảng riêng plugin khác.
8. Local hết hạn 180 ngày, xóa 500 dòng/lượt; lưu giữ Sheets do phía ngoài quản lý.
9. Mọi đăng ký qua cùng service; mọi gửi backup qua cùng adapter có ACK.
10. Mặc định local; chỉ bật gửi ngoài theo config của từng site, không bật lại webhook/copy credentials từ Hithean.

## Kiểm thử và nghiệm thu trước commit/deploy port

- Unit/domain: đủ ba mode, hết hàng/backorder/discontinued, tag/category/custom taxonomy, quyền quản trị, nonce, honeypot/quota; DB lỗi, HTTP lỗi, sai ACK, retry, generation, race, schema bị thiếu cột/unique, giữ dữ liệu khi đổi mode.
- Loader: `php tests/bootstrap-ajax.php` Theanmarket cho khách/đăng nhập; test cron preload cả notification và backup; sản phẩm không nạp ERP nặng, request thường không DDL.
- UI thực: 320/384/767/768/1366px; simple, sold individually, variable chưa chọn/đã chọn/biến thể hết hàng, backorder, catalog mode, grouped/external. Resize giữ một nút và một form; zoom/focus/Escape, lỗi và thành công có hướng dẫn.
- Giỏ: một click chỉ tăng đúng số lượng một lần; giá/add-on do form gốc tính; add thất bại vẫn sửa được; popup giỏ cũ mở đúng. Lặp mở/đóng mua nhanh không mất selection, quantity hoặc listeners.
- Hình học: chụp/đo bounding rectangles để chứng minh bar/menu/Lucky Wheel không đè nhau và không tràn ngang; thử cả khi form được đưa vào modal và khi giỏ mở.
- Runtime: WP Rocket cache ấm/lạnh, variation AJAX, mail thật và WP-Cron, schema/MySQL, Sheets ACK/upsert từ tab thử; chỉ gửi dữ liệu thử đã được phép. Local fixtures không thay thế kiểm runtime.
- Chạy suite chung hai repo và kiểm đồng bộ shared core/docs; so với baseline nếu có lỗi đã tồn tại. Commit/deploy là bước riêng sau khi được yêu cầu, không coi kế hoạch này là đã triển khai.
