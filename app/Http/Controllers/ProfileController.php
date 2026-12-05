<?php

namespace App\Http\Controllers;

use App\Http\Requests\Profile\UpdateAvatarRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Images;
use App\Models\User;
use App\Services\ProgressService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class ProfileController extends Controller
{
    public function __construct(private readonly ProgressService $progressService) {}

    /**
     * The page needs three numbers per path and nothing else, so the lessons
     * and exercises behind them are aggregated in SQL rather than hydrated.
     * Loading them cost a model per exercise and, because Inertia serializes
     * loaded relations, shipped the whole tree to a page that never reads it.
     *
     * The dashboard only ever shows one path — the most recently enrolled one
     * that isn't finished yet. Once every enrolled path is finished it shows
     * none at all, so the page can invite the user to pick up a new one rather
     * than re-offering something with nothing left to do.
     *
     * Whether today's practice has happened is decided here rather than in the
     * browser, so the day boundary is the application's own and not whatever
     * clock the viewer's device happens to be set to.
     */
    public function show(Request $request)
    {
        $user = $request->user();
        $user->loadMissing('type:id,name');

        $paths = $this->progressService->enrolledPathsWithProgress($user);

        $unfinished = $paths->where('is_finished', false);

        return Inertia::render('Profile/Show', [
            'appName' => config('app.name'),
            'user' => $user,
            'avatarUrl' => $user->avatarUrl(),
            'streakCounter' => (int) $user->streak_counter,
            'practisedToday' => $user->practisedToday(now()),
            'activeLearningPath' => $unfinished->first(),
            'enrolledCount' => $unfinished->count(),
            'finishedCount' => $paths->where('is_finished', true)->count(),
            'isPublic' => false,
        ]);
    }

    /**
     * Anyone's profile, as it looks to someone who is not its owner.
     *
     * The same page component as show(), minus the props the owner-only blocks
     * are keyed on — passing none of them is what removes the learning paths,
     * the stats link and the settings button, rather than a second copy of the
     * identity markup that would then have to be kept in step with this one.
     *
     * The email is left out on purpose: it is the one thing in the identity
     * block that is nobody else's business, and this route is reachable without
     * logging in.
     */
    public function publicShow(User $user): Response
    {
        $user->loadMissing('type:id,name');

        return Inertia::render('Profile/Show', [
            'appName' => config('app.name'),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'type' => $user->type,
                'created_at' => $user->created_at,
            ],
            'avatarUrl' => $user->avatarUrl(),
            'streakCounter' => (int) $user->streak_counter,
            'practisedToday' => $user->practisedToday(now()),
            'isPublic' => true,
        ]);
    }

    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'avatarUrl' => $request->user()->avatarUrl(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account, and their avatar file with it: the row is
     * the only record of that file, so nothing could find it afterwards. The
     * file goes after the row, so a failed delete keeps a working avatar.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        if ($user->avatar_path) {
            Images::deleteFile($user->avatar_path);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    /**
     * Replaces the user's avatar, deleting whatever it replaced
     * (User::replaceAvatar()). The old object is deleted only after the
     * upload succeeds, so a failed upload leaves the existing picture in place.
     * The bucket disk does not throw (`throw => false`), so a false path is
     * turned into an exception before the user row is touched; and if saving
     * the row fails, the object just stored is removed, so nothing is left in
     * the bucket that no row points to.
     */
    public function updateAvatar(UpdateAvatarRequest $request): RedirectResponse
    {
        $path = $request->file('avatar')->store('avatars', Images::DISK)
            ?: throw new RuntimeException('The avatar could not be uploaded.');

        try {
            $request->user()->replaceAvatar($path);
        } catch (Throwable $e) {
            Images::deleteFile($path);

            throw $e;
        }

        return Redirect::route('profile.edit')->with('status', 'avatar-updated');
    }

    /**
     * Drops the avatar and the object behind it, returning the profile to its
     * lettered tile. Doing nothing when there is none keeps a double submit from
     * turning into an error the user cannot act on.
     */
    public function destroyAvatar(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->avatar_path) {
            return Redirect::route('profile.edit');
        }

        $user->replaceAvatar(null);

        return Redirect::route('profile.edit')->with('status', 'avatar-removed');
    }
}
