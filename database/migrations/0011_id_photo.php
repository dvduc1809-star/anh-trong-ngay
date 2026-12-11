<?php
// 0011 · Giai đoạn 6 (SPEC 4): ảnh thẻ.
// - sizes.spec: thông số mẫu ảnh thẻ (JSON: tỉ lệ đầu, khoảng đỉnh đầu, màu nền, số tấm/bộ, lưu ý 5 ngôn ngữ, đã kiểm tra chưa).
//   Mẫu ảnh thẻ là một dòng của bảng sizes có product_type = 'id_photo' (giá = giá mỗi bộ), xem DECISIONS D-043.
// - order_photos.kind: 'photo' (ảnh in thường) | 'id_src' (ảnh gốc của ảnh thẻ) | 'id_out' (ảnh thẻ đã xử lý, 300 DPI);
//   src_id: ảnh gốc của một ảnh đã xử lý; meta: tham số xử lý (JSON).
// - order_items.pieces: số tấm in cho mỗi đơn vị số lượng (ảnh thẻ: số tấm mỗi bộ; ảnh thường: 1).
// - Mẫu ảnh thẻ mặc định, cài đặt id_keep_days (xoá ảnh thẻ sau khi đơn xong), bật loại "Ảnh thẻ".
declare(strict_types=1);

use App\Schema;
use App\Seed;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'sizes', 'spec', 'TEXT NULL AFTER media_id');
    Schema::addColumnIfMissing($pdo, 'order_photos', 'kind', "VARCHAR(8) NOT NULL DEFAULT 'photo' AFTER order_id");
    Schema::addColumnIfMissing($pdo, 'order_photos', 'src_id', 'INT UNSIGNED NULL AFTER kind');
    Schema::addColumnIfMissing($pdo, 'order_photos', 'meta', 'TEXT NULL AFTER faces');
    Schema::addColumnIfMissing($pdo, 'order_items', 'pieces', 'SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER qty');
    Schema::addIndexIfMissing($pdo, 'order_photos', 'idx_order_kind', 'order_id, kind');

    Seed::idPresets($pdo);
    $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('id_keep_days', '3')");
    // Bật loại "Ảnh thẻ" một lần khi cập nhật lên bản có luồng đặt ảnh thẻ (chủ tiệm tắt lại được trong Sản phẩm & giá)
    if ((int) $pdo->query("SELECT COUNT(*) FROM settings WHERE k = 'id_type_enabled_once'")->fetchColumn() === 0) {
        $pdo->exec("UPDATE product_types SET enabled = 1 WHERE code = 'id_photo'");
        $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('id_type_enabled_once', '1')");
    }
};
