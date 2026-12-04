<?php

namespace Tests\Feature;

use App\Enums\Rating;
use App\Models\Lexema;
use App\Models\ReviewLog;
use App\Models\User;
use App\Models\UserLexema;
use App\Services\GradeLexemeReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GradeLexemeReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_review_creates_a_user_lexema_row_and_a_review_log(): void
    {
        $user = User::factory()->create();
        $lexema = Lexema::factory()->create(['word' => 'куче']);

        app(GradeLexemeReviewService::class)->grade($user, $lexema, isCorrect: true, hintUsed: false, responseMs: 1200, at: now());

        $row = UserLexema::query()
            ->where('user_id', $user->id)
            ->where('lexema_id', $lexema->id)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(1, $row->reps_total);
        $this->assertSame(0, $row->lapses);
        $this->assertNotNull($row->due_at);
        $this->assertNotNull($row->last_reviewed_at);
        $this->assertGreaterThan(0, $row->stability);

        $log = ReviewLog::query()->where('user_id', $user->id)->where('lexema_id', $lexema->id)->first();
        $this->assertNotNull($log);
        $this->assertSame(Rating::Easy->value, $log->rating);
        $this->assertNull($log->stability_before);
        $this->assertSame('fsrs-6', $log->scheduler);
    }

    public function test_an_incorrect_answer_increments_lapses_on_a_repeat_review(): void
    {
        $user = User::factory()->create();
        $lexema = Lexema::factory()->create(['word' => 'котка']);

        $service = app(GradeLexemeReviewService::class);
        $service->grade($user, $lexema, isCorrect: true, hintUsed: false, responseMs: 1000, at: now());
        $service->grade($user, $lexema, isCorrect: false, hintUsed: false, responseMs: 4000, at: now());

        $row = UserLexema::query()
            ->where('user_id', $user->id)
            ->where('lexema_id', $lexema->id)
            ->first();

        $this->assertSame(2, $row->reps_total);
        $this->assertSame(1, $row->lapses);

        $this->assertSame(2, ReviewLog::query()->count());
    }

    /**
     * Another worker grading the same new word may have inserted the row a
     * moment earlier, still without a memory state. Grading then goes through
     * rather than failing on the unique index, keeps the one row, and counts
     * as the word's first review.
     */
    public function test_a_row_inserted_without_a_memory_state_is_graded_as_a_first_review(): void
    {
        $user = User::factory()->create();
        $lexema = Lexema::factory()->create(['word' => 'хляб']);
        UserLexema::query()->insert(['user_id' => $user->id, 'lexema_id' => $lexema->id]);

        app(GradeLexemeReviewService::class)->grade($user, $lexema, isCorrect: true, hintUsed: false, responseMs: 1000, at: now());

        $rows = UserLexema::query()->where('user_id', $user->id)->where('lexema_id', $lexema->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]->reps_total);
        $this->assertGreaterThan(0, $rows[0]->stability);
        $this->assertNull(ReviewLog::query()->sole()->stability_before);
    }
}
