# Checklist thử agent trên máy in thật (SPEC 12.4)

Làm theo thứ tự, đánh dấu ✅ / ❌ và ghi chú. Cần: máy Windows ở quầy, Epson L8050, giấy ảnh bóng A4, decal A4, thước thép 30 cm (vạch 0,5 mm), web đã cài trên AZDIGI (HTTPS). Dùng **đơn thử** (đặt bằng số điện thoại của anh), không dùng đơn khách thật.

## A. Cài đặt

- [ ] Cài driver Epson L8050 mới nhất (kèm EPSON Status Monitor).
- [ ] Máy in **Epson L8050 Series**: Printing preferences = A4, dọc, giấy ảnh, **không** Borderless, không Fit to page.
- [ ] Máy in thứ hai **Epson L8050 Khong le** (cùng cổng USB): giống trên nhưng **bật Borderless**.
- [ ] In thử trang từ Windows ở cả hai máy in.
- [ ] Web › Quản lý › Thiết bị in › tạo thiết bị → thấy mã + mã QR; đợi quá 10 phút thì mã bị từ chối ("Mã sai, đã dùng hoặc đã hết hạn").
- [ ] Chạy `AnhTrongNgayAgent.exe` → Ghép nối (thử cả kiểu dán chuỗi `ATN-PAIR|…`) → web hiện "Đang kết nối", nhật ký "Ghép nối thành công".
- [ ] `AnhTrongNgayAgent.exe --self-test` trong cửa sổ dòng lệnh: "Tự kiểm tra: ĐẠT".
- [ ] Cài đặt agent: chọn 2 máy in, tick tự chạy cùng Windows → khởi động lại máy, agent tự mở ở khay hệ thống.

## B. Canh chỉnh (máy in thường)

- [ ] Agent › **In trang canh chỉnh** (giấy A4 thường hoặc giấy ảnh).
- [ ] Đo A, B (thước ngang / dọc 100 mm), C, D (mép giấy tới tâm chữ thập trên-trái). Ghi: A = ____ B = ____ C = ____ D = ____
- [ ] Nhập ở Quản lý › Máy in › Canh chỉnh → trang hiện mô tả "in to hơn / nhỏ hơn … lệch …".
- [ ] Đợi tối đa 10 phút (hoặc mở lại agent): nút **Tự động** trên agent bật được.
- [ ] Kiểm lại: in một đơn thử 10×15 (mục C) và đo — sai lệch ≤ 0,5 mm.

## C. In thử từng loại sản phẩm (đo bằng thước, sai lệch cho phép ≤ 0,5 mm)

Đặt từng đơn thử, đánh dấu đã nhận tiền (hoặc tiền mặt), để chế độ **Hỏi trước**, chọn tờ và bấm In.

| Loại | Kích thước cần đo | Đo được | Đạt |
| --- | --- | --- | --- |
| Ảnh 10×15 (in tràn) | 100 × 150 mm giữa hai vạch cắt | | |
| Ảnh 6×9 (giữ trọn, có viền) | 60 × 90 mm | | |
| Ảnh 13×18 | 130 × 180 mm | | |
| Ảnh A4 nguyên tờ (**máy in không lề**) | 210 × 297 mm, không viền trắng | | |
| Ảnh thẻ 3×4 (một bộ) | 30 × 40 mm, đầu đúng tỉ lệ mẫu | | |
| Polaroid vuông | thẻ 88 × 107 mm, vùng ảnh 79 × 79 mm | | |
| Collage 4 ô 10×15 | 100 × 150 mm, khe giữa các ô đều | | |
| Sticker tròn 5 cm (**decal**) | đường cắt xám đường kính 50 mm | | |

- [ ] Cắt theo vạch cắt bằng bàn cắt: không lộ viền trắng ở tấm in tràn (phần tràn 1 mm).
- [ ] Dải nhãn mép dưới đọc được: mã đơn, tờ x/y, chất liệu.
- [ ] Màu ảnh mẫu `tests/fixtures/color/p3.jpg` (đặt như đơn thường) gần đúng với màn hình.

## D. Hành vi agent

- [ ] **Chất liệu**: đặt đơn sticker khi agent đang chọn *Giấy ảnh bóng* → agent không in tờ decal, hiện "Có N tờ Decal chờ — đổi giấy…", Telegram nhận tin. Chọn *Decal A4*, bấm Tiếp tục → in được.
- [ ] **Tự động**: bật Tự động trong giờ mở cửa → đơn thử mới đã trả tiền tự in trong ~10–20 giây; đơn chuyển "Đang in" rồi "Đã in" trên web.
- [ ] **Ngoài giờ**: đặt giờ đóng cửa sớm hơn hiện tại (Cài đặt › Giờ) → Tự động không in; Hỏi trước vẫn in được. Đặt lại giờ.
- [ ] **Hết giấy**: rút hết giấy, in một tờ → Windows báo hết giấy; sau ~45 giây tờ thành "Lỗi" trên web, Telegram báo. Nạp giấy (lệnh trong hàng đợi Windows có thể in tiếp — kiểm tra rồi đánh dấu đúng trạng thái trên web).
- [ ] **Máy in tắt**: tắt nguồn máy in, in một tờ → tờ được trả lại hàng đợi (hoặc báo lỗi sau thời gian chờ nếu driver không báo offline). Ghi lại hành vi thực tế: ______
- [ ] **Mất điện giữa chừng**: bấm In rồi tắt hẳn agent (Task Manager) ngay → sau 10 phút tờ hiện "Có thể đã in một phần — kiểm tra trước khi in lại" trên web và agent, Telegram báo; chế độ Tự động **không** tự in lại; Hỏi trước hỏi xác nhận trước khi in.
- [ ] **Mất mạng**: rút mạng 15 phút trong giờ mở cửa → Telegram báo "mất kết nối"; cắm lại → "đã kết nối lại".
- [ ] **Thu hồi**: Quản lý › Thiết bị in › Thu hồi → agent hiện "Server từ chối agent…" ngay lần hỏi kế tiếp.
- [ ] **Sao lưu**: hôm sau (sau 03:00) thư mục sao lưu có tệp `db-YYYYMMDD-020000.sql.gz` mới; không quá 30 tệp.
- [ ] **Cập nhật**: công bố một bản mới hơn (số phiên bản lớn hơn) → agent hiện "Có bản agent mới" → Cập nhật → agent tự mở lại với số phiên bản mới.

## E. Ghi chú / lỗi phát hiện

(ghi ở đây, gửi lại để sửa)
