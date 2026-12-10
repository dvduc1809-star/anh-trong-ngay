<?php
// Sao chép file này thành config.php rồi điền thông tin thật. KHÔNG đưa config.php lên git.
return [
    'env'      => 'production',          // 'production' | 'dev' | 'test'
    'base_url' => 'https://inanh.example.vn', // không có dấu / ở cuối
    'timezone' => 'Asia/Ho_Chi_Minh',
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=ten_csdl;charset=utf8mb4',
        'user' => 'ten_user',
        'pass' => 'mat_khau',
    ],
    // Thư mục lưu ảnh, tệp in, log. Nên đặt NGOÀI public_html.
    'storage'  => __DIR__ . '/storage',
    // Chuỗi ngẫu nhiên dài để ký cookie phiên admin (tạo bằng: php -r "echo bin2hex(random_bytes(32));")
    'app_key'  => 'thay-bang-chuoi-ngau-nhien-64-ky-tu',
    // Đặt true khi chạy sau Cloudflare để lấy đúng IP khách cho chống spam
    'trust_cf_ip' => true,
];
