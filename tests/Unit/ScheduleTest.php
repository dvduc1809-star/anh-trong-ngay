<?php
use App\Clock;
use App\Schedule;
use App\Settings;

function slotsAt(string $now, array $used = [], int $qty = 1, int $cap = 300, int $lead = 60, int $days = 2): array
{
    return Schedule::slots(new DateTimeImmutable($now), '08:00', '21:00', '17:00', $lead, $days, $cap, $used, $qty);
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

test('ngày nghỉ, giờ đặc biệt và thứ nghỉ hằng tuần', function () {
    $sp = ['2026-12-10' => ['closed' => true], '2026-12-11' => ['closed' => false, 'open' => '10:00', 'close' => '12:00', 'cutoff' => null]];
    $v = values(Schedule::slots(new DateTimeImmutable('2026-12-10 09:00:00'), '08:00', '21:00', '17:00', 60, 2, 0, [], 1, $sp));
    ok(!array_filter($v, fn ($s) => str_starts_with($s, '2026-12-10')), 'hôm nay nghỉ');
    eq(['2026-12-11 11:00', '2026-12-11 12:00'], array_values(array_filter($v, fn ($s) => str_starts_with($s, '2026-12-11'))), 'giờ đặc biệt 10–12');
    // 2026-12-13 là Chủ nhật
    $v = values(Schedule::slots(new DateTimeImmutable('2026-12-12 18:00:00'), '08:00', '21:00', '17:00', 60, 2, 0, [], 1, [], [7]));
    ok(!array_filter($v, fn ($s) => str_starts_with($s, '2026-12-13')), 'nghỉ Chủ nhật');
    eq('2026-12-14 09:00', $v[0]);
});

test('thời gian chuẩn bị theo số tờ, công suất theo tờ', function () {
    eq(60, Schedule::leadMinutes(50, 2, 5));
    eq('2026-12-10 12:00', values(slotsAt('2026-12-10 10:00:00', lead: Schedule::leadMinutes(60, 10, 6)))[0], '120 phút → 12:00');
    App\Settings::set('lead_minutes', '30');
    App\Settings::set('lead_per_sheet', '10');
    eq('2026-12-10 11:00', Schedule::current(1)[0]['value'], '40 phút');
    eq('2026-12-10 12:00', Schedule::current(8)[0]['value'], '110 phút');
    App\Settings::set('daily_cap_sheets', '10');
    App\Settings::set('lead_per_sheet', '0');
    eq('2026-12-10', Schedule::current(10)[0]['date'], 'vừa đủ công suất');
    eq('2026-12-10', Schedule::current(15)[0]['date'], 'đơn lớn hơn công suất ngày vẫn nhận được vào ngày còn trống');
    make_order([], [[3000, 2000], [3000, 2000], [3000, 2000], [3000, 2000]]); // 2 tờ cho hôm nay
    eq('2026-12-11', Schedule::current(9)[0]['date'], '2 + 9 > 10 tờ: dời sang mai');
    eq('2026-12-11', Schedule::current(15)[0]['date'], 'đơn lớn chỉ nhận vào ngày chưa có đơn');
});

test('usage cộng số tờ ước tính của đơn; thông báo hôm nay', function () {
    $o = make_order([], [[3000, 2000], [3000, 2000], [3000, 2000], [3000, 2000]]); // 4 tấm 10×15 = 2 tờ
    eq(2, (int) $o['sheets_est']);
    eq(2, Schedule::usage()[substr($o['slot_at'], 0, 10)] ?? 0);
    eq(null, Schedule::todayNotice());
    App\Db::run("INSERT INTO special_days (day, closed, open_time, close_time, note) VALUES ('2026-12-10', 0, '13:00', '18:00', 'Chiều mới mở')");
    eq(['closed' => false, 'open' => '13:00', 'close' => '18:00', 'note' => 'Chiều mới mở'], Schedule::todayNotice());
    App\Db::run("UPDATE special_days SET closed = 1 WHERE day = '2026-12-10'");
    eq(true, Schedule::todayNotice()['closed']);
});
