<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\VitalsCacheService;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class VitalsController extends Controller
{
    /**
     * Field-data rating thresholds from web.dev/articles/vitals, keyed by
     * metric name. A sample rates "good" at/under the first bound, "poor"
     * over the second, "needs improvement" in between.
     */
    private const THRESHOLDS = [
        'LCP' => ['label' => 'Largest Contentful Paint', 'unit' => 'ms', 'good' => 2500, 'poor' => 4000],
        'INP' => ['label' => 'Interaction to Next Paint', 'unit' => 'ms', 'good' => 200, 'poor' => 500],
        'CLS' => ['label' => 'Cumulative Layout Shift', 'unit' => 'score', 'good' => 0.1, 'poor' => 0.25],
        'TTFB' => ['label' => 'Time to First Byte', 'unit' => 'ms', 'good' => 800, 'poor' => 1800],
    ];

    /**
     * Each metric's p75 and rating breakdown, plus every kept sample, newest
     * first, with everything its beacon carried: the page component it was
     * sent from and, for INP, the interaction's target, type and timings. A
     * sample stored before a field existed shows that field as null.
     */
    public function index(VitalsCacheService $vitals): Response
    {
        $metrics = collect(self::THRESHOLDS)->map(function (array $thresholds, string $name) use ($vitals) {
            $samples = collect($vitals->get($name));
            $values = $samples->pluck('value')->sort()->values();

            return [
                'name' => $name,
                'label' => $thresholds['label'],
                'unit' => $thresholds['unit'],
                'count' => $values->count(),
                'p75' => $this->percentile($values, 0.75),
                'ratings' => [
                    'good' => 0,
                    'needsImprovement' => 0,
                    'poor' => 0,
                    ...$values->countBy(fn ($value) => $this->rating($value, $thresholds))->all(),
                ],
                'samples' => $samples->reverse()->values()->map(fn (array $sample) => [
                    'recordedAt' => $sample['recorded_at'] ?? null,
                    'route' => $sample['route'] ?? null,
                    'value' => $sample['value'],
                    'rating' => $this->rating($sample['value'], $thresholds),
                    'target' => $sample['target'] ?? null,
                    'type' => $sample['type'] ?? null,
                    'inputDelay' => $sample['inputDelay'] ?? null,
                    'processing' => $sample['processing'] ?? null,
                    'presentation' => $sample['presentation'] ?? null,
                ])->all(),
            ];
        })->values()->all();

        return Inertia::render('Admin/Vitals/Index', [
            'metrics' => $metrics,
        ]);
    }

    private function percentile(Collection $sortedValues, float $p): ?float
    {
        if ($sortedValues->isEmpty()) {
            return null;
        }

        $index = (int) ceil($p * $sortedValues->count()) - 1;

        return round($sortedValues[max(0, $index)], 4);
    }

    /**
     * "good" at or under the first bound, "poor" over the second, and
     * "needsImprovement" in between, the keys the page's breakdown uses.
     */
    private function rating(float|int $value, array $thresholds): string
    {
        return match (true) {
            $value <= $thresholds['good'] => 'good',
            $value > $thresholds['poor'] => 'poor',
            default => 'needsImprovement',
        };
    }
}
