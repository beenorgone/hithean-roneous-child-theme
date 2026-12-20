# Đồng bộ GHTK hằng ngày

Module: `custom-functions/integrations/ghtk-daily-sync.php`, nạp mọi request qua `$general_includes` để có cron, khóa webhook và renderer cài đặt.

Runtime/test giống hệt Theanmarket; bản gốc Hithean, đồng bộ bằng `php tools/ghtk-sync.php`, kiểm bằng `--check`. Giữ namespace `hithean_*` để tương thích bản cũ; dữ liệu/config riêng trong DB từng site. Adapter shipper do site sở hữu.

## Vận hành

Mở **Cài đặt ERP → Xử lý đơn → Đồng bộ GHTK** (`/?erp_settings=1&page=theme-erp-settings&tab=xu-ly-don&subtab=ghtk`). Chọn **Chạy thử chỉ đọc**, xem Dự kiến đổi / Cần kiểm tra / Lỗi rồi bật tự động, xác nhận tác động và lưu. Mặc định tính năng tắt, giờ chạy 06:00 theo múi giờ WordPress. Có Chạy ngay, Dừng lượt, Tiếp tục / thử lại lỗi, bộ lọc kết quả và phân trang 50 dòng. Tải lại trang để xem tiến độ; đổi tab dùng workspace AJAX có sẵn.

Worker `hithean_ghtk_sync_tick` được đánh thức mỗi 5 phút. Đến giờ cấu hình, worker bắt đầu tối đa một lượt ghi mỗi ngày; nếu lỡ giờ vì VPS dừng thì chạy bù khi runner hoạt động lại. Cron hệ điều hành phải gọi WordPress định kỳ; lịch WP-Cron không đảm bảo website ít traffic tự đánh thức đúng giờ. Chọn Dừng lượt không tắt lịch ngày sau; bỏ chọn Bật tự động để ngừng ghi. Chạy thử vẫn được phép khi tự động tắt.

Thẻ hiển thị lịch và lượt gần nhất tách khỏi kết quả: Đã cập nhật, Không đổi, Dự kiến đổi, Cần kiểm tra, Bỏ qua, Lỗi. Có cảnh báo không tiến triển quá 30 phút hoặc chưa có lượt ghi hôm nay sau giờ chạy. Lượt không có lỗi API/worker có thể vẫn có mục Cần kiểm tra cần nhân sự xử lý.

## Quy tắc dữ liệu

- Dùng `get_options()` và `set_sync_ghtk_status()` công khai của DevVN. Không sao chép token hoặc bảng mapping. GET trạng thái dùng cấu hình token/sandbox của plugin, TLS mặc định, timeout 15 giây, không redirect, phản hồi tối đa 256 KiB.
- Adapter bản DevVN 2.4.4 đọc `_ghtk_ordercode` qua WC CRUD vì plugin không có getter riêng cho mã vận đơn; không đọc bảng riêng hoặc ghi metadata nội bộ DevVN. Đây là ngoại lệ có chủ đích của quy tắc không đọc meta module khác: key được xác minh với template và dữ liệu thật; mọi chỗ đọc tập trung ở `hithean_ghtk_sync_label()`.
- Chọn đơn `shop_order` trong mốc khóa hiện hành, còn theo dõi giao/hoàn, có mã vận đơn đúng định dạng. Không lấy đơn nội bộ, đơn gộp Shopee (`_spx_date`), chứng từ kế toán, đơn đã đổi sang carrier khác hoặc đơn cũ, kể cả đang tạm nới khóa. Đơn đóng còn hoàn dở được theo dõi nhưng không mở lại đơn bán. Đơn đã giao vẫn được kiểm tra để phát hiện lệch cần nhân sự xem; đơn completed không còn hoàn dở thì ngừng thăm dò.
- Quét keyset ID tăng dần, tối đa 100 ID/lượt, chụp ID lớn nhất lúc bắt đầu; không phụ thuộc status trong truy vấn quét nên không bỏ sót khi các đơn đổi status. Nạp đúng ID bằng `post__in` trên cả CPT và HPOS. Job chỉ giữ ID, đọc lại vận đơn/đơn trước khi áp dụng.
- Định danh API phải khớp `partner_id = ID đơn`, mã shop và phần số cuối vận đơn. Phần tuyến ở giữa có thể đổi hợp lệ. Không chấp nhận chỉ trùng phần số cuối giữa hai shop; vận đơn nhiều kiện / mã đối tác khác đưa vào Cần kiểm tra.
- `modified` thực tế có thể null: không bịa thời điểm, không coi mã trạng thái lớn hơn là mới hơn. Worker đọc lại đơn sau GET, so trạng thái và mã vận đơn; đổi giữa chừng thì dừng ghi.
- Chỉ tự áp các chuyển giao hàng (`shipping`, `delivered`, `completed`) do mapping DevVN đang cấu hình. Mã GHTK được tự áp: 3/4/5/6/45/123 nếu mapping tương ứng có giá trị. Đơn tạm giữ, đặt trước, giao một phần, đã giao/đóng hoặc có luồng hoàn không tự đổi sang trạng thái khác.
- Mã hủy/hoàn/sự cố không được tự hủy đơn bán, nhập hoàn, trả tồn hoặc tạo ghi nhận tiền; có mapping ngoài phạm vi an toàn cũng đưa vào Cần kiểm tra. Mapping trống được tôn trọng; các mã hủy/không giao được/trả hàng/bồi hoàn cần kiểm tra, delay thông thường giữ nguyên.
- Dùng bộ chuyển trạng thái DevVN rồi đọc lại để phát hiện guard chặn. Không gọi `payment_complete()` hoặc tự ghi ngày nhận tiền/tài khoản COD. Các hook WooCommerce hiện hữu vẫn có thể chạy email, tính bước board và tích hợp EIM theo cấu hình sẵn có.
- Worker và endpoint webhook `update_shipping_status` của DevVN dùng chung khóa MySQL theo site. Khi bận, webhook nhận HTTP 503 + Retry-After 60 trước khi vào handler; handler gốc vẫn chịu trách nhiệm xác thực hash/payload. Webhook đang bật tính năng không được kéo lùi đơn đã chốt hoặc ghi đè tạm giữ/giao một phần/hoàn; guard khôi phục status/ngày và hủy status_transition, ghi chú riêng tư một lần/request.

## Hàng đợi và phục hồi

Bảng `{prefix}hithean_ghtk_sync` do module sở hữu, version `hithean_ghtk_sync_schema=1`; mỗi dòng là một job/kết quả của một đơn trong lượt, UNIQUE `(run_id,order_id)`. Dùng epoch UTC cho thời điểm. Index phục vụ lọc lượt/trạng thái, lấy job đến hạn và dọn theo ngày. Không lưu response chứa tên, SĐT, địa chỉ hay token. Giữ 90 ngày, xóa tối đa 500 dòng/lượt worker; khi tính năng tắt không có worker dọn, dữ liệu cũ được dọn khi bật/chạy lại.

Option `hithean_ghtk_sync_config` giữ bật/tắt, giờ và người/thời điểm xác nhận cuối. Option `hithean_ghtk_sync_run` chỉ giữ một lượt hiện hành (ID, dry-run, con trỏ, mốc ID, thời điểm, kết quả chạy), không chứa danh sách đơn hoặc mảng lịch sử. Hàng đợi không phụ thuộc transient. MySQL `GET_LOCK` tránh hai runner ghi cùng lúc, tự nhả khi kết nối chết.

Mỗi worker lấy tối đa 20 job, bắt đầu job mới trong ngân sách 20 giây, nghỉ 1 giây giữa các job. Một request đang gọi API có thể kéo dài thêm tới timeout. Job được đánh dấu checking với hạn phục hồi trước GET; request chết thì sau 5 phút worker lấy lại. Timeout/429/5xx thử tối đa 3 lần, giãn cách tăng và tôn trọng Retry-After. 401/403 dừng toàn lượt để sửa cấu hình. Lỗi schema/truy vấn/ghi kết quả không bị coi là thành công. Chọn Tiếp tục / thử lại lỗi để đưa job lỗi lại hàng đợi; không chạy lại job đã xong.

Chạy lại sau khi đã đổi trạng thái nhưng chưa ghi log không đổi đơn lần nữa: pipeline đọc trạng thái thực tế, thấy khớp hoặc đơn đã ra khỏi phạm vi thì không gọi bộ chuyển lần hai. Dừng/tắt không đảo ngược trạng thái đã áp dụng. Muốn sửa kết quả, kiểm tra vận đơn và dùng luồng đơn hiện có.

## Kiểm tra

- `php tests/ghtk-daily-sync.php`: identity đổi tuyến, sai shop/đơn/kiện, mapping, chống kéo lùi, dry-run, khóa đơn cũ, chạy lại, guard chặn, đổi vận đơn/status/tắt trước ghi, 429/401/JSON lỗi, khôi phục ngày khi webhook muộn và ID hydration của worker.
- `php tests/run.php`: toàn bộ kiểm thử local; không chứng minh cron/API/webhook production.
- Nghiệm thu VPS: chạy thử không đổi đơn → đối chiếu kết quả API → bật và thử một đơn → kiểm tra status thực tế/ghi chú/board/COD → chạy lượt đầu → xác nhận cron và thời điểm lần chạy sau. Không phát webhook giả vào endpoint production để thử.

## Nguồn

- [DevVN webhook và mapping](https://levantoan.com/huong-dan-plugin/devvn-ghtk/webhook/)
- [GHTK API trạng thái](https://api.ghtk.vn/docs/submit-order/tracking-status/)
- [Kế hoạch và đối chiếu chuẩn](../plans/ghtk-daily-status-sync.md)

## Nghiệm thu VPS1 — 20/12/2026

- DevVN đang cài: 2.4.4, theme hoạt động `roneous-child`; source được triển khai qua Git fast-forward từ main, không sửa lõi DevVN.
- Mapping thật: 3/4 → shipping; 5/6/45 → completed; hủy/hoàn không đồng bộ. API mẫu có `modified=null` và mã tuyến thay đổi hợp lệ, nên kiểm tra identity dùng shop + số vận đơn + partner ID.
- Dry-run bản cuối: 39 đơn, 34 dự kiến đổi, 3 không đổi, 2 cần kiểm tra, không lỗi API. Lượt ghi đầu: 34 synced, 3 unchanged, 2 review, không lỗi API/worker.
- Đơn thử #11438 đã chuyển shipping → completed; request đọc mới xác nhận bước board `none`, nhóm COD `cod_delivered`. Các meta ngày nhận tiền, tài khoản nhận, hoàn hàng và cờ restock của đơn thử không đổi.
- Hai ngoại lệ không bị tự sửa: #10251 không khớp identity; #11308 đã hủy và GHTK báo không giao được, cần kiểm tra luồng hoàn.
- Đã bật giờ 06:00 theo site timezone +07:00; cron user trên VPS1 gọi riêng Hithean mỗi 5 phút thay vì 30 phút. Có bản sao crontab trước thay đổi trên VPS. Các dòng cron website khác giữ nguyên.
- Renderer cài đặt chạy trên WordPress thật: có nonce/controls/table/filter, không hiện token; người không có quyền bị từ chối. HTTPS trang chủ trả 200. Chưa nghiệm thu tương tác bằng trình duyệt đăng nhập và chưa thể xác nhận lượt tự động ngày tiếp theo trong phiên triển khai này.
- 45 kiểm tra GHTK, lint các file PHP thay đổi và kiểm thử điều hướng settings đạt. Bộ test chung với jsdom/jquery thật còn lỗi ANC `4 !== 2` tại `tests/anc-landing-ui.cjs:119`; đã tái hiện cùng môi trường trên worktree HEAD gốc trước thay đổi. Không sửa landing trong tính năng GHTK.

## Chế độ bật khi cần — 20/12/2026

Theo đính chính cuối cùng của người dùng, Hithean giữ bật đồng bộ 06:00 và có lịch `hithean_ghtk_sync_tick`; lịch sử lượt đã xử lý được giữ nguyên. Theanmarket nhận cùng runtime, mặc định tắt và chưa chạy cập nhật đơn thật. Khi cần, vào tab Đồng bộ GHTK, chạy thử chỉ đọc, xác nhận và bật; tắt sẽ dừng lượt ghi, gỡ lịch polling. Dry-run chỉ được chạy khi người dùng chủ động yêu cầu, không tự tạo từ cấu hình tắt. Cron hệ thống chung của WordPress vẫn phục vụ các module khác. Xem [kế hoạch dùng chung](../plans/ghtk-shared-disabled.md).

## Đồng bộ thủ công trên /quan-ly-don

Nút **Đồng bộ GHTK** hiện cho người có quyền quản lý WooCommerce và quyền đổi trạng thái theo cấu hình hiện có. Bấm nút → xem phạm vi → Bắt đầu đồng bộ. Tác vụ kiểm tra toàn bộ đơn GHTK đủ điều kiện, không giới hạn các dòng đang hiển thị; modal báo tiến độ, lỗi và số cần kiểm tra. Đóng modal không dừng worker; mở lại để xem tiếp. Dùng cùng pipeline/queue của lịch ngày. AJAX `hithean_ghtk_portal_bulk` luôn nạp qua general loader, nonce riêng và kiểm quyền máy chủ.

Đồng bộ thủ công bật ở cả hai site, độc lập option lịch `enabled`: Hithean lịch bật, Theanmarket lịch tắt. Lượt manual được lưu trên run hiện hữu và tự có lịch worker đến khi xong; không bật lịch ngày. Không chạy cập nhật đơn thật trong lần thêm nút này. Tài liệu ghi “tắt tính năng” ở các mốc triển khai cũ được hiểu là tắt lịch ngày; chạy thủ công hiện không bị khóa bởi công tắc đó.

### Giao diện cửa sổ đồng bộ

Nút mở, header/nút đóng, footer và các nút hành động dùng kiểu Material riêng của portal, CSS giới hạn trong `.ghtk-bulk`/`.ghtk-bulk-trigger`. Cửa sổ có backdrop, chiều cao cuộn giới hạn, focus rõ và lưới số liệu 3 cột desktop / 2 cột mobile. Trạng thái và lỗi hiển thị riêng; các số liệu cập nhật qua textContent. Không đổi API, quyền, phạm vi đơn hoặc cấu hình lịch.
