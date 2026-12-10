-- Dữ liệu mẫu theo đúng cấu trúc v1 (dùng để kiểm migration giữ nguyên dữ liệu khi nâng cấp từ v1).
-- Có đơn đã xong, đơn chờ tiền, đơn đã trả tiền nhiều ảnh, giao dịch khớp và chưa khớp, giá đã bị chủ tiệm sửa.
INSERT INTO sizes (id, name, w_mm, h_mm, price, enabled, sort) VALUES
 (1, '6×9', 60, 90, 3000, 1, 1),
 (2, '9×12', 90, 120, 4000, 0, 2),
 (3, '10×15', 100, 150, 5500, 1, 3),
 (4, '13×18', 130, 180, 10000, 1, 4),
 (5, '15×21', 150, 210, 15000, 1, 5),
 (6, 'A4', 210, 297, 35000, 1, 6),
 (7, 'Vuông 10×10', 100, 100, 6000, 1, 7);

INSERT INTO zones (id, name, fee, enabled, sort) VALUES
 (1, 'Trung tâm thành phố', 15000, 1, 1),
 (2, 'Bắc sông Cái', 25000, 1, 2);

INSERT INTO settings (k, v) VALUES
 ('shop_name', 'Ảnh Trong Ngày'), ('shop_address', '12 Trần Phú, Nha Trang'), ('open_time', '08:00'), ('close_time', '21:00'),
 ('cutoff_time', '17:00'), ('lead_minutes', '60'), ('days_ahead', '2'), ('daily_cap', '300'), ('accepting', '1'),
 ('laminate_price', '2000'), ('free_ship_from', '200000'), ('hold_minutes', '15'), ('max_photos', '100'),
 ('bank_bin', '970436'), ('bank_name', 'Vietcombank'), ('bank_account', '1234567890'), ('bank_holder', 'DAO VAN DUC'),
 ('webhook_key', 'k-v1-sample'), ('telegram_token', ''), ('telegram_chat_id', '');

INSERT INTO counters (k, v) VALUES ('order_no', 3);

INSERT INTO admins (id, username, password_hash, failed_logins, locked_until, last_login) VALUES
 (1, 'chutiem', '$2y$10$abcdefghijklmnopqrstuuJ3Nn1pZ0q0bW3tq3yGQe1lTt3ZbG7xS', 0, NULL, '2026-12-01 09:00:00');

INSERT INTO orders (id, code, track_token, draft_token, status, lang, name, phone, note, method, zone_id, zone_name, address, slot_at,
  size_id, size_name, size_w_mm, size_h_mm, fit_mode, laminate, unit_price, laminate_price, qty_total, subtotal, ship_fee, total,
  paid_amount, review_note, expires_at, paid_at, submitted_at, created_at, updated_at) VALUES
 (1, 'IA0001', '11111111111111111111111111111111', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'done', 'vi', 'Nguyễn Văn A', '0905123456', NULL, 'pickup', NULL, NULL, NULL, '2026-12-01 15:00:00',
  3, '10×15', 100, 150, 'fill', 0, 5500, 0, 4, 22000, 0, 22000, 22000, NULL, '2026-12-01 10:15:00', '2026-12-01 10:05:00', '2026-12-01 10:00:00', '2026-12-01 09:55:00', '2026-12-01 16:00:00'),
 (2, 'IA0002', '22222222222222222222222222222222', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'pending', 'en', 'John Smith', '+447700900123', 'Please matte', 'ship', 1, 'Trung tâm thành phố', '1 Biệt thự, Lộc Thọ', '2026-12-10 18:00:00',
  4, '13×18', 130, 180, 'fit', 1, 12000, 2000, 2, 24000, 15000, 39000, 0, NULL, '2026-12-10 10:15:00', NULL, '2026-12-10 10:00:00', '2026-12-10 09:58:00', '2026-12-10 10:00:00'),
 (3, 'IA0003', '33333333333333333333333333333333', 'cccccccccccccccccccccccccccccccc', 'paid', 'vi', 'Trần Thị B', '0912000111', 'Ảnh cưới', 'pickup', NULL, NULL, NULL, '2026-12-10 17:00:00',
  3, '10×15', 100, 150, 'fill', 0, 5500, 0, 5, 27500, 0, 27500, 27500, NULL, '2026-12-10 09:15:00', '2026-12-10 09:05:00', '2026-12-10 09:00:00', '2026-12-10 08:50:00', '2026-12-10 09:05:00');

INSERT INTO order_photos (id, order_id, file, orig_name, w_px, h_px, qty, crop_x, crop_y, crop_w, crop_h, landscape, low_res, sort, created_at) VALUES
 (1, 1, '', 'IMG_0001.jpg', 3600, 2400, 4, 0, 0, 100, 100, 1, 0, 0, '2026-12-01 09:56:00'),
 (2, 2, '0123456789abcdef0123456789abcdef.jpg', 'beach.jpg', 2400, 3600, 2, 0, 0, 100, 100, 0, 0, 0, '2026-12-10 09:59:00'),
 (3, 3, 'fedcba9876543210fedcba9876543210.jpg', 'wedding-1.jpg', 3600, 2400, 3, 0, 0, 100, 100, 1, 0, 0, '2026-12-10 08:51:00'),
 (4, 3, 'abcdefabcdefabcdefabcdefabcdefab.jpg', 'wedding-2.jpg', 1200, 800, 2, 5.0000, 0, 90.0000, 100, 1, 1, 1, '2026-12-10 08:52:00');

INSERT INTO payments (id, provider, provider_txn_id, order_id, amount, content, matched, received_at) VALUES
 (1, 'sepay', '900001', 1, 22000, 'IA0001 chuyen tien', 1, '2026-12-01 10:05:00'),
 (2, 'sepay', '900002', 3, 27500, 'IA-0003', 1, '2026-12-10 09:05:00'),
 (3, 'sepay', '900003', NULL, 50000, 'chuyen khoan', 0, '2026-12-10 09:30:00');

INSERT INTO order_events (id, order_id, from_status, to_status, actor, note, created_at) VALUES
 (1, 1, 'draft', 'pending', 'khách', NULL, '2026-12-01 10:00:00'),
 (2, 1, 'pending', 'paid', 'ngân hàng', NULL, '2026-12-01 10:05:00'),
 (3, 1, 'paid', 'printing', 'chutiem', NULL, '2026-12-01 14:00:00'),
 (4, 1, 'printing', 'ready', 'chutiem', NULL, '2026-12-01 14:30:00'),
 (5, 1, 'ready', 'done', 'chutiem', NULL, '2026-12-01 16:00:00'),
 (6, 2, 'draft', 'pending', 'khách', NULL, '2026-12-10 10:00:00'),
 (7, 3, 'draft', 'pending', 'khách', NULL, '2026-12-10 09:00:00'),
 (8, 3, 'pending', 'paid', 'ngân hàng', NULL, '2026-12-10 09:05:00');

INSERT INTO rate_limits (k, window_start, hits) VALUES ('lookup:1.2.3.4', 1765300000, 2);
