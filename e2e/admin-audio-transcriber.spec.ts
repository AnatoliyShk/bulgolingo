import { test, expect, Page, Locator, Route } from '@playwright/test';

// Host base URL — override with APP_URL when Sail maps to a non-default port.
const BASE = process.env.APP_URL ?? 'http://localhost';

// Seeded admin credentials, shared with the other admin specs.
const ADMIN_EMAIL = process.env.E2E_ADMIN_EMAIL ?? 'e2e-admin@example.com';
const ADMIN_PASSWORD = process.env.E2E_ADMIN_PASSWORD ?? 'password';

// The create form hangs off a lesson and the edit form off an exercise.
const LESSON_ID = process.env.E2E_LESSON_ID ?? '';
const EXERCISE_ID = process.env.E2E_WORD_PAIR_EXERCISE_ID ?? '';

const ENDPOINT = '**/admin/transcriptions';

const GROQ_BUDGET = {
    available: true,
    percent: 87,
    remaining: 1740,
    limit: 2000,
    resets_at: '2026-12-13T10:01:30+00:00',
    blocked_until: null,
    checked_at: '2026-12-13T10:00:00+00:00',
};

// Logs in through the UI; returns false when the seeded user is unavailable
// so callers can skip instead of failing on fixture-less environments.
async function login(page: Page, email: string, password: string): Promise<boolean> {
    await page.goto(`${BASE}/login`);
    await page.fill('#email', email);
    await page.fill('#password', password);
    await page.click('button[type="submit"]');
    await page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 15000 }).catch(() => {});
    return !page.url().includes('/login');
}

// The Type label is not associated with its select, so the select is found
// by one of the type names it always lists.
const typeSelect = (page: Page) =>
    page.locator('select').filter({ has: page.getByRole('option', { name: 'True/False' }) });
const sentence = (page: Page) => page.getByPlaceholder('e.g. The sky is green.');
const explanation = (page: Page) => page.getByPlaceholder('Explain the correct answer');
const transcribers = (page: Page) => page.getByTestId('audio-transcriber');
const quota = (page: Page) => page.getByTestId('transcription-quota');
const fileInput = (transcriber: Locator) => transcriber.locator('input[type="file"]');
const languageSelect = (transcriber: Locator) => transcriber.getByLabel('Audio language');

const clip = { name: 'clip.mp3', mimeType: 'audio/mpeg', buffer: Buffer.from('fake mp3 bytes') };

// Answers every transcription request with the given JSON and status, and
// collects the multipart bodies so a test can check what was sent.
async function answerWith(page: Page, json: unknown, status = 200): Promise<string[]> {
    const bodies: string[] = [];
    await page.route(ENDPOINT, async (route: Route) => {
        bodies.push(route.request().postData() ?? '');
        await route.fulfill({ status, json });
    });
    return bodies;
}

// Stands in for the microphone and MediaRecorder, which neither CI browser can
// drive headless. Stopping yields one chunk of the given type, and every
// released track bumps window.__micReleased.
async function fakeMicrophone(page: Page, { mimeType = 'audio/webm', deny = false } = {}) {
    await page.addInitScript(({ mimeType, deny }) => {
        (window as any).__micReleased = 0;
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: {
                getUserMedia: async () => {
                    if (deny) throw new DOMException('Permission denied', 'NotAllowedError');
                    return { getTracks: () => [{ stop: () => { (window as any).__micReleased += 1; } }] };
                },
            },
        });
        (window as any).MediaRecorder = class {
            mimeType = mimeType;
            ondataavailable: ((event: { data: Blob }) => void) | null = null;
            onstop: (() => void) | null = null;
            start() {}
            stop() {
                this.ondataavailable?.({ data: new Blob(['recorded audio'], { type: mimeType }) });
                this.onstop?.();
            }
        };
    }, { mimeType, deny });
}

async function openCreateForm(page: Page, type = 'true_false') {
    await page.goto(`${BASE}/admin/lessons/${LESSON_ID}/exercises/create`);
    await typeSelect(page).selectOption(type);
}

test.describe('Admin audio transcriber, creating', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(!(await login(page, ADMIN_EMAIL, ADMIN_PASSWORD)), 'seeded admin test user is unavailable in this environment');
        test.skip(!LESSON_ID, 'set E2E_LESSON_ID to a lesson that accepts new exercises');
    });

    test('true/false shows a transcriber under the sentence and one under the explanation', async ({ page }) => {
        await openCreateForm(page);

        await expect(transcribers(page)).toHaveCount(2);
    });

    test('fill in the blank shows a transcriber under the sentence and one under the explanation', async ({ page }) => {
        await openCreateForm(page, 'fill_in_the_blank');

        await expect(transcribers(page)).toHaveCount(2);
    });

    test('image matching shows only the explanation transcriber', async ({ page }) => {
        await openCreateForm(page, 'image_matching');

        await expect(transcribers(page)).toHaveCount(1);
    });

    // CI runs with no AI_TRANSCRIPTION_PROVIDER, so transcription is on Groq,
    // and no Groq call has been made yet.
    test('the form opens with Groq available and no usage yet', async ({ page }) => {
        await openCreateForm(page);

        await expect(quota(page)).toHaveText('Groq: available, usage shown after the first transcription.');
    });

    test('an uploaded clip fills the sentence and the budget updates', async ({ page }) => {
        await answerWith(page, { text: 'Небето е синьо.', quota: GROQ_BUDGET });
        await openCreateForm(page);

        await fileInput(transcribers(page).first()).setInputFiles(clip);

        await expect(sentence(page)).toHaveValue('Небето е синьо.');
        await expect(quota(page)).toHaveText("Groq: 87% of today's requests left (1,740 / 2,000).");
    });

    test('a second clip continues the text instead of replacing it', async ({ page }) => {
        await answerWith(page, { text: 'Тревата е зелена.', quota: GROQ_BUDGET });
        await openCreateForm(page);
        await sentence(page).fill('Небето е синьо. ');

        await fileInput(transcribers(page).first()).setInputFiles(clip);

        await expect(sentence(page)).toHaveValue('Небето е синьо. Тревата е зелена.');
    });

    test('the fill in the blank sentence is filled from its transcriber', async ({ page }) => {
        await answerWith(page, { text: 'Аз пия кафе.', quota: GROQ_BUDGET });
        await openCreateForm(page, 'fill_in_the_blank');

        await fileInput(transcribers(page).first()).setInputFiles(clip);

        await expect(page.getByPlaceholder('e.g. The __ is on the table')).toHaveValue('Аз пия кафе.');
    });

    test('the explanation transcriber fills the explanation and leaves the sentence alone', async ({ page }) => {
        await answerWith(page, { text: 'The sky is blue.', quota: GROQ_BUDGET });
        await openCreateForm(page);

        await fileInput(transcribers(page).last()).setInputFiles(clip);

        await expect(explanation(page)).toHaveValue('The sky is blue.');
        await expect(sentence(page)).toHaveValue('');
    });

    test('the clip is sent with the language picked in the transcriber', async ({ page }) => {
        const bodies = await answerWith(page, { text: 'Hello.', quota: GROQ_BUDGET });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await languageSelect(transcriber).selectOption({ label: 'English' });
        const englishId = await languageSelect(transcriber).inputValue();
        await fileInput(transcriber).setInputFiles(clip);

        await expect(sentence(page)).toHaveValue('Hello.');
        expect(bodies[0]).toContain(`name="language_id"\r\n\r\n${englishId}`);
        expect(bodies[0]).toContain('filename="clip.mp3"');
    });

    test('the transcriber language follows the language taught', async ({ page }) => {
        await openCreateForm(page);
        const taught = page.getByTestId('exercise-language');

        await taught.selectOption({ label: 'English' });

        await expect(languageSelect(transcribers(page).first())).toHaveValue(await taught.inputValue());
    });

    test('the controls are disabled while a clip is transcribed', async ({ page }) => {
        let release: () => void = () => {};
        const held = new Promise<void>((resolve) => { release = resolve; });
        await page.route(ENDPOINT, async (route) => {
            await held;
            await route.fulfill({ json: { text: 'Готово.', quota: GROQ_BUDGET } });
        });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await fileInput(transcriber).setInputFiles(clip);

        await expect(transcriber.getByRole('status')).toHaveText('Transcribing…');
        await expect(languageSelect(transcriber)).toBeDisabled();
        await expect(fileInput(transcriber)).toBeDisabled();

        release();

        await expect(sentence(page)).toHaveValue('Готово.');
        await expect(transcriber.getByRole('status')).toHaveCount(0);
        await expect(languageSelect(transcriber)).toBeEnabled();
    });

    test('a refused file shows the first validation message', async ({ page }) => {
        await answerWith(page, { message: 'Invalid.', errors: { audio: ['The audio field must be a file of type: mp3.'] } }, 422);
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await fileInput(transcriber).setInputFiles(clip);

        await expect(transcriber.getByRole('alert')).toHaveText('The audio field must be a file of type: mp3.');
        await expect(sentence(page)).toHaveValue('');
    });

    test('a provider failure at the Groq limit shows the message and the limit', async ({ page }) => {
        await answerWith(page, {
            message: 'Transcription failed. Please try again.',
            quota: { ...GROQ_BUDGET, available: false, percent: 0, remaining: 0, blocked_until: '2026-12-13T10:00:30+00:00' },
        }, 502);
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await fileInput(transcriber).setInputFiles(clip);

        await expect(transcriber.getByRole('alert')).toHaveText('Transcription failed. Please try again.');
        await expect(quota(page)).toHaveText(/^Groq limit reached, available again at .+\.$/);
        await expect(quota(page)).toHaveClass(/admin-transcription-quota--blocked/);
    });

    test('an answer that is not JSON shows the generic failure', async ({ page }) => {
        await page.route(ENDPOINT, (route) => route.fulfill({ status: 413, contentType: 'text/html', body: '<h1>413</h1>' }));
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await fileInput(transcriber).setInputFiles(clip);

        await expect(transcriber.getByRole('alert')).toHaveText('Transcription failed. Please try again.');
        await expect(quota(page)).toHaveText('Groq: available, usage shown after the first transcription.');
    });

    test('a dropped connection shows the generic failure', async ({ page }) => {
        await page.route(ENDPOINT, (route) => route.abort());
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await fileInput(transcriber).setInputFiles(clip);

        await expect(transcriber.getByRole('alert')).toHaveText('Transcription failed. Please try again.');
    });

    test('silence says no speech was recognised', async ({ page }) => {
        await answerWith(page, { text: '  ', quota: GROQ_BUDGET });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await fileInput(transcriber).setInputFiles(clip);

        await expect(transcriber.getByRole('alert')).toHaveText('No speech was recognised in the audio.');
        await expect(sentence(page)).toHaveValue('');
    });

    test('a budget-less provider hides the budget line', async ({ page }) => {
        await answerWith(page, { text: 'Здравей.', quota: null });
        await openCreateForm(page);

        await fileInput(transcribers(page).first()).setInputFiles(clip);

        await expect(sentence(page)).toHaveValue('Здравей.');
        await expect(quota(page)).toHaveCount(0);
    });

    test('a recording is sent as webm and fills the sentence', async ({ page }) => {
        await fakeMicrophone(page);
        const bodies = await answerWith(page, { text: 'Записах това.', quota: GROQ_BUDGET });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await transcriber.getByRole('button', { name: 'Record' }).click();
        await expect(transcriber.getByRole('status')).toHaveText('Recording…');
        await expect(fileInput(transcriber)).toBeDisabled();
        await transcriber.getByRole('button', { name: 'Stop' }).click();

        await expect(sentence(page)).toHaveValue('Записах това.');
        expect(bodies[0]).toContain('filename="recording.webm"');
        expect(await page.evaluate(() => (window as any).__micReleased)).toBe(1);
    });

    test('a Safari recording is sent as mp4', async ({ page }) => {
        await fakeMicrophone(page, { mimeType: 'audio/mp4' });
        const bodies = await answerWith(page, { text: 'Safari.', quota: GROQ_BUDGET });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await transcriber.getByRole('button', { name: 'Record' }).click();
        await transcriber.getByRole('button', { name: 'Stop' }).click();

        await expect(sentence(page)).toHaveValue('Safari.');
        expect(bodies[0]).toContain('filename="recording.mp4"');
    });

    test('an ogg recording is sent as ogg', async ({ page }) => {
        await fakeMicrophone(page, { mimeType: 'audio/ogg;codecs=opus' });
        const bodies = await answerWith(page, { text: 'Ogg.', quota: GROQ_BUDGET });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await transcriber.getByRole('button', { name: 'Record' }).click();
        await transcriber.getByRole('button', { name: 'Stop' }).click();

        await expect(sentence(page)).toHaveValue('Ogg.');
        expect(bodies[0]).toContain('filename="recording.ogg"');
    });

    test('a denied microphone says so and sends nothing', async ({ page }) => {
        await fakeMicrophone(page, { deny: true });
        const bodies = await answerWith(page, { text: 'never', quota: GROQ_BUDGET });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await transcriber.getByRole('button', { name: 'Record' }).click();

        await expect(transcriber.getByRole('alert')).toHaveText('Microphone access was denied.');
        await expect(transcriber.getByRole('button', { name: 'Record' })).toBeVisible();
        expect(bodies).toHaveLength(0);
    });

    test('leaving the page mid-recording releases the microphone and sends nothing', async ({ page }) => {
        await fakeMicrophone(page);
        const bodies = await answerWith(page, { text: 'never', quota: GROQ_BUDGET });
        await openCreateForm(page);

        await transcribers(page).first().getByRole('button', { name: 'Record' }).click();
        await page.locator('form').getByRole('link', { name: 'Cancel' }).click();
        await page.waitForURL(new RegExp(`/admin/lessons/${LESSON_ID}/edit$`));

        expect(await page.evaluate(() => (window as any).__micReleased)).toBe(1);
        expect(bodies).toHaveLength(0);
    });

    test('a browser without MediaRecorder offers upload only', async ({ page }) => {
        await page.addInitScript(() => {
            Object.defineProperty(window, 'MediaRecorder', { configurable: true, value: undefined });
        });
        await openCreateForm(page);
        const transcriber = transcribers(page).first();

        await expect(transcriber.getByRole('button', { name: 'Record' })).toHaveCount(0);
        await expect(transcriber.getByText('Upload audio')).toBeVisible();
    });
});

test.describe('Admin audio transcriber, editing', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(!(await login(page, ADMIN_EMAIL, ADMIN_PASSWORD)), 'seeded admin test user is unavailable in this environment');
        test.skip(!EXERCISE_ID, 'set E2E_WORD_PAIR_EXERCISE_ID to a word pair exercise');
    });

    test('a word pair exercise adds a clip to its stored explanation', async ({ page }) => {
        await answerWith(page, { text: 'Added by voice.', quota: GROQ_BUDGET });
        await page.goto(`${BASE}/admin/exercises/${EXERCISE_ID}/edit`);
        const stored = await explanation(page).inputValue();

        await expect(transcribers(page)).toHaveCount(1);
        await fileInput(transcribers(page).first()).setInputFiles(clip);

        await expect(explanation(page)).toHaveValue(`${stored.trim()} Added by voice.`);
    });
});
