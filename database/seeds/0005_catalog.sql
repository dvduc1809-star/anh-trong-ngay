-- Dữ liệu mặc định cho danh mục (migration 0005 nạp; test nạp lại sau database/seed.sql).
-- Chỉ dùng INSERT IGNORE / UPDATE có điều kiện: chạy lại không đổi gì, không ghi đè giá anh đã sửa.
SET NAMES utf8mb4;

INSERT IGNORE INTO product_types (code, names, enabled, sort) VALUES
 ('print', '{"vi":"In ảnh","en":"Photo prints","zh":"照片冲印","ru":"Печать фото","ko":"사진 인화"}', 1, 1),
 ('id_photo', '{"vi":"Ảnh thẻ","en":"ID photos","zh":"证件照","ru":"Фото на документы","ko":"증명사진"}', 0, 2),
 ('polaroid', '{"vi":"Ảnh kiểu Polaroid","en":"Polaroid-style prints","zh":"拍立得风格照片","ru":"Фото в стиле полароид","ko":"폴라로이드 스타일 사진"}', 0, 3),
 ('collage', '{"vi":"Ghép nhiều ảnh","en":"Collage","zh":"多图拼贴","ru":"Коллаж","ko":"콜라주"}', 0, 4),
 ('sticker', '{"vi":"Sticker / decal ảnh","en":"Photo stickers","zh":"照片贴纸","ru":"Фотонаклейки","ko":"사진 스티커"}', 0, 5);

INSERT IGNORE INTO media (id, code, name, sheet_w_mm, sheet_h_mm, cost_per_sheet, stock, warn_at, enabled, sort) VALUES
 (1, 'glossy_a4', 'Giấy ảnh bóng A4', 210, 297, 3000, 0, 20, 1, 1),
 (2, 'decal_a4', 'Decal in phun A4', 210, 297, 6000, 0, 10, 1, 2);

-- Khổ in ảnh dùng giấy ảnh bóng nếu chưa chọn chất liệu
UPDATE sizes SET media_id = 1 WHERE media_id IS NULL AND product = 'print';

-- Ép plastic: giá lấy từ cài đặt v1 (laminate_price), áp dụng cho in ảnh và ảnh thẻ, trừ 1 túi ép mỗi tấm
INSERT IGNORE INTO addons (id, code, names, price, products, size_ids, consumable, enabled, sort)
 SELECT 1, 'laminate', '{"vi":"Ép plastic","en":"Lamination","zh":"过塑","ru":"Ламинирование","ko":"코팅"}',
        CAST(COALESCE((SELECT v FROM settings WHERE k = 'laminate_price'), '2000') AS UNSIGNED), 'print,id_photo', '', 'pouch', 1, 1;

-- Giá theo bậc cho 10×15: từ 20 tấm giảm 10%, từ 50 tấm giảm 20%, làm tròn tới 500đ
INSERT IGNORE INTO price_tiers (size_id, min_qty, unit_price)
 SELECT id, 20, CAST(ROUND(price * 0.9 / 500) * 500 AS UNSIGNED) FROM sizes WHERE w_mm = 100 AND h_mm = 150 AND product = 'print';
INSERT IGNORE INTO price_tiers (size_id, min_qty, unit_price)
 SELECT id, 50, CAST(ROUND(price * 0.8 / 500) * 500 AS UNSIGNED) FROM sizes WHERE w_mm = 100 AND h_mm = 150 AND product = 'print';

-- Công suất theo tờ A4 (v1 tính theo tấm: chia 3 vì 10×15 được 3 tấm mỗi tờ)
INSERT IGNORE INTO settings (k, v) SELECT 'daily_cap_sheets', CAST(CEIL(CAST(v AS UNSIGNED) / 3) AS CHAR) FROM settings WHERE k = 'daily_cap';
-- Giới hạn ảnh mỗi đơn mặc định nay là 200 (giữ nguyên nếu anh đã đổi khác 100)
UPDATE settings SET v = '200' WHERE k = 'max_photos' AND v = '100';
