-- Dữ liệu mặc định cho danh mục sản phẩm (nạp bởi migration 0006, và lại mỗi lần test xoá CSDL).
-- Chỉ thêm khi chưa có (INSERT IGNORE), không ghi đè thứ chủ tiệm đã sửa.
INSERT IGNORE INTO product_types (code, enabled, sort) VALUES
 ('print', 1, 1), ('id_photo', 0, 2), ('polaroid', 0, 3), ('collage', 0, 4), ('sticker', 0, 5);

INSERT IGNORE INTO media (id, code, name, sheet_w_mm, sheet_h_mm, cost_per_sheet, stock, warn_at, enabled, sort) VALUES
 (1, 'glossy', 'Giấy ảnh bóng A4', 210, 297, 3000, 0, 20, 1, 1),
 (2, 'decal', 'Decal in phun A4', 210, 297, 5000, 0, 10, 1, 2);

UPDATE sizes SET media_id = 1 WHERE media_id IS NULL AND product_type = 'print';

UPDATE sizes SET names = JSON_OBJECT('vi', name, 'en', name, 'zh', name, 'ru', name, 'ko', name) WHERE names IS NULL;

INSERT IGNORE INTO addons (code, names, price, types, size_ids, consumable, enabled, sort) VALUES
 ('laminate', '{"vi":"Ép plastic","en":"Lamination","zh":"过塑","ru":"Ламинирование","ko":"코팅"}',
  COALESCE((SELECT CAST(v AS UNSIGNED) FROM settings WHERE k = 'laminate_price'), 2000), 'print,id_photo', '', 'pouch', 1, 1);

INSERT IGNORE INTO price_tiers (size_id, min_qty, price)
 SELECT id, 20, FLOOR(price * 0.9 / 500) * 500 FROM sizes WHERE name = '10×15' AND product_type = 'print';
INSERT IGNORE INTO price_tiers (size_id, min_qty, price)
 SELECT id, 50, FLOOR(price * 0.8 / 500) * 500 FROM sizes WHERE name = '10×15' AND product_type = 'print';

INSERT IGNORE INTO settings (k, v) VALUES
 ('daily_cap_sheets', '100'), ('lead_per_sheet', '1'), ('closed_weekdays', ''),
 ('default_size_id', COALESCE((SELECT CAST(id AS CHAR) FROM sizes WHERE name = '10×15' ORDER BY id LIMIT 1), '')),
 ('coupons_enabled', '1');

UPDATE settings SET v = '200' WHERE k = 'max_photos' AND v = '100';
