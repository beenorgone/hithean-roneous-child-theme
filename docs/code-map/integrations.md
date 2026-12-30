<!-- Sinh tự động bởi tools/docs-sync.php — KHÔNG sửa tay. Sửa docblock trong code rồi chạy `php tools/docs-sync.php`. -->

# `integrations`

> Adapter ngoài theme: MCP liên site (mcp-site-link), hóa đơn eim (shipper / mã vận đơn / meta xuất kho), GHTK.

8 file · ~1.000 dòng · 32 hàm (91% có docblock)

[← Mục lục bản đồ code](README.md)

## Điểm vào

| Loại | Tên | File |
|---|---|---|
| AJAX | `hithean_ghtk_portal_bulk` | ghtk-daily-sync.php |
| AJAX công khai | `update_shipping_status` | ghtk-daily-sync.php |
| REST | `ivar-recruit/v1/refresh` | ivar-recruitment.php |
| cron | `hithean_ghtk_sync_tick` | ghtk-daily-sync.php |
| cron | `hithean_greenspark_refresh` | greenspark.php |
| cron | `hithean_recruit_refresh` | ivar-recruitment.php |
| shortcode | `[ivar_tuyen_dung]` | ivar-recruitment.php |

## Hook khu này lắng nghe

`app_shell_login_tokens` · `cron_schedules` · `devvn_ghtk_create_order_products` · `devvn_ghtk_shipping_methob` · `eim_export_meta_map` · `eim_order_shipper_label` · `eim_order_shipper_tracking_code` · `erp_mesh_activity_hooks` · `erp_mesh_order_export_confirmed` · `hithean_ghtk_sync_tick` · `hithean_greenspark_refresh` · `hithean_recruit_refresh` · `init` ×2 · `login_enqueue_scripts` · `rest_api_init` · `thean_order_portal_bulk_tools` · `woocommerce_before_order_object_save`

## File

### `integrations/app-shell-adapter.php`

Phong cách của site cho plugin App Shell: màn đăng nhập /dang-nhap/ giống trang nhân viên /quan-ly-don/. Màu: docs/theme-modules.md mục Màu; nền, font, bo góc: woocommerce/order…

### `integrations/eim-order-shipper.php`

### `integrations/erp-mesh-adapter.php`

Hithean policy for the mcp-site-link plugin. Group, peers and transport are configured in wp-config.

### `integrations/ghtk-daily-sync.php`

Đối chiếu GHTK hằng ngày, dùng cấu hình và bộ ánh xạ công khai của DevVN. GIỐNG HỆT Hithean ↔ Theanmarket; sửa bản gốc Hithean rồi chạy tools/ghtk-sync.php. Giữ tên hithean_* để…

| Hàm | Mô tả |
|---|---|
| `hithean_ghtk_sync_config()` | Trả cấu hình nhỏ, mặc định tắt; không sao chép token hoặc mapping của DevVN. |
| `hithean_ghtk_sync_table()` | Tên bảng hàng đợi/kết quả do module này sở hữu. |
| `hithean_ghtk_sync_install()` | Cài schema idempotent khi bắt đầu lượt, không kiểm bảng trên mọi request. |
| `hithean_ghtk_sync_lock(bool $release = false)` | Khóa dùng chung worker/webhook; MySQL tự nhả khi kết nối chết. |
| `hithean_ghtk_sync_ready()` | Xác nhận phụ thuộc thật; thiếu plugin/config thì từ chối tự đổi trạng thái. |
| `hithean_ghtk_sync_identity(string $label)` | Định danh giữ nguyên khi GHTK đổi tuyến: mã shop + số cuối mã vận đơn. |
| `hithean_ghtk_sync_label(WC_Order $order)` | Đọc vận đơn DevVN qua WC CRUD (HPOS-safe), không ghi metadata nội bộ plugin. Bản 2.4.4 không có getter mã vận đơn riêng; key đã đối chiếu template công khai/đơn thật. |
| `hithean_ghtk_sync_eligible(WC_Order $order)` | Xác định phạm vi theo đơn thật, không theo nhãn shipper đơn lẻ. |
| `hithean_ghtk_sync_decide(string $before, string $carrier, array $mapping, array $known, bool $returning)` | Quyết định thuần: giữ mapping duy nhất ở plugin, không suy đoán thứ tự mã trạng thái. |
| `hithean_ghtk_sync_validate(array $data, string $label, string $partner)` | Chuẩn hóa và xác thực GET; modified rỗng được giữ là chưa biết, không bịa thời điểm. |
| `hithean_ghtk_sync_fetch(string $label, string $partner)` | Lấy trạng thái bằng GET có timeout/TLS, dùng token và sandbox từ API cấu hình DevVN. |
| `hithean_ghtk_sync_save_run(array $run)` | Lưu tiến độ hữu hạn của đúng một lượt chạy; mọi nơi gọi nằm trong khóa MySQL. |
| `hithean_ghtk_sync_start(bool $dry = true, bool $manual = false)` | Bắt đầu lượt dưới khóa; không thay lượt đang chạy hoặc kích hoạt ghi khi cấu hình tắt. |
| `hithean_ghtk_sync_scan(array &$run)` | Quét keyset ổn định trên bảng WooCommerce, rồi đọc domain qua WC CRUD theo lô. |
| `hithean_ghtk_sync_result(int $id, string $state, string $message, array $fields = [])` | Ghi kết quả có kiểm tra lỗi; thông điệp được module tạo, không chứa phản hồi API/PII. |
| `hithean_ghtk_sync_process(array $job, array $run)` | Xử lý một đơn qua cùng pipeline cho chạy thử/chạy tay/lịch; luôn đọc lại trước khi ghi. |
| `hithean_ghtk_sync_tick()` | Chạy một lượt worker hữu hạn, tự phục hồi job checking khi request trước bị dừng. |
| `hithean_ghtk_sync_schedule()` | Đảm bảo runner tồn tại cả khi site ít traffic; cron VPS là bộ đánh thức. |
| `hithean_ghtk_sync_control(string $op)` | Áp lệnh vận hành dưới khóa, không chạy API nặng trong request giao diện. |
| `hithean_ghtk_sync_settings_section()` | Hiển thị cài đặt/tiến độ trên ERP frontend; form có nonce và chỉ dành cho admin. |
| `hithean_ghtk_sync_webhook_guard($order)` | Chặn webhook đến muộn kéo lùi đơn đã chốt hoặc ghi đè luồng nhân sự/hoàn. |
| `hithean_ghtk_sync_can_run()` | Quyền thay trạng thái hàng loạt dùng đúng danh sách người được phép của luồng đơn. |
| `hithean_ghtk_sync_portal_ajax()` | Endpoint điều khiển chỉ tạo lượt; kiểm tra trạng thái không thực thi job/API. |
| `hithean_ghtk_sync_portal_button()` | Nút đồng bộ tất cả đơn GHTK đủ điều kiện trên portal, không phụ thuộc lịch ngày. |

### `integrations/greenspark.php`

Widget Greenspark: giữ sẵn HTML, khách không chờ API.

| Hàm | Mô tả |
|---|---|
| `hithean_greenspark_widgets()` | Các widget đang dùng: đường dẫn API + nội dung gửi. |
| `hithean_greenspark_fetch(string $widget, int $timeout = 15)` | Gọi API và cất kết quả. Trả HTML mới, '' nếu lỗi (bản cũ giữ nguyên). |
| `hithean_greenspark_html(string $widget)` | HTML của widget. Chỉ lần đầu tiên (chưa có bản nào) mới gọi API ngay, chờ tối đa 4 giây. |

### `integrations/ivar-recruitment.php`

Landing Tuyển dụng /tuyen-dung/ — nội dung soạn ở ERP ivarvietnam (/hr/?view=recruit), hithean chỉ hiển thị.

| Hàm | Mô tả |
|---|---|
| `hithean_recruit_cache()` | — |
| `hithean_recruit_allowed_html()` | Thẻ / thuộc tính được phép trong HTML landing nhận từ IVAR. |
| `hithean_recruit_fetch()` | Lấy bản mới từ IVAR. true = đã có bản mới nhất; WP_Error = lỗi (bản cũ giữ nguyên). |

### `integrations/ops-notify-adapter.php`

Cách gửi của site cho plugin Ops Notify (tin vận hành định tuyến chủ đề → kênh — repo ivar plans/notification-hub.md N4). GIỐNG HỆT theanmarket ↔ hithean, sửa thì chép sang cả 2.

### `integrations/plugin-devvn-ghtk-tweaks.php`

| Hàm | Mô tả |
|---|---|
| `devvn_custom_ghtk_shipping_methob($methob)` | — |
| `custom_devvn_ghtk_create_order_products($products, $main_class, $order)` | — |

