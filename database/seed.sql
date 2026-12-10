-- Giá trị mặc định. Anh sửa lại trong trang admin › Bảng giá & phí ship.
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
 ('daily_cap', '300'),
 ('accepting', '1'),
 ('laminate_price', '2000'),
 ('free_ship_from', '0'),
 ('hold_minutes', '15'),
 ('max_photos', '100'),
 ('bank_bin', ''),
 ('bank_name', ''),
 ('bank_account', ''),
 ('bank_holder', ''),
 ('webhook_key', ''),
 ('telegram_token', ''),
 ('telegram_chat_id', '');

INSERT INTO counters (k, v) VALUES ('order_no', 0);
