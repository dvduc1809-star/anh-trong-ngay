-- 0004 · Danh mục sản phẩm (loại, chất liệu, giá theo bậc, tuỳ chọn thêm), mã giảm giá, đơn nhiều dòng, ngày đặc biệt.
-- Xem SPEC mục 1, 2, 3.6 và docs/DECISIONS.md D-010…D-016.
SET NAMES utf8mb4;

-- Loại sản phẩm: print, id_photo, polaroid, collage, sticker. names là JSON {"vi":…,"en":…,"zh":…,"ru":…,"ko":…}
CREATE TABLE IF NOT EXISTS product_types (
  code VARCHAR(20) PRIMARY KEY,
  names TEXT NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chất liệu in (tờ A4): giấy ảnh bóng, giấy lụa, decal…
CREATE TABLE IF NOT EXISTS media (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(80) NOT NULL,
  sheet_w_mm SMALLINT UNSIGNED NOT NULL DEFAULT 210,
  sheet_h_mm SMALLINT UNSIGNED NOT NULL DEFAULT 297,
  cost_per_sheet INT UNSIGNED NOT NULL DEFAULT 0,
  stock INT NOT NULL DEFAULT 0,
  warn_at INT UNSIGNED NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Giá theo bậc cho từng khổ: từ min_qty tấm (cùng khổ trong đơn) trở lên thì đơn giá là unit_price
CREATE TABLE IF NOT EXISTS price_tiers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  size_id INT UNSIGNED NOT NULL,
  min_qty SMALLINT UNSIGNED NOT NULL,
  unit_price INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_tier (size_id, min_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tuỳ chọn thêm (vd ép plastic). products / size_ids: danh sách cách nhau bởi dấu phẩy, trống = mọi loại / mọi khổ
CREATE TABLE IF NOT EXISTS addons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  names TEXT NOT NULL,
  price INT UNSIGNED NOT NULL DEFAULT 0,
  products VARCHAR(120) NOT NULL DEFAULT '',
  size_ids VARCHAR(255) NOT NULL DEFAULT '',
  consumable VARCHAR(30) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  sort SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mã giảm giá. kind: percent | amount | freeship. Lượt dùng được đếm từ bảng orders (xem App\Coupons)
CREATE TABLE IF NOT EXISTS coupons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  kind VARCHAR(10) NOT NULL,
  value INT UNSIGNED NOT NULL DEFAULT 0,
  max_discount INT UNSIGNED NOT NULL DEFAULT 0,
  min_subtotal INT UNSIGNED NOT NULL DEFAULT 0,
  products VARCHAR(120) NOT NULL DEFAULT '',
  size_ids VARCHAR(255) NOT NULL DEFAULT '',
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  max_uses INT UNSIGNED NOT NULL DEFAULT 0,
  per_phone INT UNSIGNED NOT NULL DEFAULT 0,
  first_order_only TINYINT(1) NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  note VARCHAR(200) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Các dòng của đơn. Tên khổ, kích thước, giá được chép lại lúc chốt đơn để đổi bảng giá sau này không ảnh hưởng đơn cũ.
CREATE TABLE IF NOT EXISTS order_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  product VARCHAR(20) NOT NULL DEFAULT 'print',
  size_id INT UNSIGNED NULL,
  size_name VARCHAR(60) NOT NULL,
  w_mm SMALLINT UNSIGNED NOT NULL,
  h_mm SMALLINT UNSIGNED NOT NULL,
  media_id INT UNSIGNED NULL,
  media_name VARCHAR(80) NULL,
  photo_id INT UNSIGNED NULL,
  qty SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  fit_mode VARCHAR(4) NOT NULL DEFAULT 'fill',
  crop_x DECIMAL(7,4) NOT NULL DEFAULT 0,
  crop_y DECIMAL(7,4) NOT NULL DEFAULT 0,
  crop_w DECIMAL(7,4) NOT NULL DEFAULT 100,
  crop_h DECIMAL(7,4) NOT NULL DEFAULT 100,
  low_res TINYINT(1) NOT NULL DEFAULT 0,
  addons TEXT NULL,
  params TEXT NULL,
  unit_price INT UNSIGNED NOT NULL DEFAULT 0,
  addon_unit INT UNSIGNED NOT NULL DEFAULT 0,
  line_total INT UNSIGNED NOT NULL DEFAULT 0,
  sort SMALLINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_order (order_id),
  KEY idx_photo (photo_id),
  CONSTRAINT fk_item_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ngày nghỉ và giờ đặc biệt (Tết, lễ). Giờ để trống thì dùng giờ thường.
CREATE TABLE IF NOT EXISTS special_days (
  day DATE PRIMARY KEY,
  closed TINYINT(1) NOT NULL DEFAULT 0,
  open_time CHAR(5) NULL,
  close_time CHAR(5) NULL,
  cutoff_time CHAR(5) NULL,
  note VARCHAR(200) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
