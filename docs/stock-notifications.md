# Đăng ký báo hàng và ngừng kinh doanh

WooCommerce → **Đăng ký báo hàng** gồm lựa chọn nơi nhận, cấu hình nhóm ngừng kinh doanh và danh sách liên hệ riêng tư (`manage_woocommerce`).

## Nơi nhận đăng ký

- Khi chọn **Database**, giao diện ẩn các trường Sheets và hiện mô tả hàng đợi local. Chuyển qua lại giữ cấu hình file/tab/endpoint/secret đã lưu. Chỉ lựa chọn Database + backup chủ động gửi bản sao local sang Sheets.
- **Database** (mặc định để giữ hành vi hiện tại): chỉ tạo bảng khi đăng ký local đầu tiên được gửi; mở admin hoặc lưu cấu hình không tạo bảng. Hàng đợi / email tự động bên dưới chạy trong Database và Database + backup.
- **Database + backup Google Sheets**: lưu local trước, trả thành công sau khi ghi DB; backup chạy nền, không làm chậm form hay làm mất đăng ký khi Google lỗi. Dùng chung kết nối Sheets. Có thể lưu nháp khi chưa thiết lập ngoài; đăng ký vẫn nhận local.
- **Google Sheets**: lưu cấu hình gồm link file, tên tab, URL Web App Apps Script `/exec` và khóa kết nối riêng 32–128 ký tự. Option `hithean_stock_notify_storage` chỉ giữ cấu hình (autoload=false), không giữ email/SĐT. Có thể lưu dở để thiết lập ngoài sau; khi chưa đủ kết nối form báo chưa sẵn sàng. Secret không xuất ra frontend / trường password admin / log.
- Sheets nhận trực tiếp, không SQL, không bảng mới, không transient chứa liên hệ, không outbox local và không fallback về Database. Site không gửi email/SMS hoặc chạy cron báo hàng ở chế độ này; nhân sự / hệ thống ngoài xử lý tiếp. Thông tin form được làm mới theo nơi nhận lúc mở, kể cả trang cache.
- Chuyển sang Sheets dừng lịch local và giữ dữ liệu local cũ nguyên trạng, không tự chuyển / xóa. Cron cũng kiểm mode trước SQL để event cũ không gửi mail. Khi quay lại Database, hàng đợi/cleanup tiếp tục; hạn 180 ngày của bản ghi cũ không được kéo dài. Việc dọn local bị tạm ngưng trong thời gian dùng Sheets.
- HTTP phía nhận phải trả JSON `ok: true` kèm đúng `spreadsheet_id`, `tab`, `subscription_key` sau khi ghi thành công. Timeout, HTTP lỗi, trả trang login, ACK sai đích hoặc bị từ chối đều trả lỗi rõ ràng cho khách. Không ghi response body hay contact vào log.
- `subscription_key` = HMAC theo site + file/tab + sản phẩm + kênh + liên hệ, hỗ trợ upsert khi request đã ghi nhưng phản hồi thất lạc. Đổi salt WordPress sẽ đổi khóa; đối soát phía ngoài khi đổi salt/destination. Mẫu receiver cập nhật một dòng theo khóa; đăng ký trực tiếp đặt `waiting`, còn backup giữ trạng thái nguồn Database.

## Backup từ Database

- Cron riêng `hithean_stock_notify_backup_tick`, chỉ chạy ở `database_sheets`. Hàng đợi nằm ngay trong bảng đăng ký hiện có, không chép PII vào bảng/option khác. Một MySQL advisory lock riêng chặn hai worker backup chạy đồng thời.
- Schema **v2** thêm `backup_revision` (BIGINT), `backup_state` (pending/synced), `backup_target` (SHA-256 file/tab/endpoint/generation), `backup_attempts` (SMALLINT), `backup_next_at` (DATETIME UTC), `backup_error` (mã lỗi cố định). Index `(backup_state,backup_next_at,id)` cho gửi và `(backup_target,id)` cho backfill theo đích.
- Bật backup, đổi file/tab/endpoint hoặc chọn **Gửi lại toàn bộ đăng ký local còn hạn** sẽ đưa dữ liệu vào hàng đợi từng lô tối đa 100 dòng; không chạy quét/gửi tất cả trên request admin. Mỗi lượt gửi tối đa 5 dòng, ngừng bắt đầu lượt gửi mới sau 8 giây; một request HTTP có thể chờ tối đa 20 giây. `backup_generation` chỉ là mã đợt, không chứa liên hệ.
- Chỉ backup bản ghi còn hạn. Gửi cả liên hệ, ID/tên/link sản phẩm, trạng thái nguồn, số lần gửi email, ID local, hạn dữ liệu local, thời điểm cập nhật và revision; bản ghi sản phẩm đã xóa vẫn có thể backup với ID gốc. `registered_at` ở payload backup là thời điểm gửi bản sao; `updated_at` giữ thời điểm cập nhật thực của Database.
- Đổi trạng thái email/SĐT hoặc đăng ký lại tăng revision, đưa về chờ backup. ACK phải khớp cả revision đang gửi; cập nhật local có điều kiện `id + revision + target` để phản hồi cũ không nuốt thay đổi mới. Mẫu Apps Script cũng chặn snapshot cũ ghi đè snapshot mới trong cùng đợt/ID local. Một đợt backup lại mới cho phép làm mới theo nguồn Database.
- Lỗi/timeout giữ nguyên dòng, tăng số lần thử và đặt lịch thử lại từ 5 phút, tăng dần, tối đa 1 ngày; không bỏ dòng chỉ vì gửi lỗi. Nếu chưa cấu hình kết nối, kiểm lại mỗi giờ. Admin thấy **Chờ backup / Đã backup / Lỗi kết nối — sẽ thử lại**. Ngừng chế độ backup dừng lịch gửi; không xóa đăng ký hay bản sao cũ.
- Local vẫn áp dụng hạn 180 ngày và cleanup đã thống nhất, kể cả các dòng backup còn lỗi; không tự kéo dài lưu PII vì dịch vụ ngoài hỏng. Sheets giữ bản sao theo chính sách bên ngoài, không tự xóa theo local. Nên dùng **tab backup riêng** vì dữ liệu này được cập nhật từ nguồn Database.
- Migration v1 → v2 dùng `dbDelta` trên bảng hiện có, có khóa schema, không xóa liên hệ. Chỉ ghi phiên bản sau khi kiểm đủ cột và UNIQUE chống trùng. Tạo bảng lần đầu khi có đăng ký local; nâng cấp bảng đã có khi admin đọc hàng đợi hoặc cron chạy. Chế độ chỉ Sheets không chạy migration/SQL.

## Thiết lập ngoài sau — chưa thực hiện trong phiên này

1. Chuẩn bị một tab riêng trong Google Sheets (trống hoặc đúng header của mẫu). Tên tab phải khớp cấu hình site.
2. Dùng mẫu local `tools/stock-notify-google-sheets.gs`; đặt Script Properties `STOCK_NOTIFY_SHEET_ID`, `STOCK_NOTIFY_TAB`, `STOCK_NOTIFY_SECRET` khớp site. Secret không ghi vào mã nguồn.
3. Triển khai Web App chạy bằng tài khoản có quyền ghi file và cho phép site gọi endpoint; dán URL `/exec` vào cấu hình. Không dùng URL `/dev`.
4. Thử đăng ký với thông tin thử và kiểm dòng đã ghi, quyền truy cập, luồng liên hệ / chính sách lưu giữ phía ngoài. Mẫu chỉ ghi/gộp dòng, không tự gửi mail/SMS hay tự xóa dòng.

Receiver dùng `e.postData.contents` và JSON ContentService theo [Web Apps](https://developers.google.com/apps-script/guides/web). ContentService chuyển hướng kết quả sang `script.googleusercontent.com` theo [tài liệu Google](https://developers.google.com/apps-script/guides/content): adapter chỉ theo đúng host/path trả kết quả bằng GET, không chuyển POST chứa khóa/liên hệ sang URL redirect.

## Trạng thái và lưu trữ Database

- Trang chi tiết sản phẩm simple / variable đã hết hàng, không cho đặt trước: desktop hiện **Tạm Hết Hàng** trong khu mua hàng (sau thông báo hết hàng, dự phòng sau giá); mobile hiện cùng nút trong thanh sticky, không có ô số lượng; bấm mở form email hoặc SĐT Việt Nam. Sản phẩm còn hàng / cho đặt trước giữ luồng mua hiện tại.
- Cấu hình chọn nhiều term từ danh mục, tag hoặc taxonomy sản phẩm hiện có (không gồm taxonomy nội bộ loại / visibility). Điều kiện OR: thuộc bất kỳ nhóm đã chọn là ngừng kinh doanh; danh mục con cần chọn riêng. Biến thể đọc term của sản phẩm cha.
- Nhóm ngừng kinh doanh khi hết hàng hiện **Ngừng kinh doanh sản phẩm này** trên cả desktop/mobile, chữ 12px, không có form. Một nút và một dialog được dùng lại khi đổi kích thước; không tạo form/nút trùng. Quy tắc này không tự thay đổi tồn kho / khả năng mua khi còn hàng. Lưu cấu hình xóa cache WP Rocket khi plugin hiện diện.
- Form yêu cầu đồng ý liên hệ. Nonce lấy khi mở qua AJAX không cache; server kiểm lại trạng thái sản phẩm, chặn honeypot, giới hạn mềm 5 lượt/IP/giờ. Cache chỉ giữ hash IP có salt, không lưu thông tin liên hệ vào option / transient.
- Bảng `{prefix}hithean_stock_notify`, schema v2 (v1 là bản đầu; v2 thêm trạng thái backup), mỗi sản phẩm × kênh × liên hệ có UNIQUE. Đăng ký lại cập nhật nguyên tử; email được chuẩn hóa chữ thường, SĐT chuẩn hóa về đầu 0. Một đăng ký chỉ dành cho một lần báo hàng. Không nhận đăng ký cho sản phẩm riêng tư / có mật khẩu.
- WP-Cron `hithean_stock_notify_tick`: tối đa 50 dòng/lượt, kiểm theo `checked_at,id` để các sản phẩm chưa về hàng không chặn dòng phía sau. MySQL advisory lock chặn hai worker gửi cùng lúc. Khi có đăng ký chờ, lịch kiểm khoảng 5 phút (phụ thuộc WP-Cron của host); kiểm trực tiếp trạng thái `instock`, sản phẩm công khai và mua được, không dựa vào trang cache. Nhóm ngừng kinh doanh cũng bị loại khỏi thông báo đã đăng ký trước đó.
- Email: dùng `wp_mail`, thành công = hệ thống mail chấp nhận, không đảm bảo thư đến inbox. Thất bại thử lại tối đa 3 lần rồi hiện **Email lỗi — cần liên hệ**. SĐT: chuyển **Cần liên hệ SĐT**, nhân sự liên hệ rồi bấm **Đã liên hệ**. Không gửi SMS. Email gửi một lần; sự cố tiến trình sau khi mail được chấp nhận nhưng trước khi lưu trạng thái có thể khiến lần thử tiếp theo gửi lại.
- Mỗi đăng ký hết hạn sau **180 ngày kể từ lần đăng ký gần nhất** (`expires_at`, không kéo dài khi gửi). Cron xóa tối đa 500 dòng/lượt; khi hết dòng chờ vẫn chạy dọn mỗi ngày. Tất cả timestamp UTC. Quy tắc 180 ngày chỉ áp dụng Database; chính sách của Sheets do phía ngoài quản lý.

Module `stock_notify` khai frontend sản phẩm, admin, AJAX và cron trong module-loader; không cần nạp trên mọi request. Chỉ tạo bảng lúc ghi đăng ký Database đầu tiên; bảng local đã có có thể nâng cấp ở admin/cron. Trang sản phẩm và chế độ chỉ Sheets không chạy DDL. Truy vấn chính: UNIQUE để upsert, `(state,checked_at,id)` cho queue, `(expires_at)` cho dọn; admin phân trang 50 dòng.

Kiểm thử: `php tests/stock-notify.php`, `php tests/stock-notify-storage.php`, `php tests/stock-notify-backup.php`, `php tests/stock-notify-schema.php`, `node tests/stock-notify-sheets-receiver.cjs`, `node tests/stock-notify-ui.cjs` (jsdom hiện đại, đã kiểm với v26), và `php tests/run.php`. Fixture CLI không kết nối DB / không gửi mail. Kiểm runtime MySQL, WP-Cron và nhận mail thật cần môi trường WordPress.
