<?php

namespace Tests\Feature\Admin;

use App\Models\Exercise;
use App\Models\Language;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Transcription;
use RuntimeException;
use Tests\TestCase;

class TranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const GROQ_TRANSCRIPTIONS = 'https://api.groq.com/openai/v1/audio/transcriptions';

    // Pinned so a local AI_TRANSCRIPTION_PROVIDER in .env cannot change what
    // these tests send.
    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.default_for_transcription' => 'groq', 'ai.providers.groq.key' => 'test-key']);
    }

    // A fake upload reports its size but holds no bytes, and the SDK refuses
    // empty audio, so the clip gets some content.
    private function clip(): UploadedFile
    {
        $clip = UploadedFile::fake()->create('clip.mp3', 10, 'audio/mpeg');
        file_put_contents($clip->getPathname(), 'not really mp3 bytes');

        return $clip;
    }

    private function transcribe(?User $user = null, array $data = []): TestResponse
    {
        return $this->actingAs($user ?? User::factory()->admin()->create())
            ->postJson(route('admin.transcriptions.store'), $data + [
                'audio' => $this->clip(),
                'language_id' => Language::idFor('bg'),
            ]);
    }

    public function test_an_admin_gets_the_text_of_an_upload_in_the_picked_language(): void
    {
        Transcription::fake(['Здравей, свят.']);

        $this->transcribe()->assertOk()->assertJsonPath('text', 'Здравей, свят.');

        Transcription::assertGenerated(fn (TranscriptionPrompt $prompt) => $prompt->language === 'bg');
    }

    public function test_english_audio_is_sent_with_the_english_code(): void
    {
        Transcription::fake(['Hello, world.']);

        $this->transcribe(data: ['language_id' => Language::idFor('en')])->assertOk();

        Transcription::assertGenerated(fn (TranscriptionPrompt $prompt) => $prompt->language === 'en');
    }

    public function test_a_provider_failure_is_a_502_the_form_can_show(): void
    {
        Transcription::fake([fn () => throw new RuntimeException('Groq is down')]);

        $this->transcribe()
            ->assertStatus(502)
            ->assertJsonPath('message', 'Transcription failed. Please try again.')
            ->assertJsonPath('quota.available', true);
    }

    public function test_a_file_that_is_not_audio_is_refused_before_the_provider(): void
    {
        Transcription::fake();

        $this->transcribe(data: ['audio' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('audio');

        Transcription::assertNothingGenerated();
    }

    public function test_a_file_over_the_providers_cap_is_refused(): void
    {
        Transcription::fake();

        $this->transcribe(data: ['audio' => UploadedFile::fake()->create('long.mp3', 25601, 'audio/mpeg')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('audio');

        Transcription::assertNothingGenerated();
    }

    public function test_an_empty_clip_is_refused(): void
    {
        Transcription::fake();

        $this->transcribe(data: ['audio' => UploadedFile::fake()->create('recording.webm', 0, 'audio/webm')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('audio');

        Transcription::assertNothingGenerated();
    }

    public function test_the_language_must_be_one_the_app_knows(): void
    {
        Transcription::fake();

        $this->transcribe(data: ['language_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('language_id');
        $this->transcribe(data: ['language_id' => null])->assertUnprocessable()->assertJsonValidationErrors('language_id');

        Transcription::assertNothingGenerated();
    }

    public function test_an_admin_visitor_cannot_spend_transcriptions(): void
    {
        Transcription::fake();

        $this->transcribe(User::factory()->adminVisitor()->create())->assertForbidden();

        Transcription::assertNothingGenerated();
    }

    public function test_a_student_cannot_transcribe(): void
    {
        Transcription::fake();

        $this->transcribe(User::factory()->create())->assertForbidden();

        Transcription::assertNothingGenerated();
    }

    // Through the real Groq gateway, so the headers reach the cache by the
    // HTTP client's ResponseReceived event, as they do in production.
    public function test_groqs_daily_request_budget_comes_back_with_the_text(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00'));

        Http::fake([self::GROQ_TRANSCRIPTIONS => Http::response(['text' => 'Добро утро.'], 200, [
            'x-ratelimit-limit-requests' => '2000',
            'x-ratelimit-remaining-requests' => '1740',
            'x-ratelimit-reset-requests' => '1m30s',
        ])]);

        $this->transcribe()
            ->assertOk()
            ->assertJsonPath('text', 'Добро утро.')
            ->assertJsonPath('quota.available', true)
            ->assertJsonPath('quota.percent', 87)
            ->assertJsonPath('quota.remaining', 1740)
            ->assertJsonPath('quota.limit', 2000)
            ->assertJsonPath('quota.resets_at', '2026-12-13T10:01:30+00:00');

        Http::assertSent(fn ($request) => $request->url() === self::GROQ_TRANSCRIPTIONS
            && $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function test_a_groq_429_reports_the_limit_reached_until_retry_after(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00'));

        Http::fake([self::GROQ_TRANSCRIPTIONS => Http::response(['error' => ['message' => 'Rate limit reached']], 429, [
            'retry-after' => '30',
            'x-ratelimit-limit-requests' => '2000',
            'x-ratelimit-remaining-requests' => '0',
            'x-ratelimit-reset-requests' => '2m',
        ])]);

        $this->transcribe()
            ->assertStatus(502)
            ->assertJsonPath('quota.available', false)
            ->assertJsonPath('quota.percent', 0)
            ->assertJsonPath('quota.blocked_until', '2026-12-13T10:00:30+00:00');
    }

    public function test_no_budget_is_reported_when_transcription_is_not_on_groq(): void
    {
        config(['ai.default_for_transcription' => 'whisper']);
        Transcription::fake(['Здравей.']);

        $this->transcribe()->assertOk()->assertJsonPath('quota', null);
    }

    public function test_the_exercise_forms_open_with_the_budget(): void
    {
        $admin = User::factory()->admin()->create();
        $lesson = Lesson::create(['name' => 'Greetings', 'description' => 'Basic greetings']);
        $exercise = Exercise::create([
            'name' => 'Sky',
            'decision_type' => 'true_false',
            'clause' => ['sentence' => 'Небето е синьо.', 'correct_option' => true, 'explanation' => 'It is.'],
        ]);

        foreach ([route('admin.exercises.create', $lesson), route('admin.exercises.edit', $exercise)] as $url) {
            $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page
                ->where('transcriptionQuota.available', true)
                ->where('transcriptionQuota.percent', null)
            );
        }
    }
}
