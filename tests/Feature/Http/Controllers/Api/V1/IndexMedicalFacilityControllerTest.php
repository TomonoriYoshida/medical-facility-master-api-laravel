<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\DepartmentBaseCategory;
use App\Enums\GeocodeLevel;
use App\Enums\InstitutionType;
use App\Enums\MedicalFacilityStatus;
use App\Enums\RhbBureau;
use App\Models\KanjiVariant;
use App\Models\MedicalFacility;
use App\Models\MedicalFacilityOpeningPeriod;
use App\Models\Municipality;
use App\Models\PublicHoliday;
use App\Services\MedicalInfoNet\OpeningPeriods;
use ArrayObject;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class IndexMedicalFacilityControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_paginated_facilities_with_enum_codes_and_japanese_labels(): void
    {
        $facility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'status' => MedicalFacilityStatus::Active,
            'bureau_code' => RhbBureau::Hokkaido,
        ]);

        $response = $this->getJson('/api/v1/medical-facilities');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $facility->id);
        $response->assertJsonPath('data.0.institution_type', ['code' => 1, 'label' => '病院']);
        $response->assertJsonPath('data.0.status', ['code' => 1, 'label' => '指定中']);
        $response->assertJsonPath('data.0.bureau', ['code' => 1, 'label' => '北海道厚生局']);
    }

    public function test_facilities_carry_their_municipality_and_can_be_filtered_by_it(): void
    {
        Municipality::factory()->create(['code' => '13101', 'prefecture_code' => '13', 'name' => '千代田区']);
        Municipality::factory()->create(['code' => '13102', 'prefecture_code' => '13', 'name' => '中央区']);
        $chiyoda = MedicalFacility::factory()->create(['prefecture_code' => '13', 'address' => '千代田区神田駿河台２丁目']);
        MedicalFacility::factory()->create(['prefecture_code' => '13', 'address' => '中央区銀座１丁目']);
        $unknown = MedicalFacility::factory()->create(['prefecture_code' => '13', 'address' => '存在しない市']);

        $response = $this->getJson('/api/v1/medical-facilities?municipality_code=13101');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $chiyoda->id);
        $response->assertJsonPath('data.0.municipality', ['code' => '13101', 'label' => '千代田区']);
        $this->assertNull($this->getJson("/api/v1/medical-facilities/{$unknown->id}")->json('data.municipality'));
    }

    public function test_nearby_search_returns_facilities_within_the_radius_nearest_first(): void
    {
        $tokyoStation = ['latitude' => 35.681236, 'longitude' => 139.767125];
        $far = MedicalFacility::factory()->create(['latitude' => 35.689592, 'longitude' => 139.691301, 'geocode_level' => GeocodeLevel::Block]);
        $near = MedicalFacility::factory()->create(['latitude' => 35.681500, 'longitude' => 139.767500, 'geocode_level' => GeocodeLevel::Residence]);
        $middle = MedicalFacility::factory()->create(['latitude' => 35.676000, 'longitude' => 139.763000, 'geocode_level' => GeocodeLevel::Town]);
        MedicalFacility::factory()->create(['latitude' => null, 'longitude' => null]);

        $response = $this->getJson('/api/v1/medical-facilities?'.http_build_query([...$tokyoStation, 'radius' => 1000]));

        $response->assertOk();
        $this->assertSame([$near->id, $middle->id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('data.0.location', ['latitude' => 35.6815, 'longitude' => 139.7675, 'level' => ['code' => 1, 'label' => '住居']]);
        $this->assertEqualsWithDelta(45, $response->json('data.0.distance'), 5);

        $wider = $this->getJson('/api/v1/medical-facilities?'.http_build_query([...$tokyoStation, 'radius' => 10000]));
        $this->assertSame([$near->id, $middle->id, $far->id], array_column($wider->json('data'), 'id'));
    }

    public function test_nearby_search_honors_an_explicit_sort(): void
    {
        $older = MedicalFacility::factory()->create(['latitude' => 35.676000, 'longitude' => 139.763000, 'geocode_level' => GeocodeLevel::Town, 'designated_on' => '2000-01-01']);
        $newer = MedicalFacility::factory()->create(['latitude' => 35.681500, 'longitude' => 139.767500, 'geocode_level' => GeocodeLevel::Town, 'designated_on' => '2020-01-01']);

        $response = $this->getJson('/api/v1/medical-facilities?latitude=35.681236&longitude=139.767125&sort=designated_on');

        $this->assertSame([$older->id, $newer->id], array_column($response->json('data'), 'id'));
    }

    public function test_distance_is_only_returned_for_nearby_search(): void
    {
        MedicalFacility::factory()->create();

        $this->getJson('/api/v1/medical-facilities')->assertOk()->assertJsonMissingPath('data.0.distance');
    }

    public function test_latitude_and_longitude_must_be_given_together_and_within_japan(): void
    {
        $this->getJson('/api/v1/medical-facilities?latitude=35.68')->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->getJson('/api/v1/medical-facilities?latitude=0&longitude=0')->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->getJson('/api/v1/medical-facilities?latitude=35.68&longitude=139.76&radius=50001')->assertUnprocessable()->assertJsonValidationErrors('radius');
    }

    public function test_municipality_code_must_be_five_digits(): void
    {
        $this->getJson('/api/v1/medical-facilities?municipality_code=131')->assertUnprocessable();
    }

    public function test_a_returned_enum_code_can_be_fed_back_as_the_corresponding_filter(): void
    {
        $clinic = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Clinic,
            'bureau_code' => RhbBureau::Tohoku,
            'department_categories' => [DepartmentBaseCategory::Dermatology],
        ]);
        MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'bureau_code' => RhbBureau::Hokkaido,
            'department_categories' => [DepartmentBaseCategory::Surgery],
        ]);

        $shown = $this->getJson("/api/v1/medical-facilities/{$clinic->id}")->json('data');

        $response = $this->getJson('/api/v1/medical-facilities?'.http_build_query([
            'institution_type' => $shown['institution_type']['code'],
            'status' => $shown['status']['code'],
            'bureau_code' => $shown['bureau']['code'],
            'department_category' => $shown['department_categories'][0]['code'],
        ]));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $clinic->id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPrefectureCodeProvider(): array
    {
        return [
            'zero' => ['00'],
            'above 47' => ['48'],
            'non-numeric' => ['ab'],
            'single digit' => ['1'],
        ];
    }

    #[DataProvider('invalidPrefectureCodeProvider')]
    public function test_returns_422_when_prefecture_code_is_not_a_valid_jis_code(string $prefectureCode): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?prefecture_code='.$prefectureCode);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('prefecture_code');
    }

    public function test_response_includes_attribution_meta_for_all_eight_bureaus(): void
    {
        MedicalFacility::factory()->create();

        $response = $this->getJson('/api/v1/medical-facilities');

        $response->assertOk();
        $response->assertJsonPath('meta.attribution.address_source.url', 'https://www.digital.go.jp/policies/base_registry_address');
        $response->assertJsonPath('meta.attribution.medical_info_net_source.url', 'https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/kenkou_iryou/iryou/newpage_43373.html');
        $response->assertJsonPath('meta.attribution.national_land_source.url', 'https://nlftp.mlit.go.jp/ksj/gml/datalist/KsjTmplt-P04-2020.html');
        $response->assertJsonPath('meta.attribution.notice', '本APIのデータは、各地方厚生局が公開する「保険医療機関・保険薬局の指定一覧」を加工して作成しています。');
        $response->assertJsonCount(8, 'meta.attribution.sources');
        $response->assertJsonPath('meta.attribution.sources.0.bureau', '北海道厚生局');
        $response->assertJsonPath('meta.attribution.license.name', '公共データ利用規約（第1.0版）');
        $response->assertJsonPath('meta.attribution.license.url', 'https://www.digital.go.jp/resources/open_data/public_data_license_v1.0');
        $response->assertJsonPath('meta.attribution.disclaimer', 'データの正確性・完全性は保証しません。最新かつ正確な情報は、各地方厚生局の公表資料を確認してください。');
    }

    public function test_filters_by_prefecture_code(): void
    {
        $matching = MedicalFacility::factory()->create(['prefecture_code' => '01']);
        MedicalFacility::factory()->create(['prefecture_code' => '13']);

        $response = $this->getJson('/api/v1/medical-facilities?prefecture_code=01');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_filters_by_institution_type(): void
    {
        $matching = MedicalFacility::factory()->create(['institution_type' => InstitutionType::Pharmacy]);
        MedicalFacility::factory()->create(['institution_type' => InstitutionType::Hospital]);

        $response = $this->getJson('/api/v1/medical-facilities?institution_type='.InstitutionType::Pharmacy->value);

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_filters_by_status(): void
    {
        $matching = MedicalFacility::factory()->create(['status' => MedicalFacilityStatus::Suspended]);
        MedicalFacility::factory()->create(['status' => MedicalFacilityStatus::Active]);

        $response = $this->getJson('/api/v1/medical-facilities?status='.MedicalFacilityStatus::Suspended->value);

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_filters_by_bureau_code(): void
    {
        $matching = MedicalFacility::factory()->create(['bureau_code' => RhbBureau::Kyushu]);
        MedicalFacility::factory()->create(['bureau_code' => RhbBureau::Hokkaido]);

        $response = $this->getJson('/api/v1/medical-facilities?bureau_code='.RhbBureau::Kyushu->value);

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_filters_by_department_category(): void
    {
        $matching = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Clinic,
            'department_categories' => [DepartmentBaseCategory::Cardiology],
        ]);
        MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Clinic,
            'department_categories' => [DepartmentBaseCategory::Dermatology],
        ]);

        $response = $this->getJson('/api/v1/medical-facilities?department_category='.DepartmentBaseCategory::Cardiology->value);

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_search_matches_facility_name_across_itaiji_variants(): void
    {
        KanjiVariant::create([
            'variant_character' => '髙',
            'canonical_character' => '高',
            'source' => 'manual',
        ]);
        $matching = MedicalFacility::factory()->create(['name' => '髙橋病院']);
        MedicalFacility::factory()->create(['name' => '山田病院']);

        $response = $this->getJson('/api/v1/medical-facilities?q='.urlencode('高橋'));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_search_matches_address_ignoring_full_width_digit_differences(): void
    {
        $matching = MedicalFacility::factory()->create(['address' => '世田谷区池尻１５７ー１']);
        MedicalFacility::factory()->create(['address' => '中央区銀座1丁目']);

        $response = $this->getJson('/api/v1/medical-facilities?q='.urlencode('157-1'));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function separatedWordsProvider(): array
    {
        return [
            'half-width space' => ['札幌 眼科'],
            'full-width space' => ['札幌　眼科'],
            'repeated and surrounding spaces' => ['  札幌 　 眼科  '],
        ];
    }

    #[DataProvider('separatedWordsProvider')]
    public function test_search_with_several_words_requires_each_in_the_name_or_address(string $term): void
    {
        $matching = MedicalFacility::factory()->create(['name' => '中央眼科', 'address' => '札幌市中央区北1条']);
        MedicalFacility::factory()->create(['name' => '中央眼科', 'address' => '函館市本町']);
        MedicalFacility::factory()->create(['name' => '札幌内科', 'address' => '札幌市北区']);

        $response = $this->getJson('/api/v1/medical-facilities?q='.urlencode($term));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_search_words_may_all_be_in_the_name(): void
    {
        $matching = MedicalFacility::factory()->create(['name' => '札幌中央眼科', 'address' => '石狩市花川']);

        $response = $this->getJson('/api/v1/medical-facilities?q='.urlencode('眼科 札幌'));

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_returns_422_for_more_than_five_search_words(): void
    {
        $this->getJson('/api/v1/medical-facilities?q='.urlencode('a b c d e'))->assertOk();
        $this->getJson('/api/v1/medical-facilities?q='.urlencode('a b c d e f'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function likeMetacharacterProvider(): array
    {
        return [
            'percent' => ['%', '100%クリニック'],
            'underscore' => ['_', 'A_B病院'],
            'backslash' => ['\\', 'C\\D病院'],
            'full-width percent (normalized to %)' => ['％', '100%クリニック'],
            'full-width underscore (normalized to _)' => ['＿', 'A_B病院'],
        ];
    }

    #[DataProvider('likeMetacharacterProvider')]
    public function test_search_treats_like_metacharacters_literally(string $term, string $matchingName): void
    {
        $matching = MedicalFacility::factory()->create(['name' => $matchingName, 'address' => '札幌市中央区']);
        MedicalFacility::factory()->create(['name' => '山田病院', 'address' => '札幌市北区']);

        $response = $this->getJson('/api/v1/medical-facilities?q='.urlencode($term));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_underscore_does_not_match_an_arbitrary_single_character(): void
    {
        MedicalFacility::factory()->create(['name' => 'AXB病院', 'address' => '札幌市中央区']);

        $response = $this->getJson('/api/v1/medical-facilities?q='.urlencode('A_B'));

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUtf8SearchTermProvider(): array
    {
        return [
            'lone invalid byte' => ['%FF'],
            'truncated multibyte character' => ['%E3%81'],
        ];
    }

    /**
     * Invalid UTF-8 used to reach AddressNormalizer, whose preg_replace()
     * returns null for it, and surface as a 500 TypeError.
     */
    #[DataProvider('invalidUtf8SearchTermProvider')]
    public function test_returns_422_when_q_is_not_valid_utf8(string $encodedTerm): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?q='.$encodedTerm);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('q');
    }

    public function test_search_total_is_reused_for_an_hour(): void
    {
        MedicalFacility::factory()->create(['name' => '札幌眼科']);
        $this->getJson('/api/v1/medical-facilities?q='.urlencode('眼科'))->assertJsonPath('meta.total', 1);
        MedicalFacility::factory()->create(['name' => '旭川眼科']);

        $cached = $this->getJson('/api/v1/medical-facilities?q='.urlencode('眼科'));

        $cached->assertJsonPath('meta.total', 1);
        $cached->assertJsonCount(2, 'data');

        $this->travel(61)->minutes();

        $this->getJson('/api/v1/medical-facilities?q='.urlencode('眼科'))->assertJsonPath('meta.total', 2);
    }

    public function test_paging_or_resorting_a_search_reuses_its_total(): void
    {
        MedicalFacility::factory()->count(3)->create(['name' => '眼科クリニック']);
        $this->getJson('/api/v1/medical-facilities?per_page=1&q='.urlencode('眼科'));
        $countQueries = $this->countQueries();

        $response = $this->getJson('/api/v1/medical-facilities?per_page=1&page=2&sort=-updated_at&q='.urlencode('眼科'));

        $response->assertOk();
        $response->assertJsonPath('meta.total', 3);
        $this->assertSame([], $countQueries->getArrayCopy());
    }

    public function test_searches_with_other_words_or_filters_are_counted_separately(): void
    {
        MedicalFacility::factory()->create(['name' => '眼科病院', 'institution_type' => InstitutionType::Hospital]);
        MedicalFacility::factory()->create(['name' => '眼科クリニック', 'institution_type' => InstitutionType::Clinic]);
        MedicalFacility::factory()->create(['name' => '歯科クリニック', 'institution_type' => InstitutionType::DentalClinic]);

        $this->getJson('/api/v1/medical-facilities?q='.urlencode('眼科'))->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/medical-facilities?q='.urlencode('歯科'))->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/medical-facilities?institution_type=1&q='.urlencode('眼科'))->assertJsonPath('meta.total', 1);
    }

    public function test_a_nearby_search_total_is_not_cached(): void
    {
        $sapporo = ['name' => '札幌眼科', 'latitude' => 43.0621, 'longitude' => 141.3544];
        MedicalFacility::factory()->create($sapporo);
        $url = '/api/v1/medical-facilities?latitude=43.0621&longitude=141.3544&q='.urlencode('眼科');
        $this->getJson($url)->assertJsonPath('meta.total', 1);
        MedicalFacility::factory()->create($sapporo);

        $this->getJson($url)->assertJsonPath('meta.total', 2);
    }

    public function test_returns_422_when_institution_type_is_not_a_valid_enum_value(): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?institution_type=999');

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['institution_type']);
    }

    public function test_per_page_limits_the_number_of_returned_facilities(): void
    {
        MedicalFacility::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/medical-facilities?per_page=2');

        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.per_page', 2);
        $response->assertJsonPath('meta.total', 3);
    }

    public function test_returns_422_when_per_page_exceeds_the_maximum(): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?per_page=101');

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['per_page']);
    }

    public function test_filters_by_designation_date_range_inclusive_of_both_ends(): void
    {
        $onFirstDay = MedicalFacility::factory()->create(['designated_on' => '2026-08-01']);
        $onLastDay = MedicalFacility::factory()->create(['designated_on' => '2026-08-31']);
        MedicalFacility::factory()->create(['designated_on' => '2026-07-31']);
        MedicalFacility::factory()->create(['designated_on' => '2026-09-01']);

        $response = $this->getJson('/api/v1/medical-facilities?designated_from=2026-08-01&designated_to=2026-08-31');

        $response->assertOk();
        $this->assertEqualsCanonicalizing([$onFirstDay->id, $onLastDay->id], $response->json('data.*.id'));
    }

    public function test_designated_from_alone_has_no_upper_bound(): void
    {
        $recent = MedicalFacility::factory()->create(['designated_on' => '2026-09-01']);
        MedicalFacility::factory()->create(['designated_on' => '1985-04-01']);

        $response = $this->getJson('/api/v1/medical-facilities?designated_from=2026-01-01');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $recent->id);
    }

    public function test_filters_by_designation_reason(): void
    {
        $newlyOpened = MedicalFacility::factory()->create([
            'designation_history' => [['reason' => '新規', 'date' => '2026-08-01']],
        ]);
        MedicalFacility::factory()->create([
            'designation_history' => [['reason' => '交代', 'date' => '2026-08-01']],
        ]);
        MedicalFacility::factory()->create(['designation_history' => []]);

        $response = $this->getJson('/api/v1/medical-facilities?designation_reason='.urlencode('新規'));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $newlyOpened->id);
    }

    public function test_filters_by_whether_the_facility_uses_e_prescriptions(): void
    {
        $usesIt = MedicalFacility::factory()->create(['e_prescription_started_on' => '2026-08-01']);
        $doesNot = MedicalFacility::factory()->create();

        // true / false is how the OpenAPI document types it and how generated clients send it.
        $this->getJson('/api/v1/medical-facilities?e_prescription=true')->assertOk()->assertJsonPath('data.*.id', [$usesIt->id]);
        $this->getJson('/api/v1/medical-facilities?e_prescription=false')->assertOk()->assertJsonPath('data.*.id', [$doesNot->id]);
        $this->getJson('/api/v1/medical-facilities?e_prescription=1')->assertOk()->assertJsonPath('data.*.id', [$usesIt->id]);
        $this->getJson('/api/v1/medical-facilities?e_prescription=0')->assertOk()->assertJsonPath('data.*.id', [$doesNot->id]);
        $this->getJson('/api/v1/medical-facilities?e_prescription=yes')
            ->assertUnprocessable()
            ->assertJsonPath('errors.e_prescription.0', 'e_prescription は true か false（1 か 0 も可）にしてください。');
    }

    public function test_sorts_by_designation_date_newest_first_with_id_as_tiebreaker(): void
    {
        $oldest = MedicalFacility::factory()->create(['designated_on' => '2001-01-01']);
        $newestA = MedicalFacility::factory()->create(['designated_on' => '2026-09-01']);
        $newestB = MedicalFacility::factory()->create(['designated_on' => '2026-09-01']);
        $undated = MedicalFacility::factory()->create(['designated_on' => null]);

        $response = $this->getJson('/api/v1/medical-facilities?sort=-designated_on');

        $response->assertOk();
        $this->assertSame([$newestA->id, $newestB->id, $oldest->id, $undated->id], $response->json('data.*.id'));
    }

    public function test_sorts_by_designation_date_oldest_first(): void
    {
        $newest = MedicalFacility::factory()->create(['designated_on' => '2026-09-01']);
        $oldest = MedicalFacility::factory()->create(['designated_on' => '2001-01-01']);

        $response = $this->getJson('/api/v1/medical-facilities?sort=designated_on');

        $response->assertOk();
        $this->assertSame([$oldest->id, $newest->id], $response->json('data.*.id'));
    }

    /**
     * @return array<string, array{InstitutionType, string}>
     */
    public static function scoreTableNumberProvider(): array
    {
        return [
            'hospital (医科)' => [InstitutionType::Hospital, '1311012345'],
            'clinic (医科)' => [InstitutionType::Clinic, '1311012345'],
            'dental clinic (歯科)' => [InstitutionType::DentalClinic, '1331012345'],
            'pharmacy (薬局)' => [InstitutionType::Pharmacy, '1341012345'],
        ];
    }

    /**
     * The nationally unique 10-digit code: prefecture (2) + score table
     * number (1: 医科, 3: 歯科, 4: 薬局) + the bureau's 7-digit code.
     */
    #[DataProvider('scoreTableNumberProvider')]
    public function test_returns_the_ten_digit_medical_institution_code(InstitutionType $institutionType, string $expectedCode): void
    {
        MedicalFacility::factory()->create([
            'prefecture_code' => '13',
            'institution_type' => $institutionType,
            'facility_code' => '1012345',
        ]);

        $response = $this->getJson('/api/v1/medical-facilities');

        $response->assertOk();
        $response->assertJsonPath('data.0.medical_institution_code', $expectedCode);
    }

    public function test_filters_by_one_or_more_medical_institution_codes(): void
    {
        $tokyoClinic = MedicalFacility::factory()->create(['prefecture_code' => '13', 'institution_type' => InstitutionType::Clinic, 'facility_code' => '1012345']);
        $tokyoPharmacy = MedicalFacility::factory()->create(['prefecture_code' => '13', 'institution_type' => InstitutionType::Pharmacy, 'facility_code' => '1012345']);
        MedicalFacility::factory()->create(['prefecture_code' => '13', 'institution_type' => InstitutionType::DentalClinic, 'facility_code' => '1012345']);

        $single = $this->getJson('/api/v1/medical-facilities?medical_institution_code=1311012345');
        $multiple = $this->getJson('/api/v1/medical-facilities?medical_institution_code=1311012345,1341012345');

        $single->assertOk();
        $this->assertSame([$tokyoClinic->id], $single->json('data.*.id'));
        $multiple->assertOk();
        $this->assertEqualsCanonicalizing([$tokyoClinic->id, $tokyoPharmacy->id], $multiple->json('data.*.id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMedicalInstitutionCodeProvider(): array
    {
        return [
            'seven digits' => ['1012345'],
            'non-numeric' => ['13101234ab'],
            'empty item' => ['1311012345,'],
            'more than 100 codes' => [implode(',', array_fill(0, 101, '1311012345'))],
        ];
    }

    #[DataProvider('invalidMedicalInstitutionCodeProvider')]
    public function test_returns_422_for_an_invalid_medical_institution_code(string $codes): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?medical_institution_code='.$codes);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['medical_institution_code']);
    }

    public function test_updated_since_returns_facilities_changed_at_or_after_the_given_time(): void
    {
        $atTheInstant = MedicalFacility::factory()->create(['updated_at' => '2026-10-01 05:00:00']);
        $later = MedicalFacility::factory()->create(['updated_at' => '2026-10-02 05:10:00']);
        MedicalFacility::factory()->create(['updated_at' => '2026-10-01 04:59:59']);

        $response = $this->getJson('/api/v1/medical-facilities?'.http_build_query(['updated_since' => '2026-10-01T05:00:00Z']));

        $response->assertOk();
        $this->assertEqualsCanonicalizing([$atTheInstant->id, $later->id], $response->json('data.*.id'));
    }

    public function test_updated_since_honors_the_given_utc_offset(): void
    {
        $changed = MedicalFacility::factory()->create(['updated_at' => '2026-10-01 05:00:00']);
        MedicalFacility::factory()->create(['updated_at' => '2026-10-01 04:00:00']);

        // 14:00 in Japan is 05:00 UTC, the timezone updated_at is stored in.
        $response = $this->getJson('/api/v1/medical-facilities?'.http_build_query(['updated_since' => '2026-10-01T14:00:00+09:00']));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $changed->id);
    }

    public function test_sorts_by_update_time_oldest_first_with_id_as_tiebreaker(): void
    {
        $latest = MedicalFacility::factory()->create(['updated_at' => '2026-10-03 05:00:00']);
        $earliestA = MedicalFacility::factory()->create(['updated_at' => '2026-10-01 05:00:00']);
        $earliestB = MedicalFacility::factory()->create(['updated_at' => '2026-10-01 05:00:00']);

        $response = $this->getJson('/api/v1/medical-facilities?sort=updated_at');

        $response->assertOk();
        $this->assertSame([$earliestA->id, $earliestB->id, $latest->id], $response->json('data.*.id'));
    }

    public function test_sorts_by_update_time_newest_first(): void
    {
        $earliest = MedicalFacility::factory()->create(['updated_at' => '2026-10-01 05:00:00']);
        $latest = MedicalFacility::factory()->create(['updated_at' => '2026-10-03 05:00:00']);

        $response = $this->getJson('/api/v1/medical-facilities?sort=-updated_at');

        $response->assertOk();
        $this->assertSame([$latest->id, $earliest->id], $response->json('data.*.id'));
    }

    public function test_returns_422_when_updated_since_is_not_a_date_time(): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?updated_since=yesterday-ish');

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['updated_since']);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidDesignationParameterProvider(): array
    {
        return [
            'designated_from not a date' => [['designated_from' => '2026/08/01'], 'designated_from'],
            'designated_to not a date' => [['designated_to' => 'yesterday'], 'designated_to'],
            'designated_to before designated_from' => [['designated_from' => '2026-09-01', 'designated_to' => '2026-08-01'], 'designated_to'],
            'unknown sort' => [['sort' => 'name'], 'sort'],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('invalidDesignationParameterProvider')]
    public function test_returns_422_for_invalid_designation_parameters(array $query, string $invalidField): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?'.http_build_query($query));

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors([$invalidField]);
    }

    public function test_page_numbers_reach_only_the_first_ten_thousand_rows(): void
    {
        config(['api.max_paginated_rows' => 10]);
        MedicalFacility::factory()->count(3)->create();

        $this->getJson('/api/v1/medical-facilities?per_page=5&page=2')
            ->assertOk()
            ->assertJsonPath('meta.max_page', 2);
        $this->getJson('/api/v1/medical-facilities?per_page=5&page=3')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);
    }

    public function test_links_stop_at_the_page_limit(): void
    {
        config(['api.max_paginated_rows' => 10]);
        MedicalFacility::factory()->count(15)->create(['prefecture_code' => '13']);

        $lastAllowed = $this->getJson('/api/v1/medical-facilities?prefecture_code=13&per_page=5&page=2');
        $first = $this->getJson('/api/v1/medical-facilities?prefecture_code=13&per_page=5');

        $lastAllowed->assertOk();
        $lastAllowed->assertJsonPath('links.next', null);
        $lastAllowed->assertJsonPath('meta.last_page', 3);
        $this->assertStringContainsString('page=2', (string) $lastAllowed->json('links.last'));
        $this->assertStringContainsString('page=2', (string) $first->json('links.next'));
        $this->assertStringContainsString('prefecture_code=13', (string) $first->json('links.next'));
    }

    public function test_the_page_limit_follows_the_default_page_size(): void
    {
        config(['api.max_paginated_rows' => 10]);

        // 25 per page by default: the first page is always reachable, even past the limit.
        $this->getJson('/api/v1/medical-facilities')->assertOk()->assertJsonPath('meta.max_page', 1);
        $this->getJson('/api/v1/medical-facilities?page=1&per_page=10')->assertOk();
        $this->getJson('/api/v1/medical-facilities?page=2&per_page=10')->assertUnprocessable();
    }

    public function test_capped_total_stops_counting_past_the_page_limit(): void
    {
        config(['api.max_paginated_rows' => 10]);
        MedicalFacility::factory()->count(15)->create();

        $response = $this->getJson('/api/v1/medical-facilities?total=capped&per_page=5&page=2');

        $response->assertOk();
        $response->assertJsonCount(5, 'data');
        $response->assertJsonPath('meta.total', 11);
        $response->assertJsonPath('meta.total_is_capped', true);
        $response->assertJsonPath('meta.last_page', 3);
        $response->assertJsonPath('meta.max_page', 2);
        $response->assertJsonPath('links.next', null);
    }

    public function test_capped_total_is_exact_within_the_page_limit(): void
    {
        config(['api.max_paginated_rows' => 10]);
        MedicalFacility::factory()->count(10)->create();

        $response = $this->getJson('/api/v1/medical-facilities?total=capped&per_page=5');

        $response->assertOk();
        $response->assertJsonPath('meta.total', 10);
        $response->assertJsonPath('meta.total_is_capped', false);
    }

    public function test_total_is_exact_unless_capped_is_asked_for(): void
    {
        config(['api.max_paginated_rows' => 10]);
        MedicalFacility::factory()->count(15)->create();

        $response = $this->getJson('/api/v1/medical-facilities?per_page=5');

        $response->assertOk();
        $response->assertJsonPath('meta.total', 15);
        $response->assertJsonPath('meta.total_is_capped', false);
    }

    public function test_capped_total_counts_a_nearby_search(): void
    {
        config(['api.max_paginated_rows' => 2]);
        MedicalFacility::factory()->count(4)->create(['latitude' => 43.0621, 'longitude' => 141.3544]);
        MedicalFacility::factory()->create(['latitude' => 35.6812, 'longitude' => 139.7671]);

        $response = $this->getJson('/api/v1/medical-facilities?total=capped&per_page=1&latitude=43.0621&longitude=141.3544');

        $response->assertOk();
        $response->assertJsonPath('meta.total', 3);
        $response->assertJsonPath('meta.total_is_capped', true);
        $response->assertJsonPath('data.0.distance', 0);
    }

    public function test_returns_422_for_an_unknown_total_mode(): void
    {
        $this->getJson('/api/v1/medical-facilities?total=exact')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['total']);
    }

    public function test_cursor_pagination_walks_every_facility_even_when_many_share_an_update_time(): void
    {
        config(['api.max_paginated_rows' => 2]);
        $sameSecond = MedicalFacility::factory()->count(5)->create(['updated_at' => '2026-10-01 05:30:00']);
        $later = MedicalFacility::factory()->create(['updated_at' => '2026-10-01 05:30:01']);
        MedicalFacility::factory()->create(['updated_at' => '2026-09-30 05:30:00']);

        $seen = [];
        $url = '/api/v1/medical-facilities?'.http_build_query([
            'pagination' => 'cursor',
            'sort' => 'updated_at',
            'updated_since' => '2026-10-01T05:30:00Z',
            'per_page' => 2,
        ]);

        for ($request = 0; $url !== null && $request < 10; $request++) {
            $response = $this->getJson($url)->assertOk();
            $seen = [...$seen, ...$response->json('data.*.id')];
            $url = $response->json('links.next');
        }

        $this->assertNull($url, 'the cursor never reached the end');
        $this->assertSame([...$sameSecond->modelKeys(), $later->id], $seen);
    }

    public function test_cursor_pagination_keeps_the_filters_in_the_next_link(): void
    {
        MedicalFacility::factory()->count(3)->create(['prefecture_code' => '13']);
        MedicalFacility::factory()->create(['prefecture_code' => '01']);

        $response = $this->getJson('/api/v1/medical-facilities?pagination=cursor&prefecture_code=13&per_page=2');

        $response->assertOk();
        $response->assertJsonMissingPath('meta.max_page');
        $this->assertNotNull($response->json('meta.next_cursor'));
        parse_str((string) parse_url((string) $response->json('links.next'), PHP_URL_QUERY), $next);
        $this->assertSame(['pagination' => 'cursor', 'prefecture_code' => '13', 'per_page' => '2'], array_diff_key($next, ['cursor' => true]));
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function unsupportedCursorOrderProvider(): array
    {
        return [
            'designated_on may be null' => [['sort' => 'designated_on']],
            'descending update time' => [['sort' => '-updated_at']],
            'distance order of a nearby search' => [['latitude' => '35.68', 'longitude' => '139.76']],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('unsupportedCursorOrderProvider')]
    public function test_cursor_pagination_rejects_orders_it_cannot_resume(array $query): void
    {
        $response = $this->getJson('/api/v1/medical-facilities?'.http_build_query(['pagination' => 'cursor', ...$query]));

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['pagination']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unusableCursorProvider(): array
    {
        $encode = fn (mixed $value): string => rtrim(strtr(base64_encode((string) json_encode($value)), '+/', '-_'), '=');

        return [
            'not a cursor' => ['id', 'abc'],
            'cut off on the way' => ['id', substr($encode(['id' => 1, '_pointsToNextItems' => true]), 0, -8)],
            'not an object' => ['id', $encode(5)],
            'no direction' => ['id', $encode(['id' => 1])],
            'a direction that is not a boolean' => ['id', $encode(['id' => 1, '_pointsToNextItems' => 'next'])],
            'an id that is not a number' => ['id', $encode(['id' => [1], '_pointsToNextItems' => true])],
            'of the id order, for the update time order' => ['updated_at', $encode(['id' => 1, '_pointsToNextItems' => true])],
            'of the update time order, for the id order' => ['id', $encode(['updated_at' => '2026-10-01 05:30:00', 'id' => 1, '_pointsToNextItems' => true])],
            'an update time that is not one' => ['updated_at', $encode(['updated_at' => 'x', 'id' => 1, '_pointsToNextItems' => true])],
            'an update time that does not exist' => ['updated_at', $encode(['updated_at' => '2026-13-01 05:30:00', 'id' => 1, '_pointsToNextItems' => true])],
        ];
    }

    #[DataProvider('unusableCursorProvider')]
    public function test_cursor_pagination_rejects_a_cursor_it_cannot_resume_from(string $sort, string $cursor): void
    {
        MedicalFacility::factory()->create();

        $this->getJson('/api/v1/medical-facilities?'.http_build_query(['pagination' => 'cursor', 'sort' => $sort, 'cursor' => $cursor]))
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['cursor']);
    }

    #[TestWith(['id'])]
    #[TestWith(['updated_at'])]
    public function test_a_previous_page_cursor_leads_back(string $sort): void
    {
        $facilities = MedicalFacility::factory()->count(3)->create(['updated_at' => '2026-10-01 05:30:00']);

        $second = $this->getJson($this->getJson("/api/v1/medical-facilities?pagination=cursor&sort={$sort}&per_page=2")->json('links.next'))->assertOk();
        $first = $this->getJson($second->json('links.prev'))->assertOk();

        $this->assertSame([$facilities[2]->id], $second->json('data.*.id'));
        $this->assertSame([$facilities[0]->id, $facilities[1]->id], $first->json('data.*.id'));
    }

    public function test_open_at_returns_facilities_open_at_that_time_in_japan(): void
    {
        // 2026-10-05 is a Monday, in the 1st week of the month.
        $morning = $this->openOn(1, '09:00:00', '12:00:00');
        $evening = $this->openOn(1, '17:00:00', '20:00:00');
        $this->openOn(2, '09:00:00', '12:00:00');

        $this->assertSame([$morning->id], $this->getJson('/api/v1/medical-facilities?open_at=2026-10-05T10:30')->json('data.*.id'));
        // Closing time itself is closed; an offset is honored (08:00Z is 17:00 in Japan).
        $this->assertSame([], $this->getJson('/api/v1/medical-facilities?open_at=2026-10-05T12:00')->json('data'));
        $this->assertSame([$evening->id], $this->getJson('/api/v1/medical-facilities?open_at='.urlencode('2026-10-05T08:00:00Z'))->json('data.*.id'));
    }

    public function test_open_at_fetches_a_page_facility_by_facility_but_counts_them_together(): void
    {
        $open = $this->openOn(1, '09:00:00', '12:00:00');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'exists') && str_contains($query->sql, 'medical_facility_opening_periods')) {
                $queries[] = $query->sql;
            }
        });

        $response = $this->getJson('/api/v1/medical-facilities?open_at=2026-10-05T10:30');

        $response->assertJsonPath('meta.total', 1);
        $response->assertJsonPath('data.0.id', $open->id);
        $this->assertCount(2, $queries);
        $this->assertStringNotContainsString('NO_SEMIJOIN', $queries[0]);
        $this->assertStringContainsString('NO_SEMIJOIN', $queries[1]);
    }

    public function test_open_at_near_a_place_fetches_a_page_with_the_facilities_open_collected_first(): void
    {
        $open = $this->openOn(1, '09:00:00', '12:00:00');
        $open->update(['latitude' => 35.681, 'longitude' => 139.767]);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains($query->sql, 'exists') && str_contains($query->sql, 'medical_facility_opening_periods')) {
                $queries[] = $query->sql;
            }
        });

        $response = $this->getJson('/api/v1/medical-facilities?open_at=2026-10-05T10:30&latitude=35.68&longitude=139.76&radius=50000');

        $response->assertJsonPath('data.0.id', $open->id);
        $this->assertCount(2, $queries);
        $this->assertStringNotContainsString('NO_SEMIJOIN', implode(' ', $queries));
    }

    public function test_open_at_uses_the_holiday_hours_on_a_public_holiday(): void
    {
        PublicHoliday::factory()->create(['date' => '2026-10-12', 'name' => 'スポーツの日']);
        $this->openOn(1, '09:00:00', '12:00:00');
        $holiday = $this->openOn(OpeningPeriods::HOLIDAY, '09:00:00', '12:00:00');

        $this->assertSame([$holiday->id], $this->getJson('/api/v1/medical-facilities?open_at=2026-10-12T10:00')->json('data.*.id'));
    }

    public function test_open_at_leaves_out_the_weeks_a_facility_is_closed(): void
    {
        // Closed on the 2nd Wednesday: 2026-10-14 is one, 2026-10-07 is the 1st.
        $facility = $this->openOn(3, '09:00:00', '12:00:00', weeks: 0b11101);

        $this->assertSame([$facility->id], $this->getJson('/api/v1/medical-facilities?open_at=2026-10-07T10:00')->json('data.*.id'));
        $this->assertSame([], $this->getJson('/api/v1/medical-facilities?open_at=2026-10-14T10:00')->json('data'));
    }

    public function test_open_at_leaves_out_the_days_off_around_the_new_year(): void
    {
        // Thursdays: closed on 2026-12-31 (bit 6), open on 2027-01-07.
        $closed = $this->openOn(4, '09:00:00', '12:00:00');
        MedicalFacilityOpeningPeriod::query()->where('medical_facility_id', $closed->id)->update(['year_end_days_off' => 1 << 6]);
        $open = $this->openOn(4, '09:00:00', '12:00:00');

        $this->assertSame([$open->id], $this->getJson('/api/v1/medical-facilities?open_at=2026-12-31T10:00')->json('data.*.id'));
        $this->assertSame([$closed->id, $open->id], $this->getJson('/api/v1/medical-facilities?open_at=2027-01-07T10:00')->json('data.*.id'));
    }

    public function test_travel_and_wait_leave_out_the_days_off_around_the_new_year(): void
    {
        // Wednesday 2026-12-30 23:30 with an hour's wait reaches Thursday 12-31 (bit 6), which is off for one.
        $closed = $this->openNear(100, [[4, '00:00:00', '12:00:00']]);
        MedicalFacilityOpeningPeriod::query()->where('medical_facility_id', $closed->id)->update(['year_end_days_off' => 1 << 6]);
        $open = $this->openNear(100, [[4, '00:00:00', '12:00:00']]);

        $this->assertSame([$open->id], $this->nearbyOpen('2026-12-30T23:30', ['travel' => 'walk', 'wait' => 60])->json('data.*.id'));
        $this->assertSame([$open->id], $this->nearbyOpen('2026-12-31T10:00', ['travel' => 'walk'])->json('data.*.id'));
    }

    public function test_open_until_stops_at_midnight_when_the_next_day_is_off(): void
    {
        // Wednesday 2026-12-30 18:00 to 02:00, but 12-31 (bit 6) is off.
        $facility = $this->openOn(3, '18:00:00', '24:00:00');
        MedicalFacilityOpeningPeriod::factory()->create(['medical_facility_id' => $facility->id, 'day' => 4, 'opens' => '00:00:00', 'closes' => '02:00:00']);
        MedicalFacilityOpeningPeriod::query()->update(['year_end_days_off' => 1 << 6]);

        $this->getJson('/api/v1/medical-facilities?open_at=2026-12-30T20:00')
            ->assertJsonPath('data.0.open_until', '2026-12-31T00:00:00+09:00');
    }

    public function test_open_at_returns_when_each_facility_closes(): void
    {
        $morning = $this->openOn(1, '09:00:00', '12:00:00');
        MedicalFacilityOpeningPeriod::factory()->create(['medical_facility_id' => $morning->id, 'day' => 1, 'opens' => '15:00:00', 'closes' => '18:30:00']);

        $this->getJson('/api/v1/medical-facilities?open_at=2026-10-05T10:30')
            ->assertJsonPath('data.0.open_until', '2026-10-05T12:00:00+09:00');
        $this->getJson('/api/v1/medical-facilities?open_at='.urlencode('2026-10-05T07:00:00Z'))
            ->assertJsonPath('data.0.open_until', '2026-10-05T18:30:00+09:00');
    }

    public function test_open_until_follows_hours_past_midnight_into_the_next_day(): void
    {
        // Monday 18:00 to Tuesday 02:00, stored as two ranges.
        $facility = $this->openOn(1, '18:00:00', '24:00:00');
        MedicalFacilityOpeningPeriod::factory()->create(['medical_facility_id' => $facility->id, 'day' => 2, 'opens' => '00:00:00', 'closes' => '02:00:00']);
        $allDay = $this->openOn(1, '00:00:00', '24:00:00');

        $response = $this->getJson('/api/v1/medical-facilities?open_at=2026-10-05T20:00');

        $response->assertJsonPath('data.0.id', $facility->id);
        $response->assertJsonPath('data.0.open_until', '2026-10-06T02:00:00+09:00');
        $response->assertJsonPath('data.1.id', $allDay->id);
        $response->assertJsonPath('data.1.open_until', '2026-10-06T00:00:00+09:00');
        $this->getJson('/api/v1/medical-facilities?open_at=2026-10-06T01:00')
            ->assertJsonPath('data.0.open_until', '2026-10-06T02:00:00+09:00');
    }

    public function test_open_until_stops_at_midnight_when_the_next_day_is_a_holiday(): void
    {
        // 2026-10-12 (Monday) is a holiday, so the Monday range after midnight does not apply.
        PublicHoliday::factory()->create(['date' => '2026-10-12', 'name' => 'スポーツの日']);
        $facility = $this->openOn(7, '18:00:00', '24:00:00');
        MedicalFacilityOpeningPeriod::factory()->create(['medical_facility_id' => $facility->id, 'day' => 1, 'opens' => '00:00:00', 'closes' => '02:00:00']);

        $this->getJson('/api/v1/medical-facilities?open_at=2026-10-11T20:00')
            ->assertJsonPath('data.0.open_until', '2026-10-12T00:00:00+09:00');
    }

    public function test_open_until_is_only_returned_with_open_at(): void
    {
        $this->openOn(1, '09:00:00', '12:00:00');

        $this->assertArrayNotHasKey('open_until', $this->getJson('/api/v1/medical-facilities')->json('data.0'));
        $this->getJson('/api/v1/medical-facilities?pagination=cursor&open_at=2026-10-05T10:30')
            ->assertJsonPath('data.0.open_until', '2026-10-05T12:00:00+09:00');
    }

    public function test_returns_422_when_open_at_is_not_a_date_time(): void
    {
        $this->getJson('/api/v1/medical-facilities?open_at=now')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('open_at');
    }

    public function test_nearby_search_narrows_the_area_with_the_location_index_for_both_page_and_count(): void
    {
        // One in the area, so that the page is fetched after the count.
        MedicalFacility::factory()->create(['latitude' => 35.681, 'longitude' => 139.761]);
        $queries = new ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($queries): void {
            if (str_contains($query->sql, 'ST_Distance_Sphere')) {
                $queries[] = $query->sql;
            }
        });

        $this->getJson('/api/v1/medical-facilities?latitude=35.68&longitude=139.76&radius=20000')->assertOk();

        $this->assertCount(2, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('force index (medical_facilities_latitude_longitude_index)', $sql);
        }
    }

    public function test_travel_judges_each_facility_at_its_estimated_arrival(): void
    {
        // Monday 08:30. 1,500m on foot is ~25 minutes (1,500 x 1.3 / 80), by car ~6.
        $closingSoon = $this->openNear(1500, [[1, '08:00:00', '08:40:00']]);
        $opensAtNine = $this->openNear(1500, [[1, '09:00:00', '12:00:00']]);

        $this->assertSame([], $this->nearbyOpen('2026-10-05T08:30', ['travel' => 'walk'])->json('data'));

        $byCar = $this->nearbyOpen('2026-10-05T08:30', ['travel' => 'car']);
        $this->assertSame([$closingSoon->id], $byCar->json('data.*.id'));
        $byCar->assertJsonPath('data.0.arrives_at', '2026-10-05T08:36:00+09:00');
        $byCar->assertJsonPath('data.0.open_until', '2026-10-05T08:40:00+09:00');
        $byCar->assertJsonMissingPath('data.0.opens_at');
        $this->assertNotContains($opensAtNine->id, $byCar->json('data.*.id'));
    }

    public function test_wait_also_returns_facilities_opening_shortly_after_the_arrival(): void
    {
        // Monday 08:30, 200m on foot: arriving 08:34.
        $opensAtNine = $this->openNear(200, [[1, '09:00:00', '12:00:00']]);
        $this->openNear(200, [[1, '10:00:00', '12:00:00']]);

        $this->assertSame([], $this->nearbyOpen('2026-10-05T08:30', ['travel' => 'walk'])->json('data'));

        $waiting = $this->nearbyOpen('2026-10-05T08:30', ['travel' => 'walk', 'wait' => 30]);
        $this->assertSame([$opensAtNine->id], $waiting->json('data.*.id'));
        $waiting->assertJsonPath('data.0.arrives_at', '2026-10-05T08:34:00+09:00');
        $waiting->assertJsonPath('data.0.opens_at', '2026-10-05T09:00:00+09:00');
        $waiting->assertJsonPath('data.0.open_until', '2026-10-05T12:00:00+09:00');
    }

    public function test_wait_without_travel_counts_from_open_at(): void
    {
        $opensAtNine = $this->openNear(200, [[1, '09:00:00', '12:00:00']]);

        $response = $this->nearbyOpen('2026-10-05T08:45', ['wait' => 15]);

        $this->assertSame([$opensAtNine->id], $response->json('data.*.id'));
        $response->assertJsonPath('data.0.opens_at', '2026-10-05T09:00:00+09:00');
        $response->assertJsonMissingPath('data.0.arrives_at');
    }

    public function test_an_arrival_past_midnight_uses_the_next_days_hours(): void
    {
        // Monday 23:50, 1,500m on foot: arriving Tuesday 00:15.
        $lateNight = $this->openNear(1500, [[1, '18:00:00', '24:00:00'], [2, '00:00:00', '02:00:00']]);
        $this->openNear(1500, [[1, '18:00:00', '24:00:00']]);

        $response = $this->nearbyOpen('2026-10-05T23:50', ['travel' => 'walk']);

        $this->assertSame([$lateNight->id], $response->json('data.*.id'));
        $response->assertJsonPath('data.0.arrives_at', '2026-10-06T00:15:00+09:00');
        $response->assertJsonPath('data.0.open_until', '2026-10-06T02:00:00+09:00');
    }

    public function test_travel_and_wait_need_the_departure_time_and_place(): void
    {
        $this->getJson('/api/v1/medical-facilities?travel=walk&open_at=2026-10-05T08:30')->assertJsonValidationErrors('travel');
        $this->getJson('/api/v1/medical-facilities?travel=walk&latitude=35.68&longitude=139.76')->assertJsonValidationErrors('travel');
        $this->getJson('/api/v1/medical-facilities?travel=bike&open_at=2026-10-05T08:30&latitude=35.68&longitude=139.76')->assertJsonValidationErrors('travel');
        $this->getJson('/api/v1/medical-facilities?wait=30')->assertJsonValidationErrors('wait');
        $this->getJson('/api/v1/medical-facilities?wait=30&open_at=2026-10-05T08:30')->assertJsonValidationErrors('wait');
        $this->getJson('/api/v1/medical-facilities?wait=61&open_at=2026-10-05T08:30&latitude=35.68&longitude=139.76')->assertJsonValidationErrors('wait');
        // wait=0 is no wait, as if left out: fine without a place.
        $this->getJson('/api/v1/medical-facilities?wait=0&open_at=2026-10-05T08:30')->assertOk();
    }

    /**
     * A facility $meters north of the search point (35.68, 139.76), open in the given ranges.
     *
     * @param  list<array{int, string, string}>  $ranges  [day, opens, closes]
     */
    private function openNear(int $meters, array $ranges): MedicalFacility
    {
        $facility = MedicalFacility::factory()->create(['latitude' => 35.68 + $meters / 111_195, 'longitude' => 139.76]);

        foreach ($ranges as [$day, $opens, $closes]) {
            MedicalFacilityOpeningPeriod::factory()->create(['medical_facility_id' => $facility->id, 'day' => $day, 'opens' => $opens, 'closes' => $closes]);
        }

        return $facility;
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function nearbyOpen(string $openAt, array $query): TestResponse
    {
        return $this->getJson('/api/v1/medical-facilities?'.http_build_query([
            'latitude' => 35.68, 'longitude' => 139.76, 'radius' => 5000, 'open_at' => $openAt, ...$query,
        ]))->assertOk();
    }

    private function openOn(int $day, string $opens, string $closes, int $weeks = OpeningPeriods::ALL_WEEKS): MedicalFacility
    {
        $facility = MedicalFacility::factory()->create();
        MedicalFacilityOpeningPeriod::factory()->create([
            'medical_facility_id' => $facility->id,
            'day' => $day,
            'opens' => $opens,
            'closes' => $closes,
            'weeks' => $weeks,
        ]);

        return $facility;
    }

    /**
     * Collects the SQL of every count query run from now on.
     *
     * @return ArrayObject<int, string>
     */
    private function countQueries(): ArrayObject
    {
        $queries = new ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($queries): void {
            if (str_contains($query->sql, 'count(')) {
                $queries[] = $query->sql;
            }
        });

        return $queries;
    }
}
