<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class TranscribeAudioRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The formats and the 25 MB cap are the transcription provider's own
     * limits, so a file it would refuse is turned away before it is sent. The
     * 1 KB floor turns away an empty clip, such as a recording stopped at once,
     * which the AI SDK would otherwise fail on.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'audio' => ['required', 'file', 'mimes:mp3,mp4,mpeg,mpga,m4a,wav,webm,ogg,oga,flac', 'min:1', 'max:25600'],
            'language_id' => ['required', 'integer', 'exists:languages,id'],
        ];
    }
}
