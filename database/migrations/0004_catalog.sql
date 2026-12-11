-- 0004 · Danh mục sản phẩm (SPEC 1), đơn nhiều dòng (SPEC 2), mã giảm giá, ngày nghỉ / giờ đặc biệt (SPEC 3.6).
SET NAMES utf8mb4;

-- Loại sản phẩm: print, id_photo, polaroid, collage, sticker. Tên hiển thị nằm trong từ điển (ptype.<mã>).
CREATE TABLE IF NOT EXISTS product_types (
  code VARCHAR(16) PRIMARY KEY,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chất liệu in (tờ A4): giấy ảnh bóng, decal…
CREATE TABLE IF NOT EXISTS media (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  name VARCHAR(80) NOT NULL,
  sheet_w_mm SMALLINT UNSIGNED NOT NULL DEFAULT 210,
  sheet_h_mm SMALLINT UNSIGNED NOT NULL DEFAULT 297,
  cost_per_sheet INT UNSIGNED NOT NULL DEFAULT 0,
  stock INT NOT NULL DEFAULT 0,
  warn_at INT UNSIGNED NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tuỳ chọn thêm (vd ép plastic). names: JSON theo ngôn ngữ. types / size_ids: danh sách cách nhau dấu phẩy, rỗng = tất cả.
CREATE TABLE IF NOT EXISTS addons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  names TEXT NOT NULL,
  price INT UNSIGNED NOT NULL DEFAULT 0,
  types VARCHAR(100) NOT NULL DEFAULT '',
  size_ids VARCHAR(200) NOT NULL DEFAULT '',
  consumable VARCHAR(40) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Giá theo bậc: từ min_qty tấm cùng khổ trong đơn thì đơn giá là price.
CREATE TABLE IF NOT EXISTS price_tiers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  size_id INT UNSIGNED NOT NULL,
  min_qty SMALLINT UNSIGNED NOT NULL,
  price INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_size_min (size_id, min_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mã giảm giá. kind: percent | amount | free_ship. Số 0 ở max_* nghĩa là không giới hạn.
CREATE TABLE IF NOT EXISTS coupons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(32) NOT NULL UNIQUE,
  kind VARCHAR(12) NOT NULL,
  value INT UNSIGNED NOT NULL DEFAULT 0,
  max_discount INT UNSIGNED NOT NULL DEFAULT 0,
  min_subtotal INT UNSIGNED NOT NULL DEFAULT 0,
  types VARCHAR(100) NOT NULL DEFAULT '',
  size_ids VARCHAR(200) NOT NULL DEFAULT '',
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  max_uses INT UNSIGNED NOT NULL DEFAULT 0,
  max_per_phone INT UNSIGNED NOT NULL DEFAULT 0,
  first_order_only TINYINT(1) NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  note VARCHAR(200) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dòng của đơn. Giá, tên khổ, kích thước được chép vào dòng lúc chốt đơn (đổi bảng giá sau đó không ảnh hưởng).
CREATE TABLE IF NOT EXISTS order_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  photo_id INT UNSIGNED NULL,
  product_type VARCHAR(16) NOT NULL DEFAULT 'print',
  size_id INT UNSIGNED NULL,
  size_name VARCHAR(40) NOT NULL,
  w_mm SMALLINT UNSIGNED NOT NULL,
  h_mm SMALLINT UNSIGNED NOT NULL,
  media_id INT UNSIGNED NULL,
  qty SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  unit_price INT UNSIGNED NOT NULL DEFAULT 0,
  addon_price INT UNSIGNED NOT NULL DEFAULT 0,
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

-- Khoản cần thu thêm (charge) hoặc cần hoàn (refund) khi sửa đơn / hoàn tiền. Hoàn tiền chủ tiệm chuyển tay.
CREATE TABLE IF NOT EXISTS order_adjustments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  kind VARCHAR(8) NOT NULL,
  amount INT UNSIGNED NOT NULL,
  reason VARCHAR(300) NOT NULL,
  status VARCHAR(8) NOT NULL DEFAULT 'open',
  ref VARCHAR(64) NULL,
  actor VARCHAR(60) NOT NULL,
  created_at DATETIME NOT NULL,
  done_at DATETIME NULL,
  KEY idx_order (order_id),
  CONSTRAINT fk_adj_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ngày nghỉ và giờ đặc biệt theo ngày (Tết, lễ). Giờ để trống = dùng giờ thường.
CREATE TABLE IF NOT EXISTS special_days (
  day DATE PRIMARY KEY,
  closed TINYINT(1) NOT NULL DEFAULT 0,
  open_time CHAR(5) NULL,
  close_time CHAR(5) NULL,
  cutoff_time CHAR(5) NULL,
  note VARCHAR(200) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
