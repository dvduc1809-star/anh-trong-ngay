<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/** Tính các khung giờ trả ảnh còn nhận được. Hàm thuần. */
final class Schedule
{
    /**
     * @param array<string,int> $usedByDate số tấm đã nhận cho mỗi ngày 'Y-m-d'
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
        int $qtyNeeded
    ): array {
        $out = [];
        $leadMinutes = max(0, $leadMinutes);
        for ($d = 0; $d <= max(0, $daysAhead); $d++) {
            $day = $now->setTime(0, 0)->modify("+$d day");
            $date = $day->format('Y-m-d');
            $openAt = self::at($day, $open);
            $closeAt = self::at($day, $close);
            if ($closeAt <= $openAt) {
                continue;
            }
            if ($d === 0 && $now >= self::at($day, $cutoff)) {
                continue;
            }
            if ($dailyCap > 0 && ($usedByDate[$date] ?? 0) + $qtyNeeded > $dailyCap) {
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

    /** Số tấm đã giữ chỗ theo ngày (đơn chờ tiền còn hạn + đơn đã trả tiền chưa xong). */
    public static function usage(): array
    {
        $rows = Db::all(
            "SELECT DATE(slot_at) d, SUM(qty_total) q FROM orders
             WHERE slot_at >= ? AND (status IN ('paid','printing','ready','review') OR (status = 'pending' AND expires_at > ?))
             GROUP BY DATE(slot_at)",
            [Clock::now()->format('Y-m-d 00:00:00'), Clock::sql()]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['d']] = (int) $r['q'];
        }
        return $out;
    }

    public static function current(int $qtyNeeded): array
    {
        if (Settings::get('accepting') !== '1') {
            return [];
        }
        return self::slots(
            Clock::now(),
            Settings::get('open_time'),
            Settings::get('close_time'),
            Settings::get('cutoff_time'),
            Settings::int('lead_minutes'),
            Settings::int('days_ahead'),
            Settings::int('daily_cap'),
            self::usage(),
            $qtyNeeded
        );
    }
}
