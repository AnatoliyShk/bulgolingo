<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

/**
 * Groq's daily request budget for transcription, as its last response reported
 * it. Groq has no endpoint that reports usage without spending a request, and
 * its audio-seconds limits travel in no header, so this is the request count
 * seen on the most recent real call.
 */
#[Singleton]
class GroqRateLimitCacheService
{
    private const KEY = 'ai:groq:transcription_rate_limit';

    private const TTL_SECONDS = 86400;

    private const UNIT_SECONDS = ['ms' => 0.001, 's' => 1, 'm' => 60, 'h' => 3600];

    public function __construct(private readonly Repository $store) {}

    /**
     * Keeps the `x-ratelimit-*-requests` headers (requests per day) of a Groq
     * transcription response, and on a 429 the moment its `retry-after` ends.
     * Responses from any other host or endpoint are ignored: OpenAI sends the
     * same header names counted per minute. A 429 without the limit headers
     * keeps the counts already stored.
     */
    public function record(Request $request, Response $response, CarbonInterface $at): void
    {
        if (! str_starts_with($request->url(), static::baseUrl().'/audio/transcriptions')) {
            return;
        }

        $limit = $response->header('x-ratelimit-limit-requests');
        $throttled = $response->status() === 429;

        if ($limit === '' && ! $throttled) {
            return;
        }

        $previous = $this->store->get(self::KEY, []);

        $this->store->put(self::KEY, [
            'limit' => $limit === '' ? ($previous['limit'] ?? null) : (int) $limit,
            'remaining' => $limit === '' ? ($previous['remaining'] ?? null) : (int) $response->header('x-ratelimit-remaining-requests'),
            'resets_at' => $limit === ''
                ? ($previous['resets_at'] ?? null)
                : $at->copy()->addMilliseconds((int) round(static::durationSeconds($response->header('x-ratelimit-reset-requests')) * 1000))->toIso8601String(),
            'blocked_until' => $throttled ? $at->copy()->addSeconds((int) $response->header('retry-after'))->toIso8601String() : null,
            'checked_at' => $at->toIso8601String(),
        ], self::TTL_SECONDS);
    }

    /**
     * What the exercise form shows about the transcription budget, or null when
     * transcription does not go to Groq. Before the first call only
     * `available` is known. Groq is unavailable until a 429's `retry-after`
     * has passed, or, with no requests left, until the reported reset.
     *
     * @return array{available: bool, percent: ?int, remaining: ?int, limit: ?int, resets_at: ?string, blocked_until: ?string, checked_at: ?string}|null
     */
    public function status(CarbonInterface $at): ?array
    {
        if (! static::isTranscriptionProvider()) {
            return null;
        }

        $stored = $this->store->get(self::KEY, []);
        $limit = $stored['limit'] ?? null;
        $remaining = $stored['remaining'] ?? null;
        $resetsAt = $stored['resets_at'] ?? null;
        $blockedUntil = $stored['blocked_until'] ?? null;

        $blocked = $blockedUntil !== null && $at->lt(Carbon::parse($blockedUntil));
        $exhausted = $remaining === 0 && $resetsAt !== null && $at->lt(Carbon::parse($resetsAt));

        return [
            'available' => ! $blocked && ! $exhausted,
            'percent' => $limit > 0 && $remaining !== null ? (int) floor($remaining * 100 / $limit) : null,
            'remaining' => $remaining,
            'limit' => $limit,
            'resets_at' => $resetsAt,
            'blocked_until' => $blocked ? $blockedUntil : null,
            'checked_at' => $stored['checked_at'] ?? null,
        ];
    }

    /**
     * Seconds in a Groq reset value, a Go-style duration such as `2m59.56s`,
     * `7.66s` or `500ms`; anything unparsable counts as zero.
     */
    public static function durationSeconds(string $value): float
    {
        preg_match_all('/(\d+(?:\.\d+)?)(ms|h|m|s)/', $value, $parts, PREG_SET_ORDER);

        return array_sum(array_map(
            fn (array $part) => (float) $part[1] * self::UNIT_SECONDS[$part[2]],
            $parts,
        ));
    }

    private static function isTranscriptionProvider(): bool
    {
        return config('ai.providers.'.config('ai.default_for_transcription').'.driver') === 'groq';
    }

    private static function baseUrl(): string
    {
        return rtrim(config('ai.providers.groq.url', 'https://api.groq.com/openai/v1'), '/');
    }
}
