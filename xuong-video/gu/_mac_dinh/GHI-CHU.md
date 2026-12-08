# Mặc định của máy cho gói gu

Mỗi file `<mảng>.json` ở đây (am, nhip, nhac, khung, nhan-mat, cong-thuc, chu, dao-dien, duyet) là giá trị máy dùng khi gói gu không ghi khoá đó.

Luật duy nhất: **chỉ được thêm, không được sửa hay xoá.**

- Thêm núm mới: giá trị mặc định phải đúng như hành vi trước khi có núm. Gói cũ không biết núm mới vẫn ra video y như trước.
- Muốn đổi gu thì sửa trong gói (`khoi-dau/` hoặc gói riêng), không sửa ở đây.
- Test `tests/test_gu.py` so toàn bộ giá trị ở đây với bản ghim `tests/gu_mac_dinh_ghim.json`. Sửa giá trị cũ thì test đỏ. Thêm khoá mới thì phải ghim thêm khoá đó.
- Dict có `"_mo": true` là bảng mở: gói được thêm mục mới, ví dụ thêm một bố cục. Ở dict thường, khoá gói ghi mà máy không có sẽ bị bỏ qua kèm cảnh báo.
- Khoá bắt đầu bằng `_` (ví dụ `_ghi_chu`) chỉ để ghi chú, máy bỏ qua.
