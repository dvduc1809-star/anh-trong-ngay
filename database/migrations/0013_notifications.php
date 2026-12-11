<?php
// 0013 · Giai đoạn 8 (SPEC 10): thông báo cho khách và cho tiệm.
// - notifications: hàng đợi + nhật ký gửi (mỗi dòng = một tin cho một người nhận qua một kênh). Khoá dedupe UNIQUE để không gửi trùng.
// - push_subscriptions: đăng ký Web Push của trình duyệt khách, gắn với một đơn (khách bật ở trang theo dõi đơn).
// - notify_templates: mẫu tin chủ tiệm đã sửa (theo sự kiện × ngôn ngữ); mẫu chưa sửa lấy từ src/lang/*.php.
// - orders.notify: kênh khách chọn lúc đặt (zns, sms, email — cách nhau bằng dấu phẩy).
// - admins.alert_sound / alert_browser: tiếng "ting" và thông báo trình duyệt khi có đơn mới đã trả tiền (theo từng tài khoản).
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id INT UNSIGNED NULL,
        event VARCHAR(24) NOT NULL,
        channel VARCHAR(12) NOT NULL,
        recipient VARCHAR(191) NOT NULL,
        lang CHAR(2) NOT NULL DEFAULT 'vi',
        subject VARCHAR(200) NULL,
        body TEXT NOT NULL,
        data TEXT NULL,
        dedupe CHAR(40) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'queued',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        run_after DATETIME NOT NULL,
        lease_until DATETIME NULL,
        last_error VARCHAR(500) NULL,
        provider_id VARCHAR(100) NULL,
        sent_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_notifications_dedupe (dedupe),
        KEY ix_notifications_due (status, run_after),
        KEY ix_notifications_order (order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id INT UNSIGNED NOT NULL,
        endpoint TEXT NOT NULL,
        endpoint_hash CHAR(64) NOT NULL,
        p256dh VARCHAR(120) NOT NULL,
        auth VARCHAR(40) NOT NULL,
        lang CHAR(2) NOT NULL DEFAULT 'vi',
        fails TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_ok_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_push_order_endpoint (order_id, endpoint_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS notify_templates (
        event VARCHAR(24) NOT NULL,
        lang CHAR(2) NOT NULL,
        subject VARCHAR(200) NULL,
        body TEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (event, lang)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    Schema::addColumnIfMissing($pdo, 'orders', 'notify', 'VARCHAR(40) NULL');
    Schema::addColumnIfMissing($pdo, 'admins', 'alert_sound', 'TINYINT(1) NOT NULL DEFAULT 1');
    Schema::addColumnIfMissing($pdo, 'admins', 'alert_browser', 'TINYINT(1) NOT NULL DEFAULT 0');
};
