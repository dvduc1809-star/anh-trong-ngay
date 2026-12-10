<?php
// Test trình duyệt: giả lập "vừa tải code mới, CSDL chưa cập nhật" bằng cách bỏ ghi nhận bước migration mới nhất.
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
$last = App\Db::value('SELECT MAX(version) FROM schema_migrations');
App\Db::run('DELETE FROM schema_migrations WHERE version = ?', [$last]);
echo "behind $last\n";
