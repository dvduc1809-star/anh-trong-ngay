<?php
// 0006 · Nạp danh mục mặc định (database/seeds/0006_catalog.sql) và chuyển đơn v1 (một khổ cho cả đơn) sang mô hình
// nhiều dòng: mỗi ảnh của đơn v1 thành một dòng order_items cùng khổ, cùng chế độ in, ép plastic thành tuỳ chọn thêm.
// Chạy lại không tạo dòng trùng (bỏ qua ảnh đã có dòng). Đơn nháp không chuyển (bị xoá sau 1 ngày như v1).
declare(strict_types=1);

use App\Imposition;
use App\Migrator;

return function (PDO $pdo): void {
    foreach (Migrator::splitSql((string) file_get_contents(dirname(__DIR__) . '/seeds/0006_catalog.sql')) as $stmt) {
        $pdo->exec($stmt);
    }

    $lam = $pdo->query("SELECT id, names FROM addons WHERE code = 'laminate'")->fetch();
    $lamName = $lam ? (string) (json_decode((string) $lam['names'], true)['vi'] ?? 'Ép plastic') : 'Ép plastic';
    $orders = $pdo->query(
        "SELECT * FROM orders WHERE status <> 'draft' AND size_w_mm IS NOT NULL
         AND id NOT IN (SELECT DISTINCT order_id FROM order_items) ORDER BY id"
    )->fetchAll();
    $ins = $pdo->prepare(
        'INSERT INTO order_items (order_id, photo_id, product_type, size_id, size_name, w_mm, h_mm, media_id, qty, unit_price, addon_price,
         line_total, addons, fit_mode, crop_x, crop_y, crop_w, crop_h, low_res, sort, created_at)
         VALUES (?, ?, \'print\', ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $upd = $pdo->prepare('UPDATE orders SET sheets_est = ?, summary = ? WHERE id = ?');
    foreach ($orders as $o) {
        $photos = $pdo->prepare('SELECT * FROM order_photos WHERE order_id = ? AND qty > 0 ORDER BY sort, id');
        $photos->execute([$o['id']]);
        $lamPrice = (int) $o['laminate'] ? (int) $o['laminate_price'] : 0;
        $unit = max(0, (int) $o['unit_price'] - $lamPrice);
        $addons = $lamPrice > 0 ? json_encode([['id' => $lam ? (int) $lam['id'] : 0, 'code' => 'laminate', 'name' => $lamName, 'price' => $lamPrice]], JSON_UNESCAPED_UNICODE) : null;
        $qty = 0;
        foreach ($photos->fetchAll() as $i => $p) {
            $q = (int) $p['qty'];
            $qty += $q;
            $ins->execute([
                $o['id'], $p['id'], $o['size_id'], (string) $o['size_name'], $o['size_w_mm'], $o['size_h_mm'], $q, $unit, $lamPrice,
                ($unit + $lamPrice) * $q, $addons, $o['fit_mode'] === 'fit' ? 'fit' : 'fill',
                $p['crop_x'], $p['crop_y'], $p['crop_w'], $p['crop_h'], $p['low_res'], $i, $p['created_at'],
            ]);
        }
        $sheets = $qty > 0 ? Imposition::sheetCount([['key' => 's', 'w' => (int) $o['size_w_mm'], 'h' => (int) $o['size_h_mm'], 'qty' => $qty]]) : 0;
        $summary = $qty . '×' . $o['size_name'] . ((int) $o['laminate'] ? ' (ép)' : '');
        $upd->execute([$sheets, mb_substr($summary, 0, 300), $o['id']]);
    }
};
