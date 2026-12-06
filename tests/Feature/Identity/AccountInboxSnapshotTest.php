<?php

use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use App\Features\Communications\Actions\ManageCommunicationsAccountLifecycleAction;
use App\Features\Communications\Persistence\AccountInboxSnapshotStore;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\DeletedModels\Models\DeletedModel;

it('persists and restores complete inbox history without embedding rows in the deleted account', function (): void {
    $user = User::factory()->create();

    for ($index = 0; $index < 205; $index++) {
        createTestRecord(NotificationInbox::class, [
            'recipient_type' => $user->getMorphClass(),
            'recipient_id' => $user->getKey(),
            'family' => NotificationFamily::EventUpdate->value,
            'priority' => NotificationPriority::Normal->value,
            'trigger' => NotificationTrigger::EventCancelled->value,
            'title' => 'Retained notification '.$index,
        ]);
    }

    $id = (string) $user->getKey();
    $user->delete();
    $deleted = DeletedModel::query()->where('key', $id)->where('model', $user->getMorphClass())->sole();
    $manifest = $deleted->values['deleted_relations_snapshot']['communications']['notification_inbox_snapshot'];

    expect($manifest)->toHaveKeys(['id', 'rows'])
        ->and($manifest['rows'])->toBe(205)
        ->and(DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $manifest['id'])->count())->toBe(3)
        ->and(NotificationInbox::query()->where('recipient_id', $id)->count())->toBe(0);

    DB::table('account_inbox_snapshots')->where('id', $manifest['id'])->update(['created_at' => now()->subDays(2)]);
    expect(app(AccountInboxSnapshotStore::class)->pruneOrphans())->toBe(0);

    $restored = User::restoreDeletedUser($id);
    app(AccountInboxSnapshotStore::class)->restore($restored, $manifest);

    expect(NotificationInbox::query()->where('recipient_id', $id)->count())->toBe(205)
        ->and(DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $manifest['id'])->count())->toBe(0)
        ->and(DB::table('account_inbox_snapshots')->where('id', $manifest['id'])->value('consumed_at'))->not->toBeNull()
        ->and(app(AccountInboxSnapshotStore::class)->pruneOrphans())->toBe(1);
});

it('rolls back inbox and routing restoration when the durable snapshot is incomplete', function (): void {
    $user = User::factory()->create();

    for ($index = 0; $index < 101; $index++) {
        createTestRecord(NotificationInbox::class, [
            'recipient_type' => $user->getMorphClass(),
            'recipient_id' => $user->getKey(),
            'family' => NotificationFamily::EventUpdate->value,
            'priority' => NotificationPriority::Normal->value,
            'trigger' => NotificationTrigger::EventCancelled->value,
            'title' => 'Notification '.$index,
        ]);
    }

    $action = app(ManageCommunicationsAccountLifecycleAction::class);
    $id = (string) $user->getKey();
    $snapshot = $action->snapshot($id);
    $manifest = $snapshot['notification_inbox_snapshot'];
    $action->detach($id);

    DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $manifest['id'])->where('position', 1)->delete();

    expect(fn () => $action->restore($id, $snapshot))->toThrow(RuntimeException::class, 'Account inbox snapshot row count does not match.')
        ->and(NotificationInbox::query()->where('recipient_id', $id)->count())->toBe(0)
        ->and(DB::table('account_inbox_snapshots')->where('id', $manifest['id'])->value('consumed_at'))->toBeNull();
});

it('does not consume another account inbox snapshot', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Private notification',
    ]);

    $action = app(ManageCommunicationsAccountLifecycleAction::class);
    $snapshot = $action->snapshot((string) $user->getKey());
    $action->detach((string) $user->getKey());

    expect(fn () => $action->restore((string) $other->getKey(), $snapshot))->toThrow(RuntimeException::class, 'Account inbox snapshot is missing or does not belong to this account.')
        ->and(NotificationInbox::query()->where('recipient_id', $other->getKey())->count())->toBe(0)
        ->and(DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $snapshot['notification_inbox_snapshot']['id'])->count())->toBe(1);
});


it('rolls back the whole account restoration when a durable inbox row is corrupt', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $id = (string) $user->getKey();

    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $id,
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Private notification',
    ]);

    $user->delete();
    $deleted = DeletedModel::query()->where('key', $id)->where('model', $user->getMorphClass())->sole();
    $manifest = $deleted->values['deleted_relations_snapshot']['communications']['notification_inbox_snapshot'];

    $payload = DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $manifest['id'])->value('payload');
    $rows = json_decode((string) $payload, true, flags: JSON_THROW_ON_ERROR);
    $rows[0]['recipient_id'] = $other->getKey();
    DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $manifest['id'])->update(['payload' => json_encode($rows, JSON_THROW_ON_ERROR)]);

    expect(fn () => User::restoreDeletedUser($id))->toThrow(RuntimeException::class, 'Invalid account inbox snapshot row.')
        ->and(User::query()->whereKey($id)->exists())->toBeFalse()
        ->and(DeletedModel::query()->whereKey($deleted->getKey())->exists())->toBeTrue()
        ->and(NotificationInbox::query()->where('recipient_id', $id)->count())->toBe(0)
        ->and(NotificationInbox::query()->where('recipient_id', $other->getKey())->count())->toBe(0)
        ->and(DB::table('account_inbox_snapshots')->where('id', $manifest['id'])->value('consumed_at'))->toBeNull();
});
