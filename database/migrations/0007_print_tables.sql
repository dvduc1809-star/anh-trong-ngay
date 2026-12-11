-- 0007 · Ghép khổ và file in (SPEC 8): máy in (thông số + canh chỉnh), tờ in của từng đơn, hàng đợi việc nền.
SET NAMES utf8mb4;

-- Máy in. Mỗi máy một bộ thông số ghép khổ (SPEC 8.1) và hệ số canh chỉnh (SPEC 8.4).
-- Ghép khổ dùng máy mặc định (is_default = 1). cal_* = số đo thực tế chủ tiệm nhập từ trang canh chỉnh.
-- scale_*/offset_*: hệ số agent áp dụng khi in (vị trí in = vị trí trên file × scale + offset, tính từ góc trên trái tờ, mm).
CREATE TABLE IF NOT EXISTS printers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  margin_mm DECIMAL(4,1) NOT NULL DEFAULT 3.0,
  label_mm DECIMAL(4,1) NOT NULL DEFAULT 5.0,
  gap_mm DECIMAL(4,1) NOT NULL DEFAULT 2.0,
  bleed_mm DECIMAL(4,1) NOT NULL DEFAULT 1.0,
  borderless TINYINT(1) NOT NULL DEFAULT 1,
  cal_a_mm DECIMAL(6,2) NULL,
  cal_b_mm DECIMAL(6,2) NULL,
  cal_c_mm DECIMAL(6,2) NULL,
  cal_d_mm DECIMAL(6,2) NULL,
  scale_x DECIMAL(9,6) NOT NULL DEFAULT 1,
  scale_y DECIMAL(9,6) NOT NULL DEFAULT 1,
  offset_x_mm DECIMAL(7,3) NOT NULL DEFAULT 0,
  offset_y_mm DECIMAL(7,3) NOT NULL DEFAULT 0,
  calibrated_at DATETIME NULL,
  calibrated_by VARCHAR(60) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tờ in A4 của đơn. kind: 'order' (tờ gốc, seq = thứ tự) | 'reprint' (in lại, có lý do).
-- layout = JSON {"items":[{"item":12,"copy":1,"x":..,"y":..,"w":..,"h":..,"rot":false}]} — toạ độ mm tính từ góc trên trái TỜ.
-- spec = JSON thông số dùng lúc ghép (lề, dải nhãn, khe, tràn, không lề) để dựng lại đúng như lúc tạo.
-- status: queued (chờ in) | printing (đang in) | printed (đã in) | failed (lỗi).
CREATE TABLE IF NOT EXISTS print_sheets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  kind VARCHAR(10) NOT NULL DEFAULT 'order',
  seq SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  media_id INT UNSIGNED NOT NULL DEFAULT 1,
  full_page TINYINT(1) NOT NULL DEFAULT 0,
  pieces SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  layout MEDIUMTEXT NOT NULL,
  spec TEXT NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'queued',
  reprint_of INT UNSIGNED NULL,
  reason VARCHAR(300) NULL,
  error VARCHAR(300) NULL,
  printed_at DATETIME NULL,
  created_by VARCHAR(60) NOT NULL DEFAULT 'hệ thống',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_order (order_id, kind, seq),
  KEY idx_status (status, media_id),
  CONSTRAINT fk_sheet_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hàng đợi việc nền do cron xử lý (SPEC 8.4, 16). open = 1 khi việc còn chờ, NULL khi đã xong/lỗi hẳn:
-- khoá UNIQUE (type, ref_id, open) chặn xếp trùng một việc đang chờ mà vẫn giữ được lịch sử.
CREATE TABLE IF NOT EXISTS jobs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type VARCHAR(30) NOT NULL,
  ref_id INT UNSIGNED NOT NULL DEFAULT 0,
  open TINYINT(1) NULL DEFAULT 1,
  status VARCHAR(10) NOT NULL DEFAULT 'queued',
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  run_after DATETIME NOT NULL,
  lease_until DATETIME NULL,
  last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_open (type, ref_id, open),
  KEY idx_due (open, run_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
