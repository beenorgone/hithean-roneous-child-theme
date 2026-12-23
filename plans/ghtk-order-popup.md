# Popup GHTK từng đơn trên /quan-ly-don

## Phạm vi và phương án

- Xác minh DevVN 2.4.4 trên VPS1 bằng Reflection và render action box chỉ đọc.
- Nút trạng thái thực tế `.check_status_ghtk` mang nonce, label và ID từng đơn. Luồng đăng dùng nút `.devvn_ghtk_popup_button` mở form riêng của plugin (`ghtk_creat_order_ajax` là tên AJAX, không phải class).
- Thêm nút GHTK trong renderer dòng đơn, xem nhanh và bảng điều phối. Popup Material chọn đăng hoặc cập nhật; iframe cùng origin tải lười trang sửa đơn, dùng handler/plugin/form gốc.
- Không tạo endpoint, không gửi đơn thật khi phát triển. Không tự bật lịch đồng bộ.
- Báo lỗi đăng nhập/plugin, trạng thái không có nút, timeout; giữ liên kết trang sửa đơn. Chặn đóng khi AJAX trong iframe còn chạy. Làm mới đơn khi đóng sau request.

## Đối chiếu chuẩn

- Một sự thật, một chỗ: dữ liệu, nonce, phân quyền, form tạo và mapping trạng thái vẫn do DevVN sở hữu; không sao chép API/token.
- Sai lầm không kêu: báo lỗi tải/mất nút; test DOM cho tải lười, nút gốc, khóa khi ghi, refresh và thiếu đăng nhập.
- Giao diện dùng textContent cho dữ liệu động, URL cùng origin; PHP kiểm quyền quản lý và sửa từng đơn trước khi render nút. Trang iframe và endpoint plugin tiếp tục kiểm quyền/nonce gốc; guard sự cố/HSD hiện có chạy nguyên trạng.
- Checklist 2.9: không tạo bảng, option, meta, migration, nhật ký hoặc cache mới; không có tự động hóa nền. Ghi vận đơn/trạng thái qua luồng gốc. Iframe tải đúng một đơn khi người dùng chọn thao tác, không gọi API trên mỗi dòng.
- Đã đối chiếu bản Theanmarket: renderer chung có chỗ tương ứng; adapter popup triển khai tại Hithean trong phạm vi yêu cầu, fallback cũ vẫn giữ khi không có adapter.

## Kiểm chứng

Chạy `node tests/order-ghtk-popup.cjs`, `php tests/run.php`, PHP/JS lint và docs-sync --check. DOM test không chứng minh iframe/CSP, popup DevVN và cập nhật trạng thái thực tế trong trình duyệt đăng nhập. Nghiệm thu sau triển khai: mở đơn chưa đăng, kiểm form; đơn đã đăng, kiểm cập nhật; quyền hạn chế, sự cố/HSD, mobile và refresh dòng. Đăng vận đơn thật chỉ khi người vận hành xác nhận form.
