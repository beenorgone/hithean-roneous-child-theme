# ERP Settings → Plugins

Tab Plugins gom điểm truy cập cấu hình EIM (kế toán), CDH (dữ liệu), OPS (thông báo vận hành) và MKH (marketing/messaging).
Chỉ quản trị viên `manage_options` được mở tab. Link hub/vệ tinh được chọn theo API của plugin; quyền riêng của EIM/CDH/MKH vẫn áp dụng.
Plugin chưa bật hoặc không có quyền cấu hình hiển thị trạng thái thay vì liên kết chết.

Các nút mở renderer gốc của plugin trên frontend qua `/?erp_settings=1&page=<màn hình>`. Form, assets, nonce, lưu và chuyển hướng vẫn do plugin sở hữu; tab này không nhúng hoặc sao chép form.
Bookmark/menu wp-admin cũ chuyển hướng GET tới frontend; form lưu, AJAX và OAuth giữ endpoint có nonce/quyền gốc. The An Market có tab này ở cả `erp-settings` và `theme-erp-settings`; IVAR ở `erp-settings`, Hi The An ở `theme-erp-settings`.

Nguồn dùng chung: `ivarvietnam-wr-nitro-child-theme/custom-functions/core/erp-plugin-settings.php`.
Đồng bộ sang hai theme bằng `php tools/plugin-settings-sync.php` từ repo IVAR.
Kiểm tra: `php tests/test-plugin-settings.php` trong mỗi repo.

Router dùng chung: `custom-functions/core/settings-router.php`, đồng bộ bằng `php tools/settings-router-sync.php` ở IVAR. Settings API dùng URL tuyệt đối tới `options.php`; form GET giữ marker frontend.

Trang cài đặt dùng styles/token của màn ERP, không tải CSS hoặc header/footer website và không gọi `wp_head` / `wp_footer`. Callback `assets` khai riêng script form/AJAX; hook `erp_settings_head` / `erp_settings_footer` chỉ in giao diện ERP và công cụ của plugin. CSS/JS `settings-ui.*` cùng token mặc định được đồng bộ bằng tool của IVAR.

Thanh `erp-settings-home` liên kết tới Cài đặt ERP, Trang ERP và các màn cài đặt khác cùng plugin; chỉ hiện route khả dụng và đủ quyền, không trỏ về trang chủ website. Theme khai điểm ERP, plugin khai `group` và đích tab trong registry; MKH phân biệt Cài đặt site / Cài đặt hub.
