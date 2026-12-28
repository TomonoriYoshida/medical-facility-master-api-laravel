<?php

namespace Tests\Unit\Services\MedicalInfoNet;

use App\Services\MedicalInfoNet\YearEndDaysOff;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class YearEndDaysOffTest extends TestCase
{
    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('texts')]
    public function test_the_days_off_around_the_new_year_are_read_from_the_free_text(?string $text, array $expected): void
    {
        $daysOff = (new YearEndDaysOff)->fromText($text);

        $this->assertSame($expected, $this->dates($daysOff));
    }

    /**
     * @return array<string, array{string|null, list<string>}>
     */
    public static function texts(): array
    {
        $usual = ['12-30', '12-31', '01-01', '01-02', '01-03'];

        return [
            'nothing' => [null, []],
            'dates, with others of the year' => ['01月01日，01月02日，01月03日，08月13日，12月30日，12月31日', $usual],
            'dates separated by spaces' => ['1月1日 1月2日 8月15日 12月31日', ['12-31', '01-01', '01-02']],
            'full-width range' => ['年末年始（１２／３０～１／３）、お盆（８／１３～８／１５）', $usual],
            'range in words, on its own line' => ["盆休み\n年末年始（12月30日から1月3日まで）", $usual],
            'range with years' => ['令和8年12月30日から令和9年1月3日まで', $usual],
            'range with weekdays' => ['12/30(水)-翌年1/3(日)', $usual],
            'range within a month' => ['年始1月1日から4日まで', ['01-01', '01-02', '01-03', '01-04']],
            'days after a month' => ['12/30,31,1/1,2,3、8/13,14', $usual],
            'days after a month without separators' => ['12月30日31日・1月1日2日3日', $usual],
            'to the ends of the days kept' => ['12月20日，12月25日，1月9日，1月10日', ['12-25', '01-09']],
            'no dates' => ['GW、お盆、年末年始', ['12-31', '01-01', '01-02', '01-03']],
            'new year only' => ['正月三が日', ['01-01', '01-02', '01-03']],
            'dates over words' => ["年末年始\n12月31日，1月1日", ['12-31', '01-01']],
            'half day at the start of a range' => ['12/30午後～1/3', ['12-31', '01-01', '01-02', '01-03']],
            'half day alone' => ['12月30日（水）午後、12月31日', ['12-31']],
            'hours on the date' => ["12月29日／9：00～13：00\n12月31日", ['12-31']],
            'open' => ['年末年始も診療', []],
            'open on the dates' => ["12/30～1/3は営業\n1/4", ['01-04']],
            'by the calendar' => ['年末年始はカレンダー通り', []],
            'dates beside another by the calendar' => ['GWはカレンダー通り、12/31～1/1', ['12-31', '01-01']],
            'other days off' => ['GW、お盆（8/13～8/15）、11月2日、2/1、21/1', []],
            'range not around the new year' => ['1/3～12/28', []],
        ];
    }

    public function test_the_date_is_the_one_in_japan(): void
    {
        // 15:00Z is midnight in Japan.
        $this->assertSame(['12-31'], $this->dates(YearEndDaysOff::bit(Carbon::parse('2026-12-30T15:00:00Z'))));
        $this->assertSame(0, YearEndDaysOff::bit(Carbon::parse('2026-12-24T14:59:59Z')));
        $this->assertSame(0, YearEndDaysOff::bit(Carbon::parse('2027-01-09T15:00:00Z')));
    }

    /**
     * The dates of the bits, from 12/25 (bit 0) to 1/9 (bit 15).
     *
     * @return list<string>
     */
    private function dates(int $bits): array
    {
        $dates = [];

        for ($bit = 0; $bit < 16; $bit++) {
            if (($bits >> $bit & 1) === 1) {
                $dates[] = Carbon::create(2026, 12, 25)->addDays($bit)->format('m-d');
            }
        }

        return $dates;
    }
}
