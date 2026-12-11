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
        // Mẫu ngày (js.fmt_*): mỗi ngôn ngữ một thứ tự riêng, chỉ được dùng các biến của I18n::date
        if (str_starts_with($k, 'js.fmt_')) {
            if (array_diff($vars($v), ['wd', 'd', 'm', 'dd', 'mm', 'mon', 'y'])) {
                $errors[] = "$lang: khoá '$k' dùng biến lạ (chỉ {wd} {d} {m} {dd} {mm} {mon} {y})";
            }
            if ($k === 'js.fmt_wd' && count(explode(',', $v)) !== 7) {
                $errors[] = "$lang: js.fmt_wd phải có đúng 7 thứ (Chủ nhật trước)";
            }
            if ($k === 'js.fmt_mon' && count(explode(',', $v)) !== 12) {
                $errors[] = "$lang: js.fmt_mon phải có đúng 12 tháng";
            }
            continue;
        }
        if (isset($base[$k]) && $vars($v) !== $vars((string) $base[$k])) {
            $errors[] = "$lang: khoá '$k' có biến {…} khác bản tiếng Việt";
        }
    }
}
// Khoá được gọi trong code phải có trong từ điển: t('khoa') ở PHP, T('khoa') ở JavaScript (khoá js.khoa)
$used = [];
$phpFiles = array_merge(glob($root . '/src/*.php') ?: [], glob($root . '/src/Controllers/*.php') ?: []);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/views', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
        $phpFiles[] = $f->getPathname();
    }
}
foreach ($phpFiles as $f) {
    preg_match_all("/(?<![A-Za-z_>:\$])t\('([a-z0-9_.]+)'[,)]/", (string) file_get_contents($f), $m);
    foreach ($m[1] as $k) {
        $used[$k][] = str_replace($root . '/', '', $f);
    }
}
foreach (glob($root . '/public/assets/js/*.js') ?: [] as $f) {
    preg_match_all("/\bT\('([a-z0-9_]+)'[,)]/", (string) file_get_contents($f), $m);
    foreach ($m[1] as $k) {
        $used['js.' . $k][] = str_replace($root . '/', '', $f);
    }
}
foreach ($used as $k => $where) {
    if (!array_key_exists($k, $base)) {
        $errors[] = "khoá '$k' được dùng trong " . implode(', ', array_unique($where)) . ' nhưng chưa có trong vi.php';
    }
}
if ($errors) {
    echo "Từ điển có " . count($errors) . " lỗi:\n  - " . implode("\n  - ", $errors) . "\n";
    exit(1);
}
printf("Từ điển OK: %d ngôn ngữ (%s), %d khoá mỗi ngôn ngữ.\n", count($files), implode(', ', $found), count($base));
