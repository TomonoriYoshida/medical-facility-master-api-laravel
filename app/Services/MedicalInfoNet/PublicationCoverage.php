<?php

namespace App\Services\MedicalInfoNet;

use App\Enums\InstitutionType;
use App\Models\MedicalInfoNetLocation;
use App\Services\Rhb\RhbScope;
use stdClass;

/**
 * How many facilities the imported 医療情報ネット holds, and how many of them
 * have each item served from it, per institution type and prefecture.
 * Comparing two publications tells a truncated file or a renamed column,
 * which reads as empty, from the ordinary turnover (mass_loss in
 * config/medical_info_net.php).
 */
final class PublicationCoverage
{
    private const array ITEMS = [
        'facilities' => 'COUNT(*)',
        'positions' => 'COUNT(medical_info_net_locations.latitude)',
        'hours' => 'COUNT(medical_info_net_schedules.source_id)',
        'days off' => 'COUNT(medical_info_net_locations.closures)',
        'free-text days off' => "COALESCE(SUM(JSON_TYPE(JSON_EXTRACT(medical_info_net_locations.closures, '$.other')) = 'STRING'), 0)",
        'name readings' => 'COUNT(medical_info_net_locations.name_kana)',
        'websites' => 'COUNT(medical_info_net_locations.website_url)',
    ];

    public function __construct(private readonly RhbScope $scope) {}

    /**
     * The counts now in the tables.
     *
     * @return array<string, array<string, int>> "institution type-prefecture" => item => facilities
     */
    public function counts(): array
    {
        $query = MedicalInfoNetLocation::query()
            ->leftJoin('medical_info_net_schedules', 'medical_info_net_schedules.source_id', '=', 'medical_info_net_locations.source_id')
            ->selectRaw('institution_type, LEFT(municipality_code, 2) AS prefecture_code')
            ->groupByRaw('institution_type, LEFT(municipality_code, 2)');

        foreach (array_values(self::ITEMS) as $index => $expression) {
            $query->selectRaw("{$expression} AS item_{$index}");
        }

        $counts = [];

        /** @var stdClass $row */
        foreach ($query->toBase()->get() as $row) {
            foreach (array_keys(self::ITEMS) as $index => $item) {
                $counts["{$row->institution_type}-{$row->prefecture_code}"][$item] = (int) $row->{"item_{$index}"};
            }
        }

        return $counts;
    }

    /**
     * What $after lacks of $before beyond the ordinary turnover, worded for
     * an error message. Prefectures no longer in scope are left out.
     *
     * @param  array<string, array<string, int>>  $before
     * @param  array<string, array<string, int>>  $after
     * @return list<string>
     */
    public function massLosses(array $before, array $after): array
    {
        $losses = [];

        foreach ($before as $group => $items) {
            [$institutionType, $prefectureCode] = explode('-', $group);

            if (! $this->scope->includesPrefecture($prefectureCode)) {
                continue;
            }

            foreach ($items as $item => $count) {
                $left = $after[$group][$item] ?? 0;
                $lost = $count - $left;

                if ($lost > config()->integer('medical_info_net.mass_loss.count') && $lost > $count * config()->float('medical_info_net.mass_loss.ratio')) {
                    $losses[] = InstitutionType::from((int) $institutionType)->name." in prefecture {$prefectureCode}: {$item} {$count} -> {$left}";
                }
            }
        }

        return $losses;
    }
}
