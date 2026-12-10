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
