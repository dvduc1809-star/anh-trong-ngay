<?php
use App\Clock;
use App\Db;
use App\Jobs;
use App\Orders;
use App\PrintFiles;
use App\SheetLayout;

/** Đơn đã trả tiền: 2 ảnh, 10×15 ×3 (in tràn) + 6×9 ×2 (giữ trọn). */
function paid_print_order(): array
{
    $o = make_order(['lines' => fn ($photos) => [
        ['photo_id' => (int) $photos[0]['id'], 'size_id' => 3, 'qty' => 3, 'fit' => 'fill'],
        ['photo_id' => (int) $photos[1]['id'], 'size_id' => 1, 'qty' => 2, 'fit' => 'fit'],
    ]], [[3000, 2000], [1600, 2400]]);
    return Orders::transition((int) $o['id'], 'paid', 'test');
}

/** Đọc PDF của chính bộ ghi (không nén đối tượng): kích thước trang, ảnh và khung đặt ảnh. */
function pdf_facts(string $path): array
{
    $raw = (string) file_get_contents($path);
    preg_match_all('#/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]#', $raw, $boxes, PREG_SET_ORDER);
    preg_match_all('#(\d+) 0 obj\n<< /Type /XObject /Subtype /Image /Width (\d+) /Height (\d+)#', $raw, $imgs, PREG_SET_ORDER);
    $dims = [];
    foreach ($imgs as $m) {
        $dims['Im' . $m[1]] = [(int) $m[2], (int) $m[3]];
    }
    $places = [];
    preg_match_all('#stream\n(.*?)\nendstream#s', $raw, $streams);
    foreach ($streams[1] as $st) {
        $txt = @gzuncompress($st);
        if ($txt === false) {
            continue;
        }
        preg_match_all('#q ([\d.]+) 0 0 ([\d.]+) ([\d.\-]+) ([\d.\-]+) cm /(Im\d+) Do Q#', $txt, $ms, PREG_SET_ORDER);
        foreach ($ms as $m) {
            $places[] = ['w' => (float) $m[1], 'h' => (float) $m[2], 'img' => $m[5]];
        }
    }
    return ['pages' => array_map(fn ($b) => [(float) $b[1], (float) $b[2]], $boxes), 'images' => $dims, 'places' => $places, 'raw' => $raw];
}

test('đơn sang "đã trả tiền" tự xếp việc tạo file in; cron tạo PDF A4 300 DPI', function () {
    $o = paid_print_order();
    eq('queued', $o['print_state']);
    ok(Jobs::pending('print_file', (int) $o['id']) !== null, 'có việc chờ');
    $r = Jobs::run(microtime(true) + 60);
    eq(1, $r['done']);
    $o = Orders::find((int) $o['id']);
    eq('ready', $o['print_state']);
    $sheets = PrintFiles::sheets((int) $o['id']);
    eq((int) $o['sheets'], count($sheets));
    eq(5, array_sum(array_column($sheets, 'pieces')));
    $pdf = PrintFiles::pdfPath($o);
    ok(is_file($pdf), 'có PDF');
    $f = pdf_facts($pdf);
    eq(count($sheets), count($f['pages']));
    foreach ($f['pages'] as [$w, $h]) {
        near(210 / 25.4 * 72, $w, 0.01, 'trang rộng 210 mm');
        near(297 / 25.4 * 72, $h, 0.01, 'trang cao 297 mm');
    }
    eq(5, count($f['places']));
    foreach ($f['places'] as $p) {
        [$pw, $ph] = $f['images'][$p['img']];
        near(300.0, $pw / ($p['w'] / 72), 0.5, 'ảnh 300 DPI theo chiều ngang');
        near(300.0, $ph / ($p['h'] / 72), 0.5, 'ảnh 300 DPI theo chiều dọc');
    }
    ok(count($f['images']) < 5, 'ảnh trùng (cùng dòng, cùng ô) chỉ nhúng một lần');
    if (trim((string) shell_exec('command -v pdfinfo 2>/dev/null')) !== '') {
        $info = (string) shell_exec('pdfinfo ' . escapeshellarg($pdf) . ' 2>&1');
        ok(str_contains($info, '595.276 x 841.89 pts (A4)'), 'pdfinfo đọc được, khổ A4: ' . $info);
    }
    if (trim((string) shell_exec('command -v qpdf 2>/dev/null')) !== '') {
        exec('qpdf --check ' . escapeshellarg($pdf) . ' 2>&1', $out, $code);
        eq(0, $code, 'qpdf --check: ' . implode(' ', $out));
    }
});

test('tạo lại không dựng lại ảnh; khoá theo đơn chặn tạo trùng', function () {
    $o = paid_print_order();
    ok(PrintFiles::withLock((int) $o['id'], fn () => PrintFiles::build((int) $o['id'])) === true);
    $pdf = PrintFiles::pdfPath(Orders::find((int) $o['id']));
    $m = filemtime($pdf);
    clearstatcache();
    PrintFiles::build((int) $o['id']);
    eq($m, filemtime($pdf), 'dùng lại PDF đã có');
    // giữ khoá ở kết nối khác → withLock trả null
    $other = new PDO((string) App\Config::get('db.dsn'), (string) App\Config::get('db.user'), (string) App\Config::get('db.pass'));
    eq(1, (int) $other->query("SELECT GET_LOCK('inanh_print_" . (int) $o['id'] . "', 0)")->fetchColumn());
    eq(null, PrintFiles::withLock((int) $o['id'], fn () => true));
    $other->query("SELECT RELEASE_LOCK('inanh_print_" . (int) $o['id'] . "')");
});

test('làm dở khi hết giờ: lượt sau làm tiếp, không lỗi', function () {
    $o = paid_print_order();
    $r = Jobs::run(microtime(true) - 1); // hết giờ ngay từ đầu
    eq(0, $r['done'] + $r['partial']);
    ok(PrintFiles::build((int) $o['id'], microtime(true)) === false, 'hết giờ trước khi dựng xong ảnh');
    ok(!is_file(PrintFiles::pdfPath(Orders::find((int) $o['id']))));
    eq(1, Jobs::run(microtime(true) + 60)['done']);
    eq('ready', Orders::find((int) $o['id'])['print_state']);
});

test('việc lỗi được thử lại có giãn cách, quá số lần thì báo lỗi ở đơn', function () {
    $o = paid_print_order();
    foreach (Orders::photos((int) $o['id']) as $p) {
        App\Images::delete($p['file']);
    }
    for ($i = 1; $i <= Jobs::MAX_ATTEMPTS; $i++) {
        $r = Jobs::run(microtime(true) + 30);
        eq(1, $r['failed'], "lần $i");
        Clock::fix(Clock::now()->modify('+2 hours'));
    }
    eq(null, Jobs::pending('print_file', (int) $o['id']));
    $o = Orders::find((int) $o['id']);
    eq('error', $o['print_state']);
    ok(str_contains((string) $o['print_error'], 'photos_deleted'));
});

test('sửa đơn bỏ tờ cũ và tạo lại; dọn ảnh sau 7 ngày xoá file in', function () {
    $o = paid_print_order();
    Jobs::run(microtime(true) + 60);
    $dir = PrintFiles::dir((int) $o['id']);
    ok(is_dir($dir));
    $items = Orders::items((int) $o['id']);
    $lines = array_map(fn ($it) => ['item_id' => (int) $it['id'], 'photo_id' => (int) $it['photo_id'], 'size_id' => (int) $it['size_id'], 'qty' => 1, 'fit' => $it['fit_mode']], $items);
    $r = Orders::edit((int) $o['id'], $lines, 'chủ', 'khách giảm số tấm');
    eq([], $r['errors']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM print_sheets WHERE order_id = ?', [$o['id']]));
    eq('queued', Orders::find((int) $o['id'])['print_state']);
    Jobs::run(microtime(true) + 60);
    eq(2, array_sum(array_column(PrintFiles::sheets((int) $o['id']), 'pieces')));
    Clock::fix(Clock::now()->modify('+8 days'));
    Orders::cleanup();
    ok(!is_dir($dir), 'xoá thư mục file in');
    eq('deleted', Orders::find((int) $o['id'])['print_state']);
});

test('in lại tờ / in lại dòng: bắt buộc lý do, ghi lịch sử, tờ mới chờ in', function () {
    $o = paid_print_order();
    $sheets = PrintFiles::plan(Orders::find((int) $o['id']));
    throws(App\HttpException::class, fn () => PrintFiles::reprintSheet((int) $sheets[0]['id'], '  ', 'chủ'), 'reason_required');
    PrintFiles::setStatus((int) $sheets[0]['id'], 'printed', 'chủ');
    $id = PrintFiles::reprintSheet((int) $sheets[0]['id'], 'mực bị lem', 'chủ');
    $new = PrintFiles::sheet($id);
    eq('reprint', $new['kind']);
    eq('queued', $new['status']);
    eq((int) $sheets[0]['id'], (int) $new['reprint_of']);
    eq($sheets[0]['items'][0]['x'], $new['items'][0]['x']);
    $item = Orders::items((int) $o['id'])[0];
    throws(App\HttpException::class, fn () => PrintFiles::reprintItem((int) $o['id'], (int) $item['id'], 99, 'x', 'chủ'), 'bad_qty');
    $ids = PrintFiles::reprintItem((int) $o['id'], (int) $item['id'], 1, 'tấm bị gập', 'chủ');
    eq(1, count($ids));
    eq(2, (int) PrintFiles::sheet($ids[0])['seq']);
    $notes = implode(' | ', array_column(Orders::events((int) $o['id']), 'note'));
    ok(str_contains($notes, 'mực bị lem') && str_contains($notes, 'tấm bị gập') && str_contains($notes, 'Đã in'), $notes);
    $pdf = PrintFiles::sheetPdf(PrintFiles::sheet($id));
    eq(1, count(pdf_facts($pdf)['pages']));
    ok(str_contains(implode('', array_map(fn ($s) => (string) @gzuncompress($s), (function () use ($pdf) {
        preg_match_all('#stream\n(.*?)\nendstream#s', (string) file_get_contents($pdf), $m);
        return $m[1];
    })())), 'IN LAI #1'), 'dải nhãn ghi IN LAI');
});

test('dải nhãn: mã đơn, số tờ, chất liệu, khổ — không dấu', function () {
    $o = paid_print_order();
    $sheets = PrintFiles::plan(Orders::find((int) $o['id']));
    $items = [];
    foreach (Orders::items((int) $o['id']) as $it) {
        $items[(int) $it['id']] = $it;
    }
    $label = PrintFiles::label($o, $sheets[0], $items, PrintFiles::mediaNames(), count($sheets));
    ok(str_starts_with($label, Orders::displayCode($o['code'])), $label);
    ok(str_contains($label, 'To 1/' . count($sheets)), $label);
    ok(str_contains($label, 'Giay anh bong A4'), $label);
    ok((bool) preg_match('/^[\x20-\x7E]+$/', $label), 'chỉ ASCII');
    ok(SheetLayout::labelAt($sheets[0]['spec']) !== null);
});
