<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/**
 * Khung giờ trả ảnh còn nhận được. Công suất tính theo tờ A4 (SPEC 3.6).
 * Phần tính toán là hàm thuần; current()/usage()/dayHours() đọc cài đặt và CSDL.
 */
final class Schedule
{
    /**
     * @param callable(string):?array{open:string,close:string,cutoff:string} $hours giờ làm của một ngày 'Y-m-d' (null = nghỉ)
     * @param int $leadMinutes thời gian chuẩn bị của đơn này (đã gồm phút theo số tờ)
     * @param int $dailyCap công suất mỗi ngày (tờ A4); 0 = không giới hạn
     * @param array<string,int> $usedByDate số tờ đã nhận cho mỗi ngày
     * @param int $sheetsNeeded số tờ của đơn này
     * @return list<array{value:string, date:string, time:string, day:int}>
     */
    public static function slots(
        DateTimeImmutable $now,
        callable $hours,
        int $leadMinutes,
        int $daysAhead,
        int $dailyCap,
        array $usedByDate,
        int $sheetsNeeded
    ): array {
        $out = [];
        $leadMinutes = max(0, $leadMinutes);
        for ($d = 0; $d <= max(0, $daysAhead); $d++) {
            $day = $now->setTime(0, 0)->modify("+$d day");
            $date = $day->format('Y-m-d');
            $h = $hours($date);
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

    /**
     * Giờ làm của một ngày. Hàm thuần.
     * @param array{open:string,close:string,cutoff:string} $defaults giờ thường
     * @param array<string, array{closed:int|string, open_time:?string, close_time:?string, cutoff_time:?string}> $special theo ngày 'Y-m-d'
     * @param list<int> $closedWeekdays thứ nghỉ hằng tuần (0 = Chủ nhật … 6 = Thứ bảy)
     * @return null|array{open:string,close:string,cutoff:string,special:bool}
     */
    public static function hoursOf(string $date, array $defaults, array $special, array $closedWeekdays): ?array
    {
        $sp = $special[$date] ?? null;
        if ($sp !== null) {
            if ((int) $sp['closed'] === 1) {
                return null;
            }
            return [
                'open' => $sp['open_time'] ?: $defaults['open'],
                'close' => $sp['close_time'] ?: $defaults['close'],
                'cutoff' => $sp['cutoff_time'] ?: $defaults['cutoff'],
                'special' => true,
            ];
        }
        $w = (int) (new DateTimeImmutable($date))->format('w');
        if (in_array($w, $closedWeekdays, true)) {
            return null;
        }
        return $defaults + ['special' => false];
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

    /** Thời gian chuẩn bị của đơn: phút cơ bản + phút mỗi tờ. */
    public static function leadFor(int $sheets, int $baseMinutes, int $perSheet): int
    {
        return max(0, $baseMinutes) + max(0, $perSheet) * max(0, $sheets);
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

    /** Trạng thái đơn đang giữ công suất. */
    public const HOLDING = ['review', 'paid', 'printing', 'printed', 'ready', 'shipping'];

    /** Số tờ đã giữ chỗ theo ngày (đơn chờ tiền còn hạn + đơn đã trả tiền chưa xong). */
    public static function usage(): array
    {
        $in = "'" . implode("','", self::HOLDING) . "'";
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

    /** Hàm giờ làm theo ngày, đọc từ cài đặt và bảng special_days. @return callable(string):?array */
    public static function hoursReader(): callable
    {
        $defaults = ['open' => Settings::get('open_time'), 'close' => Settings::get('close_time'), 'cutoff' => Settings::get('cutoff_time')];
        $special = [];
        $from = Clock::now()->modify('-1 day')->format('Y-m-d');
        foreach (Db::all('SELECT * FROM special_days WHERE day >= ? ORDER BY day LIMIT 400', [$from]) as $r) {
            $special[$r['day']] = $r;
        }
        $closed = self::closedWeekdays();
        return fn (string $date): ?array => self::hoursOf($date, $defaults, $special, $closed);
    }

    /** @return list<int> */
    public static function closedWeekdays(): array
    {
        $out = [];
        foreach (explode(',', Settings::get('closed_weekdays')) as $d) {
            $d = trim($d);
            if ($d !== '' && ctype_digit($d) && (int) $d <= 6) {
                $out[] = (int) $d;
            }
        }
        return array_values(array_unique($out));
    }

    /** Khung giờ còn nhận cho một đơn cần $sheets tờ A4. */
    public static function current(int $sheets): array
    {
        if (Settings::get('accepting') !== '1') {
            return [];
        }
        return self::slots(
            Clock::now(),
            self::hoursReader(),
            self::leadFor($sheets, Settings::int('lead_minutes'), Settings::int('lead_per_sheet')),
            Settings::int('days_ahead'),
            Settings::int('daily_cap_sheets'),
            self::usage(),
            $sheets
        );
    }

    /**
     * Thông báo hôm nay cho trang chủ / trang đặt: nghỉ, hoặc giờ khác thường.
     * @return null|array{kind:string, open?:string, close?:string, note:string}
     */
    public static function todayNotice(): ?array
    {
        $today = Clock::now()->format('Y-m-d');
        $h = self::hoursReader()($today);
        $note = (string) (Db::value('SELECT note FROM special_days WHERE day = ?', [$today]) ?? '');
        if ($h === null) {
            return ['kind' => 'closed', 'note' => $note];
        }
        if ($h['special']) {
            return ['kind' => 'hours', 'open' => $h['open'], 'close' => $h['close'], 'note' => $note];
        }
        return null;
    }
}
