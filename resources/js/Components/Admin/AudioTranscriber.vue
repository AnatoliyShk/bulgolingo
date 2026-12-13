<script setup>
import '@/assets/scss/components/admin/_admin-audio-transcriber.scss';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { csrfToken } from '@/csrfToken';

// Turns a recorded or uploaded clip into text through the admin transcription
// endpoint and emits it for the field it sits under. The language starts as
// the exercise's and follows it until the admin picks another here. Every
// answer, failed or not, carries the provider's rate-limit status, which is
// emitted as `quota` for the form to show once for all its transcribers.
const props = defineProps({
    languages:  { type: Array,  required: true },
    languageId: { type: Number, required: true },
});

const emit = defineEmits(['transcribed', 'quota']);

const FAILED = 'Transcription failed. Please try again.';

const selectedLanguageId = ref(props.languageId);
const canRecord = ref(false);
const recording = ref(false);
const busy = ref(false);
const error = ref('');

let recorder = null;
let stream = null;

watch(() => props.languageId, (id) => { selectedLanguageId.value = id; });

// Recording needs browser APIs, so whether it is offered is settled once the
// component is in the page.
onMounted(() => {
    canRecord.value = Boolean(navigator.mediaDevices?.getUserMedia && window.MediaRecorder);
});

// Leaving the page mid-recording drops the clip and releases the microphone.
onBeforeUnmount(() => {
    if (recorder) {
        recorder.onstop = null;
        recorder.stop();
    }
    releaseMicrophone();
});

function releaseMicrophone() {
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
}

// The file name tells the server the clip's format, and the browser decides
// it: webm in Chrome and Firefox, mp4 in Safari.
function extensionFor(type) {
    if (type.includes('mp4')) return 'mp4';
    if (type.includes('ogg')) return 'ogg';
    return 'webm';
}

async function startRecording() {
    error.value = '';

    try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch {
        error.value = 'Microphone access was denied.';
        return;
    }

    const chunks = [];
    recorder = new MediaRecorder(stream);
    recorder.ondataavailable = (event) => chunks.push(event.data);
    recorder.onstop = () => {
        const type = recorder.mimeType || 'audio/webm';
        recorder = null;
        recording.value = false;
        releaseMicrophone();
        transcribe(new File([new Blob(chunks, { type })], `recording.${extensionFor(type)}`, { type }));
    };
    recorder.start();
    recording.value = true;
}

function stopRecording() {
    recorder?.stop();
}

// The input is cleared so picking the same file again still fires a change.
function onFileChange(event) {
    const file = event.target.files[0];
    event.target.value = '';
    if (file) transcribe(file);
}

// Posts the clip and emits the text. A validation error shows its first
// message, a provider failure the server's message, and a response that is
// not JSON at all (an oversized upload stopped before Laravel) the generic one.
async function transcribe(file) {
    busy.value = true;
    error.value = '';

    const body = new FormData();
    body.append('audio', file);
    body.append('language_id', selectedLanguageId.value);

    try {
        const response = await fetch(route('admin.transcriptions.store'), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': csrfToken(),
            },
            body,
        });
        const data = await response.json().catch(() => ({}));

        if ('quota' in data) emit('quota', data.quota);

        if (!response.ok) {
            error.value = Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? FAILED;
            return;
        }

        const text = data.text?.trim();
        if (text) {
            emit('transcribed', text);
        } else {
            error.value = 'No speech was recognised in the audio.';
        }
    } catch {
        error.value = FAILED;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="admin-audio-transcriber" data-testid="audio-transcriber">
        <div class="admin-audio-transcriber__controls">
            <select
                v-model="selectedLanguageId"
                class="admin-audio-transcriber__language"
                aria-label="Audio language"
                :disabled="busy || recording"
            >
                <option v-for="language in languages" :key="language.id" :value="language.id">
                    {{ language.name }}
                </option>
            </select>

            <button
                v-if="canRecord"
                type="button"
                class="admin-audio-transcriber__button"
                :class="{ 'admin-audio-transcriber__button--recording': recording }"
                :disabled="busy"
                @click="recording ? stopRecording() : startRecording()"
            >{{ recording ? 'Stop' : 'Record' }}</button>

            <label
                class="admin-audio-transcriber__button"
                :class="{ 'admin-audio-transcriber__button--disabled': busy || recording }"
            >
                Upload audio
                <input
                    type="file"
                    accept="audio/*,.webm,.mp4,.m4a"
                    class="admin-audio-transcriber__file-input"
                    :disabled="busy || recording"
                    @change="onFileChange"
                />
            </label>

            <span v-if="recording" class="admin-audio-transcriber__status" role="status">Recording…</span>
            <span v-else-if="busy" class="admin-audio-transcriber__status" role="status">Transcribing…</span>
        </div>

        <p v-if="error" class="admin-audio-transcriber__error" role="alert">{{ error }}</p>
    </div>
</template>
