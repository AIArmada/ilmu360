<?php

use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use App\Features\Events\Actions\Submission\ClaimGuestSubmissionsAction;
use App\Features\Events\Api\GuestSubmissionClaims;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function createGuestEventSubmissionForClaim(string $email): EventSubmission
{
    $submission = EventSubmission::factory()->create([
        'submitter_type' => null,
        'submitter_id' => null,
    ]);

    $submission->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => $email,
        'is_public' => false,
        'sort_order' => 1,
    ]);

    return $submission->fresh();
}

it('claims guest submissions matching the verified email', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $first = createGuestEventSubmissionForClaim('claimer@example.com');
    $second = createGuestEventSubmissionForClaim('claimer@example.com');

    $claimed = app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey());

    expect($claimed)->toBe(2);

    foreach ([$first, $second] as $submission) {
        $fresh = $submission->fresh();

        expect($fresh->submitter)->toBeInstanceOf(User::class)
            ->and((string) $fresh->submitter_id)->toBe((string) $user->getKey())
            ->and((string) $fresh->event->created_by_id)->toBe((string) $user->getKey());
    }
});

it('locks candidate event roots in order before locking guest submissions', function (): void {
    $user = User::factory()->create(['email' => 'lock-order@example.com']);
    createGuestEventSubmissionForClaim('lock-order@example.com');
    createGuestEventSubmissionForClaim('lock-order@example.com');

    $locks = [];
    DB::listen(static function (QueryExecuted $query) use (&$locks): void {
        $sql = strtolower($query->sql);

        if (! str_contains($sql, 'for update')) {
            return;
        }

        if (str_contains($sql, 'from "events"')) {
            $locks[] = ['event', $sql];
        } elseif (str_contains($sql, 'from "event_submissions"')) {
            $locks[] = ['submission', $sql];
        }
    });

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(2)
        ->and(array_column($locks, 0))->toBe(['event', 'submission'])
        ->and($locks[0][1])->toContain('order by "id" asc')
        ->and($locks[1][1])->toContain('order by "id" asc');
});

it('rechecks guest eligibility after acquiring the event root lock', function (): void {
    $user = User::factory()->create(['email' => 'recheck@example.com']);
    $submission = createGuestEventSubmissionForClaim('recheck@example.com');
    $changed = false;

    DB::listen(static function (QueryExecuted $query) use ($submission, &$changed): void {
        $sql = strtolower($query->sql);

        if (! $changed && str_contains($sql, 'from "events"') && str_contains($sql, 'for update')) {
            $changed = true;
            $submission->contactMethods()->update(['value' => 'different@example.com']);
        }
    });

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(0)
        ->and($changed)->toBeTrue()
        ->and($submission->fresh()->submitter_id)->toBeNull();
});

it('ignores submissions with a different email', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('someone-else@example.com');

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(0)
        ->and($submission->fresh()->submitter_id)->toBeNull();
});

it('ignores already-linked submissions', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $linked = EventSubmission::factory()->create();
    $linked->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => 'claimer@example.com',
        'is_public' => false,
        'sort_order' => 1,
    ]);
    $originalSubmitterId = $linked->submitter_id;

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(0)
        ->and((string) $linked->fresh()->submitter_id)->toBe((string) $originalSubmitterId);
});

it('does nothing for unverified users', function () {
    $user = User::factory()->unverified()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(0)
        ->and($submission->fresh()->submitter_id)->toBeNull();
});

it('matches the submitter email case-insensitively', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('CLAIMER@EXAMPLE.COM');

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(1)
        ->and((string) $submission->fresh()->submitter_id)->toBe((string) $user->getKey());
});

it('preserves an existing event creator when claiming', function () {
    $creator = User::factory()->create();
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');
    $submission->event->forceFill([
        'created_by_type' => $creator->getMorphClass(),
        'created_by_id' => $creator->getKey(),
    ])->save();

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(1);

    $fresh = $submission->fresh();

    expect((string) $fresh->submitter_id)->toBe((string) $user->getKey())
        ->and((string) $fresh->event->created_by_id)->toBe((string) $creator->getKey());
});

it('claims when the email address is verified', function () {
    $user = User::factory()->unverified()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');

    // Bind a session so the listener notice has somewhere to flash.
    $this->get(route('home'))->assertOk();

    $user->markEmailAsVerified();

    event(new Verified($user));

    expect((string) $submission->fresh()->submitter_id)->toBe((string) $user->getKey());

    $toast = session('toast');

    expect($toast['type'] ?? null)->toBe('success')
        ->and((string) $toast['message'] ?? '')->toContain('1');
});

it('claims when the verification link is opened', function () {
    $user = User::factory()->unverified()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');

    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $user->getKey(),
        'hash' => sha1((string) $user->email),
    ]);

    $response = $this->actingAs($user)->get($url);

    $response->assertRedirect();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and((string) $submission->fresh()->submitter_id)->toBe((string) $user->getKey());
    $response->assertSessionHas('toast.type', 'success');
});

it('claims post-verification guest submissions on password login', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');

    $response = $this->post(route('login'), [
        'email' => 'claimer@example.com',
        'password' => 'password',
    ]);

    $response->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect((string) $submission->fresh()->submitter_id)->toBe((string) $user->getKey());
    $response->assertSessionHas('toast.type', 'success');
});

it('claims on Google login', function () {
    config()->set('app.url', 'https://ilmu360.test');
    config()->set('services.google.client_id', 'google-client-id');
    config()->set('services.google.client_secret', 'google-client-secret');
    config()->set('services.google.redirect', 'https://ilmu360.test/oauth/google/callback');

    $submission = createGuestEventSubmissionForClaim('oauth-claim@example.com');
    $state = googleOAuthState();

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-claim-123',
        'name' => 'OAuth Claim',
        'email' => 'oauth-claim@example.com',
        'avatar' => 'https://example.com/oauth-claim.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $response = $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]));

    $response->assertRedirect(route('home'));
    $this->assertAuthenticated();
    expect((string) $submission->fresh()->submitter_id)->toBe((string) auth()->id());
    $response->assertSessionHas('toast.type', 'success');
});

it('does not claim submissions from a stale verified account model', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');

    $user->fresh()->forceFill(['email_verified_at' => null])->save();

    expect(app(ClaimGuestSubmissionsAction::class)->handle($user))->toBe(0)
        ->and($submission->fresh()->submitter_id)->toBeNull();
});

it('does not claim a submission with an existing submitter type', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submission = createGuestEventSubmissionForClaim('claimer@example.com');
    $submission->forceFill(['submitter_type' => $user->getMorphClass()])->save();

    expect(app(GuestSubmissionClaims::class)->claimForAccount((string) $user->getKey()))->toBe(0)
        ->and($submission->fresh()->submitter_id)->toBeNull();
});

it('claims more than one batch and is idempotent on replay', function () {
    $user = User::factory()->create(['email' => 'claimer@example.com']);
    $submissionIds = [];

    for ($i = 0; $i < 101; $i++) {
        $submissionIds[] = createGuestEventSubmissionForClaim('claimer@example.com')->getKey();
    }

    $unrelated = createGuestEventSubmissionForClaim('other@example.com');
    $claims = app(GuestSubmissionClaims::class);

    expect($claims->claimForAccount((string) $user->getKey()))->toBe(101)
        ->and($claims->claimForAccount((string) $user->getKey()))->toBe(0)
        ->and(EventSubmission::query()->whereKey($submissionIds)->where('submitter_id', $user->getKey())->count())->toBe(101)
        ->and($unrelated->fresh()->submitter_id)->toBeNull();
});

it('rejects malformed account IDs before looking up guest submissions', function () {
    expect(app(GuestSubmissionClaims::class)->claimForAccount('not-a-uuid'))->toBe(0);
});
