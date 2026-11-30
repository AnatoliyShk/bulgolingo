<?php

namespace App\Services;

use App\Enums\ExerciseType;
use App\Enums\UserType;
use App\Models\Type;
use App\Models\User;
use App\Models\UserLexema;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[Singleton]
class StatsService
{
    public function __construct(
        private readonly ProgressService $progressService,
        private readonly CompletedLessonStatsCacheService $lessonStatsCache,
        private readonly ExerciseActivityCacheService $activityCache,
        private readonly TopUsersCacheService $topUsersCache,
    ) {}

    /**
     * Everything the stats page shows for $user as of $now, which the caller
     * reads once.
     */
    public function build(User $user, CarbonInterface $now): array
    {
        $completedLessonStats = $this->completedLessonStats($user);

        $days = $this->activityDayRange($now);
        $countsByTypeAndDay = $this->exerciseActivityCounts($user->id, $days);

        return [
            'completedLessons' => $completedLessonStats['completed_lessons'],
            'completedExercises' => $completedLessonStats['total_exercises'],
            'completedLearningPaths' => $completedLessonStats['completed_paths'],
            'lexemas' => UserLexema::lexemas($user),
            'activityByType' => $this->activityByType($countsByTypeAndDay),
            'activityDays' => $this->activityWeekLabels($days),
            'topUsers' => $this->topUsersByExperience($user),
        ];
    }

    /**
     * avatar_path has to be selected for avatarUrl() to find it — the accessor
     * reads the column, so a narrowed select would silently leave every face
     * blank rather than fail. Signing five links costs five local HMACs and no
     * round trip, which is what makes it affordable to do per render for a list
     * this short.
     *
     * The rows come from TopUsersCacheService, so the users table is sorted
     * once every 30 minutes rather than on every view (or on every view while
     * Redis is unreachable). The avatar URL is signed here, after the cache,
     * because it expires in an hour, and isCurrentUser belongs to this viewer
     * alone.
     *
     * @return array<int, array{id: int, name: string, experience: int, avatarUrl: string|null, isCurrentUser: bool}>
     */
    private function topUsersByExperience(User $user): array
    {
        $rows = $this->topUsersCache->remember(function () {
            $excludedTypeIds = Type::query()
                ->whereIn('name', [UserType::Playwright->value, UserType::Filler->value])
                ->pluck('id');

            return User::query()
                ->whereNotIn('type_id', $excludedTypeIds)
                ->orderByDesc('experience')
                ->orderBy('id')
                ->limit(5)
                ->toBase()
                ->get(['id', 'name', 'experience', 'avatar_path'])
                ->map(fn (object $row) => (array) $row)
                ->all();
        });

        return User::hydrate($rows)
            ->map(fn (User $topUser) => [
                'id' => $topUser->id,
                'name' => $topUser->name,
                'experience' => $topUser->experience,
                'avatarUrl' => $topUser->avatarUrl(),
                'isCurrentUser' => $topUser->id === $user->id,
            ])
            ->toArray();
    }

    /**
     * @return array{completed_lessons: int, total_exercises: int, completed_paths: int}
     */
    private function completedLessonStats(User $user): array
    {
        $stats = $this->lessonStatsCache->get($user->id);

        if ($stats === null) {
            $stats = $this->progressService->completedLessonStats($user);

            $this->lessonStatsCache->warm($user->id, $stats);
        }

        return $stats;
    }

    /**
     * 49 days back so the activity chart can bucket into 7 full weeks; the
     * cache below still holds a field per day, only the chart output groups
     * them. This range is the one definition of the window — the database
     * fallback reads its first day rather than counting back on its own, so
     * the two cannot drift into a query narrower than the chart it fills.
     * The days are learner days, ending on $now's date in the learner time
     * zone, so the chart and the streak agree on which day an answer fell on.
     */
    private function activityDayRange(CarbonInterface $now): Collection
    {
        $today = $now->copy()->setTimezone(config('learning.timezone'))->startOfDay();

        return collect(range(48, 0))->map(fn ($i) => $today->copy()->subDays($i)->toDateString());
    }

    /**
     * One label per week bucket, named after the bucket's first day.
     */
    private function activityWeekLabels(Collection $days): array
    {
        return $days->chunk(7)
            ->map(fn ($week) => Carbon::parse($week->first())->format('M j'))
            ->values()
            ->toArray();
    }

    /**
     * @return Collection<string, Collection<int, int>> keyed by ExerciseType value, one count per day (same order as $days)
     */
    private function exerciseActivityCounts(int $userId, Collection $days): Collection
    {
        $counts = $this->activityCache->get($userId, $days);

        if ($counts === null) {
            $counts = $this->exerciseActivityCountsFromDatabase($userId, $days);

            $this->activityCache->warm($userId, $days, $counts);
        }

        return $counts;
    }

    /**
     * Completions per type and learner day. created_at is stored in UTC
     * without a zone, so it is read as UTC and converted to the learner time
     * zone before its date is taken, and the window opens at the first day's
     * learner midnight, converted back to UTC to compare with the column.
     *
     * @return Collection<string, Collection<string, int>> keyed by ExerciseType value, then by day
     */
    private function exerciseActivityCountsFromDatabase(int $userId, Collection $days): Collection
    {
        $timezone = config('learning.timezone');

        $rawActivity = DB::table('user_exercise_completions')
            ->join('exercises', 'exercises.id', '=', 'user_exercise_completions.exercise_id')
            ->selectRaw(
                "exercises.decision_type, DATE(user_exercise_completions.created_at AT TIME ZONE 'UTC' AT TIME ZONE ?) as day, COUNT(*) as cnt",
                [$timezone],
            )
            ->where('user_exercise_completions.user_id', $userId)
            ->where('user_exercise_completions.created_at', '>=', Carbon::parse($days->first(), $timezone)->utc())
            ->groupBy('exercises.decision_type', 'day')
            ->get()
            ->groupBy('decision_type');

        return collect(ExerciseType::cases())->mapWithKeys(function ($type) use ($days, $rawActivity) {
            $byDay = ($rawActivity->get($type->value) ?? collect())->keyBy('day');

            return [$type->value => $days->mapWithKeys(fn ($d) => [$d => (int) ($byDay->get($d)?->cnt ?? 0)])];
        });
    }

    /**
     * Daily counts summed into 7-day buckets, so the chart shows a 7-week
     * interval by default instead of raw daily activity.
     */
    private function activityByType(Collection $countsByTypeAndDay): array
    {
        return collect(ExerciseType::cases())->map(fn ($type) => [
            'name' => $type->getDescription(),
            'type' => $type->value,
            'values' => $countsByTypeAndDay->get($type->value)
                ->values()
                ->chunk(7)
                ->map(fn ($week) => $week->sum())
                ->values()
                ->toArray(),
        ])->values()->toArray();
    }
}
