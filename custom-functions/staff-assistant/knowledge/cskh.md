---
id: cskh
title: CSKH — tư vấn và chat với khách
roles: [cskh]
pages: [/quan-ly-don, /tao-don, /tien-ich-admin]
keywords: [tư vấn, chat, khách hỏi, zalo, messenger, trả lời khách]
ui_sources: [woocommerce/orders/order-portal.php, woocommerce/orders/order-universal-search.php, woocommerce/orders/order-actions-column.php, woocommerce/orders/order-product-tools.php, shortcodes/shortcode-product-info-search.php, shortcodes/consult-library.php, shortcodes/assets/consult-views.js, shortcodes/assets/consult-flows.js, shortcodes/assets/product-advisor.js, shortcodes/shortcode-product-advisor.php, woocommerce/orders/order-creator/create-order-for-customer.php, woocommerce/orders/order-workspace.php]
---

<!--
Viết tay cho phần CHƯA có HDSD trên giao diện. Quy ước: chữ **in đậm** chỉ dùng cho tên nút / tab đúng như trên màn hình
(test `php tests/staff-assistant.php` kiểm tên đó còn trong mã nguồn ở `ui_sources`).
-->

## Công cụ của CSKH nằm ở đâu
<!-- keywords: ở đâu, công cụ, trang nào -->
- Trang Quản lý đơn (/quan-ly-don/), tab **📦 Sản phẩm - Tư vấn**: 4 công cụ **Tra thông tin & HDSD sản phẩm**, **📚 Thư viện tư vấn** (bên trong có tab con **✨ AI tư vấn**), **So sánh sản phẩm**, **Tính protein**.
- Cùng trang, tab **📋 Đơn hàng**: tìm đơn của khách (SĐT, mã đơn, email) để trả lời khách hỏi đơn đang ở đâu.
- Tab **＋ Tạo đơn** (hoặc trang /tao-don/): tạo đơn hộ khách đặt qua chat / điện thoại.

## Tra thông tin và HDSD sản phẩm để gửi khách
<!-- keywords: thành phần, cách dùng, hướng dẫn sử dụng, hdsd, giới thiệu sản phẩm -->
1. Vào tab **📦 Sản phẩm - Tư vấn** → **Tra thông tin & HDSD sản phẩm**.
2. Gõ tên sản phẩm, chọn đúng sản phẩm hoặc biến thể (vị, dung tích).
3. Đọc thông tin, thành phần, hướng dẫn sử dụng. Bấm **Copy giới thiệu** hoặc **Copy HDSD** để dán gửi khách.

Lưu ý: chọn sai biến thể thì nội dung có thể sai (khác vị / khác size). Luôn đọc lại trước khi gửi.

## Thư viện tư vấn: hỏi đáp nhanh và kịch bản
<!-- keywords: kịch bản, faq, câu mẫu, hỏi đáp, biến {ten} -->
1. Tab **📦 Sản phẩm - Tư vấn** → **📚 Thư viện tư vấn**.
2. Gõ câu hỏi của khách, tên sản phẩm hoặc SKU để tìm. Lọc theo **Hỏi đáp nhanh** (một câu trả lời) hoặc **Kịch bản** (nhiều bước).
3. Gõ tên khách để thay vào chỗ `{ten}` trong câu mẫu. Dùng **Chèn biến** / **Xem thử** để có tên, link, giá, tình trạng còn hàng theo SKU.
4. Bấm vào câu mẫu để copy, dán gửi khách.
5. Gặp câu hỏi mới mà thư viện chưa có: nhân viên được thêm hỏi đáp mới; quản lý duyệt nháp. Nội dung nháp chưa được AI dùng.

## Soạn tin nhắn trả lời khách bằng AI tư vấn
<!-- keywords: ai tư vấn, soạn tin nhắn, trả lời khách bằng ai, hỏi ai -->
1. Trong **📚 Thư viện tư vấn**, mở tab con **✨ AI tư vấn** (hoặc bấm **✨ Hỏi AI** để mang theo nội dung đang tìm).
2. Dán câu hỏi hoặc cả đoạn chat của khách. Biết SKU thì thêm vào; hệ thống cũng tự nhận SKU / tên sản phẩm trong câu.
3. Có thông tin riêng cho lần này (ưu đãi đang chạy, tình trạng khách…) thì điền ô tham khảo thêm.
4. Bấm **✨ Soạn câu trả lời**. Đọc lại, sửa cho hợp rồi bấm **📋 Copy tin nhắn**.
5. Câu trả lời tốt, dùng lại được: bấm **💾 Lưu vào thư viện**.

Quy tắc khi tư vấn: không nói sản phẩm chữa / trị bệnh hay thay thuốc; khách có bệnh nền, đang dùng thuốc, mang thai / cho con bú thì khuyên hỏi ý kiến bác sĩ. AI chỉ soạn nháp — người gửi chịu trách nhiệm nội dung.

## Tra cứu đơn khi khách hỏi đơn hàng
<!-- keywords: đơn đang ở đâu, tra đơn, kiểm tra đơn, hóa đơn, vận đơn -->
1. Tab **📋 Đơn hàng** → gõ SĐT, mã đơn hoặc email của khách vào ô tìm.
2. Nhãn bước trên dòng đơn cho biết đơn đang ở đâu (chờ xác nhận, đang đóng gói, đang giao…).
3. Bấm **Xem nhanh & Thao tác** để xem chi tiết, ghi chú, mã vận đơn.
4. Khách cần hóa đơn: **🧾 Xem hóa đơn** → xuất ảnh / copy ảnh để gửi qua chat.

## Tạo đơn hộ khách đặt qua chat
<!-- keywords: tạo đơn, lên đơn, đặt hàng hộ, ai tạo đơn, khách mới -->
<!-- pages: /tao-don, /quan-ly-don -->
1. Mở tab **＋ Tạo đơn** (hoặc trang /tao-don/), chọn chế độ **✨ AI tạo đơn**.
2. Dán tin nhắn đặt hàng của khách, hoặc dán / chọn ảnh chụp màn hình (tối đa 4 ảnh) → **Bóc tách & lên đơn**.
3. Kiểm tra từng dòng AI đề xuất: khách, địa chỉ, sản phẩm, số lượng, mã ưu đãi. Dòng chưa chắc phải xác nhận lại.
4. Cần sửa tay: bấm **Chỉnh đơn** để mở form đầy đủ. Khách chưa có tài khoản: **Khách hàng mới** (có **✨ Nhập khách hàng bằng AI**).
5. Bấm **Tạo đơn** khi đã đúng; chưa chốt thì **Lưu nháp**.

## Khách muốn chuyển khoản
<!-- keywords: chuyển khoản, qr, mã qr, nội dung ck, thanh toán trước -->
1. Trên dòng đơn bấm **QR thanh toán**, hoặc mở bảng điều phối của đơn (trang sửa đơn) → khung mã QR chuyển khoản.
2. Gửi khách bằng **📋 Tin nhắn kèm QR**, hoặc **🔗 Link QR** / **📋 Nội dung CK**. Nội dung CK có dạng P1 + mã đơn — khách cần ghi đúng để hệ thống khớp tiền.
3. CSKH KHÔNG tự xác nhận thanh toán khi khách gửi ảnh chụp chuyển khoản — việc xác nhận do người kiểm tra tiền thực nhận làm (xem hướng dẫn Giao hàng & kho vận).
