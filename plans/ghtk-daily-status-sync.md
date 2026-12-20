# Kế hoạch đồng bộ trạng thái GHTK hằng ngày

Ngày khảo sát: 17/12/2026. Được yêu cầu triển khai ngày 20/12/2026; đặc tả thực thi và vận hành: [docs/ghtk-daily-sync.md](../docs/ghtk-daily-sync.md). Các mục dưới ghi phương án khảo sát ban đầu, chưa phải báo cáo nghiệm thu.

## 1. Kết quả khảo sát và giới hạn

- DevVN có webhook, bảng ánh xạ trạng thái và nút Check đơn hàng để tra cứu khi thiếu webhook. Tài liệu công khai ghi phiên bản 2.4.7; chưa xác minh phiên bản cài trên Hithean.
- GHTK có `GET /services/shipment/v2/{TRACKING_ORDER}`, xác thực bằng header theo tài liệu API. Phản hồi có `label_id`, `partner_id`, `status`, `modified`. Webhook dùng `status_id`, `action_time`: cần chuẩn hóa hai dạng dữ liệu, không chuyển nguyên phản hồi GET vào webhook.
- Local thiếu mã lõi DevVN: `custom-plugins/devvn-woo-ghtk/` chỉ còn thư mục phụ. Chưa biết tên hàm kiểm tra, meta vận đơn, cách lấy token và khả năng tái sử dụng bộ xử lý của bản đang cài.
- `custom-functions/integrations/plugin-devvn-ghtk-tweaks.php` chỉ chỉnh phương thức giao và tên sản phẩm. Chưa thấy tác vụ đồng bộ trạng thái hằng ngày trong phần tích hợp này.
- Hithean có `shipping`, `delivered`, khóa đơn cũ, tab COD và quy trình hoàn kho. Không áp mặc định DevVN (giao → completed; đang trả → cancelled) trước khi kiểm tra tác động thực tế.
- Chưa đọc cấu hình, log webhook, cron hoặc đơn thật production; chưa kết luận nguyên nhân webhook ngừng cập nhật.

## 2. Bước đầu: chẩn đoán chỉ đọc trên production

1. Xác định phiên bản DevVN, đọc mã nguồn hàm Check đơn hàng, webhook, bảng mapping, getter vận đơn/token và các hook công khai. Kiểm tra plugin đã có lịch đồng bộ nền hay chưa để tránh tạo lịch thứ hai.
2. Kiểm tra URL webhook đang lưu ở hai đầu, hash đã được lưu, trạng thái hoạt động, định dạng JSON, HTTPS/redirect, cache và WAF; không đưa hash/token vào báo cáo. Không tự đổi webhook key.
3. Lấy mẫu đơn đang giao nhưng thực tế đã giao, đang hoàn và đơn cập nhật đúng: đối chiếu vận đơn, shop sở hữu, ghi chú đơn, log request và kết quả API chỉ đọc. Phân biệt không nhận webhook, nhận nhưng mapping bỏ qua, tìm sai đơn và bị guard chặn lưu.
4. Kiểm tra scheduler/cron thật của máy chủ và Action Scheduler. Xác định có dùng chung tài khoản GHTK với site khác không; chỉ xử lý đơn thuộc site hiện tại.

Đầu ra: nguyên nhân có bằng chứng, bảng mapping thực tế và adapter contract xác nhận theo phiên bản. Chỉ sau bước này mới chốt tên hàm/meta và nơi đặt module.

## 3. Thiết kế đề xuất

- Giữ webhook để nhận nhanh; thêm lượt đối chiếu API hằng ngày để bù sự kiện bị thiếu. Đây là kiểm tra trạng thái hiện tại, không khôi phục toàn bộ lịch sử vận đơn.
- Ưu tiên tái sử dụng API/bộ xử lý công khai của DevVN nếu qua kiểm tra thấy an toàn và đầy đủ guard. Hook `ghtk_after_webhook_process` là thông báo sau xử lý, không mặc nhiên là hàm có thể gọi để áp trạng thái.
- Nếu DevVN thiếu điểm mở rộng phù hợp: adapter tích hợp riêng, không sửa file plugin; một hàm áp trạng thái cho mọi đường vào thuộc tính năng mới. Mapping dùng nguồn cấu hình duy nhất; kiểm tra cả đường webhook để không có hai chính sách trái nhau.
- Đề xuất lịch 06:00 theo múi giờ WordPress, mỗi ngày một lượt; giờ này có thể đổi trong cài đặt. Cron hệ điều hành đánh thức lịch WordPress mỗi 5 phút để không phụ thuộc lượt truy cập. Nếu máy chủ đã có scheduler ổn định thì dùng lại.
- Dùng Action Scheduler nếu đã sẵn có và được runner thực sự xử lý; nếu không thì WP-Cron theo lô có checkpoint. Đăng ký đường nạp cron/WP-CLI đúng loader, không dựa vào request admin.
- Mỗi lô tối đa 20 đơn, khởi điểm 1 request API/giây, timeout 15 giây, giới hạn thời gian mỗi worker; đây là tham số đề xuất, không phải hạn mức GHTK đã xác nhận. Retry có giãn cách cho timeout/5xx/429, tôn trọng Retry-After; 401/403 dừng lượt và báo lỗi cấu hình.
- Quét phân trang ổn định theo ID, chỉ giữ ID trong job và đọc lại trước khi áp dụng. Có checkpoint để tiếp tục sau gián đoạn, không bỏ sót do trạng thái đơn đổi giữa các trang. Chụp mốc ID đầu lượt để tránh quét vô hạn khi có đơn mới.

## 4. Phạm vi đơn và chính sách chuyển

- Chọn đơn có vận đơn GHTK xác thực thuộc site/shop hiện tại, còn theo dõi giao hoặc hoàn. Không chọn chỉ vì nhãn shipper là GHTK. Đơn mở lâu ngày vẫn phải được xét trong phạm vi khóa đơn hiện hành; không cắt tùy tiện 30 ngày.
- Loại chứng từ kế toán, đơn gộp Shopee, đơn bị khóa cũ và đơn không xác định chắc vận đơn. Đơn hủy/hoàn tiền nhưng còn hàng đang trả vẫn có thể theo dõi vận đơn, không tự mở lại đơn bán.
- Dừng thăm dò thường xuyên khi vận đơn kết thúc và quy trình liên quan đã xong; chính sách theo dõi COD đọc từ luồng đối soát hiện có.
- Mapping phải xác nhận sau khảo sát. Đề xuất: đã lấy/đang giao → `shipping`; giao thành công → trạng thái giao/hoàn thành theo cấu hình nghiệp vụ được duyệt; giao một phần → luồng tương ứng; trả hàng → luồng hoàn hiện có, không tự xác nhận nhập kho.
- Đã giao/đã đối soát vận chuyển không tự tạo bản ghi nhận tiền, ngày thanh toán hay tài khoản nhận. Không dùng `payment_complete()` thay cho chuyển trạng thái giao.
- Vận đơn bị hủy không đủ để tự hủy đơn bán: có thể đã tạo lại vận đơn. Mã không biết, nhiều vận đơn mâu thuẫn, vận đơn cũ hoặc đơn nhân sự đã tạm giữ/chốt khác → đưa vào Cần kiểm tra.
- Chống trùng theo vận đơn + sự kiện/phiên bản nguồn; không tạo ghi chú hoặc phát email lặp khi không đổi. Dùng khóa MySQL theo site/đơn cho worker, đọc lại dữ liệu sát lúc ghi; kiểm tra khả năng phối hợp khóa với webhook thực tế.
- So thời điểm `modified`/`action_time` khi có căn cứ so sánh; kết quả thiếu thời điểm, phản hồi cũ hoặc webhook đến muộn không được kéo lùi trạng thái đã xác nhận. Không coi mã trạng thái số lớn hơn là mới hơn.
- Lưu qua WC CRUD và domain API, giữ guard khóa đơn cũ. Xác minh cache/board cập nhật qua hook hiện có; đọc lại trạng thái sau lưu để phát hiện bị guard chặn. Kiểm tra side effect email, tồn kho, tự động đơn, EIM và liên site.

## 5. Theo dõi trên giao diện

Trong Cài đặt ERP → Xử lý đơn, thêm thẻ Material gọn: bật/tắt, giờ chạy, lần thử gần nhất, lần thành công gần nhất, lịch kế tiếp; các số Đã kiểm tra / Đã đổi / Không đổi / Bỏ qua / Lỗi. Có Chạy thử, Chạy ngay và Thử lại lỗi, kiểm nonce + quyền phía server.

Chi tiết theo luồng Chờ kiểm tra → Đang kiểm tra → Đã xử lý / Cần kiểm tra / Lỗi; từng đơn hiện lý do và thao tác tiếp theo. Dùng hàng đợi scheduler hiện có, không dựng một board quản lý đơn song song. Báo rõ quá hạn chưa chạy hoặc lượt chạy chỉ thành công một phần.

Chỉ lưu mã đơn, vận đơn cần thiết, trạng thái trước/sau, thời điểm và mã lỗi; không lưu nguyên phản hồi chứa tên/SĐT/địa chỉ/token. Tái sử dụng log có sẵn nếu đáp ứng truy vấn và lưu giữ; nếu cần lịch sử riêng thì bảng sự kiện có index, không mảng trong option. Đề xuất giữ log kỹ thuật 90 ngày, dọn theo lô; ghi chú thay đổi thực tế theo chính sách đơn hiện tại.

## 6. Triển khai và nghiệm thu

1. Hoàn thành khảo sát production và chốt mapping, đặc biệt `delivered`/`completed`, hủy vận đơn và hoàn hàng.
2. Viết adapter, worker, cấu hình và trạng thái theo dõi; mặc định tắt. Kiểm tra bản tương ứng Theanmarket, nhưng chỉ triển khai cho Hithean trong phạm vi này.
3. Kiểm thử mapping, phản hồi sai/mã lạ, token lỗi, 429/timeout, khóa trùng, chạy lại, webhook cùng lúc, sự kiện đến muộn, đổi vận đơn, nhiều kiện, đơn cũ, hoàn dở, COD và HPOS/legacy. Thêm test loader rồi chạy `php tests/run.php` và lint phần thay đổi.
4. Chạy dry-run chỉ đọc, xuất danh sách trạng thái hiện tại → dự kiến và lý do giữ lại. Sau khi kiểm tra kết quả, bật thử phạm vi nhỏ, đối chiếu API/ghi chú/board/side effect thực tế.
5. Bật lịch hằng ngày sau nghiệm thu; lần đầu đối chiếu tất cả đơn đủ điều kiện theo lô. Xác nhận ít nhất hai lượt theo lịch và tình huống retry/khôi phục sau gián đoạn.
6. Tắt công tắc thì ngừng tạo job và job đang chờ phải kiểm lại công tắc trước ghi. Không tự đảo ngược trạng thái đã áp dụng; tra log và xử lý qua luồng nghiệp vụ khi cần sửa.

## 7. Đối chiếu chuẩn

- Một sự thật, một chỗ: DevVN sở hữu cấu hình/vận đơn; WooCommerce sở hữu đơn; module mới sở hữu trạng thái chạy. Không truy cập bảng nội bộ plugin khác, không nhân bản mapping hoặc token.
- Sai lầm không kêu: phân biệt runner chạy và đồng bộ thành công; có lỗi cụ thể, dry-run, cảnh báo quá hạn và kiểm tra sau ghi.
- Checklist 2.9: (1) dùng chủ sở hữu hiện có; (2) job/log tăng trưởng nằm ở scheduler/bảng sự kiện; (3) khóa MySQL + chống trùng; (4) job chỉ giữ ID; (5) schema mới nếu cần có version và migration idempotent; (6) truy vấn giới hạn/index theo truy vấn thực tế, tránh N+1; (7) adapter API công khai; (8) dọn log kỹ thuật theo lô; (9) cùng hàm domain cho các đường vào mới; (10) mặc định tắt, bật sau preview và nghiệm thu theo chuẩn 2.6.
- Ngoại lệ đã xác minh khi triển khai: DevVN 2.4.4 không có getter mã vận đơn riêng; adapter đọc `_ghtk_ordercode` qua WC CRUD (key đối chiếu template/đơn thật), không ghi meta hoặc đọc bảng riêng plugin. Tập trung tại một hàm và có test identity. Giờ chạy, cỡ lô và giữ log ban đầu là mặc định đề xuất; xem tài liệu vận hành cho bản thực thi.

## Nguồn

- DevVN webhook/mapping: https://levantoan.com/huong-dan-plugin/devvn-ghtk/webhook/
- DevVN thao tác Check đơn hàng: https://levantoan.com/huong-dan-plugin/devvn-ghtk/dang-don/
- DevVN hook công khai: https://levantoan.com/huong-dan-plugin/devvn-ghtk/hooks/
- GHTK API trạng thái: https://api.ghtk.vn/docs/submit-order/tracking-status/
- GHTK webhook: https://api.ghtk.vn/docs/submit-order/webhook/
- Nội bộ: docs/order-workflow.md, docs/order-incidents.md, docs/erp-mesh.md, docs/theme-modules.md, docs/architecture.md, docs/coding-standards.md.
