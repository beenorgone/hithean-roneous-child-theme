<!-- Bản chép của CLAUDE.md, sinh bởi tools/docs-sync.php — sửa CLAUDE.md, đừng sửa file này. -->

# Hi The An — Roneous Child Theme

<!-- CODING-STANDARDS:BEGIN — sinh bởi tools/coding-standards-sync.php (repo ivarvietnam-wr-nitro-child-theme), không sửa tay -->
> **BẮT BUỘC:** trước khi viết code hoặc đề xuất, đọc [chuẩn chung](docs/coding-standards.md):
> phần Đọc nhanh, hai nguyên tắc **Một sự thật, một chỗ** và **Sai lầm không kêu**, rồi mục liên quan.
> Dữ liệu / bảng: mục 1–2 và checklist 2.9. Nếu đi ngược chuẩn, nêu luật và lý do.
<!-- CODING-STANDARDS:END -->

WordPress child theme cho hithean.com, dùng theme cha `roneous`. Hi The An bán sản phẩm do IVAR sản xuất.
Đơn xuất từ kho chung của The An Market, xem [đối soát liên site](docs/erp-mesh.md).

> `AGENTS.md` sinh từ file này bằng `tools/docs-sync.php`. Sửa `CLAUDE.md` khi cập nhật hướng dẫn gốc.

## Đọc gì, khi nào

Đọc mục ứng với phần đang sửa và đọc quy tắc nghiệp vụ trước khi đổi logic.

| Công việc | Tài liệu |
|---|---|
| Route, loader, AJAX, REST, cron hoặc tìm chỗ đặt module | [Kiến trúc](docs/architecture.md), [cấu trúc module](docs/theme-modules.md), [bản đồ code](docs/code-map/README.md) |
| Port từ The An Market, đồng bộ module hoặc thay màu ERP | [Cấu trúc module](docs/theme-modules.md), mục khác biệt và màu |
| Đơn, HPOS, khóa đơn cũ, COD, HSD, Sepay, hoàn hàng, ảnh xuất kho hoặc AI tạo đơn | [Luồng xử lý đơn](docs/order-workflow.md) |
| Bố cục trang quản lý đơn, tải board hoặc sự cố đơn | [Trang quản lý đơn](docs/order-portal.md), [hiệu năng board](docs/order-board-performance.md), [sự cố đơn hàng](docs/order-incidents.md) |
| Thanh menu đáy, ưu đãi, trạng thái hàng, hồ sơ khoa học hoặc Lark | [Công cụ storefront](docs/storefront-tools.md) |
| Tab sản phẩm, thư viện hoặc AI tư vấn | [Công cụ tư vấn](docs/product-consultation.md) |
| Trợ lý AI hướng dẫn nhân sự (tab 🤖 ở /quan-ly-don, 🧭 Hỏi cách dùng), thư viện câu trả lời, báo câu chưa đúng | [Trợ lý hướng dẫn nhân sự](docs/staff-assistant.md) — code dùng chung với The An Market |
| Quản lý tài liệu và các lệnh kiểm tra | [Mục lục](docs/README.md), [kiểm thử theo module](docs/theme-modules.md#test) |

## Kiểm tra và đồng bộ

- Đăng ký điều kiện nạp trong `custom-functions/core/module-loader.php`. Chạy `php tests/run.php` để kiểm tra thay đổi.
- Thêm route frontend thì cập nhật bảng `<!-- ROUTES -->` trong [tài liệu kiến trúc](docs/architecture.md).
- Kiểm tra bản tương ứng ở The An Market khi sửa module dùng chung. Đọc mục “Khác biệt với theanmarket” trước khi port.
- Bật hook một lần mỗi bản clone bằng `git config core.hooksPath .githooks`. Chạy `php tools/docs-sync.php` để sinh lại hướng dẫn và `php tools/docs-sync.php --check` để kiểm tra.

## Quy ước

- Commit & push thẳng `main` (như theanmarket).
- Comment / commit message bằng tiếng Việt, kiểu `feat(orders): …`, `fix(…)`.
- `custom-functions/firebase_credentials.json` không commit (.gitignore).
