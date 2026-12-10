<?php
// Kiểm từ điển giao diện: mọi ngôn ngữ trong App\I18n::LANGS phải có file src/lang/<mã>.php,
// đủ đúng bộ khoá như tiếng Việt và giữ nguyên các biến {ten_bien}. Chạy:  php scripts/check-i18n.php
// Không cần CSDL. Trả mã thoát 1 nếu có lỗi (CI dùng mã này).
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/src/I18n.php';

$errors = [];
$vars = static function (string $s): array {
    preg_match_all('/\{([a-z0-9_]+)\}/i', $s, $m);
    $v = array_unique($m[1]);
    sort($v);
    return $v;
};
$base = require $root . '/src/lang/vi.php';
$files = glob($root . '/src/lang/*.php') ?: [];
$found = array_map(fn ($f) => basename($f, '.php'), $files);
foreach (App\I18n::LANGS as $lang) {
    if (!in_array($lang, $found, true)) {
        $errors[] = "Thiếu file src/lang/$lang.php (ngôn ngữ đang bật trong I18n::LANGS)";
    }
}
foreach ($files as $file) {
    $lang = basename($file, '.php');
    $dict = require $file;
    if (!is_array($dict)) {
        $errors[] = "$lang: file không trả về mảng";
        continue;
    }
    foreach (array_diff(array_keys($base), array_keys($dict)) as $k) {
        $errors[] = "$lang: thiếu khoá '$k'";
    }
    foreach (array_diff(array_keys($dict), array_keys($base)) as $k) {
        $errors[] = "$lang: thừa khoá '$k' (không có trong vi.php)";
    }
    foreach ($dict as $k => $v) {
        if (!is_string($v) || trim($v) === '') {
            $errors[] = "$lang: khoá '$k' rỗng";
            continue;
        }
        if (isset($base[$k]) && $vars($v) !== $vars((string) $base[$k])) {
            $errors[] = "$lang: khoá '$k' có biến {…} khác bản tiếng Việt";
        }
    }
}
if ($errors) {
    echo "Từ điển có " . count($errors) . " lỗi:\n  - " . implode("\n  - ", $errors) . "\n";
    exit(1);
}
printf("Từ điển OK: %d ngôn ngữ (%s), %d khoá mỗi ngôn ngữ.\n", count($files), implode(', ', $found), count($base));
