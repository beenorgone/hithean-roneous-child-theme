# GHTK dùng chung, bật khi cần

Phạm vi: port tính năng đã triển khai tại Hithean sang Theanmarket; Theanmarket mặc định tắt; Hithean giữ bật theo đính chính sau cùng của người dùng. Không chạy đối chiếu API hay đổi đơn thật trên Theanmarket trong lần triển khai này.

1. Đọc loader, adapter shipper/HPOS, luồng kho và trạng thái từng site; xác minh theme/plugin thật trên VPS. Hithean trên VPS1, Theanmarket trên VPS2.
2. Giữ runtime và test giống hệt giữa hai repo, bản gốc Hithean, thêm `tools/ghtk-sync.php --check`. Dùng adapter `thean_issue_field_values()` hiện hữu để đọc `order_shipper`/`shipper`; không viết thêm bảng danh mục hoặc mapping.
3. Giữ namespace `hithean_*` tương thích config, lịch và bảng đã có; từng WordPress sở hữu option/bảng trong DB riêng, không chuyển hoặc chia sẻ dữ liệu giữa site.
4. Đăng ký module trong general loader và tab Đồng bộ GHTK trong Cài đặt ERP. Mặc định false; chặn yêu cầu ghi trước plugin/schema khi tắt. Lịch chỉ tạo khi bật hoặc người dùng yêu cầu dry-run. Lượt ghi cũ không được tự khởi động lại lịch khi đã tắt.
5. Kiểm thử mặc định tắt, không gọi API/DB nghiệp vụ khi tắt, quét đúng ID, dùng adapter shipper và parity. Chạy toàn bộ test mỗi repo, phân biệt lỗi nền đã có. Deploy SHA cụ thể, giữ checkout sạch; kiểm chứng trên WordPress thật và xác nhận Hithean bật/có lịch và Theanmarket tắt/không có lịch.

## Đối chiếu chuẩn

Giữ checklist dữ liệu của kế hoạch gốc `ghtk-daily-status-sync.md`: không schema mới trên Hithean, Theanmarket chỉ tạo bảng version 1 khi người dùng chủ động bắt đầu lượt; không backfill khi deploy. Queue/log vẫn ở bảng riêng, UNIQUE run/order, khóa MySQL, truy vấn giới hạn, giữ log 90 ngày, không sao chép token/mapping, các đường chạy chung domain. Ngoại lệ đọc meta vận đơn DevVN qua WC CRUD vẫn tập trung ở một adapter, có test identity; không đọc/ghi bảng nội bộ DevVN. Bổ sung công cụ/test parity thay cho hai bản sửa tay (mục 1), kiểm đường nạp cron/settings (mục 3), mặc định tắt và xác nhận khi bật (2.6). Không thay đổi trạng thái đơn hoặc trừ/cộng kho khi triển khai mặc định tắt.

## Đồng bộ thủ công từ portal

Theo yêu cầu tiếp theo: cả hai site bật đồng bộ thủ công; chỉ lịch ngày Theanmarket tắt. Nút tại /quan-ly-don có hộp xác nhận phạm vi toàn bộ đơn đủ điều kiện và tiến độ nền. Endpoint nonce + quyền đổi trạng thái hiện hữu, không cấp thêm quyền cho tài khoản. Lượt thủ công lưu cờ manual trong con trỏ hiện có, dùng cùng queue/pipeline/lock; không đổi option lịch, không thêm bảng. Tắt lịch không chặn hoặc dừng lượt thủ công. Đối chiếu chuẩn 1/2.6/3: một pipeline, phân quyền rõ, đường nạp general cho AJAX; tests giữ chặt phân biệt manual/daily, mặc định lịch tắt, không tự chạy lô khi deploy.
