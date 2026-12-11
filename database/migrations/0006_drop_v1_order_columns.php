<?php
// 0006 · Bỏ các cột của mô hình v1 (một khổ cho cả đơn; số tấm và khung cắt ghi ở ảnh).
// Dữ liệu đã được chép sang order_items ở migration 0005, nên ở đây chỉ dọn cột thừa cho dễ đọc.
// An toàn: chỉ bỏ khi mọi đơn v1 có ảnh đều đã có dòng (nếu không thì dừng lại báo lỗi, không mất gì).
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    if (Schema::hasColumn($pdo, 'orders', 'size_id')) {
        $missing = (int) $pdo->query(
            'SELECT COUNT(*) FROM orders o WHERE o.size_id IS NOT NULL
               AND EXISTS (SELECT 1 FROM order_photos p WHERE p.order_id = o.id AND p.qty > 0)
               AND NOT EXISTS (SELECT 1 FROM order_items i WHERE i.order_id = o.id)'
        )->fetchColumn();
        if ($missing > 0) {
            throw new RuntimeException("Còn $missing đơn v1 chưa chuyển sang order_items — chạy lại migration 0005 trước.");
        }
    }
    foreach (['size_id', 'size_name', 'size_w_mm', 'size_h_mm', 'fit_mode', 'laminate', 'unit_price', 'laminate_price'] as $c) {
        Schema::dropColumnIfExists($pdo, 'orders', $c);
    }
    foreach (['qty', 'crop_x', 'crop_y', 'crop_w', 'crop_h', 'landscape', 'low_res'] as $c) {
        Schema::dropColumnIfExists($pdo, 'order_photos', $c);
    }
};
