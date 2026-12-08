# ERP Settings → Plugins

Tab Plugins gom điểm truy cập cấu hình EIM (kế toán), CDH (dữ liệu), OPS (thông báo vận hành) và MKH (marketing/messaging).
Chỉ quản trị viên `manage_options` được mở tab. Link hub/vệ tinh được chọn theo API của plugin; quyền riêng của EIM/CDH/MKH vẫn áp dụng.
Plugin chưa bật hoặc không có quyền cấu hình hiển thị trạng thái thay vì liên kết chết.

Các nút mở trang cấu hình gốc của plugin. Form, assets, nonce, lưu và chuyển hướng vẫn do plugin sở hữu; tab này không nhúng hoặc sao chép form.
Các menu cũ vẫn sử dụng được. The An Market có tab này ở cả `erp-settings` và `theme-erp-settings`; IVAR ở `erp-settings`, Hi The An ở `theme-erp-settings`.

Nguồn dùng chung: `ivarvietnam-wr-nitro-child-theme/custom-functions/core/erp-plugin-settings.php`.
Đồng bộ sang hai theme bằng `php tools/plugin-settings-sync.php` từ repo IVAR.
Kiểm tra: `php tests/test-plugin-settings.php` trong mỗi repo.
