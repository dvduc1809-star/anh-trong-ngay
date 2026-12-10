<?php
// Cấu hình CSDL test. scripts/cloud-setup.sh và CI chép file này thành config.test.php ở gốc repo.
// Đọc biến môi trường INANH_DB_DSN / INANH_DB_USER / INANH_DB_PASS nếu có (CI dùng tài khoản root).
return [
    'env' => 'test',
    'base_url' => 'http://127.0.0.1:8090',
    'timezone' => 'Asia/Ho_Chi_Minh',
    'db' => ['dsn' => getenv('INANH_DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=inanh_test;charset=utf8mb4', 'user' => getenv('INANH_DB_USER') ?: 'inanh', 'pass' => getenv('INANH_DB_PASS') ?: 'inanh'],
    'storage' => sys_get_temp_dir() . '/inanh-test-storage',
    'app_key' => str_repeat('ab', 32),
    'trust_cf_ip' => false,
];
