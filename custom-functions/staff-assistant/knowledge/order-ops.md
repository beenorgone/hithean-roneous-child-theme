---
id: order-ops
title: Xử lý đơn — trang Tiện ích admin
roles: [order_ops]
pages: [/tien-ich-admin, /quan-ly-don]
keywords: [tiện ích admin, kho, soạn hàng, lấy hàng, đóng gói]
ui_sources: [woocommerce/orders/order-portal.php, woocommerce/orders/order-product-tools.php, woocommerce/orders/order-export-missing-images.php, woocommerce/orders/order-universal-search.php, woocommerce/orders/order-actions-column.php, woocommerce/orders/order-expiry-guard.php, shortcodes/shortcode-order-export-confirm.php, shortcodes/shortcode-order-shipped.php, shortcodes/shortcode-order-return-manager.php, shortcodes/shortcode-product-info-search.php]
---

<!--
Viết tay cho phần CHƯA có HDSD trên giao diện. Cách up ảnh xuất kho và nhận hàng hoàn chi tiết nằm ở khung 📖 HDSD kho
trên từng trang — file này không chép lại. Chữ **in đậm** chỉ dùng cho tên nút / khung đúng như trên màn hình.
-->

## Trang Tiện ích admin có gì
<!-- keywords: ở đâu, trang nào, khung nào, công cụ -->
Trang /tien-ich-admin/ gom các khung công cụ của kho (thứ tự tùy trang được dựng):
- **Upload ảnh đơn hàng** — up ảnh lấy hàng / ảnh xuất kho cho đơn website.
- **Ảnh lấy hàng chờ kiểm tra** — duyệt ảnh + kết quả AI rồi **Xác nhận xuất kho**.
- **Đơn đã upload ảnh nhưng chưa giao đi** — đơn có ảnh nhưng chưa bàn giao vận chuyển.
- **Kiểm soát xuất kho trong ngày** — tổng hợp theo ngày / shipper, lọc đơn thiếu ảnh, chưa xác nhận, dữ liệu bất thường.
- **Quản lý hoàn hàng** — board nhận hàng hoàn đơn website.
- **Tra thông tin & HDSD sản phẩm** — tra nhanh sản phẩm, biến thể khi soạn hàng.

Cùng công cụ cũng có ở /quan-ly-don/ → tab **📤 Xuất kho** (**Ảnh chờ duyệt**, **Đơn đã upload ảnh nhưng chưa giao đi**, **Up ảnh**). Làm ở đâu cũng ghi vào cùng đơn — không làm 2 lần.

## Soạn hàng (lấy hàng) cho đơn website
<!-- keywords: soạn hàng, lấy hàng, in phiếu, phiếu xuất kho, đóng gói, pxk, ghtk -->
1. Danh sách việc: board /quan-ly-don/ tab Cần xuất kho, đóng gói (hoặc danh sách **Đơn chưa upload ảnh** trong khung **Upload ảnh đơn hàng**).
2. In phiếu: **In phiếu GHTK** hoặc **In PXK IVAR** trên dòng đơn tùy đơn vị giao.
3. Soạn đúng sản phẩm, biến thể, số lượng theo phiếu. Đặt phiếu / nhãn có mã đơn cạnh toàn bộ sản phẩm rồi chụp ảnh.
4. Up ảnh theo khung 📖 HDSD kho của **Upload ảnh đơn hàng**. Upload ảnh CHƯA trừ tồn — tồn chỉ trừ khi bấm **Xác nhận xuất kho**.

## Nút in phiếu bị khóa vì hạn sử dụng (HSD)
<!-- keywords: hsd, hạn sử dụng, cận date, hết hạn, khóa in phiếu, không in được -->
Đơn có sản phẩm cận date (còn dưới 90 ngày là đỏ, dưới 120 ngày là vàng) hoặc chưa có HSD trên hệ thống thì nút in phiếu / đăng GHTK bị khóa tới khi tích đủ:
1. Mở bảng điều phối của đơn → khung HSD dưới phần Việc tiếp theo.
2. Sản phẩm chưa có HSD: kiểm HSD thật trên bao bì rồi tích **Đã kiểm HSD thực tế trên bao bì**.
3. Sản phẩm cận date: phải báo khách trước (CSKH / người xác nhận đơn) rồi tích **Đã xác nhận với khách**.
4. Tích đủ thì nút in mở lại. HSD trên hệ thống đổi (lô mới) thì phải tích lại.

## Đơn đã giao đi mà thiếu ảnh / chưa xác nhận xuất kho
<!-- keywords: thiếu ảnh, thiếu chứng từ, chưa xác nhận xuất kho, bổ sung ảnh -->
1. Board tab Thiếu / chưa xác nhận ảnh xuất kho: đơn đã giao đi nhưng còn thiếu ảnh hoặc thiếu người xác nhận.
2. Bổ sung ảnh (**Ảnh xuất kho** trên dòng đơn) rồi kiểm và **Xác nhận xuất kho**.
3. Khung **Kiểm soát xuất kho trong ngày** cũng lọc được đơn thiếu ảnh / chưa xác nhận theo ngày.

## Cuối ca / cuối ngày
<!-- keywords: cuối ngày, cuối ca, kiểm tra cuối ngày, tổng kết -->
1. **Ảnh lấy hàng chờ kiểm tra** không còn đơn tồn — đơn nào cũng đã **Xác nhận xuất kho** hoặc có lý do chờ.
2. **Đơn đã upload ảnh nhưng chưa giao đi** chỉ còn đơn thật sự chưa bàn giao.
3. **Quản lý hoàn hàng**: dùng bộ lọc thiếu mã hoàn / chưa upload ảnh để không sót đơn hoàn.
