<?php

namespace Tests\Feature\Logging;

use App\Logging\SummarizeForAlert;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Where a visitor searched from must not reach the log or the alert webhook
 * when their search fails.
 */
class SearchLocationPrivacyTest extends TestCase
{
    public function test_a_failed_nearby_search_is_reported_without_the_searched_location(): void
    {
        Exceptions::fake();
        config([
            'database.connections.unreachable' => ['port' => 1] + config('database.connections.mysql'),
            'database.default' => 'unreachable',
        ]);

        $this->getJson('/api/v1/medical-facilities?latitude=35.681236&longitude=139.767125')
            ->assertInternalServerError();

        Exceptions::assertReported(function (QueryException $exception): bool {
            $this->assertStringContainsString('ST_Distance_Sphere', $exception->getMessage());
            $this->assertStringNotContainsString('35.6', $exception->getMessage());
            $this->assertStringNotContainsString('139.7', $exception->getMessage());

            return true;
        });
    }

    #[DataProvider('requestUris')]
    public function test_an_alert_names_the_request_without_the_searched_location(string $uri, string $expected): void
    {
        // The request is only added outside the console, which tests run in.
        (fn () => $this->isRunningInConsole = false)->call($this->app);
        $this->app->instance('request', Request::create($uri));

        $record = (new SummarizeForAlert)(new LogRecord(new DateTimeImmutable, 'alert', Level::Error, 'boom'));

        $this->assertSame($expected, $record->extra['request']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function requestUris(): array
    {
        return [
            'nearby search with other filters' => [
                '/api/v1/medical-facilities?latitude=35.681236&radius=500&longitude=139.767125&q=%E5%86%85%E7%A7%91',
                'GET /api/v1/medical-facilities?radius=500&q=%E5%86%85%E7%A7%91',
            ],
            'location only' => [
                '/api/v1/medical-facilities?latitude=35.681236&longitude=139.767125',
                'GET /api/v1/medical-facilities',
            ],
            'location given as an array' => [
                '/api/v1/medical-facilities?latitude[]=35.681236&longitude[]=139.767125',
                'GET /api/v1/medical-facilities',
            ],
            "the public site's parameters" => [
                '/?lat=35.681236&lng=139.767125&place=%E6%9D%B1%E4%BA%AC%E9%A7%85',
                'GET /',
            ],
            'no query' => ['/api/v1/options', 'GET /api/v1/options'],
        ];
    }
}
