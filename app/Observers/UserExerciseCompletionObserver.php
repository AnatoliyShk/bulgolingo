<?php

namespace App\Observers;

use App\Models\UserExerciseCompletion;
use App\Services\CompletionCacheSyncService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class UserExerciseCompletionObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly CompletionCacheSyncService $sync) {}

    public function created(UserExerciseCompletion $pivot): void
    {
        $this->sync->recorded(
            $pivot->user_id,
            $pivot->exercise_id,
            $pivot->created_at,
        );
    }

    public function deleted(UserExerciseCompletion $pivot): void
    {
        $this->sync->removed(
            $pivot->user_id,
            $pivot->exercise_id,
            $pivot->created_at,
        );
    }
}
