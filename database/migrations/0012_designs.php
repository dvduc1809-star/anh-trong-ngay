<?php
// 0012 · Giai đoạn 7 (SPEC 5, 6, 7): ảnh kiểu Polaroid, collage, sticker.
// - Bảng layouts: bố cục collage (ô theo % khổ, JSON [[x,y,w,h],…]), tên 5 ngôn ngữ, bật/tắt, thứ tự.
// - Kiểu polaroid = dòng sizes có product_type 'polaroid' + sizes.spec (viền, màu, phông, cỡ chữ, số ký tự) — như mẫu ảnh thẻ.
//   Khổ collage = dòng sizes 'collage'; cỡ sticker = dòng sizes 'sticker' (chất liệu Decal A4). Xem DECISIONS D-052…
// - Ảnh dùng trong polaroid / collage / sticker: order_photos.kind = 'part' (không cần đổi cột, VARCHAR(8)).
// - Dữ liệu mặc định (Seed::designs, chỉ nạp một lần) và bật ba loại sản phẩm một lần.
declare(strict_types=1);

use App\Seed;

return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS layouts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(60) NOT NULL,
        names TEXT NULL,
        cells TEXT NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        sort SMALLINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Seed::designs($pdo);
    if ((int) $pdo->query("SELECT COUNT(*) FROM settings WHERE k = 'design_types_enabled_once'")->fetchColumn() === 0) {
        $pdo->exec("UPDATE product_types SET enabled = 1 WHERE code IN ('polaroid', 'collage', 'sticker')");
        $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('design_types_enabled_once', '1')");
    }
};
