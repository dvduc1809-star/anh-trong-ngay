<?php
use App\Clock;
use App\Schedule;
use App\Settings;

/** Giờ thường 08:00–21:00, chốt 17:00 (như v1). $qty nay là số tờ A4, $cap là tờ tối đa mỗi ngày. */
function slotsAt(string $now, array $used = [], int $qty = 1, int $cap = 300, int $lead = 60, int $days = 2, ?callable $hours = null): array
{
    $hours ??= fn (string $d): array => ['open' => '08:00', 'close' => '21:00', 'cutoff' => '17:00'];
    return Schedule::slots(new DateTimeImmutable($now), $hours, $lead, $days, $cap, $used, $qty);
}
function values(array $slots): array
{
    return array_column($slots, 'value');
}

test('T10 · đặt lúc 16:59: còn khung hôm nay từ 18:00', function () {
    $v = values(slotsAt('2026-12-10 16:59:00'));
    eq('2026-12-10 18:00', $v[0]);
    ok(in_array('2026-12-10 21:00', $v, true), 'có 21:00');
    ok(!in_array('2026-12-10 17:00', $v, true), 'không có 17:00 vì cần 60 phút chuẩn bị');
});

test('T10 · đặt lúc 17:01: hết khung hôm nay, bắt đầu từ 09:00 ngày mai', function () {
    $v = values(slotsAt('2026-12-10 17:01:00'));
    eq('2026-12-11 09:00', $v[0]);
    ok(!array_filter($v, fn ($s) => str_starts_with($s, '2026-12-10')), 'không còn khung hôm nay');
});

test('trước giờ mở cửa: khung sớm nhất là mở cửa + chuẩn bị', function () {
    eq('2026-12-10 09:00', values(slotsAt('2026-12-10 06:30:00'))[0]);
});

test('giờ lẻ được làm tròn lên giờ chẵn', function () {
    eq('2026-12-10 12:00', values(slotsAt('2026-12-10 10:20:00'))[0]);
    eq('2026-12-10 11:00', values(slotsAt('2026-12-10 10:00:00'))[0]);
});

test('T10 · ngày đủ công suất bị dời sang ngày sau', function () {
    $v = values(slotsAt('2026-12-10 10:00:00', ['2026-12-10' => 295], 10, 300));
    eq('2026-12-11 09:00', $v[0]);
    $v2 = values(slotsAt('2026-12-10 10:00:00', ['2026-12-10' => 290], 10, 300));
    eq('2026-12-10 11:00', $v2[0], 'vừa đủ 300 vẫn nhận');
});

test('số ngày nhận trước', function () {
    $days = array_unique(array_column(slotsAt('2026-12-10 10:00:00', days: 0), 'date'));
    eq(['2026-12-10'], array_values($days));
    $days = array_unique(array_column(slotsAt('2026-12-10 10:00:00', days: 2), 'date'));
    eq(3, count($days));
});

test('T11 · tạm ngưng nhận đơn thì không có khung giờ', function () {
    Settings::set('accepting', '0');
    eq([], Schedule::current(1));
});

test('isValid chỉ nhận khung có trong danh sách', function () {
    $s = slotsAt('2026-12-10 10:00:00');
    ok(Schedule::isValid('2026-12-10 12:00', $s));
    ok(!Schedule::isValid('2026-12-10 12:30', $s));
    ok(!Schedule::isValid('2026-12-09 12:00', $s));
});

test('usage tính đơn đã trả tiền và đơn chờ tiền còn hạn', function () {
    Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
    $o = make_order();
    $used = Schedule::usage();
    eq(1, $used[substr($o['slot_at'], 0, 10)] ?? 0);
    Clock::fix(new DateTimeImmutable('2026-12-10 10:30:00'));
    eq([], Schedule::usage(), 'đơn chờ tiền hết hạn không giữ chỗ');
});

test('ngày nghỉ và giờ đặc biệt: hàm giờ làm theo ngày', function () {
    $def = ['open' => '08:00', 'close' => '21:00', 'cutoff' => '17:00'];
    $special = [
        '2026-12-11' => ['closed' => 1, 'open_time' => null, 'close_time' => null, 'cutoff_time' => null],
        '2026-12-12' => ['closed' => 0, 'open_time' => '10:00', 'close_time' => '15:00', 'cutoff_time' => null],
    ];
    eq(null, Schedule::hoursOf('2026-12-11', $def, $special, []));
    eq(['open' => '10:00', 'close' => '15:00', 'cutoff' => '17:00', 'special' => true], Schedule::hoursOf('2026-12-12', $def, $special, []));
    eq(null, Schedule::hoursOf('2026-12-13', $def, $special, [0]), '13/12/2026 là Chủ nhật, nghỉ hằng tuần');
    eq($def + ['special' => false], Schedule::hoursOf('2026-12-14', $def, $special, [0]));
    $v = slotsAt('2026-12-10 18:00:00', hours: fn ($d) => Schedule::hoursOf($d, $def, $special, []));
    eq('2026-12-12 11:00', $v[0]['value'], 'nghỉ ngày 11 → sớm nhất 12/12 lúc mở 10:00 + 60 phút');
    eq('2026-12-12 15:00', end($v)['value']);
});

test('thời gian chuẩn bị theo số tờ; ngày nghỉ, giờ đặc biệt từ CSDL và cài đặt', function () {
    eq(60 + 2 * 7, Schedule::leadFor(7, 60, 2));
    Settings::set('lead_per_sheet', '30');
    eq('2026-12-10 12:00', Schedule::current(2)[0]['value'], '10:00 + 60 + 2×30 phút');
    App\Db::insert('special_days', ['day' => '2026-12-10', 'closed' => 1, 'note' => 'Nghỉ lễ']);
    ok(!array_filter(Schedule::current(1), fn ($s) => $s['date'] === '2026-12-10'));
    eq(['kind' => 'closed', 'note' => 'Nghỉ lễ'], Schedule::todayNotice());
    App\Db::run("UPDATE special_days SET closed = 0, open_time = '13:00', close_time = '18:00' WHERE day = '2026-12-10'");
    eq('hours', Schedule::todayNotice()['kind']);
    eq('13:00', Schedule::todayNotice()['open']);
    App\Db::run('DELETE FROM special_days');
    eq(null, Schedule::todayNotice());
    Settings::set('closed_weekdays', '4'); // 10/12/2026 là thứ Năm
    eq('closed', Schedule::todayNotice()['kind']);
    eq([4], Schedule::closedWeekdays());
});
