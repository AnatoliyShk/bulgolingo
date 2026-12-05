<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\VitalsCacheService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VitalsPageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->when(VitalsCacheService::class)
            ->needs(Repository::class)
            ->give(fn () => Cache::store('array'));
    }

    // Every field a beacon carried reaches the page, newest sample first, each
    // rated by the same thresholds as the breakdown; a sample stored before a
    // field existed shows it as null rather than breaking the page.
    public function test_every_sample_is_listed_newest_first_with_all_its_fields(): void
    {
        $vitals = app(VitalsCacheService::class);
        $vitals->record('INP', ['name' => 'INP', 'value' => 120]);
        $vitals->record('INP', [
            'name' => 'INP',
            'value' => 640,
            'route' => 'Exercise/Show',
            'target' => 'button.nb-ex-action',
            'type' => 'pointer',
            'inputDelay' => 12,
            'processing' => 500,
            'presentation' => 128,
            'recorded_at' => '2026-12-04T10:00:00+00:00',
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.vitals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Vitals/Index')
                ->where('metrics.1.name', 'INP')
                ->where('metrics.1.ratings', ['good' => 1, 'needsImprovement' => 0, 'poor' => 1])
                ->where('metrics.1.samples', [
                    [
                        'recordedAt' => '2026-12-04T10:00:00+00:00',
                        'route' => 'Exercise/Show',
                        'value' => 640,
                        'rating' => 'poor',
                        'target' => 'button.nb-ex-action',
                        'type' => 'pointer',
                        'inputDelay' => 12,
                        'processing' => 500,
                        'presentation' => 128,
                    ],
                    [
                        'recordedAt' => null,
                        'route' => null,
                        'value' => 120,
                        'rating' => 'good',
                        'target' => null,
                        'type' => null,
                        'inputDelay' => null,
                        'processing' => null,
                        'presentation' => null,
                    ],
                ])
                ->where('metrics.0.samples', [])
                ->where('metrics.0.ratings', ['good' => 0, 'needsImprovement' => 0, 'poor' => 0])
            );
    }

    public function test_a_value_between_the_bounds_needs_improvement(): void
    {
        app(VitalsCacheService::class)->record('LCP', ['name' => 'LCP', 'value' => 3000]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.vitals.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('metrics.0.samples.0.rating', 'needsImprovement')
                ->where('metrics.0.ratings.needsImprovement', 1)
            );
    }
}
