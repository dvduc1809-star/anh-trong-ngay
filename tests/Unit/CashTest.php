<?php
// Giai đoạn 5 (SPEC 3.7, 3.8): trả tiền mặt khi nhận tại tiệm, liên hệ thêm, biên nhận.
declare(strict_types=1);

use App\Cash;
use App\Clock;
use App\Db;
use App\Orders;
use App\Receipt;
use App\Settings;

function cash_on(array $over = []): void
{
    foreach ($over + ['cash_enabled' => '1', 'cash_max_total' => '200000', 'cash_print_policy' => 'print_now'] as $k => $v) {
        Settings::set($k, (string) $v);
    }
    Settings::flush();
}

test('Cash::check: tắt / chỉ nhận tại tiệm / giới hạn tổng / số bị chặn', function () {
    eq('disabled', Cash::check(false, 'pickup', 1000, 200000, false));
    eq('method', Cash::check(true, 'ship', 1000, 200000, false));
    eq('over_max', Cash::check(true, 'pickup', 200001, 200000, false));
    eq(null, Cash::check(true, 'pickup', 200000, 200000, false), 'đúng bằng mức tối đa vẫn được');
    eq('blocked', Cash::check(true, 'pickup', 5000, 200000, true));
});

test('Cash::printAfter: in ngay, hoặc trước giờ hẹn X phút (không sớm hơn bây giờ)', function () {
    $now = new DateTimeImmutable('2026-12-10 10:00:00');
    $slot = new DateTimeImmutable('2026-12-10 17:00:00');
    eq('2026-12-10 10:00:00', Cash::printAfter('print_now', 60, $now, $slot)->format('Y-m-d H:i:s'));
    eq('2026-12-10 16:00:00', Cash::printAfter('print_before_slot', 60, $now, $slot)->format('Y-m-d H:i:s'));
    eq('2026-12-10 10:00:00', Cash::printAfter('print_before_slot', 600, $now, $slot)->format('Y-m-d H:i:s'), 'giờ hẹn gần → in ngay');
    $o = ['status' => 'pending_cash', 'slot_at' => '2026-12-10 17:00:00'];
    ok(!Cash::noShowDue($o, new DateTimeImmutable('2026-12-10 18:59:00'), 2));
    ok(Cash::noShowDue($o, new DateTimeImmutable('2026-12-10 19:00:00'), 2));
    ok(!Cash::noShowDue(['status' => 'done'] + $o, new DateTimeImmutable('2026-12-11 19:00:00'), 2));
});

test('tắt tiền mặt (mặc định): đơn chọn trả tiền mặt bị từ chối', function () {
    fresh_db();
    eq('0', Settings::get('cash_enabled'), 'mặc định TẮT');
    throws(RuntimeException::class, fn () => make_order(['pay' => 'cash']));
    $o = Orders::createDraft('vi');
    Orders::addPhoto($o, App\Images::store(make_jpeg(1800, 1200)), 'a.jpg');
    $r = Orders::submit(Orders::find((int) $o['id']), ['lines' => lines_for((int) $o['id']), 'method' => 'pickup',
        'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách', 'phone' => '0905123456', 'pay' => 'cash']);
    eq('disabled', $r['errors']['pay'] ?? null);
});

test('đơn tiền mặt in ngay: pending_cash, không hết hạn giữ chỗ, xếp tạo file in, báo Telegram', function () {
    fresh_db();
    cash_on();
    $o = make_order(['pay' => 'cash', 'lang' => 'ru']);
    eq('pending_cash', $o['status']);
    eq('cash', $o['pay_method']);
    eq(null, $o['expires_at'], 'đơn tiền mặt không hết hạn giữ chỗ');
    eq(Clock::sql(), $o['print_after']);
    eq('queued', $o['print_state'], 'in ngay → đã xếp việc tạo file in');
    ok(Db::value("SELECT 1 FROM jobs WHERE type = 'print_file' AND ref_id = ?", [$o['id']]) !== null, 'có việc trong hàng đợi');
    ok(str_contains(implode("\n", App\Telegram::$sent), 'TIỀN MẶT'), 'Telegram báo đơn tiền mặt');
    eq(0, Orders::expireStale(), 'cron hết hạn không đụng đơn tiền mặt');
    eq(0, Cash::releaseDue(), 'không xếp lại lần hai');
    ok(in_array('pending_cash', App\Schedule::USING, true), 'vẫn chiếm công suất');
    ok(App\PrintFiles::runJob((int) $o['id'], INF), 'dựng được file in khi chưa trả tiền');
    eq('ready', Orders::find((int) $o['id'])['print_state']);
});

test('đơn tiền mặt "in trước giờ hẹn": cron chỉ xếp in khi tới giờ', function () {
    fresh_db();
    cash_on(['cash_print_policy' => 'print_before_slot', 'cash_print_before_min' => '30']);
    $slots = App\Schedule::current(1);
    $last = end($slots);
    $o = make_order(['pay' => 'cash', 'slot' => $last['value']]);
    eq('', $o['print_state'], 'chưa xếp in');
    $at = (new DateTimeImmutable($last['value'] . ':00'))->modify('-30 minutes');
    eq($at->format('Y-m-d H:i:s'), $o['print_after']);
    Clock::fix($at->modify('-1 minute'));
    eq(0, Cash::releaseDue());
    Clock::fix($at);
    eq(1, Cash::releaseDue());
    eq('queued', Orders::find((int) $o['id'])['print_state']);
    ok(str_contains((string) Db::value("SELECT note FROM order_events WHERE order_id = ? ORDER BY id DESC LIMIT 1", [$o['id']]), 'tiền mặt'));
});

test('tiền mặt: chỉ nhận tại tiệm, tổng ≤ mức tối đa, số bị chặn', function () {
    fresh_db();
    cash_on(['cash_max_total' => '9000']);
    $zone = (int) Db::value('SELECT id FROM zones ORDER BY id LIMIT 1');
    $try = function (array $in): ?string {
        try {
            make_order($in);
            return null;
        } catch (RuntimeException $e) {
            return (string) (json_decode(substr($e->getMessage(), 12), true)['pay'] ?? 'khác');
        }
    };
    eq('method', $try(['pay' => 'cash', 'method' => 'ship', 'zone_id' => $zone, 'address' => '12 Trần Phú, Nha Trang']));
    eq('over_max', $try(['pay' => 'cash', 'lines' => fn ($p) => [['photo_id' => $p[0]['id'], 'size_id' => 3, 'qty' => 2, 'fit' => 'fill']]]));
    eq(null, $try(['pay' => 'cash']), '1 tấm 5.000 ₫ ≤ 9.000 ₫');
    Db::run("INSERT INTO cash_blocks (phone, order_id, reason, created_by, created_at) VALUES ('0905999888', NULL, 'thử', 'test', ?)", [Clock::sql()]);
    eq('blocked', $try(['pay' => 'cash', 'phone' => '0905 999 888']));
    eq(null, $try(['pay' => 'bank', 'phone' => '0905 999 888']), 'số bị chặn vẫn chuyển khoản được');
});

test('tiền mặt khi chưa cài tài khoản ngân hàng: đơn tiền mặt vẫn đặt được, chuyển khoản thì báo chưa cài', function () {
    fresh_db();
    cash_on();
    Settings::set('bank_account', '');
    Settings::flush();
    eq('pending_cash', make_order(['pay' => 'cash'])['status']);
    throws(App\HttpException::class, fn () => make_order(['pay' => 'bank']), 'payment_not_configured');
});

test('nhận tiền mặt & giao ảnh: done, ghi số tiền, mã giảm giá tính là đã dùng, có biên nhận', function () {
    fresh_db();
    cash_on();
    $o = make_order(['pay' => 'cash']);
    ok(!Receipt::available($o), 'chưa trả tiền thì chưa có biên nhận');
    $after = Cash::collect((int) $o['id'], 'nhanvien');
    eq('done', $after['status']);
    eq((int) $o['total'], (int) $after['paid_amount']);
    ok($after['paid_at'] !== null);
    ok(Receipt::available($after));
    throws(App\HttpException::class, fn () => Cash::collect((int) $o['id'], 'x'), 'bad_transition');
    // Trả tiền trước rồi mới in (luồng thường)
    $o2 = make_order(['pay' => 'cash']);
    eq('paid', Orders::transition((int) $o2['id'], 'paid', 'nv', null, ['paid_amount' => (int) $o2['total']])['status']);
});

test('khách không tới nhận: huỷ đơn, tắt trả tiền mặt của số đó; chủ tiệm bỏ chặn được', function () {
    fresh_db();
    cash_on();
    $o = make_order(['pay' => 'cash', 'phone' => '0905 777 666']);
    $after = Cash::noShow((int) $o['id'], 'chutiem');
    eq('cancelled', $after['status']);
    ok(Cash::isBlocked('0905777666'));
    eq(1, count(Cash::blocks()));
    ok(str_contains((string) Cash::blocks()[0]['reason'], Orders::displayCode($o['code'])));
    throws(RuntimeException::class, fn () => make_order(['pay' => 'cash', 'phone' => '0905777666']));
    Cash::unblock('0905777666');
    ok(!Cash::isBlocked('0905777666'));
    eq('pending_cash', make_order(['pay' => 'cash', 'phone' => '0905777666'])['status']);
});

test('liên hệ thêm khi chốt đơn: email, ứng dụng + ID, ngôn ngữ lúc chốt', function () {
    fresh_db();
    $o = make_order(['email' => 'Guest@Example.com', 'contact_app' => 'whatsapp', 'contact_id' => '+7 916 123 45 67', 'lang' => 'ko']);
    eq('guest@example.com', $o['email']);
    eq('whatsapp', $o['contact_app']);
    eq('+7 916 123 45 67', $o['contact_id']);
    eq('ko', $o['lang']);
    $e = null;
    try {
        make_order(['email' => 'sai@', 'contact_app' => 'myspace']);
    } catch (RuntimeException $ex) {
        $e = json_decode(substr($ex->getMessage(), 12), true);
    }
    eq('invalid', $e['email'] ?? null);
    eq('invalid', $e['contact'] ?? null);
});

test('biên nhận: gộp dòng giống nhau, đủ khoản tiền, ghi "không phải hoá đơn GTGT" theo ngôn ngữ', function () {
    fresh_db();
    $lam = laminate_id();
    $o = make_order(['lines' => fn ($p) => [
        ['photo_id' => $p[0]['id'], 'size_id' => 3, 'qty' => 2, 'fit' => 'fill'],
        ['photo_id' => $p[1]['id'], 'size_id' => 3, 'qty' => 1, 'fit' => 'fit'],
        ['photo_id' => $p[1]['id'], 'size_id' => 4, 'qty' => 1, 'fit' => 'fill', 'addons' => [$lam]],
    ]], [[3000, 2000], [2000, 3000]]);
    $o = Orders::transition((int) $o['id'], 'paid', 'test', null, ['paid_amount' => (int) $o['total']]);
    $d = Receipt::data($o, 'zh');
    eq(2, count($d['rows']), 'hai dòng 10×15 gộp làm một');
    eq(3, $d['rows'][0]['qty']);
    eq(15000, $d['rows'][0]['total']);
    ok(str_contains($d['rows'][1]['label'], '防水过塑'), 'tên tuỳ chọn theo ngôn ngữ');
    eq('IA-0001', $d['no']);
    eq('银行转账（VietQR）', $d['method']);
    ok(str_contains($d['issued'], '2026年12月10日'), 'ngày theo ngôn ngữ');
    ok(str_contains($d['phone'], '***') || str_contains($d['phone'], '•'), 'che số điện thoại');
    $labels = array_column($d['sums'], 0);
    ok(in_array('合计', $labels, true) && in_array('已付', $labels, true));
    eq('收据，非增值税发票', App\I18n::t('rc.not_vat', [], 'zh'));
});

test('biên nhận PDF: A5, mọi ngôn ngữ, tên khách chữ Trung/Hàn/Nga được vẽ', function () {
    fresh_db();
    $o = make_order(['name' => '王小明 김민수 Иван']);
    $o = Orders::transition((int) $o['id'], 'paid', 'test', null, ['paid_amount' => (int) $o['total']]);
    foreach (App\I18n::LANGS as $l) {
        $pdf = Receipt::pdf($o, $l);
        ok(str_starts_with($pdf, '%PDF-'), "$l là PDF");
        ok(str_contains($pdf, '/MediaBox [0 0 419.53 595.28]') || preg_match('#/MediaBox \[0 0 419\.5\d* 595\.2\d*\]#', $pdf) === 1, "$l khổ A5");
    }
    $pages = Receipt::render(Receipt::data($o, 'vi'));
    eq(1, count($pages));
    // Vùng tên khách (dòng thứ 3 phần thông tin) có chữ: so với bản tên trống
    $d = Receipt::data($o, 'vi');
    $blank = Receipt::render(['customer' => ''] + $d)[0];
    $full = $pages[0];
    $diff = 0;
    for ($y = 0; $y < imagesy($full); $y += 3) {
        for ($x = 0; $x < imagesx($full); $x += 3) {
            $diff += imagecolorat($full, $x, $y) !== imagecolorat($blank, $x, $y) ? 1 : 0;
        }
    }
    ok($diff > 50, 'tên khách nhiều thứ tiếng có hiện trên biên nhận');
    if (trim((string) shell_exec('command -v pdfinfo')) !== '') {
        $tmp = tempnam(sys_get_temp_dir(), 'rc') . '.pdf';
        file_put_contents($tmp, Receipt::pdf($o, 'ko'));
        $info = (string) shell_exec('pdfinfo ' . escapeshellarg($tmp));
        ok(str_contains($info, '419.528 x 595.276'), 'pdfinfo: A5 ' . $info);
        @unlink($tmp);
    }
    // Đơn rất nhiều dòng khác nhau → nhiều trang, không tràn
    $many = ['customer' => 'A'] + $d;
    $many['rows'] = array_map(fn ($i) => ['label' => "Khổ thử $i · ép plastic", 'qty' => 1, 'unit' => 1000, 'total' => 1000], range(1, 60));
    ok(count(Receipt::render($many)) >= 2, 'nhiều dòng → nhiều trang');
});
