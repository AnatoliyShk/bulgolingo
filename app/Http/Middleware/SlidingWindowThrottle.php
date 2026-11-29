<?php

namespace App\Http\Middleware;

use App\Support\RedisScript;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\ThrottleRequests;

class SlidingWindowThrottle extends ThrottleRequests
{
    /**
     * Counts the request against every limit in one atomic Redis script. The
     * keys share a hash tag so they land in the same Redis Cluster slot. The
     * script returns {0, failed limit index, retry after} when it rejects and
     * {1, remaining per limit...} when it allows, and the response headers keep
     * the lowest remaining across limits, as Laravel's do. A Redis failure
     * lets the request through, so an outage does not take the app down,
     * except on the tutor: it is public and every reply is a paid model call,
     * so without a working limit it answers 503 instead.
     */
    protected function handleRequest($request, Closure $next, array $limits)
    {
        $limits = array_values($limits);
        $now = microtime(true);

        $tag = '{'.$limits[0]->key.'}';

        $keys = [];
        $args = [$now];

        foreach ($limits as $limit) {
            $window = intdiv((int) $now, $limit->decaySeconds);
            $base = "rl:{$tag}:{$limit->key}:";

            array_push($keys, $base.$window, $base.($window - 1));
            array_push($args, $limit->maxAttempts, $limit->decaySeconds);
        }

        try {
            $result = RedisScript::named('sliding_window')->run($keys, $args);
        } catch (\Throwable $e) {
            report($e);

            abort_if($request->routeIs('tutor.ask'), 503);

            return $next($request);
        }

        if ((int) $result[0] === 0) {
            $limit = $limits[$result[1] - 1];
            $headers = $this->getHeaders($limit->maxAttempts, 0, (int) $result[2]);

            throw is_callable($limit->responseCallback)
                ? new HttpResponseException(($limit->responseCallback)($request, $headers))
                : new ThrottleRequestsException('Too Many Attempts.', null, $headers);
        }

        $response = $next($request);

        foreach ($limits as $i => $limit) {
            $response = $this->addHeaders($response, $limit->maxAttempts, (int) $result[$i + 1]);
        }

        return $response;
    }
}
