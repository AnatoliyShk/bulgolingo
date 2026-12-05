<?php

namespace App\Providers;

use App\Enums\UserType;
use App\Models\User;
use App\Models\UserExerciseCompletion;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\Adapter;
use Prometheus\Storage\Redis;
use Spatie\Prometheus\Facades\Prometheus;

class PrometheusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Adapter::class, function () {
            return new Redis($this->storageOptions());
        });

        $this->app->singleton(CollectorRegistry::class, function ($app) {
            return new CollectorRegistry($app->make(Adapter::class), false);
        });
    }

    /**
     * The gauges' closures run only when /prometheus is scraped, so booting
     * the app never queries the database.
     */
    public function boot(): void
    {
        Prometheus::addGauge('Users')
            ->helpText('Number of regular users')
            ->value(fn () => User::whereRelation('type', 'name', UserType::Regular)->count());

        Prometheus::addGauge('Completed exercises')
            ->helpText('Number of exercise completions across all users')
            ->value(fn () => UserExerciseCompletion::count());
    }

    /**
     * Build the Prometheus storage options from the default Redis connection.
     * The connection config is resolved the same way Laravel's own Redis
     * manager resolves it, so a single REDIS_URL and a tls:// scheme both work,
     * and — most importantly — the ACL username is passed through: managed
     * Redis instances (Laravel Cloud) disable the "default" user, so
     * authenticating with the password alone is rejected with WRONGPASS.
     * Metrics are kept in their own Redis database so their keys can never
     * collide with the cache or queue ones. An empty username or password
     * means none, as it does for Laravel's own connector: the Prometheus
     * client would otherwise send AUTH with an empty string, which a Redis
     * without a password rejects.
     */
    private function storageOptions(): array
    {
        $config = new ConfigurationUrlParser()->parseConfiguration(
            config('database.redis.default', [])
        );

        $scheme = strtolower($config['driver'] ?? '');
        $host = (string) ($config['host'] ?? '127.0.0.1');

        return [
            'host' => in_array($scheme, ['tcp', 'tls']) ? Str::start($host, "{$scheme}://") : $host,
            'port' => (int) ($config['port'] ?? 6379),
            'user' => ($config['username'] ?? null) ?: null,
            'password' => ($config['password'] ?? null) ?: null,
            'database' => 2,
            'timeout' => 0.1,
            'read_timeout' => 0.1,
        ];
    }
}
