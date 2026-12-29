<?php

namespace Tests\Feature\Mcp;

use App\Logging\SummarizeForAlert;
use App\Mcp\Servers\MedicalFacilityServer;
use App\Mcp\Tools\SearchFacilitiesTool;
use DateTimeImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Mcp\Server\Testing\TestResponse;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

/**
 * Without a database (so apart from MedicalFacilityServerTest): what the
 * tools leave in the log when a call fails.
 */
class InternalApiTest extends TestCase
{
    public function test_a_failed_query_is_reported_without_the_searched_location(): void
    {
        $this->loseTheDatabase();
        Exceptions::fake();

        $this->searchNearby()->assertHasErrors();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(function (QueryException $exception): bool {
            $this->assertStringContainsString('ST_Distance_Sphere', $exception->getMessage());
            $this->assertStringNotContainsString('35.6', $exception->getMessage());
            $this->assertStringNotContainsString('139.7', $exception->getMessage());

            return true;
        });
    }

    public function test_the_alert_names_the_api_route_without_the_searched_location(): void
    {
        $this->loseTheDatabase();
        // The request is only added outside the console, which tests run in.
        (fn () => $this->isRunningInConsole = false)->call($this->app);
        $request = null;
        $this->app->make(ExceptionHandler::class)->reportable(function (QueryException $exception) use (&$request): bool {
            $request = (new SummarizeForAlert)(new LogRecord(new DateTimeImmutable, 'alert', Level::Error, 'boom'))->extra['request'];

            return false;
        });

        $this->searchNearby()->assertHasErrors();

        $this->assertIsString($request);
        $this->assertStringStartsWith('GET /api/v1/medical-facilities?', $request);
        $this->assertStringNotContainsString('35.6', $request);
        $this->assertStringNotContainsString('139.7', $request);
    }

    public function test_invalid_arguments_are_not_reported(): void
    {
        Exceptions::fake();

        MedicalFacilityServer::tool(SearchFacilitiesTool::class, ['prefecture_code' => '99'])
            ->assertHasErrors();

        Exceptions::assertNothingReported();
    }

    private function loseTheDatabase(): void
    {
        config([
            'database.connections.unreachable' => ['port' => 1] + config('database.connections.mysql'),
            'database.default' => 'unreachable',
        ]);
    }

    private function searchNearby(): TestResponse
    {
        return MedicalFacilityServer::tool(SearchFacilitiesTool::class, ['latitude' => 35.681236, 'longitude' => 139.767125]);
    }
}
