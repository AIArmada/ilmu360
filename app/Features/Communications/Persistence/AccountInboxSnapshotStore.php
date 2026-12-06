<?php

declare(strict_types=1);

namespace App\Features\Communications\Persistence;

use AIArmada\Communications\Features\Inbox\Actions\ManageRecipientInboxLifecycle;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Platform\RecipientSnapshotRowGuard;
use App\Shared\Auth\UserMorphType;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class AccountInboxSnapshotStore
{
    public function __construct(
        private ManageRecipientInboxLifecycle $inboxes,
        private UserMorphType $userMorphType,
        private RecipientSnapshotRowGuard $rowGuard,
    ) {}

    /** @return array{id: string, rows: int}|null */
    public function capture(Model $recipient): ?array
    {
        $this->assertConnection($recipient);

        return DB::transaction(function () use ($recipient): ?array {
            $id = (string) Str::uuid7();
            $position = 0;
            $count = 0;

            $this->inboxes->snapshot($recipient, function (array $batch) use ($recipient, $id, &$position, &$count): void {
                if ($position === 0) {
                    DB::table('account_inbox_snapshots')->insert([
                        'id' => $id,
                        'account_id' => $recipient->getKey(),
                        'row_count' => 0,
                        'created_at' => now(),
                    ]);
                }

                DB::table('account_inbox_snapshot_chunks')->insert([
                    'snapshot_id' => $id,
                    'position' => $position++,
                    'payload' => json_encode($batch, JSON_THROW_ON_ERROR),
                ]);
                $count += count($batch);
            });

            if ($count === 0) {
                return null;
            }

            DB::table('account_inbox_snapshots')->where('id', $id)->update(['row_count' => $count]);

            return ['id' => $id, 'rows' => $count];
        });
    }

    public function restore(Model $recipient, mixed $manifest): void
    {
        if ($manifest === null) {
            return;
        }

        $this->assertConnection($recipient);
        if (! is_array($manifest)
            || count($manifest) !== 2
            || ! is_string($manifest['id'] ?? null)
            || ! Str::isUuid($manifest['id'])
            || ! is_int($manifest['rows'] ?? null)
            || $manifest['rows'] < 1) {
            throw new RuntimeException('Invalid account inbox snapshot.');
        }

        $id = $manifest['id'];
        $expected = $manifest['rows'];

        DB::transaction(function () use ($recipient, $id, $expected): void {
            $recipient->newQuery()->whereKey($recipient->getKey())->lockForUpdate()->firstOrFail();

            $header = DB::table('account_inbox_snapshots')
                ->where('id', $id)
                ->where('account_id', $recipient->getKey())
                ->lockForUpdate()
                ->first();

            if ($header === null || (int) $header->row_count !== $expected) {
                throw new RuntimeException('Account inbox snapshot is missing or does not belong to this account.');
            }

            if ($header->consumed_at !== null) {
                return;
            }

            $this->inboxes->restore($recipient, $this->rows($recipient, $id, $expected));

            DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $id)->delete();
            DB::table('account_inbox_snapshots')->where('id', $id)->update(['consumed_at' => now()]);
        });
    }

    public function pruneOrphans(): int
    {
        $model = $this->userMorphType->morphClass();
        $pruned = 0;

        $this->orphanQuery($model)
            ->select('account_inbox_snapshots.id')
            ->chunkById(100, function ($records) use ($model, &$pruned): void {
                $ids = $records->pluck('id')->all();

                $pruned += DB::transaction(function () use ($model, $ids): int {
                    $locked = $this->orphanQuery($model)
                        ->whereIn('account_inbox_snapshots.id', $ids)
                        ->orderBy('account_inbox_snapshots.id')
                        ->lockForUpdate()
                        ->pluck('account_inbox_snapshots.id')
                        ->all();

                    if ($locked === []) {
                        return 0;
                    }

                    DB::table('account_inbox_snapshot_chunks')->whereIn('snapshot_id', $locked)->delete();

                    return DB::table('account_inbox_snapshots')->whereIn('id', $locked)->delete();
                });
            }, 'account_inbox_snapshots.id', 'id');

        return $pruned;
    }

    private function orphanQuery(string $model): Builder
    {
        return DB::table('account_inbox_snapshots')
            ->where('created_at', '<', now()->subDay())
            ->whereNotExists(static function (Builder $query) use ($model): void {
                $query->selectRaw('1')
                    ->from('deleted_models')
                    ->where('model', $model)
                    ->whereRaw('deleted_models.key = account_inbox_snapshots.account_id::text')
                    ->whereRaw("deleted_models.values #>> '{deleted_relations_snapshot,communications,notification_inbox_snapshot,id}' = account_inbox_snapshots.id::text");
            });
    }

    /** @return Generator<int, array<string, mixed>> */
    private function rows(Model $recipient, string $id, int $expected): Generator
    {
        $position = 0;
        $count = 0;
        $previous = null;
        $config = NotificationInbox::ownerScopeConfig();

        foreach (DB::table('account_inbox_snapshot_chunks')->where('snapshot_id', $id)->lazyById(1, 'position') as $chunk) {
            if ((int) $chunk->position !== $position++) {
                throw new RuntimeException('Account inbox snapshot chunks are incomplete.');
            }

            $rows = json_decode((string) $chunk->payload, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($rows) || ! array_is_list($rows) || $rows === [] || count($rows) > 100) {
                throw new RuntimeException('Invalid account inbox snapshot chunk.');
            }

            foreach ($rows as $row) {
                if (! is_array($row) || ! $this->rowGuard->matches($recipient, $row, $config)) {
                    throw new RuntimeException('Invalid account inbox snapshot row.');
                }

                $rowId = mb_strtolower((string) $row['id']);
                if ($previous !== null && strcmp($rowId, $previous) <= 0) {
                    throw new RuntimeException('Account inbox snapshot rows are duplicated or unordered.');
                }
                $previous = $rowId;

                $count++;
                if ($count > $expected) {
                    throw new RuntimeException('Account inbox snapshot row count does not match.');
                }

                yield $row;
            }
        }

        if ($count !== $expected) {
            throw new RuntimeException('Account inbox snapshot row count does not match.');
        }
    }

    private function assertConnection(Model $recipient): void
    {
        if ($recipient->getMorphClass() !== $this->userMorphType->morphClass()
            || $recipient->getConnection() !== DB::connection()) {
            throw new RuntimeException('Account inbox snapshots require a canonical account on the shared database connection.');
        }
    }
}
