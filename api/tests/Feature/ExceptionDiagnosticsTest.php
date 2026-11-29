<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * Guards the global exception diagnostics registered in bootstrap/app.php.
 *
 * An unexpected 5xx used to return Laravel's bare {"message":"Server Error"}
 * with nothing in the log stream: no exception class, no file, no way to tie
 * the response to a log line. These tests pin the replacement contract:
 *
 *  - a 5xx logs a structured traceback and echoes a correlation id in the body;
 *  - an ordinary 4xx stays quiet and keeps its body untouched.
 */
class ExceptionDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A route that fails the way an undocumented bug would, so the global
        // handler (report + respond) is exercised end to end. Registered under
        // /api/v1 so the handler renders JSON, exactly like the real API.
        Route::get('/api/v1/__diagnostics/boom', function () {
            throw new RuntimeException('diagnostics probe');
        });
    }

    public function test_an_unexpected_500_logs_a_traceback_and_returns_a_request_id(): void
    {
        Log::spy();

        $response = $this->getJson('/api/v1/__diagnostics/boom')->assertStatus(500);

        $requestId = $response->json('request_id');

        $this->assertIsString($requestId);
        $this->assertNotSame('', $requestId);

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $context = []): bool {
                return $message === 'Unhandled exception'
                    && ($context['exception'] ?? null) === RuntimeException::class
                    && ($context['message'] ?? null) === 'diagnostics probe'
                    && isset($context['file'], $context['trace'])
                    && ($context['request_id'] ?? null) !== null;
            })
            ->once();
    }

    public function test_a_not_found_response_is_not_reported_and_keeps_its_body(): void
    {
        Log::spy();

        $response = $this->getJson('/api/v1/__diagnostics/missing')->assertNotFound();

        // 4xx is expected control flow: no traceback, and the correlation id is
        // only attached to server errors.
        $this->assertNull($response->json('request_id'));

        Log::shouldNotHaveReceived('error');
    }
}
