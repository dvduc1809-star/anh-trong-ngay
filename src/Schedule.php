<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/**
 * Tính các khung giờ trả ảnh còn nhận được. Hàm thuần (slots) + phần đọc cài đặt (current).
 * Công suất tính theo số tờ A4 (SPEC 3.6): mỗi đơn chiếm số tờ ước tính bằng thuật toán ghép khổ.
 */
final class Schedule
{
    /** Trạng thái đơn đang chiếm công suất của ngày hẹn. */
    public const BUSY = ['paid', 'printing', 'printed', 'ready', 'shipping', 'review', 'pending_cash'];

    /**
     * @param array<string,int> $usedByDate số tờ đã nhận cho mỗi ngày 'Y-m-d'
     * @param int $needed số tờ của đơn đang đặt
     * @param array<string, array{closed?:bool|int, open?:?string, close?:?string, cutoff?:?string}> $special ngày nghỉ / giờ đặc biệt
     * @param list<int> $closedWeekdays thứ nghỉ hằng tuần (1 = thứ Hai … 7 = Chủ nhật)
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
        int $needed,
        array $special = [],
        array $closedWeekdays = []
    ): array {
        $out = [];
        $leadMinutes = max(0, $leadMinutes);
        for ($d = 0; $d <= max(0, $daysAhead); $d++) {
            $day = $now->setTime(0, 0)->modify("+$d day");
            $date = $day->format('Y-m-d');
            $h = self::hoursFor($date, $open, $close, $cutoff, $special, $closedWeekdays);
            if ($h === null) {
                continue;
            }
            $openAt = self::at($day, $h['open']);
            $closeAt = self::at($day, $h['close']);
            if ($closeAt <= $openAt) {
                continue;
            }
            if ($d === 0 && $now >= self::at($day, $h['cutoff'])) {
                continue;
            }
            $used = $usedByDate[$date] ?? 0;
            // Vượt công suất thì bỏ ngày đó; riêng đơn lớn hơn cả công suất một ngày vẫn nhận vào ngày chưa có đơn nào
            if ($dailyCap > 0 && $used + $needed > $dailyCap && !($used === 0 && $needed > $dailyCap)) {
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

    /**
     * Giờ làm việc của một ngày, hoặc null nếu nghỉ.
     * @return null|array{open:string, close:string, cutoff:string, special:bool, note:?string}
     */
    public static function hoursFor(string $date, string $open, string $close, string $cutoff, array $special, array $closedWeekdays): ?array
    {
        $sp = $special[$date] ?? null;
        if ($sp !== null) {
            if (!empty($sp['closed'])) {
                return null;
            }
            return [
                'open' => ($sp['open'] ?? null) ?: $open,
                'close' => ($sp['close'] ?? null) ?: $close,
                'cutoff' => ($sp['cutoff'] ?? null) ?: $cutoff,
                'special' => true,
                'note' => $sp['note'] ?? null,
            ];
        }
        $wd = (int) (new DateTimeImmutable($date))->format('N');
        if (in_array($wd, $closedWeekdays, true)) {
            return null;
        }
        return ['open' => $open, 'close' => $close, 'cutoff' => $cutoff, 'special' => false, 'note' => null];
    }

    /** Thời gian chuẩn bị (phút) = phút cơ bản + phút mỗi tờ. */
    public static function leadMinutes(int $base, int $perSheet, int $sheets): int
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

    /** Số tờ đã giữ chỗ theo ngày (đơn chờ tiền còn hạn + đơn đã trả tiền chưa xong). */
    public static function usage(): array
    {
        $in = "'" . implode("','", self::BUSY) . "'";
        $rows = Db::all(
            "SELECT DATE(slot_at) d, SUM(sheets_est) q FROM orders
             WHERE slot_at >= ? AND (status IN ($in) OR (status = 'pending' AND expires_at > ?))
             GROUP BY DATE(slot_at)",
            [Clock::now()->format('Y-m-d 00:00:00'), Clock::sql()]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['d']] = (int) $r['q'];
        }
        return $out;
    }

    /** Ngày nghỉ / giờ đặc biệt từ hôm nay trở đi. */
    public static function specials(): array
    {
        $out = [];
        foreach (Db::all('SELECT * FROM special_days WHERE day >= ? ORDER BY day', [Clock::now()->format('Y-m-d')]) as $r) {
            $out[$r['day']] = [
                'closed' => (int) $r['closed'] === 1,
                'open' => $r['open_time'], 'close' => $r['close_time'], 'cutoff' => $r['cutoff_time'], 'note' => $r['note'],
            ];
        }
        return $out;
    }

    /** @return list<int> */
    public static function closedWeekdays(): array
    {
        return array_values(array_filter(array_map('intval', Catalog::csv(Settings::get('closed_weekdays'))), fn ($d) => $d >= 1 && $d <= 7));
    }

    /** @param int $sheets số tờ A4 của đơn đang đặt */
    public static function current(int $sheets): array
    {
        if (Settings::get('accepting') !== '1') {
            return [];
        }
        return self::slots(
            Clock::now(),
            Settings::get('open_time'),
            Settings::get('close_time'),
            Settings::get('cutoff_time'),
            self::leadMinutes(Settings::int('lead_minutes'), Settings::int('lead_per_sheet'), $sheets),
            Settings::int('days_ahead'),
            Settings::int('daily_cap_sheets'),
            self::usage(),
            max(1, $sheets),
            self::specials(),
            self::closedWeekdays()
        );
    }

    /**
     * Thông báo cho hôm nay khi tiệm nghỉ hoặc đổi giờ (hiện ở trang chủ và trang đặt).
     * @return null|array{closed:bool, open:string, close:string, note:?string}
     */
    public static function todayNotice(): ?array
    {
        $date = Clock::now()->format('Y-m-d');
        $h = self::hoursFor($date, Settings::get('open_time'), Settings::get('close_time'), Settings::get('cutoff_time'), self::specials(), self::closedWeekdays());
        if ($h === null) {
            $sp = self::specials()[$date] ?? null;
            return ['closed' => true, 'open' => '', 'close' => '', 'note' => $sp['note'] ?? null];
        }
        return $h['special'] ? ['closed' => false, 'open' => $h['open'], 'close' => $h['close'], 'note' => $h['note']] : null;
    }
}
