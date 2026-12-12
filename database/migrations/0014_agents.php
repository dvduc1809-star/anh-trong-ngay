<?php
// 0014 · Giai đoạn 9 (SPEC 12): agent in tự động trên máy Windows.
// - agents: thiết bị in (agent) — mã ghép nối dùng một lần (lưu dạng băm, hết hạn sau 10 phút), token (lưu dạng băm SHA-256),
//   thu hồi được; trạng thái gần nhất agent báo về (chế độ, chất liệu đang nạp, máy in) để admin xem và cron cảnh báo mất kết nối.
// - agent_events: nhật ký thao tác của agent (ghép nối, nhận tờ, in xong, lỗi, thu hồi…). Không có chức năng xoá.
// - print_sheets.agent_id / lease_until: tờ đang được một agent "thuê" để in (thuê có hạn).
// - print_sheets.needs_check: hết hạn thuê mà agent chưa báo kết quả → tờ quay lại hàng đợi với nhãn
//   "Có thể đã in một phần, kiểm tra trước khi in lại"; agent không tự in lại tờ này khi chưa có người xác nhận.
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS agents (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(60) NOT NULL,
        printer_id INT UNSIGNED NULL,
        token_hash CHAR(64) NULL,
        token_hint CHAR(4) NULL,
        pair_hash CHAR(64) NULL,
        pair_expires DATETIME NULL,
        paired_at DATETIME NULL,
        revoked_at DATETIME NULL,
        revoked_by VARCHAR(60) NULL,
        last_seen_at DATETIME NULL,
        last_ip VARCHAR(45) NULL,
        version VARCHAR(20) NULL,
        hostname VARCHAR(60) NULL,
        mode VARCHAR(8) NOT NULL DEFAULT 'ask',
        media_id INT UNSIGNED NULL,
        printer_state VARCHAR(10) NOT NULL DEFAULT 'unknown',
        printer_msg VARCHAR(200) NULL,
        allow_backup TINYINT(1) NOT NULL DEFAULT 1,
        offline_alert_at DATETIME NULL,
        media_alert VARCHAR(500) NULL,
        created_by VARCHAR(60) NOT NULL DEFAULT 'hệ thống',
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_agents_token (token_hash),
        UNIQUE KEY uq_agents_pair (pair_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        agent_id INT UNSIGNED NOT NULL,
        event VARCHAR(24) NOT NULL,
        detail VARCHAR(300) NULL,
        ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL,
        KEY ix_agent_events_agent (agent_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    Schema::addColumnIfMissing($pdo, 'print_sheets', 'agent_id', 'INT UNSIGNED NULL AFTER status');
    Schema::addColumnIfMissing($pdo, 'print_sheets', 'lease_until', 'DATETIME NULL AFTER agent_id');
    Schema::addColumnIfMissing($pdo, 'print_sheets', 'needs_check', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER lease_until');
    Schema::addIndexIfMissing($pdo, 'print_sheets', 'ix_sheets_lease', 'status, lease_until');
};
