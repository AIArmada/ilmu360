<?php

use App\Features\Identity\Api\AccountLifecycle;
use App\Features\Identity\Api\AccountPreferences;
use App\Features\Identity\Api\PrayerType;
use App\Features\Identity\Models\SocialAccount;
use App\Features\Institutions\Models\Institution;
use App\Features\Reports\Models\Report;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Support\Facades\DB;
use Spatie\DeletedModels\Models\DeletedModel;

it('stores lifecycle state under contributor and authorization keys', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Daily, [$institution->id]);

    $socialAccount = SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'snapshot-shape-user',
    ]);
    $report = Report::factory()->create([
        'reporter_id' => $user->id,
        'reviewed_by_id' => $user->id,
    ]);
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'Snapshot Shape Search',
    ]);

    $userId = (string) $user->id;
    $user->createToken('deleted-account-test');
    $user->delete();

    expect($user->tokens()->count())->toBe(0);

    $deleted = DeletedModel::query()
        ->where('key', $userId)
        ->where('model', (new User)->getMorphClass())
        ->firstOrFail();

    $values = $deleted->values;
    $snapshot = $values['deleted_relations_snapshot'];

    expect($values)->not->toHaveKey('deleted_affiliate_tracking_snapshot')
        ->and($snapshot)->toHaveKeys([
            'organizations',
            'identity',
            'reports',
            'saved_searches',
            'membership',
            'directory',
            'events',
            'moderation',
            'contributions',
            'engagement',
            'ai',
            'communications',
            'authorization',
            'share_tracking',
        ])
        ->and($snapshot)->not->toHaveKeys(['report_ids', 'handled_report_ids', 'social_accounts'])
        ->and($snapshot['events'])->toHaveKeys([
            'owned_event_ids',
            'event_submission_ids',
            'verified_event_checkin_ids',
            'registration_ids',
            'event_checkin_ids',
            'retained_fact_counts',
        ])
        ->and($snapshot['contributions'])->toHaveKeys(['proposer_ids', 'reviewer_ids'])
        ->and($snapshot['moderation'])->toHaveKey('moderation_review_ids')
        ->and($snapshot['identity']['social_accounts'])->toHaveCount(1)
        ->and($snapshot['identity']['social_accounts'][0]['id'])->toBe($socialAccount->id)
        ->and($snapshot['reports']['report_ids'])->toContain((string) $report->id)
        ->and($snapshot['reports']['handled_report_ids'])->toContain((string) $report->id)
        ->and($snapshot['saved_searches']['records'])->toHaveCount(1)
        ->and($snapshot['saved_searches']['records'][0]['id'])->toBe($savedSearch->id)
        ->and($snapshot['engagement'])->toHaveKeys(['follows', 'bookmarks', 'responses', 'collection_items'])
        ->and($snapshot['ai'])->toHaveKey('ai_usage_log_ids')
        ->and($snapshot['communications'])->toHaveKeys(['notification_setting', 'notification_destinations', 'notification_inbox_snapshot'])
        ->and($snapshot['authorization'])->toHaveKeys(['model_has_roles', 'model_has_permissions'])
        ->and(DB::table('user_prayer_institutions')->where('user_id', $userId)->count())->toBe(1);

    User::restoreDeletedUser($userId);

    expect(DB::table('user_prayer_institutions')->where('user_id', $userId)->count())->toBe(1);

    $this->assertDatabaseMissing('deleted_models', [
        'key' => $userId,
        'model' => (new User)->getMorphClass(),
    ]);
});

it('orders tagged contributors by priority and key', function (): void {
    $user = User::factory()->create();

    expect(array_keys(app(AccountLifecycle::class)->snapshot((string) $user->id)))
        ->toBe(['organizations', 'identity', 'reports', 'saved_searches', 'membership', 'directory', 'events', 'contributions', 'moderation', 'engagement', 'ai', 'communications', 'share_tracking']);
});

it('captures owned events in global context and restores only still-ownerless captured rows', function (): void {
    $account = User::factory()->create();
    $other = User::factory()->create();
    $event = App\Features\Events\Models\Event::factory()->create();
    $reassigned = App\Features\Events\Models\Event::factory()->create();
    $foreign = App\Features\Events\Models\Event::factory()->create();
    $unrelated = App\Features\Events\Models\Event::factory()->create();

    foreach ([$event, $reassigned, $foreign] as $owned) {
        $owner = $owned->is($foreign) ? $other : $account;
        $owned->forceFill(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()])->saveQuietly();
    }

    config()->set(['events.owner.enabled' => true, 'events.owner.include_global' => false]);

    AIArmada\CommerceSupport\Support\OwnerContext::withOwner(null, function () use ($account, $other, $event, $reassigned, $foreign, $unrelated): void {
        $accountId = (string) $account->getKey();
        $snapshot = app(App\Features\Events\Actions\Account\CaptureEventAccountOwnershipAction::class)->handle($accountId);

        expect($snapshot['owned_event_ids'])->toHaveCount(2)
            ->toContain($event->getKey(), $reassigned->getKey());

        app(App\Features\Events\Actions\Account\DetachEventAccountOwnershipAction::class)->handle($accountId);

        $reassigned->refresh()->forceFill(['owner_type' => $other->getMorphClass(), 'owner_id' => $other->getKey()])->saveQuietly();

        app(App\Features\Events\Actions\Account\RestoreEventAccountOwnershipAction::class)->handle($accountId, $snapshot);

        expect($event->fresh()->owner_id)->toBe($accountId)
            ->and($reassigned->fresh()->owner_id)->toBe($other->getKey())
            ->and($foreign->fresh()->owner_id)->toBe($other->getKey())
            ->and($unrelated->fresh()->owner_id)->toBeNull();
    });
});

it('rolls back a vetoed account deletion and clears the captured snapshot', function (): void {
    $user = User::factory()->create();
    $search = SavedSearchFactory::new()->create(['user_id' => $user->getKey()]);
    $veto = true;

    User::deleting(static function (User $candidate) use ($user, &$veto): ?bool {
        return $veto && $candidate->is($user) ? false : null;
    });

    expect($user->delete())->toBeFalse()
        ->and($user->attributesToKeep()['deleted_relations_snapshot'])->toBe([])
        ->and($search->fresh()?->user_id)->toBe($user->getKey())
        ->and(User::query()->whereKey($user->getKey())->exists())->toBeTrue();

    $veto = false;
    expect($user->delete())->toBeTrue();
    User::restoreDeletedUser($user->getKey());
    expect($search->fresh()?->user_id)->toBe($user->getKey());
});

it('captures account deletion in global context and restores owned events', function (): void {
    $account = User::factory()->create();
    $ambient = User::factory()->create();
    $event = App\Features\Events\Models\Event::factory()->create();
    $event->forceFill(['owner_type' => $account->getMorphClass(), 'owner_id' => $account->getKey()])->saveQuietly();

    config()->set(['events.owner.enabled' => true, 'events.owner.include_global' => false]);

    AIArmada\CommerceSupport\Support\OwnerContext::withOwner($ambient, function () use ($account): void {
        expect($account->delete())->toBeTrue();
    });

    AIArmada\CommerceSupport\Support\OwnerContext::withOwner(null, function () use ($account, $event): void {
        $deleted = DeletedModel::query()->where('key', $account->getKey())->firstOrFail();
        expect($deleted->values['deleted_relations_snapshot']['events']['owned_event_ids'])->toContain($event->getKey())
            ->and($event->fresh()?->owner_id)->toBeNull();

        User::restoreDeletedUser($account->getKey());
        expect($event->fresh()?->owner_id)->toBe($account->getKey());
    });
});

it('does not retain a captured deletion snapshot after an enclosing rollback', function (): void {
    $user = User::factory()->create();
    $search = SavedSearchFactory::new()->create(['user_id' => $user->getKey()]);

    DB::beginTransaction();
    try {
        expect($user->delete())->toBeTrue()
            ->and($user->attributesToKeep()['deleted_relations_snapshot'])->toBe([]);
    } finally {
        DB::rollBack();
    }

    expect(User::query()->whereKey($user->getKey())->exists())->toBeTrue()
        ->and($search->fresh()?->user_id)->toBe($user->getKey())
        ->and(DeletedModel::query()->where('key', $user->getKey())->exists())->toBeFalse();
});

it('deletes and archives the locked account rather than stale attributes', function (): void {
    $user = User::factory()->create(['email' => 'previous-account@example.test']);
    $accountId = $user->getKey();

    User::query()->findOrFail($accountId)->forceFill([
        'email' => 'current-account@example.test',
        'name' => 'Current account name',
    ])->saveOrFail();

    $other = User::factory()->create(['email' => 'previous-account@example.test']);

    DB::table('password_reset_tokens')->insert([
        ['email' => 'previous-account@example.test', 'token' => 'other-token', 'created_at' => now()],
        ['email' => 'current-account@example.test', 'token' => 'deleted-token', 'created_at' => now()],
    ]);

    expect($user->delete())->toBeTrue();

    $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'current-account@example.test']);
    $this->assertDatabaseHas('password_reset_tokens', [
        'email' => $other->email,
        'token' => 'other-token',
    ]);

    $deleted = DeletedModel::query()->where('key', $accountId)->firstOrFail();

    expect($deleted->values['email'])->toBe('current-account@example.test')
        ->and($deleted->values['name'])->toBe('Current account name');

    $restored = User::restoreDeletedUser($accountId);
    expect($restored->email)->toBe('current-account@example.test')
        ->and($restored->name)->toBe('Current account name');
});

it('does not archive or detach an already deleted account through a stale instance', function (): void {
    $user = User::factory()->create();
    $stale = User::query()->findOrFail($user->getKey());
    $accountId = $user->getKey();

    expect($user->delete())->toBeTrue()
        ->and($stale->delete())->toBeNull()
        ->and($stale->exists)->toBeFalse()
        ->and(DeletedModel::query()->where('key', $accountId)->count())->toBe(1);
});

it('revokes credentials inserted after deletion cleanup before restoring an account', function (): void {
    $user = User::factory()->create();
    $accountId = (string) $user->getKey();

    expect($user->delete())->toBeTrue();

    $lateToken = $user->createToken('late-credential')->accessToken;
    DB::table('password_reset_tokens')->insert([
        'email' => $user->email,
        'token' => 'late-reset-token',
        'created_at' => now(),
    ]);

    expect($lateToken->fresh())->not->toBeNull();

    $restored = User::restoreDeletedUser($accountId);

    expect($restored->tokens()->count())->toBe(0);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
});
