---
id: logistics
title: Giao hàng & kho vận
roles: [logistics]
pages: [/quan-ly-don, /tien-ich-admin]
keywords: [giao hàng, vận chuyển, kho vận, board]
ui_sources: [woocommerce/orders/order-portal.php, woocommerce/orders/order-universal-search.php, woocommerce/orders/order-workspace.php, woocommerce/orders/order-flow-notes.php, woocommerce/orders/order-actions-column.php, woocommerce/orders/order-anxu-fee.php, woocommerce/orders/order-expiry-guard.php, woocommerce/orders/assets/order-issues.js, shortcodes/shortcode-order-return-manager.php]
---

<!--
Viết tay cho phần CHƯA có HDSD trên giao diện; thứ tự tab board và hướng dẫn từng tab lấy từ 📖 Quy trình (nguồn board),
HDSD kho lấy từ khung 📖 của từng trang. Chữ **in đậm** chỉ dùng cho tên nút / tab đúng như trên màn hình.
-->

## Một ngày làm việc trên board
<!-- keywords: bắt đầu ngày, mỗi ngày, việc hằng ngày, checklist -->
1. Mở /quan-ly-don/ → tab **📋 Đơn hàng**. Board tự tải đơn cần xử lý; mỗi tab có số đếm.
2. Làm theo thứ tự luồng chính: Chờ khách xác nhận / thanh toán → … → Chờ thu COD. Mỗi đơn có nút việc tiếp theo; không chắc thì bấm **Xem nhanh & Thao tác**.
3. Mỗi ngày kiểm thêm các tab ngoại lệ: Sự cố, Thiếu / chưa xác nhận ảnh xuất kho, Hoàn hàng, Đặt trước, Đơn nội bộ.
4. Đối soát tiền về: tab **🏦 Sepay**; đối soát vận chuyển: tab **🚚 Đối soát vận chuyển**.

## Gọi xác nhận đơn COD
<!-- keywords: gọi khách, xác nhận đơn, gọi điện, nghe máy, cod, khách đồng ý, không nghe máy -->
1. Tab Chờ khách xác nhận / thanh toán, nhóm Đơn chờ xác nhận. Trên dòng đơn có nút gọi người đặt / người nhận; mở bảng điều phối sẽ thấy khung Khách xác nhận đơn (COD) kèm SĐT và link Zalo.
2. Gọi khách, đọc lại sản phẩm, số lượng, địa chỉ, số tiền thu hộ.
3. Ghi kết quả bằng một trong ba nút:
   - **✅ Khách đã xác nhận** → đơn sang bước soạn hàng.
   - **⏳ Chờ khách phản hồi** → chưa liên lạc được / khách hẹn trả lời; gọi lại sau.
   - **✖️ Khách không nhận – cần báo hủy** → khách không lấy đơn.
4. Đơn khách tự đặt trên web cần gọi mà chưa vào danh sách: **📞 Gắn: cần gọi xác nhận**.
5. Khách đổi ý muốn chuyển khoản: trong khung đó mở 💳 Khách chuyển khoản → **🔄 Chuyển sang chờ CK (COD → BACS)** rồi gửi QR; khách đã chuyển rồi thì xác nhận thanh toán ngay bên dưới.

Ghi chú nhanh: có sẵn mẫu ghi chú (vd "Đã gọi khách, chờ phản hồi.") — bấm chip mẫu thay vì gõ lại.

## Xác nhận thanh toán chuyển khoản
<!-- keywords: xác nhận thanh toán, chuyển khoản, ck, tiền về, sepay, đã thanh toán, bank -->
Nguyên tắc: CHỈ xác nhận khi đã thấy tiền thực nhận trong tài khoản (Sepay / sao kê). Ảnh chụp chuyển khoản của khách không đủ. Khách đồng ý đơn KHÔNG có nghĩa là đã thanh toán.
1. Tab Chờ khách xác nhận / thanh toán, nhóm Đơn chờ thanh toán trước.
2. Kiểm tiền ở tab **🏦 Sepay** (hàng đợi giao dịch). Nội dung CK đúng dạng P1 + mã đơn thì thường đã tự khớp.
3. Trên đơn bấm **💳 Xác nhận thanh toán**: chọn người thanh toán (**Khách CK**, **Shipper COD**, **NV thu COD**), tài khoản nhận, ngày nhận, số tiền (trống = đủ) → xác nhận.
4. Hệ thống chặn chuyển Hoàn thành / Đã giao khi đơn chưa xác nhận thanh toán — gặp chặn thì xác nhận thanh toán trước.
5. Tài khoản nhận tiền lấy từ cấu hình chung; thiếu tài khoản trong danh sách thì báo quản trị, không chọn tạm tài khoản khác.

## Thu tiền COD
<!-- keywords: thu cod, tiền cod, đối soát cod, shipper nộp tiền, ghtk trả tiền -->
1. Tab Chờ thu COD: đơn COD đã giao đi mà chưa xác nhận thu tiền (nhóm giao nhanh / đã giao, và nhóm GHTK / Viettel đã giao).
2. Khi tiền thực về (shipper nộp, đơn vị vận chuyển chuyển khoản đối soát): mở đơn → **✅ Xác nhận đã thu COD**, chọn người thu, tài khoản, số tiền.
3. Bấm Hoàn thành đơn KHÔNG thay cho xác nhận thu COD.

## Sự cố giao hàng
<!-- keywords: sự cố, giao không được, không liên lạc được, sai địa chỉ, khách từ chối, boom hàng, giao thất bại -->
1. Đơn đang ở bước Đã đóng gói, chờ giao VC hoặc Đang giao mà giao không được → bấm **⚠️ Báo sự cố** (BẮT BUỘC ghi chú lý do).
2. Đơn chuyển vào tab Sự cố (nhóm Sự cố giao hàng). Liên hệ khách / đơn vị vận chuyển; có tiến triển thì **⚠️ Cập nhật sự cố**.
3. Xử lý xong (khách hẹn lại, đổi địa chỉ…) → **✅ Xử lý xong sự cố** để đơn quay lại luồng giao.
4. Không giao được hẳn: chọn loại **Không giao được** khi ghi sự cố → hệ thống mở sẵn form hoàn hàng (chưa ghi gì cho tới khi bạn xác nhận trong form). Đã hủy form thì mở lại bằng **Tiếp tục hoàn hàng**.
5. Đơn chuyển Đã giao / Hoàn thành / Hủy thì cờ sự cố tự gỡ.

Cảnh báo tự động trong tab Sự cố: đơn quá 7 ngày chưa giao xong, đơn GHTK quá 7 ngày, đơn đặt gần nhau của cùng khách (≤ 24 giờ) — chỉ cảnh báo, kiểm tra rồi xử lý theo hướng dẫn trong popup.

## Tạm giữ, hủy đơn
<!-- keywords: tạm giữ, hủy đơn, dừng đơn, khách hủy, giữ đơn -->
1. Cần dừng để điều chỉnh / chờ khách: **⏸️ Tạm giữ / Hủy đơn** → chọn **⏸️ Tạm giữ** (ghi lý do). Làm tiếp: **▶️ Tiếp tục**.
2. Khách hủy trước khi giao đi: chọn **✖️ Hủy đơn (trả hàng về tồn kho)**.
3. Đơn đã giao cho đơn vị vận chuyển thì không hủy kiểu này — đi luồng hoàn hàng.

## Hoàn hàng đơn website
<!-- keywords: hoàn hàng, trả hàng, đổi hàng, thu hồi, hoàn đơn, khách trả -->
1. Phát sinh hoàn / đổi / thu hồi: trên đơn bấm **↩️ Tạo yêu cầu hoàn / đổi…** (hoặc **Ghi nhận đơn hoàn hàng** ở cột Thao tác).
2. Theo dõi ở tab Hoàn hàng của board; khung **Quản lý hoàn hàng** ngay dưới danh sách: nhập mã vận đơn hoàn, chờ hàng về.
3. Hàng về kho: kho up ảnh hàng hoàn và chọn có / không sự cố (xem HDSD kho: xử lý hoàn hàng).
4. Đơn hoàn do khách (hủy, không nhận…) có phát sinh phí: **💸 Ghi phí phát sinh** trên đơn. Khoản phí thành khoản phải thu, tự cộng vào đơn sau của khách (nhận theo SĐT / email).

## Đơn đặt trước (pre-order)
<!-- keywords: đặt trước, pre-order, hàng về, hẹn giao -->
1. Tab Đặt trước giữ đơn đến lịch hẹn.
2. Hàng về / tới hẹn: **▶️ Tiếp tục** → đơn vào bước xác nhận; nhắn / gọi khách rồi bấm **📞 Xác nhận giao đơn đặt trước**.
