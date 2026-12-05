<?php

namespace Tests\Feature;

use App\Models\Images;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ProfileAvatarTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Images::DISK);
    }

    private function image(string $name = 'face.jpg', int $kilobytes = 100): UploadedFile
    {
        return UploadedFile::fake()->image($name, 300, 300)->size($kilobytes);
    }

    public function test_guests_cannot_upload_an_avatar(): void
    {
        $this->post(route('profile.avatar.update'), ['avatar' => $this->image()])
            ->assertRedirect(route('login'));
    }

    public function test_uploading_stores_the_object_and_records_its_key(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.avatar.update'), ['avatar' => $this->image()])
            ->assertRedirect(route('profile.edit'));

        $path = $user->fresh()->avatar_path;

        $this->assertNotNull($path);
        $this->assertStringStartsWith('avatars/', $path);
        Storage::disk(Images::DISK)->assertExists($path);
    }

    public function test_uploading_again_removes_the_object_it_replaced(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image('first.jpg')]);
        $first = $user->fresh()->avatar_path;

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image('second.png')]);
        $second = $user->fresh()->avatar_path;

        $this->assertNotSame($first, $second);
        Storage::disk(Images::DISK)->assertMissing($first);
        Storage::disk(Images::DISK)->assertExists($second);
    }

    public function test_a_file_that_is_not_an_image_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.avatar.update'), ['avatar' => UploadedFile::fake()->create('notes.pdf', 40)])
            ->assertSessionHasErrors('avatar');

        $this->assertNull($user->fresh()->avatar_path);
    }

    public function test_an_image_over_two_megabytes_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('profile.avatar.update'), ['avatar' => $this->image('huge.jpg', 2049)])
            ->assertSessionHasErrors('avatar');

        $this->assertNull($user->fresh()->avatar_path);
    }

    /**
     * A rejected upload must not disturb the picture already in place — the
     * replacement is only removed once its successor is safely stored.
     */
    public function test_a_rejected_upload_leaves_the_existing_avatar_alone(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image()]);
        $existing = $user->fresh()->avatar_path;

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image('huge.jpg', 2049)]);

        $this->assertSame($existing, $user->fresh()->avatar_path);
        Storage::disk(Images::DISK)->assertExists($existing);
    }

    /**
     * The bucket disk reports a failed upload by returning false rather than
     * throwing. That must stop the request before the user row changes, or
     * the old picture would be deleted for a replacement that does not exist.
     */
    public function test_an_upload_the_bucket_refuses_keeps_the_existing_avatar(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image()]);
        $existing = $user->fresh()->avatar_path;

        $disk = Mockery::mock(Storage::disk(Images::DISK))->makePartial();
        $disk->shouldReceive('putFileAs')->andReturnFalse();
        Storage::set(Images::DISK, $disk);

        $this->actingAs($user)
            ->post(route('profile.avatar.update'), ['avatar' => $this->image('new.jpg')])
            ->assertServerError();

        $this->assertSame($existing, $user->fresh()->avatar_path);
        Storage::disk(Images::DISK)->assertExists($existing);
    }

    /**
     * When the object is stored but the user row cannot be saved, the new
     * object is removed again and the old picture stays, so the bucket holds
     * nothing that no row points to.
     */
    public function test_a_failed_save_removes_the_object_it_just_stored(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image()]);
        $existing = $user->fresh()->avatar_path;

        User::saving(fn () => throw new RuntimeException('Database went away.'));

        $this->actingAs($user)
            ->post(route('profile.avatar.update'), ['avatar' => $this->image('new.jpg')])
            ->assertServerError();

        $this->assertSame([$existing], Storage::disk(Images::DISK)->allFiles('avatars'));
        $this->assertSame($existing, $user->fresh()->avatar_path);
    }

    public function test_removing_deletes_the_object_and_clears_the_column(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image()]);
        $path = $user->fresh()->avatar_path;

        $this->actingAs($user)
            ->delete(route('profile.avatar.destroy'))
            ->assertRedirect(route('profile.edit'));

        $this->assertNull($user->fresh()->avatar_path);
        Storage::disk(Images::DISK)->assertMissing($path);
    }

    public function test_removing_an_avatar_that_is_not_there_is_harmless(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->delete(route('profile.avatar.destroy'))
            ->assertRedirect(route('profile.edit'));

        $this->assertNull($user->fresh()->avatar_path);
    }

    public function test_a_user_without_an_avatar_gets_no_url(): void
    {
        $this->assertNull(User::factory()->create()->avatarUrl());
    }

    public function test_the_edit_page_carries_the_avatar_url(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image()]);

        $this->actingAs($user->fresh())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Profile/Edit')
                ->where('avatarUrl', fn ($url) => is_string($url) && $url !== '')
            );
    }

    public function test_the_profile_page_carries_no_url_when_there_is_no_avatar(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('avatarUrl', null));
    }

    public function test_deleting_the_account_deletes_the_avatar_object(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.avatar.update'), ['avatar' => $this->image()]);
        $path = $user->fresh()->avatar_path;

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect('/');

        $this->assertNull(User::find($user->id));
        Storage::disk(Images::DISK)->assertMissing($path);
    }
}
