<?php

namespace App\Providers;

use App\Models\User;
use App\Models\UserExerciseCompletion;
use App\Observers\UserExerciseCompletionObserver;
use App\Services\CacheHitRateCacheService;
use App\Services\CompletedLessonStatsCacheService;
use App\Services\ExerciseActivityCacheService;
use App\Services\GroqRateLimitCacheService;
use App\Services\SiteSettingsService;
use App\Services\SlowRequestCacheService;
use App\Services\TopUsersCacheService;
use App\Services\VitalsCacheService;
use App\Ssr\PageSsrGateway;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Inertia\Ssr\Gateway;
use Laravel\Mcp\Client;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The cache services whose data has to outlive a deploy and be shared by
     * the web, queue and scheduler processes, whatever CACHE_STORE says.
     */
    private const REDIS_CACHE_SERVICES = [
        CacheHitRateCacheService::class,
        CompletedLessonStatsCacheService::class,
        ExerciseActivityCacheService::class,
        SlowRequestCacheService::class,
        TopUsersCacheService::class,
        VitalsCacheService::class,
    ];

    /**
     * Gives the cache services their store: this is the one place that picks
     * Redis for them, so a test can rebind the store, or mock a service
     * outright, without touching the services themselves. Every other
     * Repository type-hint keeps the default store.
     */
    public function register(): void
    {
        $this->app->when(self::REDIS_CACHE_SERVICES)
            ->needs(Repository::class)
            ->give(fn () => Cache::store('redis'));

        $this->app->bind(Gateway::class, PageSsrGateway::class);
    }

    /**
     * Bootstrap any application services. The log viewer is for admins alone:
     * the read-only admin visitor role is kept out, since logs can carry user
     * emails and the viewer can delete log files. Every HTTP client response
     * is offered to the Groq rate-limit cache, which keeps only Groq
     * transcription headers, because the AI SDK hands back the transcript
     * without them.
     */
    public function boot(): void
    {
        Gate::define('viewLogViewer', fn (User $user) => $user->isAdmin());

        UserExerciseCompletion::observe(UserExerciseCompletionObserver::class);
        if (! function_exists('nativephp_call')) {
            Vite::prefetch(concurrency: 3);
        }

        Event::listen(function (CacheHit $event) {
            if (static::isTrackedCacheEvent($event)) {
                app(CacheHitRateCacheService::class)->recordHit();
            }
        });

        Event::listen(function (CacheMissed $event) {
            if (static::isTrackedCacheEvent($event)) {
                app(CacheHitRateCacheService::class)->recordMiss();
            }
        });

        Event::listen(function (ResponseReceived $event) {
            app(GroqRateLimitCacheService::class)->record($event->request, $event->response, now());
        });

        RateLimiter::for('api', static::apiLimit(...));
        RateLimiter::for('learning-path-search', static::learningPathSearchLimit(...));
        RateLimiter::for('stats-view', static::statsViewLimit(...));
        RateLimiter::for('exercise-completion', static::exerciseCompletionLimit(...));
        RateLimiter::for('tutor-bot', static::tutorBotLimit(...));

        Mcp::registerClient('balkanbuddy', fn () => Client::web(config('services.balkanbuddy.mcp_url'))
            ->withToken(config('services.balkanbuddy.mcp_token')));

        Passport::authorizationView(fn (array $parameters) => view('mcp::authorize', $parameters));
    }

    /**
     * Every API request is capped at 1000 a minute per access token, or per
     * address without one.
     */
    private static function apiLimit(Request $request): Limit
    {
        $key = $request->user()?->currentAccessToken()?->id ?? $request->ip();

        return Limit::perMinute(1000)->by("key:$key");
    }

    /**
     * The catalog is public and every search is a paid embedding call, so a
     * search is capped per viewer — the user when signed in, the address
     * otherwise. Loading the catalog without a search costs nothing extra and
     * is not limited, and neither is anything while search is turned off,
     * since the controller then ignores q and embeds nothing.
     */
    private static function learningPathSearchLimit(Request $request): Limit
    {
        return filled($request->query('q')) && app(SiteSettingsService::class)->embeddingSearchEnabled()
            ? Limit::perMinute(20)->by('learning-path-search:'.($request->user()?->id ?? $request->ip()))
            : Limit::none();
    }

    /**
     * The stats page rebuilds several aggregates per view (completed lesson
     * counts, activity-by-day, the leaderboard) with no caching, so repeated
     * views are capped per user. The route requires `auth`, so the user is
     * always present and no IP fallback is needed.
     */
    private static function statsViewLimit(Request $request): Limit
    {
        return Limit::perMinute(30)->by('stats-view:'.$request->user()->id);
    }

    /**
     * Completion sits on the hot path of doing exercises, so the cap stays
     * loose enough for legitimate rapid-fire answering while still bounding a
     * scripted client hammering the endpoint. The route requires `auth`, so
     * the user is always present and no IP fallback is needed.
     */
    private static function exerciseCompletionLimit(Request $request): Limit
    {
        return Limit::perMinute(60)->by('exercise-completion:'.$request->user()->id);
    }

    /**
     * The tutor answers anonymous visitors on the welcome page and every reply
     * is a paid completion, so the cap is the tightest of the three: tight
     * enough that a scripted client cannot run up a bill, loose enough for a
     * real back-and-forth. It is keyed by the viewer — the user when signed
     * in, the address otherwise — the way the catalog search is, and drops to
     * no limit while the bot is switched off, since the controller then
     * refuses before reaching a provider.
     */
    private static function tutorBotLimit(Request $request): Limit
    {
        return app(SiteSettingsService::class)->tutorBotEnabled()
            ? Limit::perMinute(3)->by('tutor-bot:'.($request->user()?->id ?? $request->ip()))
            : Limit::none();
    }

    /**
     * Scopes hit-rate tracking to the "redis" store, where the app's own data
     * caching (CompletedLessonStatsCacheService, ExerciseActivityCacheService) lives, and
     * excludes the metrics/vitals bookkeeping keys themselves — otherwise the
     * default store's framework-internal lookups (e.g. login throttling) and
     * the dashboard reading its own counters would dilute the signal.
     */
    private static function isTrackedCacheEvent(CacheHit|CacheMissed $event): bool
    {
        return $event->storeName === 'redis'
            && ! str_starts_with($event->key, 'metrics:')
            && ! str_starts_with($event->key, 'vitals:');
    }
}
