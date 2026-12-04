<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory;
use Tests\TestCase;

class MetricsQueueStatsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_queue_depth_is_listed_per_queue_by_name(): void
    {
        $registry = new CollectorRegistry(new InMemory, false);
        $depth = $registry->registerGauge('laravel', 'queue_depth', 'Jobs waiting', ['queue']);

        $depth->set(7, ['learning_path']);
        $depth->set(2, ['default']);

        $this->app->instance(CollectorRegistry::class, $registry);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.metrics.user'))
            ->assertInertia(fn (Assert $page) => $page->where('queues', [
                ['name' => 'default', 'depth' => 2],
                ['name' => 'learning_path', 'depth' => 7],
            ]));
    }
}
