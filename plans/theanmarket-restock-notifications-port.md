# Plan riêng: báo hàng và backup Google Sheets trên Theanmarket

Ngày: 2026-11-30. Nguồn nghiệp vụ: Hithean (tính năng gốc `31af9d2` và bản desktop hiện tại). Đích: Theanmarket. Phạm vi file này là **kế hoạch port báo hàng**, không phải xác nhận backend đã chạy trên Theanmarket. Sticky mua hàng có kế hoạch tích hợp trong [plan sticky ATC](theanmarket-restock-sticky-atc-port.md).

## Kết quả cần giữ

| Trường hợp | Khách nhìn thấy | Kết quả nghiệp vụ |
|---|---|---|
| Hết hàng, không cho đặt trước | Desktop: nút trong khu mua hàng; mobile: nút sticky “Tạm Hết Hàng” | Mở một form email hoặc SĐT, có consent và trạng thái gửi/lỗi/thành công |
| Nhóm ngừng kinh doanh + hết hàng | Chữ 12px “Ngừng kinh doanh sản phẩm này” | Không nhận đăng ký |
| Còn hàng / cho đặt trước | Luồng mua hiện có | Không bị đổi thành form báo hàng |
| Database | Xác nhận sau khi lưu local | Email tự báo hàng về; SĐT vào hàng đợi nhân sự |
| Chỉ Google Sheets | Xác nhận khi phía nhận ACK đúng file/tab/key | Không tạo bảng local, không fallback DB, xử lý liên hệ bên ngoài |
| Database + backup Sheets | Xác nhận ngay sau khi ghi DB | Google lỗi không làm mất đăng ký; backup có queue/retry/revision |

## Khảo sát trước triển khai

- Xác minh trên WordPress đích có plugin/dữ liệu waitlist hay chức năng báo hàng đang hoạt động không; nếu có, xác định owner/API và phương án giữ dữ liệu trước khi tạo owner mới. Hiện khảo sát mã theme chưa phải bằng chứng về danh sách plugin live.
- Kiểm tra catalog mode, simple/variable và `woocommerce/single-product/add-to-cart/oos-notice.php`; helper này cố ý hiện nội dung cho backorder-only, không được dùng trực tiếp làm luật chặn đăng ký.
- Xác nhận loader frontend/admin/AJAX/cron của Theanmarket. Loader path/AJAX hiện tại không tương đương cấu hình `condition/admin/cron_hooks` của Hithean.
- Kiểm lại branch/worktree và việc dở trước khi sửa. Không mang theo dữ liệu khách, secret, term ID hoặc cấu hình Sheets của Hithean.

## Chia phần triển khai

1. **Core dùng chung có kiểm đồng bộ**
   - Owner nguồn: `stock-notify.php`, `stock-notify-storage.php`, `stock-notify-backup.php`, `assets/stock-notify.js` và mẫu `tools/stock-notify-google-sheets.gs` của Hithean.
   - Tách adapter tên bảng/option/action, đường dẫn asset, DOM summary và màu/font. Giữ nguyên identifiers Hithean để không làm gián đoạn dữ liệu đang dùng; Theanmarket dùng identifiers riêng, không đọc bảng của Hithean.
   - Core / tests / receiver chung đi qua công cụ sync và kiểm hash; không chép rồi sửa hai bản thủ công. CSS dialog được tách khỏi dependencies offers/gallery/quote của Hithean.
2. **Nối loader và giao diện Nitro**
   - Frontend sản phẩm dùng đường nạp Woo hiện có; admin chỉ nạp phần cần menu/settings; AJAX cho khách và đăng nhập có đường nạp rõ; hai worker notification/backup có preload cron riêng.
   - Desktop gắn CTA cạnh form ATC priority 7 (giá priority 6); mobile dùng cùng renderer trên bar dự kiến. Một dialog, giữ state khi resize; không sửa template gallery hoặc phần giá.
   - Nút đang chuẩn bị form / đang gửi / gửi lỗi có trạng thái rõ; thiếu config chỉ Sheets thì không báo thành công. Chế độ local + backup vẫn nhận đăng ký ngay cả khi Google chưa được thiết lập.
3. **Database và migration**
   - Khi owner mới thực sự cần thiết: một bảng schema v2, UNIQUE sản phẩm+kênh+liên hệ, contact validation/canonicalization dùng core chung.
   - Chỉ tạo bảng lúc đăng ký local đầu tiên; không DDL ở trang khách. Migration kiểm đủ cột/UNIQUE và có advisory lock; không xóa dữ liệu cũ.
   - Có hạn 180 ngày kể từ lần đăng ký gần nhất, index queue/retention, xóa tối đa 500 dòng/lượt. Không lưu contact trong options/transients/log.
4. **Nhân sự và thông báo**
   - WooCommerce → Đăng ký báo hàng: các nhóm Chờ hàng về, Cần liên hệ SĐT, Email lỗi, Đã thông báo; mỗi dòng hiện việc tiếp theo.
   - Chọn category/tag/custom taxonomy theo OR, danh mục con chọn riêng; dựa taxonomy/term thực của Theanmarket, không copy ID từ Hithean.
   - Cron local kiểm kho thực qua API Woo; tối đa 50 dòng/lượt, fair queue, lock chống gửi trùng; `wp_mail` lỗi thử tối đa ba lần. SĐT không tự gửi SMS.
5. **Sheets và backup**
   - Lưu file/tab/Apps Script URL/secret trong cấu hình private, không gửi secret ra browser. Mặc định Database; Google chưa được cấu hình/bật thì không gửi dữ liệu ra ngoài.
   - Direct Sheets giữ quy tắc ACK đúng file/tab/subscription key; Google redirect chỉ GET kết quả từ host/path cho phép, không chuyển tiếp POST secret/contact.
   - Backup giữ DB làm nguồn chính, seed tối đa 100 dòng, gửi tối đa năm bản sao/lượt; revision+target guard cho ACK, backoff tối đa một ngày, hiển thị chờ/đã/lỗi backup. Đổi đích hoặc yêu cầu gửi lại tạo đợt backfill mới có giới hạn.
   - Dùng tab backup riêng; chỉ đưa đăng ký Theanmarket còn hạn vào backup. Không tự nhập danh sách Hithean. Sheets có chính sách lưu giữ bên ngoài, không tự xóa theo hạn local.

## Đối chiếu chuẩn / checklist dữ liệu 2.9

- Một core, một owner mỗi site; khảo sát owner sẵn có trước khi thêm schema (1, 2.9.1).
- Queue nằm trong dòng owner; option chỉ cấu hình/mã đợt; không nhân đôi local contact (2.1, 2.3, checklist 2–4).
- UNIQUE, locks, revision và migration giữ dữ liệu cũ; backfill có giới hạn (2.2, 2.4, checklist 3–5).
- Index đúng query, LIMIT ở worker/cleanup, API Woo thay vì bảng plugin khác (2.5–2.6, checklist 6–7).
- Retention 180 ngày local; mọi đăng ký/gửi đi qua service/adapter chung; bật gửi ngoài rõ ràng theo từng site (2.8, checklist 8–10).
- AJAX nonce, capability admin, output escaping, quota mềm và honeypot; không log PII/secret. Không có ngoại lệ chuẩn dự kiến.

## Nghiệm thu

- Port bộ test `stock-notify*`, thêm test site adapter và chạy `php tests/bootstrap-ajax.php` để chứng minh guest/admin đều nạp handler; test preload từng cron.
- Test cả ba chế độ và các lỗi DB, network, ACK sai, timeout sau khi đã ghi, retry, đổi đích, dữ liệu sửa trong lúc backup, schema thiếu cột/unique, worker overlap và retention.
- Test Nitro desktop/mobile: simple, variable, sold individually, backorder-only, catalog, product có/không tabs; một nút, một dialog; resize giữ input và handler.
- Preview cô lập dùng markup/JS/CSS nguồn với dữ liệu thử; không được coi là xác nhận MySQL, mail, Sheets hay Woo checkout live.
- Sau khi triển khai local đạt: kiểm môi trường WordPress thật, mail thử, cron, bảng/schema, cache và Sheet thử trước khi bật public. Commit/push/deploy Theanmarket là bước riêng, không suy ra từ việc xem preview.
