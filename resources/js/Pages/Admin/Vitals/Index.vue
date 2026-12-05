<script setup>
import '@/assets/scss/components/admin/vitals.scss';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Breadcrumb from '@/Components/Breadcrumb.vue';
import { computed, ref } from 'vue';

const props = defineProps({
    metrics: {
        type: Array,
        default: () => [],
    },
});

const RATINGS = {
    good: { label: 'Good', modifier: 'good' },
    needsImprovement: { label: 'Needs improvement', modifier: 'needs-improvement' },
    poor: { label: 'Poor', modifier: 'poor' },
};

const formatNumber = (value, unit) => {
    if (value === null || value === undefined) {
        return '—';
    }

    return unit === 'score' ? Number(value).toFixed(3) : `${Math.round(value)}ms`;
};

const formatValue = (metric) => formatNumber(metric.p75, metric.unit);

const formatDate = (iso) => (iso ? new Date(iso).toLocaleString() : '—');

// The samples table shows one metric at a time, the first until another tab
// is picked. Only INP beacons carry the interaction's type and timings, so
// those columns appear for it alone.
const selectedName = ref(props.metrics[0]?.name ?? null);
const selected = computed(() => props.metrics.find((metric) => metric.name === selectedName.value) ?? null);
const isInteraction = computed(() => selected.value?.name === 'INP');

const ratingPercent = (metric, key) => {
    if (metric.count === 0) {
        return 0;
    }

    return (metric.ratings[key] / metric.count) * 100;
};
</script>

<template>
    <AuthenticatedLayout>
        <template #header>
            <Breadcrumb :items="[
                { label: 'Admin', href: route('admin.index') },
                { label: 'Web Vitals' },
            ]" />
        </template>

        <div class="admin-vitals__body">
            <div class="admin-vitals__container">
                <section class="admin-vitals__grid">
                    <div v-for="metric in metrics" :key="metric.name" class="admin-vitals__panel">
                        <h2 class="admin-vitals__panel-title">{{ metric.name }}</h2>
                        <p class="admin-vitals__panel-subtitle">{{ metric.label }}</p>

                        <template v-if="metric.count > 0">
                            <div class="admin-vitals__stat">
                                <span class="admin-vitals__stat-value">{{ formatValue(metric) }}</span>
                                <span class="admin-vitals__stat-label">p75 of {{ metric.count }} samples</span>
                            </div>

                            <div class="admin-vitals__bar">
                                <div
                                    class="admin-vitals__bar-segment admin-vitals__bar-segment--good"
                                    :style="{ width: `${ratingPercent(metric, 'good')}%` }"
                                />
                                <div
                                    class="admin-vitals__bar-segment admin-vitals__bar-segment--needs-improvement"
                                    :style="{ width: `${ratingPercent(metric, 'needsImprovement')}%` }"
                                />
                                <div
                                    class="admin-vitals__bar-segment admin-vitals__bar-segment--poor"
                                    :style="{ width: `${ratingPercent(metric, 'poor')}%` }"
                                />
                            </div>

                            <ul class="admin-vitals__legend">
                                <li><span class="admin-vitals__legend-swatch admin-vitals__legend-swatch--good" />Good: {{ metric.ratings.good }}</li>
                                <li><span class="admin-vitals__legend-swatch admin-vitals__legend-swatch--needs-improvement" />Needs improvement: {{ metric.ratings.needsImprovement }}</li>
                                <li><span class="admin-vitals__legend-swatch admin-vitals__legend-swatch--poor" />Poor: {{ metric.ratings.poor }}</li>
                            </ul>
                        </template>
                        <p v-else class="admin-vitals__empty">No {{ metric.name }} samples recorded yet.</p>
                    </div>
                </section>

                <section v-if="selected" class="admin-vitals__samples">
                    <h2 class="admin-vitals__panel-title">Samples</h2>
                    <p class="admin-vitals__panel-subtitle">
                        Every kept sample, newest first. Page is the screen the visitor was on when the value was sent.
                    </p>

                    <div class="admin-vitals__tabs" role="tablist" aria-label="Metric">
                        <button
                            v-for="metric in metrics"
                            :key="metric.name"
                            type="button"
                            role="tab"
                            class="admin-vitals__tab"
                            :class="{ 'admin-vitals__tab--active': metric.name === selectedName }"
                            :aria-selected="metric.name === selectedName"
                            @click="selectedName = metric.name"
                        >
                            {{ metric.name }} ({{ metric.count }})
                        </button>
                    </div>

                    <div v-if="selected.samples.length" class="admin-vitals__table-wrap">
                        <table class="admin-vitals__table">
                            <thead>
                                <tr>
                                    <th>Recorded</th>
                                    <th>Page</th>
                                    <th>Value</th>
                                    <th>Rating</th>
                                    <th>Element</th>
                                    <template v-if="isInteraction">
                                        <th>Interaction</th>
                                        <th>Input delay</th>
                                        <th>Processing</th>
                                        <th>Presentation</th>
                                    </template>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(sample, index) in selected.samples" :key="index" class="admin-vitals__sample">
                                    <td>{{ formatDate(sample.recordedAt) }}</td>
                                    <td>{{ sample.route ?? '—' }}</td>
                                    <td>{{ formatNumber(sample.value, selected.unit) }}</td>
                                    <td>
                                        <span class="admin-vitals__rating" :class="`admin-vitals__rating--${RATINGS[sample.rating].modifier}`">
                                            {{ RATINGS[sample.rating].label }}
                                        </span>
                                    </td>
                                    <td class="admin-vitals__target" :title="sample.target ?? undefined">{{ sample.target ?? '—' }}</td>
                                    <template v-if="isInteraction">
                                        <td>{{ sample.type ?? '—' }}</td>
                                        <td>{{ formatNumber(sample.inputDelay, 'ms') }}</td>
                                        <td>{{ formatNumber(sample.processing, 'ms') }}</td>
                                        <td>{{ formatNumber(sample.presentation, 'ms') }}</td>
                                    </template>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="admin-vitals__empty">No {{ selected.name }} samples recorded yet.</p>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
