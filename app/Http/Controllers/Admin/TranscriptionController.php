<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TranscribeAudioRequest;
use App\Models\Language;
use App\Services\GroqRateLimitCacheService;
use Illuminate\Http\JsonResponse;
use Laravel\Ai\Transcription;
use Throwable;

class TranscriptionController extends Controller
{
    /**
     * Turns an uploaded or recorded clip into text for the exercise form,
     * hinting the provider with the picked language's ISO-639-1 code. Nothing
     * is stored: the text goes back to the form and the clip is dropped. A
     * provider failure is reported and answered with a message the form can
     * show, rather than a 500 page the fetch call cannot render. Both answers
     * carry the provider's rate-limit status as this call left it, so the form
     * updates it without reloading.
     */
    public function __invoke(TranscribeAudioRequest $request, GroqRateLimitCacheService $rateLimit): JsonResponse
    {
        $language = Language::findOrFail($request->validated('language_id'));

        try {
            $transcript = Transcription::fromUpload($request->file('audio'))
                ->language($language->code)
                ->timeout(120)
                ->generate();
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Transcription failed. Please try again.',
                'quota' => $rateLimit->status(now()),
            ], 502);
        }

        return response()->json([
            'text' => $transcript->text,
            'quota' => $rateLimit->status(now()),
        ]);
    }
}
