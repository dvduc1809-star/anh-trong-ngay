<?php
// 0006 · Chuyển đơn v1 (một khổ cho cả đơn, số tấm nằm ở từng ảnh) sang đơn nhiều dòng (bảng order_items),
// rồi bỏ các cột cũ. Chạy lại được: dòng đã chuyển thì bỏ qua; cột đã bỏ thì không làm gì.
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    if (Schema::hasColumn($pdo, 'orders', 'size_id') && Schema::hasColumn($pdo, 'order_photos', 'qty')) {
        $lastId = 0;
        $now = date('Y-m-d H:i:s');
        $ins = $pdo->prepare(
            'INSERT INTO order_items (order_id, photo_id, product_type, size_id, size_name, w_mm, h_mm, media_id, qty, unit_price, addons_price,
               line_total, addons, fit_mode, crop_x, crop_y, crop_w, crop_h, low_res, sort, created_at)
             VALUES (?, ?, \'print\', ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $has = $pdo->prepare('SELECT COUNT(*) FROM order_items WHERE order_id = ? AND photo_id = ?');
        $upd = $pdo->prepare('UPDATE orders SET summary = ?, sheets = ? WHERE id = ?');
        $lamName = 'Ép plastic';
        $lamId = $pdo->query("SELECT id FROM addons WHERE code = 'laminate'")->fetchColumn();
        while (true) {
            // Chia lô 200 đơn để không vượt giới hạn bộ nhớ / thời gian của shared hosting.
            $st = $pdo->prepare("SELECT * FROM orders WHERE id > ? AND size_id IS NOT NULL AND status <> 'draft' ORDER BY id LIMIT 200");
            $st->execute([$lastId]);
            $orders = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$orders) {
                break;
            }
            foreach ($orders as $o) {
                $lastId = (int) $o['id'];
                $ph = $pdo->prepare('SELECT * FROM order_photos WHERE order_id = ? AND qty > 0 ORDER BY sort, id');
                $ph->execute([$o['id']]);
                $lam = (int) $o['laminate'] === 1;
                $lamPrice = $lam ? (int) $o['laminate_price'] : 0;
                $unit = max(0, (int) $o['unit_price'] - $lamPrice);
                $addons = $lam ? json_encode([['id' => $lamId !== false ? (int) $lamId : 0, 'code' => 'laminate', 'name' => $lamName, 'price' => $lamPrice]], JSON_UNESCAPED_UNICODE) : null;
                $qtyTotal = 0;
                foreach ($ph->fetchAll(PDO::FETCH_ASSOC) as $i => $p) {
                    $has->execute([$o['id'], $p['id']]);
                    $qty = (int) $p['qty'];
                    $qtyTotal += $qty;
                    if ((int) $has->fetchColumn() > 0) {
                        continue;
                    }
                    $ins->execute([
                        $o['id'], $p['id'], $o['size_id'], $o['size_name'], $o['size_w_mm'], $o['size_h_mm'], $qty, $unit, $lamPrice,
                        ($unit + $lamPrice) * $qty, $addons, $o['fit_mode'], $p['crop_x'], $p['crop_y'], $p['crop_w'], $p['crop_h'],
                        $p['low_res'], $i, $p['created_at'] ?: $now,
                    ]);
                }
                // Ước lượng số tờ A4 như bản v1 (một khổ, xếp lưới): đủ dùng cho công suất các ngày còn lại.
                $w = (int) $o['size_w_mm'] + 2;
                $h = (int) $o['size_h_mm'] + 2;
                $per = max(intdiv(206, $w) * intdiv(288, $h), intdiv(206, $h) * intdiv(288, $w));
                $sheets = $per > 0 ? (int) ceil($qtyTotal / $per) : $qtyTotal;
                $upd->execute([$qtyTotal . '×' . $o['size_name'], min(65535, $sheets), $o['id']]);
            }
        }
    }
    foreach (['size_id', 'size_name', 'size_w_mm', 'size_h_mm', 'fit_mode', 'laminate', 'unit_price', 'laminate_price'] as $col) {
        Schema::dropColumnIfExists($pdo, 'orders', $col);
    }
    foreach (['qty', 'crop_x', 'crop_y', 'crop_w', 'crop_h', 'landscape', 'low_res'] as $col) {
        Schema::dropColumnIfExists($pdo, 'order_photos', $col);
    }
    // Giá ép plastic đã chuyển sang bảng addons; công suất theo tấm đã đổi sang tờ (daily_cap_sheets).
    $pdo->exec("DELETE FROM settings WHERE k IN ('laminate_price', 'daily_cap')");
};
