<?php
// 0005 · Thêm cột cho khổ (loại sản phẩm, tên 5 ngôn ngữ, chất liệu) và đơn (mã giảm giá, số tờ dự kiến),
// nạp danh mục mặc định, rồi chuyển đơn v1 (một khổ cho cả đơn, số tấm ghi ở từng ảnh) sang các dòng order_items.
// Chạy lại được: đơn đã có dòng thì bỏ qua. Chia lô 200 đơn để không vượt giới hạn bộ nhớ của shared hosting.
declare(strict_types=1);

use App\Imposition;
use App\Migrator;
use App\Schema;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'sizes', 'product', "VARCHAR(20) NOT NULL DEFAULT 'print' AFTER id");
    Schema::addColumnIfMissing($pdo, 'sizes', 'names', 'TEXT NULL AFTER name');
    Schema::addColumnIfMissing($pdo, 'sizes', 'media_id', 'INT UNSIGNED NULL AFTER h_mm');
    Schema::addColumnIfMissing($pdo, 'orders', 'coupon_id', 'INT UNSIGNED NULL AFTER subtotal');
    Schema::addColumnIfMissing($pdo, 'orders', 'coupon_code', 'VARCHAR(30) NULL AFTER coupon_id');
    Schema::addColumnIfMissing($pdo, 'orders', 'discount', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER coupon_code');
    Schema::addColumnIfMissing($pdo, 'orders', 'sheets_est', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER qty_total');
    Schema::addIndexIfMissing($pdo, 'orders', 'idx_coupon', 'coupon_id');
    Schema::addColumnIfMissing($pdo, 'order_photos', 'taken_at', 'DATETIME NULL AFTER h_px');

    foreach (Migrator::splitSql((string) file_get_contents(dirname(__DIR__) . '/seeds/0005_catalog.sql')) as $stmt) {
        $pdo->exec($stmt);
    }

    // Đơn v1: còn các cột size_* trên bảng orders (migration 0006 mới bỏ đi)
    if (!Schema::hasColumn($pdo, 'orders', 'size_id')) {
        return;
    }
    $media = $pdo->query("SELECT id, name FROM media WHERE code = 'glossy_a4'")->fetch() ?: ['id' => null, 'name' => null];
    $lam = $pdo->query("SELECT id, code, names FROM addons WHERE code = 'laminate'")->fetch() ?: null;
    $insert = $pdo->prepare(
        'INSERT INTO order_items (order_id, product, size_id, size_name, w_mm, h_mm, media_id, media_name, photo_id, qty, fit_mode,
           crop_x, crop_y, crop_w, crop_h, low_res, addons, unit_price, addon_unit, line_total, sort, created_at)
         VALUES (?, \'print\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $lastId = 0;
    while (true) {
        $st = $pdo->prepare(
            'SELECT o.* FROM orders o WHERE o.id > ? AND o.size_id IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM order_items i WHERE i.order_id = o.id) ORDER BY o.id LIMIT 200'
        );
        $st->execute([$lastId]);
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$orders) {
            break;
        }
        foreach ($orders as $o) {
            $lastId = (int) $o['id'];
            $photos = $pdo->prepare('SELECT * FROM order_photos WHERE order_id = ? AND qty > 0 ORDER BY sort, id');
            $photos->execute([$o['id']]);
            $lamPrice = (int) $o['laminate_price'];
            $addons = null;
            if ((int) $o['laminate'] === 1 && $lam) {
                $names = json_decode((string) $lam['names'], true) ?: [];
                $addons = json_encode([['id' => (int) $lam['id'], 'code' => 'laminate', 'name' => $names['vi'] ?? 'Ép plastic', 'price' => $lamPrice]], JSON_UNESCAPED_UNICODE);
            }
            $base = max(0, (int) $o['unit_price'] - ((int) $o['laminate'] === 1 ? $lamPrice : 0));
            $addonUnit = (int) $o['laminate'] === 1 ? $lamPrice : 0;
            $qty = 0;
            foreach ($photos->fetchAll(PDO::FETCH_ASSOC) as $i => $p) {
                $q = (int) $p['qty'];
                $qty += $q;
                $insert->execute([
                    $o['id'], $o['size_id'], $o['size_name'], (int) $o['size_w_mm'], (int) $o['size_h_mm'], $media['id'], $media['name'],
                    $p['id'], $q, $o['fit_mode'], $p['crop_x'], $p['crop_y'], $p['crop_w'], $p['crop_h'], (int) $p['low_res'], $addons,
                    $base, $addonUnit, ($base + $addonUnit) * $q, $i, $p['created_at'],
                ]);
            }
            if ($qty > 0) {
                $sheets = Imposition::sheetCount([['key' => 's', 'w' => (int) $o['size_w_mm'], 'h' => (int) $o['size_h_mm'], 'qty' => $qty]]);
                $pdo->prepare('UPDATE orders SET sheets_est = ? WHERE id = ?')->execute([$sheets, $o['id']]);
            }
        }
    }
};
