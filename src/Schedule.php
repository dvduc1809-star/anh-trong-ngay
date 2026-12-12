<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/**
 * Khung giờ trả ảnh còn nhận được (SPEC 3.6). slots() là hàm thuần.
 * Công suất tính theo TỜ A4 (daily_cap_sheets); thời gian chuẩn bị = phút cơ bản + phút mỗi tờ.
 * Ngày nghỉ / giờ đặc biệt (bảng special_days) đè lên giờ thường của ngày đó.
 */
final class Schedule
{
    /** Trạng thái đơn đang chiếm công suất của ngày hẹn. */
    public const USING = ['paid', 'printing', 'printed', 'ready', 'review', 'pending_cash'];

    /**
     * @param array<string,int> $usedByDate số tờ đã nhận cho mỗi ngày 'Y-m-d'
     * @param array<string, array{closed:bool, open:?string, close:?string, cutoff:?string}> $special ngày đặc biệt theo 'Y-m-d'
     * @return list<array{value:string, date:string, time:string, day:int}>
     */
    public static function slots(
        DateTimeImmutable $now,
        string $open,
        string $close,
        string $cutoff,
        int $leadMinutes,
        int $daysAhead,
        int $dailyCap,
        array $usedByDate,
        int $sheetsNeeded,
        array $special = []
    ): array {
        $out = [];
        $leadMinutes = max(0, $leadMinutes);
        for ($d = 0; $d <= max(0, $daysAhead); $d++) {
            $day = $now->setTime(0, 0)->modify("+$d day");
            $date = $day->format('Y-m-d');
            $sp = $special[$date] ?? null;
            if ($sp !== null && $sp['closed']) {
                continue;
            }
            $openAt = self::at($day, $sp['open'] ?? null ?: $open);
            $closeAt = self::at($day, $sp['close'] ?? null ?: $close);
            if ($closeAt <= $openAt) {
                continue;
            }
            if ($d === 0 && $now >= self::at($day, $sp['cutoff'] ?? null ?: $cutoff)) {
                continue;
            }
            if ($dailyCap > 0 && ($usedByDate[$date] ?? 0) + $sheetsNeeded > $dailyCap) {
                continue;
            }
            // Giờ sớm nhất: in được từ giờ mở cửa (hoặc từ bây giờ nếu là hôm nay), cộng thời gian chuẩn bị
            $start = $d === 0 ? max($now, $openAt) : $openAt;
            $earliest = $start->modify("+$leadMinutes minutes");
            $t = self::ceilHour($earliest);
            while ($t <= $closeAt) {
                $out[] = ['value' => $t->format('Y-m-d H:i'), 'date' => $date, 'time' => $t->format('H:i'), 'day' => $d];
                $t = $t->modify('+1 hour');
            }
        }
        return $out;
    }

    /** Thời gian chuẩn bị (phút) cho đơn cần $sheets tờ. */
    public static function leadFor(int $base, int $perSheet, int $sheets): int
    {
        return max(0, $base) + max(0, $perSheet) * max(0, $sheets);
    }

    public static function isValid(string $value, array $slots): bool
    {
        foreach ($slots as $s) {
            if ($s['value'] === $value) {
                return true;
            }
        }
        return false;
    }

    private static function at(DateTimeImmutable $day, string $hhmm): DateTimeImmutable
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $hhmm, $m)) {
            throw new \InvalidArgumentException('time ' . $hhmm);
        }
        return $day->setTime((int) $m[1], (int) $m[2]);
    }

    private static function ceilHour(DateTimeImmutable $t): DateTimeImmutable
    {
        $floor = $t->setTime((int) $t->format('H'), 0);
        return $floor < $t ? $floor->modify('+1 hour') : $floor;
    }

    /** Số tờ đã giữ chỗ theo ngày (đơn chờ tiền còn hạn + đơn đã trả tiền chưa giao xong). */
    public static function usage(?int $excludeOrderId = null): array
    {
        $in = "'" . implode("','", self::USING) . "'";
        $rows = Db::all(
            "SELECT DATE(slot_at) d, SUM(sheets) q FROM orders
             WHERE slot_at >= ? AND id <> ? AND (status IN ($in) OR (status = 'pending' AND expires_at > ?))
             GROUP BY DATE(slot_at)",
            [Clock::now()->format('Y-m-d 00:00:00'), $excludeOrderId ?? 0, Clock::sql()]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['d']] = (int) $r['q'];
        }
        return $out;
    }

    /** @return array<string, array{closed:bool, open:?string, close:?string, cutoff:?string, note:?string}> */
    public static function specialDays(): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM special_days WHERE day >= ? ORDER BY day', [Clock::now()->format('Y-m-d')]) as $r) {
            $out[$r['day']] = [
                'closed' => (int) $r['closed'] === 1, 'open' => $r['open_time'] ?: null, 'close' => $r['close_time'] ?: null,
                'cutoff' => $r['cutoff_time'] ?: null, 'note' => $r['note'],
            ];
        }
        return $out;
    }

    public static function current(int $sheetsNeeded, ?int $excludeOrderId = null): array
    {
        if (Settings::get('accepting') !== '1') {
            return [];
        }
        $sheetsNeeded = max(1, $sheetsNeeded);
        return self::slots(
            Clock::now(),
            Settings::get('open_time'),
            Settings::get('close_time'),
            Settings::get('cutoff_time'),
            self::leadFor(Settings::int('lead_minutes'), Settings::int('lead_per_sheet'), $sheetsNeeded),
            Settings::int('days_ahead'),
            Settings::int('daily_cap_sheets'),
            self::usage($excludeOrderId),
            $sheetsNeeded,
            self::specialDays()
        );
    }

    /**
     * Hàm thuần: tiệm có đang mở cửa lúc $now không (giờ thường, hoặc giờ của ngày đặc biệt nếu có).
     * Dùng cho agent (chế độ Tự động chỉ in trong giờ mở cửa) và cảnh báo agent mất kết nối (SPEC 10.2, 12.3).
     * @param null|array{closed:bool, open:?string, close:?string} $special ngày đặc biệt của hôm nay
     */
    public static function isOpen(DateTimeImmutable $now, string $open, string $close, ?array $special = null): bool
    {
        if ($special !== null && $special['closed']) {
            return false;
        }
        $day = $now->setTime(0, 0);
        $openAt = self::at($day, ($special['open'] ?? null) ?: $open);
        $closeAt = self::at($day, ($special['close'] ?? null) ?: $close);
        return $now >= $openAt && $now < $closeAt;
    }

    /** Tiệm đang mở cửa (theo cài đặt và ngày đặc biệt). */
    public static function openNow(): bool
    {
        $now = Clock::now();
        return self::isOpen($now, Settings::get('open_time'), Settings::get('close_time'), self::specialDays()[$now->format('Y-m-d')] ?? null);
    }

    /**
     * Giờ mở / đóng cửa hôm nay (null khi nghỉ).
     * @return null|array{open:string, close:string}
     */
    public static function todayHours(): ?array
    {
        $sp = self::specialDays()[Clock::now()->format('Y-m-d')] ?? null;
        if ($sp !== null && $sp['closed']) {
            return null;
        }
        return ['open' => ($sp['open'] ?? null) ?: Settings::get('open_time'), 'close' => ($sp['close'] ?? null) ?: Settings::get('close_time')];
    }

    /**
     * Thông báo cho trang chủ / trang đặt khi hôm nay nghỉ hoặc đổi giờ (SPEC 3.6).
     * @return null|array{closed:bool, open:string, close:string, note:?string}
     */
    public static function todayNotice(): ?array
    {
        $sp = self::specialDays()[Clock::now()->format('Y-m-d')] ?? null;
        if ($sp === null) {
            return null;
        }
        return [
            'closed' => $sp['closed'], 'open' => $sp['open'] ?? Settings::get('open_time'),
            'close' => $sp['close'] ?? Settings::get('close_time'), 'note' => $sp['note'],
        ];
    }
}
