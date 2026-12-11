<?php
use App\Clock;
use App\Schedule;
use App\Settings;

function slotsAt(string $now, array $used = [], int $sheets = 1, int $cap = 100, int $lead = 60, int $days = 2, array $special = []): array
{
    return Schedule::slots(new DateTimeImmutable($now), '08:00', '21:00', '17:00', $lead, $days, $cap, $used, $sheets, $special);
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

test('T10 · ngày đủ công suất (số tờ A4) bị dời sang ngày sau', function () {
    $v = values(slotsAt('2026-12-10 10:00:00', ['2026-12-10' => 95], 10, 100));
    eq('2026-12-11 09:00', $v[0]);
    $v2 = values(slotsAt('2026-12-10 10:00:00', ['2026-12-10' => 90], 10, 100));
    eq('2026-12-10 11:00', $v2[0], 'vừa đủ 100 tờ vẫn nhận');
});

test('SPEC 3.6 · thời gian chuẩn bị = phút cơ bản + phút mỗi tờ', function () {
    eq(60, Schedule::leadFor(40, 2, 10));
    eq('2026-12-10 12:00', values(slotsAt('2026-12-10 10:00:00', [], 10, 100, Schedule::leadFor(40, 5, 10)))[0], '10:00 + 90 phút → 12:00');
    Settings::set('lead_minutes', '30');
    Settings::set('lead_per_sheet', '20');
    eq('2026-12-10 12:00', Schedule::current(4)[0]['value'], '10:00 + 30 + 4×20 = 11:50 → 12:00');
});

test('SPEC 3.6 · ngày nghỉ và giờ đặc biệt', function () {
    $sp = ['2026-12-11' => ['closed' => true, 'open' => null, 'close' => null, 'cutoff' => null],
           '2026-12-12' => ['closed' => false, 'open' => '10:00', 'close' => '13:00', 'cutoff' => null]];
    $s = slotsAt('2026-12-10 18:00:00', [], 1, 100, 60, 2, $sp);
    eq(['2026-12-12 11:00', '2026-12-12 12:00', '2026-12-12 13:00'], values($s), 'ngày 11 nghỉ, ngày 12 mở 10–13 giờ');
    $s = slotsAt('2026-12-10 11:30:00', [], 1, 100, 60, 0, ['2026-12-10' => ['closed' => false, 'open' => null, 'close' => null, 'cutoff' => '11:00']]);
    eq([], $s, 'giờ chốt đặc biệt 11:00 đã qua');
    App\Db::run("INSERT INTO special_days (day, closed, note) VALUES ('2026-12-10', 1, 'Nghỉ lễ')");
    eq([], array_filter(Schedule::current(1), fn ($x) => $x['date'] === '2026-12-10'));
    eq(['closed' => true, 'open' => '08:00', 'close' => '21:00', 'note' => 'Nghỉ lễ'], Schedule::todayNotice());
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

test('usage tính số tờ của đơn đã trả tiền và đơn chờ tiền còn hạn', function () {
    Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
    $o = make_order(['lines' => fn ($ph) => [['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 7]]]);
    $used = Schedule::usage();
    eq(3, $used[substr($o['slot_at'], 0, 10)] ?? 0, '7 tấm 10×15 = 3 tờ A4');
    eq([], Schedule::usage((int) $o['id']), 'bỏ qua chính đơn đó');
    Clock::fix(new DateTimeImmutable('2026-12-10 10:30:00'));
    eq([], Schedule::usage(), 'đơn chờ tiền hết hạn không giữ chỗ');
});
