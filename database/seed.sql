-- Giá trị mặc định (khổ in, khu vực giao, cài đặt). Anh sửa lại trong trang admin.
-- Chỉ dùng các cột có từ v1 (migration 0002 nạp file này ngay sau 0001). Dữ liệu mặc định mới hơn nằm ở src/Seed.php.
INSERT INTO sizes (name, w_mm, h_mm, price, enabled, sort) VALUES
 ('6×9',   60,  90,  3000, 1, 1),
 ('9×12',  90, 120,  4000, 1, 2),
 ('10×15', 100, 150, 5000, 1, 3),
 ('13×18', 130, 180, 10000, 1, 4),
 ('15×21', 150, 210, 15000, 1, 5),
 ('A4',    210, 297, 35000, 1, 6);

INSERT INTO zones (name, fee, enabled, sort) VALUES
 ('Trung tâm thành phố', 15000, 1, 1),
 ('Bắc sông Cái, phía Nam thành phố', 25000, 1, 2),
 ('Diên Khánh, Cam Lâm', 40000, 1, 3);

INSERT INTO settings (k, v) VALUES
 ('shop_name', 'Ảnh Trong Ngày'),
 ('shop_address', '[Địa chỉ tiệm], Nha Trang'),
 ('shop_phone', ''),
 ('shop_zalo', ''),
 ('map_url', ''),
 ('open_time', '08:00'),
 ('close_time', '21:00'),
 ('cutoff_time', '17:00'),
 ('lead_minutes', '60'),
 ('days_ahead', '2'),
 ('accepting', '1'),
 ('free_ship_from', '0'),
 ('hold_minutes', '15'),
 ('max_photos', '200'),
 ('bank_bin', ''),
 ('bank_name', ''),
 ('bank_account', ''),
 ('bank_holder', ''),
 ('webhook_key', ''),
 ('telegram_token', ''),
 ('telegram_chat_id', '');

INSERT INTO counters (k, v) VALUES ('order_no', 0);
