<?php

namespace App\Services\MedicalInfoNet;

use Illuminate\Support\Carbon;
use Normalizer;

/**
 * Reads the days off around the new year (12/25-1/9) out of the
 * 医療情報ネット's free-text days off (closures.other), as a bit per day
 * (bit 0 = 12/25 .. bit 15 = 1/9).
 *
 * - Dates and ranges are read as written: "12月30日，12月31日，01月01日",
 *   "12/30～1/3", "12月29日から1月3日まで", "12/30,31,1/1,2,3".
 * - Only when there are none, 年末 counts as 12/31 and 年始, 正月 and
 *   三が日 as 1/1-1/3: the days nearly every facility that lists its dates
 *   is closed on.
 * - What is not surely a whole day off is left out, so the facility stays
 *   open then: a date off for half the day (12/30午後) or listed with its
 *   hours, and any line that speaks of being open (年末年始も診療).
 */
final class YearEndDaysOff
{
    private const int DAYS = 16;

    /** 12/31. */
    private const int YEAR_END = 1 << 6;

    /** 1/1-1/3. */
    private const int NEW_YEAR = 0b111 << 7;

    private const string OPEN = '/診療(?!時間|所|科)|営業(?!所)|開局|開店|開院|通常|除く|除き|以外|休まず|無休/u';

    /** Follows the calendar, which has no days off of its own but 1/1. */
    private const string BY_CALENDAR = '/カレンダー|暦/u';

    private const string DATE = '(?<month>\d{1,2})\s*(?:月|\/)\s*(?<day>\d{1,2})(?!\d)\s*日?';

    private const string RANGE = '(?:\([^()\d]{1,4}\))?\s*(?:~|-|から|より)\s*(?:翌年?|年始|(?:令和|R)?\d{1,4}年)?\s*';

    /**
     * The bit of the day in Japan, or 0 when it is not around the new year.
     */
    public static function bit(Carbon $at): int
    {
        $at = $at->copy()->setTimezone('Asia/Tokyo');

        return self::dateBit($at->month, $at->day);
    }

    public function fromText(?string $text): int
    {
        if ($text === null) {
            return 0;
        }

        $dates = 0;
        $words = 0;

        foreach (preg_split('/[\n。]/u', $this->normalize($text)) ?: [] as $line) {
            if (preg_match(self::OPEN, $line) === 1) {
                continue;
            }

            $dates |= $this->dates($line);

            if (preg_match(self::BY_CALENDAR, $line) === 1) {
                continue;
            }

            $words |= str_contains($line, '年末') ? self::YEAR_END : 0;
            $words |= preg_match('/年始|正月|[三3]が日/u', $line) === 1 ? self::NEW_YEAR : 0;
        }

        return $dates !== 0 ? $dates : $words;
    }

    private function dates(string $line): int
    {
        $bits = 0;
        $offset = 0;

        while (preg_match('/(?<!\d)'.self::DATE.'/u', $line, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $month = (int) $match['month'][0];
            $start = (int) $match['day'][0];
            $offset = $match[0][1] + strlen($match[0][0]);

            do {
                $startIsWhole = ! $this->isHalfDay($line, $offset);
                [$endMonth, $end, $offset] = $this->rangeEnd($line, $offset, $month) ?? [$month, $start, $offset];
                $range = $this->range($month, $start, $endMonth, $end);

                if (! $startIsWhole) {
                    $range &= ~self::dateBit($month, $start);
                }

                if ($this->isHalfDay($line, $offset)) {
                    $range &= ~self::dateBit($endMonth, $end);
                }

                $bits |= $this->hasHours($line, $offset) ? 0 : $range;
                $month = $endMonth;

                // More days of the same month: "12/30,31", "1月1・2・3日", "29日30日".
                $hasMore = preg_match('/\G(?:\s*[,、・.]\s*(\d{1,2})(?![\d月\/:時年週回])\s*日?(?!間)|\s*(\d{1,2})日(?!間))/u', $line, $more, PREG_UNMATCHED_AS_NULL, $offset) === 1;

                if ($hasMore) {
                    $start = (int) ($more[1] ?? $more[2]);
                    $offset += strlen((string) $more[0]);
                }
            } while ($hasMore);
        }

        return $bits;
    }

    /**
     * The end of the range going on at $offset ("～1/3", "から4日"), with the
     * offset after it; null when the date stands alone.
     *
     * @return array{int, int, int}|null month, day, offset
     */
    private function rangeEnd(string $line, int $offset, int $month): ?array
    {
        if (preg_match('/\G\s*(?:午前|午後)?'.self::RANGE.'(?:'.self::DATE.'|(?<same_month>\d{1,2})\s*日)/u', $line, $match, PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            return [(int) ($match['month'] ?? $month), (int) ($match['day'] ?? $match['same_month']), $offset + strlen((string) $match[0])];
        }

        return null;
    }

    private function isHalfDay(string $line, int $offset): bool
    {
        return preg_match('/\G\s*(?:\([^()\d]{1,4}\))?\s*の?\(?(?:午前|午後|AM|PM|昼)/iu', $line, $match, 0, $offset) === 1;
    }

    /**
     * Whether hours follow the date ("12月29日／9:00～13:00"): open then.
     */
    private function hasHours(string $line, int $offset): bool
    {
        return preg_match('/\G\s*(?:\([^()\d]{1,4}\))?[\s\/:は(]*\d{1,2}(?::|時)/u', $line, $match, 0, $offset) === 1;
    }

    /**
     * The bits from one date to another, 0 unless both are around the same
     * new year and in order.
     */
    private function range(int $startMonth, int $start, int $endMonth, int $end): int
    {
        $first = self::dateBit($startMonth, $start);
        $last = self::dateBit($endMonth, $end);

        return $first === 0 || $last < $first ? 0 : ($last << 1) - $first;
    }

    private static function dateBit(int $month, int $day): int
    {
        $index = match ($month) {
            12 => $day - 25,
            1 => $day + 6,
            default => -1,
        };

        return $index >= ($month === 1 ? 7 : 0) && $index < ($month === 12 ? 7 : self::DAYS) ? 1 << $index : 0;
    }

    private function normalize(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;

        return (string) preg_replace(['/[〜∼˜→]/u', '/[‐-―−ー](?=\s*(?:\d|年始|翌))/u', '/[ケヶ](?=日)/u'], ['~', '-', 'が'], $text);
    }
}
