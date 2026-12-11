-- 0004 · Bảng mới cho danh mục sản phẩm, mã giảm giá, đơn nhiều dòng, lịch ngày nghỉ, hoàn tiền (SPEC mục 1, 2, 3.6).
-- Bảng "sizes" của v1 được giữ làm bảng KHỔ (variant) và thêm cột ở 0005 (xem DECISIONS D-010).
SET NAMES utf8mb4;

-- Loại sản phẩm: print, id_photo, polaroid, collage, sticker. names = JSON {"en": "...", ...}; tiếng Việt nằm ở name.
CREATE TABLE IF NOT EXISTS product_types (
  code VARCHAR(20) PRIMARY KEY,
  name VARCHAR(60) NOT NULL,
  names TEXT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chất liệu in (tờ A4).
CREATE TABLE IF NOT EXISTS media (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  sheet_w_mm SMALLINT UNSIGNED NOT NULL DEFAULT 210,
  sheet_h_mm SMALLINT UNSIGNED NOT NULL DEFAULT 297,
  cost_per_sheet INT UNSIGNED NOT NULL DEFAULT 0,
  stock INT NOT NULL DEFAULT 0,
  warn_at INT UNSIGNED NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Giá theo bậc của từng khổ: từ min_qty tấm (cộng mọi dòng cùng khổ trong đơn) thì đơn giá = price.
CREATE TABLE IF NOT EXISTS price_tiers (
  size_id INT UNSIGNED NOT NULL,
  min_qty SMALLINT UNSIGNED NOT NULL,
  price INT UNSIGNED NOT NULL,
  PRIMARY KEY (size_id, min_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tuỳ chọn thêm (vd ép plastic). product_types / size_ids: danh sách cách nhau bằng dấu phẩy, rỗng = mọi loại / mọi khổ.
CREATE TABLE IF NOT EXISTS addons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(80) NOT NULL,
  names TEXT NULL,
  price INT UNSIGNED NOT NULL DEFAULT 0,
  product_types VARCHAR(120) NOT NULL DEFAULT '',
  size_ids VARCHAR(300) NOT NULL DEFAULT '',
  consumable VARCHAR(40) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mã giảm giá. kind: percent | amount | free_ship. Số 0 ở max_discount / max_uses / max_per_phone = không giới hạn.
CREATE TABLE IF NOT EXISTS coupons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  kind VARCHAR(10) NOT NULL,
  value INT UNSIGNED NOT NULL DEFAULT 0,
  max_discount INT UNSIGNED NOT NULL DEFAULT 0,
  min_subtotal INT UNSIGNED NOT NULL DEFAULT 0,
  product_types VARCHAR(120) NOT NULL DEFAULT '',
  size_ids VARCHAR(300) NOT NULL DEFAULT '',
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  max_uses INT UNSIGNED NOT NULL DEFAULT 0,
  max_per_phone INT UNSIGNED NOT NULL DEFAULT 0,
  first_order_only TINYINT(1) NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  note VARCHAR(200) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lượt dùng mã: held (đơn đang giữ chỗ) | used (đơn đã trả tiền) | released (đơn hết hạn / huỷ — trả lượt).
CREATE TABLE IF NOT EXISTS coupon_uses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  coupon_id INT UNSIGNED NOT NULL,
  order_id INT UNSIGNED NOT NULL,
  phone VARCHAR(32) NOT NULL,
  discount INT UNSIGNED NOT NULL DEFAULT 0,
  status VARCHAR(10) NOT NULL DEFAULT 'held',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_order (order_id),
  KEY idx_coupon (coupon_id, status),
  KEY idx_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dòng của đơn. Giữ ảnh chụp nhanh tên khổ, kích thước, giá tại lúc đặt để đổi bảng giá không làm sai đơn cũ.
-- addons = JSON [{"id":1,"code":"laminate","name":"Ép plastic","price":2000}]; params = tham số dựng riêng của từng loại.
CREATE TABLE IF NOT EXISTS order_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  photo_id INT UNSIGNED NULL,
  product_type VARCHAR(20) NOT NULL DEFAULT 'print',
  size_id INT UNSIGNED NULL,
  size_name VARCHAR(40) NOT NULL,
  w_mm SMALLINT UNSIGNED NOT NULL,
  h_mm SMALLINT UNSIGNED NOT NULL,
  media_id INT UNSIGNED NOT NULL DEFAULT 1,
  qty SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  unit_price INT UNSIGNED NOT NULL DEFAULT 0,
  addons_price INT UNSIGNED NOT NULL DEFAULT 0,
  line_total INT UNSIGNED NOT NULL DEFAULT 0,
  addons TEXT NULL,
  fit_mode VARCHAR(4) NOT NULL DEFAULT 'fill',
  crop_x DECIMAL(7,4) NOT NULL DEFAULT 0,
  crop_y DECIMAL(7,4) NOT NULL DEFAULT 0,
  crop_w DECIMAL(7,4) NOT NULL DEFAULT 100,
  crop_h DECIMAL(7,4) NOT NULL DEFAULT 100,
  params TEXT NULL,
  low_res TINYINT(1) NOT NULL DEFAULT 0,
  sort SMALLINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_order (order_id),
  KEY idx_photo (photo_id),
  CONSTRAINT fk_item_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ngày nghỉ và giờ đặc biệt (Tết, lễ). closed = 1: nghỉ cả ngày. Giờ để trống = dùng giờ thường.
CREATE TABLE IF NOT EXISTS special_days (
  day DATE PRIMARY KEY,
  closed TINYINT(1) NOT NULL DEFAULT 0,
  open_time CHAR(5) NULL,
  close_time CHAR(5) NULL,
  cutoff_time CHAR(5) NULL,
  note VARCHAR(120) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Khoản hoàn tiền (chủ tiệm chuyển tay ngoài hệ thống, ở đây chỉ ghi nhận).
CREATE TABLE IF NOT EXISTS refunds (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  amount INT UNSIGNED NOT NULL,
  reason VARCHAR(300) NOT NULL,
  txn_ref VARCHAR(64) NULL,
  actor VARCHAR(60) NOT NULL,
  refunded_at DATE NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
