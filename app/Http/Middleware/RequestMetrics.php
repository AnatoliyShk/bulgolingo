<?php

namespace App\Http\Middleware;

use App\Services\SlowRequestCacheService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Prometheus\CollectorRegistry;
use Symfony\Component\HttpFoundation\Response;

class RequestMetrics
{
    public function __construct(
        private CollectorRegistry $registry,
        private SlowRequestCacheService $slowRequests,
    ) {}

    public function handle(Request $request, Closure $next)
    {
        DB::enableQueryLog();

        return $next($request);
    }

    /**
     * The query log is read once, for the slow-request record, and then dropped
     * and switched off again: it retains every statement and its bindings for
     * the life of the connection, so on a long-lived worker (Octane) leaving it
     * on accumulates across requests until the worker's memory is exhausted.
     * It is released before the early return as well, so the excluded paths do
     * not leak what handle() turned on for them.
     *
     * The duration runs from the request's own REQUEST_TIME_FLOAT rather than
     * LARAVEL_START, which an Octane worker defines once at boot.
     */
    public function terminate(Request $request, Response $response): void
    {
        $queries = count(DB::getQueryLog());

        DB::disableQueryLog();
        DB::flushQueryLog();

        if ($request->is('up', 'health', 'telescope*', 'horizon*')) {
            return;
        }

        $area = $this->area($request);

        $duration = microtime(true) - (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));

        try {
            $histogram = $this->registry->getOrRegisterHistogram(
                'app',
                'http_request_duration_seconds',
                'HTTP request duration',
                ['method', 'route', 'status', 'area'],
                [0.05, 0.1, 0.15, 0.2, 0.25, 0.3, 0.4, 0.5, 0.75, 1, 2, 5, 10, 30]
            );

            $histogram->observe($duration, [
                $request->method(),
                $request->route()?->uri() ?? 'unmatched',
                (string) $response->getStatusCode(),
                $area,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        $this->warnIfSlowerThanP95($request, $response, $duration, $area, $queries);
    }

    /**
     * The Redis cache key holding the cached p95 duration (in seconds) for a
     * given traffic area — admin panel requests and everything else are
     * tracked, and warned about, independently since their latency profiles
     * differ (admin CRUD/reporting is naturally heavier than public pages).
     */
    public static function p95CacheKey(string $area): string
    {
        return "metrics:request_duration_p95_seconds:{$area}";
    }

    private function area(Request $request): string
    {
        return $request->is('admin', 'admin/*') ? 'admin' : 'user';
    }

    /**
     * Records a request that ran slower than the cached p95 for its area.
     *
     * Every Redis call here is inside the try: this runs on the terminating
     * request, so an unreachable or slow cache would otherwise turn a merely
     * slow request into a failed one, and the recording is bookkeeping that
     * nothing downstream depends on. Note the self-reinforcing shape it
     * guards — the slower a request is, the more likely it is to take this
     * branch and so to pay for the extra reads and writes on top.
     */
    private function warnIfSlowerThanP95(Request $request, Response $response, float $duration, string $area, int $queries): void
    {
        try {
            $p95 = Cache::store('redis')->get(self::p95CacheKey($area));

            if ($p95 === null || $duration <= $p95) {
                return;
            }

            $method = $request->method();
            $route = $request->route()?->uri() ?? 'unmatched';
            $status = $response->getStatusCode();
            $durationMs = round($duration * 1000, 1);
            $p95Ms = round($p95 * 1000, 1);
            $memoryMb = round(memory_get_peak_usage(true) / 1048576, 1);

            Log::warning('Request duration exceeded p95 threshold', [
                'area' => $area,
                'method' => $method,
                'route' => $route,
                'status' => $status,
                'duration_ms' => $durationMs,
                'p95_ms' => $p95Ms,
                'queries' => $queries,
                'memory_mb' => $memoryMb,
            ]);

            $this->slowRequests->record($area, [
                'method' => $method,
                'route' => $route,
                'status' => $status,
                'durationMs' => $durationMs,
                'p95Ms' => $p95Ms,
                'queries' => $queries,
                'memoryMb' => $memoryMb,
                'occurredAt' => now()->toDateTimeString(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
