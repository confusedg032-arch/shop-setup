<?php
declare(strict_types=1);

namespace App\Dashboard;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The dates behind one dashboard answer. Days start and end at midnight in the SHOP's time zone and are converted to UTC for the
 * queries (the database stores UTC). The previous period has the same number of days and ends where this one starts.
 *   today = the shop's today              (previous: yesterday)
 *   7d    = today and the 6 days before   (previous: the 7 days before that)
 *   30d   = today and the 29 days before  (previous: the 30 days before that)
 * Ranges are half open: created_at >= start AND created_at < end.
 */
final class Range
{
    public const KEYS = ['today', '7d', '30d'];
    private const DAYS = ['today' => 1, '7d' => 7, '30d' => 30];

    public readonly DateTimeImmutable $start;
    public readonly DateTimeImmutable $end;
    public readonly DateTimeImmutable $prevStart;
    public readonly DateTimeImmutable $prevEnd;

    /** @throws \InvalidArgumentException for an unknown range */
    public function __construct(public readonly string $key, public readonly DateTimeZone $tz, ?DateTimeImmutable $now = null)
    {
        if (!isset(self::DAYS[$key])) {
            throw new \InvalidArgumentException('Unknown range.');
        }
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($tz);
        $days = self::DAYS[$key];
        $today = $now->setTime(0, 0);
        $this->start = $today->modify('-' . ($days - 1) . ' days')->setTime(0, 0);
        $this->end = $today->modify('+1 day')->setTime(0, 0);
        $this->prevStart = $this->start->modify("-$days days")->setTime(0, 0);
        $this->prevEnd = $this->start;
    }

    public function days(): int
    {
        return self::DAYS[$this->key];
    }

    /** The chart is per hour for "today" and per day otherwise. */
    public function hourly(): bool
    {
        return $this->key === 'today';
    }

    /** A moment as the database stores it: UTC, "Y-m-d H:i:s". */
    public static function utc(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * The chart buckets in order. Each has the UTC start (a bucket ends where the next starts; the last ends at $end), a short label and,
     * for day buckets, the shop-local date. Hours are counted from local midnight, so a day with a clock change has 23 or 25 of them.
     * @return array<int,array{start:string,label:string,date:?string}>
     */
    public function buckets(): array
    {
        $out = [];
        if ($this->hourly()) {
            $end = $this->end->getTimestamp();
            for ($t = $this->start->getTimestamp(); $t < $end; $t += 3600) {
                $local = (new DateTimeImmutable('@' . $t))->setTimezone($this->tz);
                $out[] = ['start' => gmdate('Y-m-d H:i:s', $t), 'label' => $local->format('H:i'), 'date' => null];
            }
            return $out;
        }
        for ($i = 0; $i < $this->days(); $i++) {
            $s = $this->start->modify("+$i days")->setTime(0, 0);
            $out[] = ['start' => self::utc($s), 'label' => $s->format('j M'), 'date' => $s->format('Y-m-d')];
        }
        return $out;
    }
}
