<?php
use App\Imposition;
use App\Orders;
use App\PrintFiles;
use App\SheetLayout;

/*
 * Ảnh mẫu vàng (SPEC 17): dựng tờ ghép / file in cho các ca chuẩn rồi so điểm ảnh với ảnh đã duyệt.
 * Ảnh minh hoạ của docs/IMPOSITION.md cũng chính là ảnh mẫu vàng ở đây.
 * Cố ý đổi thuật toán / giao diện tờ in thì dựng lại:  UPDATE_GOLDEN=1 php tests/run.php Golden
 */

const GOLDEN_TABLE = [[60, 90, 9, '6x9'], [90, 120, 4, '9x12'], [100, 150, 3, '10x15'], [130, 180, 2, '13x18'], [150, 210, 1, '15x21'],
    [30, 40, 42, '3x4'], [40, 60, 18, '4x6'], [88, 107, 5, '88x107'], [54, 86, 10, '54x86']];

/**
 * So ảnh với ảnh mẫu (cùng kích thước). Cho phép sai khác nhỏ (bộ mã hoá JPEG / GD khác phiên bản):
 * trung bình |chênh| mỗi kênh ≤ $meanTol và ≤ 1% điểm ảnh lệch quá 48.
 * @return array{mean:float, bad:float}
 */
function image_diff(GdImage $a, GdImage $b, int $skipBottomPx = 0): array
{
    eq([imagesx($b), imagesy($b)], [imagesx($a), imagesy($a)], 'cùng kích thước');
    $w = imagesx($a);
    $h = imagesy($a) - $skipBottomPx;
    $sum = 0;
    $bad = 0;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $p = imagecolorat($a, $x, $y);
            $q = imagecolorat($b, $x, $y);
            $d = abs((($p >> 16) & 255) - (($q >> 16) & 255)) + abs((($p >> 8) & 255) - (($q >> 8) & 255)) + abs(($p & 255) - ($q & 255));
            $sum += $d;
            if ($d > 48 * 3) {
                $bad++;
            }
        }
    }
    return ['mean' => $sum / ($w * $h * 3), 'bad' => $bad / ($w * $h)];
}

function golden_check(GdImage $img, string $file, float $meanTol, int $skipBottomPx = 0): void
{
    if (getenv('UPDATE_GOLDEN') === '1') {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        imagepng($img, $file, 9);
    }
    ok(is_file($file), 'thiếu ảnh mẫu ' . basename($file) . ' — chạy UPDATE_GOLDEN=1 php tests/run.php Golden');
    $ref = imagecreatefrompng($file);
    $d = image_diff($img, $ref, $skipBottomPx);
    ok($d['mean'] <= $meanTol && $d['bad'] <= 0.01, sprintf('%s: lệch trung bình %.2f, %.2f%% điểm ảnh lệch nhiều', basename($file), $d['mean'], $d['bad'] * 100));
}

/** Ảnh chụp giả định, dựng bằng GD (không phụ thuộc ảnh ngoài): nền chuyển màu, khối màu, vòng tròn, mũi tên chỉ "trên". */
function golden_photo(int $w, int $h, int $seed): string
{
    $im = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y += 4) {
        $t = $y / $h;
        imagefilledrectangle($im, 0, $y, $w, $y + 3, imagecolorallocate($im, (int) (40 + 160 * $t), (int) (90 + $seed * 30 % 120), (int) (200 - 150 * $t)));
    }
    imagefilledrectangle($im, intdiv($w, 10), intdiv($h, 10), intdiv($w, 3), intdiv($h, 3), imagecolorallocate($im, 240, 200, 40));
    imagefilledellipse($im, intdiv($w * 2, 3), intdiv($h * 2, 3), intdiv(min($w, $h), 3), intdiv(min($w, $h), 3), imagecolorallocate($im, 220, 50, 60));
    imagefilledpolygon($im, [intdiv($w, 2), 10, intdiv($w, 2) - 60, 120, intdiv($w, 2) + 60, 120], imagecolorallocate($im, 255, 255, 255));
    $path = tempnam(sys_get_temp_dir(), 'gold') . '.jpg';
    imagejpeg($im, $path, 92);
    imagedestroy($im);
    return $path;
}

test('ảnh minh hoạ docs/IMPOSITION.md: mỗi khổ bảng 8.3 một tờ (ảnh mẫu vàng)', function () {
    $spec = Imposition::defaultSpec() + ['borderless' => true];
    foreach (GOLDEN_TABLE as [$w, $h, $n, $name]) {
        $pack = Imposition::pack([['key' => 'a', 'w' => $w, 'h' => $h, 'qty' => $n]], $spec);
        $s = SheetLayout::sheet($pack['sheets'][0], $spec, fn () => true);
        $s['items'] = array_map(fn ($it) => $it + ['item' => 1, 'caption' => $name], $s['items']);
        $img = PrintFiles::rasterSheet($s, [], 2, true);
        golden_check($img, APP_ROOT . "/docs/imposition/$name.png", 0.5);
        imagedestroy($img);
    }
    // khổ trộn trong một đơn: 10×15 ×2 + 9×12 ×1 + 6×9 ×4
    $pack = Imposition::pack([['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 2], ['key' => 'b', 'w' => 90, 'h' => 120, 'qty' => 1], ['key' => 'c', 'w' => 60, 'h' => 90, 'qty' => 4]], $spec);
    $names = ['a' => '10x15', 'b' => '9x12', 'c' => '6x9'];
    $items = ['a' => 1, 'b' => 2, 'c' => 3];
    foreach ($pack['sheets'] as $i => $ps) {
        $s = SheetLayout::sheet($ps, $spec, fn ($k) => $k !== 'c');
        $s['items'] = array_map(fn ($it) => $it + ['item' => $items[$it['key']], 'caption' => $names[$it['key']]], $s['items']);
        golden_check(PrintFiles::rasterSheet($s, [], 2, true), APP_ROOT . '/docs/imposition/tron-' . ($i + 1) . '.png', 0.5);
    }
});

test('file in mẫu vàng: tờ ghép từ ảnh thật và PDF (dựng lại bằng pdftoppm) khớp ảnh đã duyệt', function () {
    $paths = [golden_photo(3000, 2000, 1), golden_photo(1600, 2400, 2), golden_photo(2000, 2000, 3)];
    $o = App\Orders::createDraft('vi');
    foreach ($paths as $i => $p) {
        Orders::addPhoto($o, App\Images::store($p), "golden$i.jpg");
        @unlink($p);
    }
    $photos = Orders::photos((int) $o['id']);
    $slots = App\Schedule::current(1);
    $r = Orders::submit(Orders::find((int) $o['id']), [
        'lines' => [
            ['photo_id' => (int) $photos[0]['id'], 'size_id' => 3, 'qty' => 2, 'fit' => 'fill'],
            ['photo_id' => (int) $photos[1]['id'], 'size_id' => 2, 'qty' => 1, 'fit' => 'fill'],
            ['photo_id' => (int) $photos[2]['id'], 'size_id' => 1, 'qty' => 3, 'fit' => 'fit'],
        ],
        'coupon' => '', 'method' => 'pickup', 'slot' => $slots[0]['value'], 'name' => 'Golden', 'phone' => '0905123456', 'note' => '',
    ]);
    eq([], $r['errors']);
    $o = Orders::transition((int) $r['order']['id'], 'paid', 'test');
    ok(PrintFiles::build((int) $o['id']) === true);
    $o = Orders::find((int) $o['id']);
    $sheets = array_values(array_filter(PrintFiles::sheets((int) $o['id']), fn ($s) => $s['kind'] === 'order'));
    $k = 2; // 2 điểm ảnh / mm = 50,8 DPI
    $hasPoppler = trim((string) shell_exec('command -v pdftoppm 2>/dev/null')) !== '';
    if ($hasPoppler) {
        $prefix = sys_get_temp_dir() . '/golden-pdf';
        exec(sprintf('pdftoppm -r %s -png %s %s 2>&1', 25.4 * $k, escapeshellarg(PrintFiles::pdfPath($o)), escapeshellarg($prefix)), $out, $code);
        eq(0, $code, implode(' ', $out));
    }
    foreach ($sheets as $i => $s) {
        $files = array_map(fn ($p) => PrintFiles::piecePath((int) $o['id'], $p, $s['spec']), $s['items']);
        $img = PrintFiles::rasterSheet($s, $files, $k, false);
        golden_check($img, APP_ROOT . '/tests/fixtures/golden/order-sheet-' . ($i + 1) . '.png', 2.5);
        if ($hasPoppler) {
            $png = glob(sys_get_temp_dir() . '/golden-pdf-*' . ($i + 1) . '.png')[0] ?? '';
            ok(is_file($png), 'pdftoppm ra trang ' . ($i + 1));
            $pdfImg = imagecreatefrompng($png);
            // pdftoppm làm tròn lên (421×595): cắt về đúng 420×594 để so
            $pdfImg = imagecrop($pdfImg, ['x' => 0, 'y' => 0, 'width' => imagesx($img), 'height' => imagesy($img)]);
            // PDF có thêm chữ dải nhãn (tờ dựng bằng GD không vẽ chữ): bỏ qua 10 mm dưới cùng khi so
            $d = image_diff($img, $pdfImg, 10 * $k);
            ok($d['mean'] <= 6.0 && $d['bad'] <= 0.03, sprintf('PDF trang %d khớp tờ dựng: lệch %.2f, %.2f%%', $i + 1, $d['mean'], $d['bad'] * 100));
            @unlink($png);
        }
        imagedestroy($img);
    }
});
