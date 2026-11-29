<?php

use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A stable id for the request an exception came from, so the JSON error body
 * and the log entry can be matched up. Stored on the request so the report and
 * respond callbacks below always agree, even if only one of them runs.
 */
$requestId = static function (?Request $request): ?string {
    if ($request === null) {
        return null;
    }

    if ($request->attributes->get('rateguard.request_id') === null) {
        $request->attributes->set('rateguard.request_id', (string) Str::uuid());
    }

    return $request->attributes->get('rateguard.request_id');
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();

        $middleware->alias([
            'org' => \App\Http\Middleware\SetCurrentOrganization::class,
        ]);

        // Tenant context must be resolved before route model binding, so that
        // implicit binding runs through the tenancy global scope and another
        // organization's id resolves to a 404 instead of being loadable.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\SetCurrentOrganization::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) use ($requestId): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // An unexpected failure used to leave nothing behind but Laravel's
        // generic body: no exception class, no file, no way to tie the response
        // to a log line. Log it with the request it came from so a 500 can be
        // traced back to the exact row and route.
        $exceptions->report(function (Throwable $e) use ($requestId): void {
            // 4xx is expected control flow, not an incident.
            if ($e instanceof HttpExceptionInterface) {
                return;
            }

            try {
                // php artisan / queue:work have no request (or only a synthetic
                // one), but the test suite runs an HTTP kernel from the CLI, so
                // tests must still see the request they made.
                $request = app()->runningInConsole() && ! app()->runningUnitTests()
                    ? null
                    : request();
                $route = $request?->route();
                $invoice = $route?->parameter('invoice');

                Log::error('Unhandled exception', [
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                    'method' => $request?->method(),
                    'path' => $request?->path(),
                    'route' => $route?->uri(),
                    'action' => $route?->getActionName(),
                    'user_id' => $request?->user()?->getAuthIdentifier(),
                    'organization_id' => app(CurrentOrganization::class)->id(),
                    'invoice_id' => $invoice instanceof Model ? $invoice->getKey() : $invoice,
                    'request_id' => $requestId($request),
                    'trace' => $e->getTraceAsString(),
                ]);
            } catch (Throwable $lookupFailure) {
                // Diagnostics must never mask the failure they describe: if any
                // lookup above throws (auth, tenancy, binding), still record the
                // exception itself.
                Log::error('Unhandled exception', [
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                    'trace' => $e->getTraceAsString(),
                    'context_error' => $lookupFailure->getMessage(),
                ]);
            }
        });

        // Echo the correlation id on server-error responses, so the failing
        // request can be found in the log. Only JSON bodies are rewritten, so an
        // HTML error page is never mangled.
        $exceptions->respond(function ($response, Throwable $e, Request $request) use ($requestId) {
            if (! $response instanceof Response || $response->getStatusCode() < 500) {
                return $response;
            }

            $data = json_decode($response->getContent(), true);

            if (! is_array($data)) {
                return $response;
            }

            $data['request_id'] = $requestId($request);

            return $response->setContent(json_encode($data, JSON_UNESCAPED_SLASHES));
        });
    })->create();
