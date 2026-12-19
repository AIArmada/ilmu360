<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Models\DiscoverySearchStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class DiscoverySearchOutboxProcessor
{
    /** @var array<string, true> */
    private array $publishing = [];

    public function __construct(
        private readonly DiscoveryTypesenseClient $client,
        private readonly DiscoveryDocumentProvider $provider,
    ) {}

    /**
     * @return array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int}
     */
    public function process(int $limit = 100, ?DiscoverySurface $surface = null, ?string $targetCollection = null): array
    {

        $stats = ['claimed' => 0, 'completed' => 0, 'deleted' => 0, 'superseded' => 0, 'failed' => 0, 'retried' => 0, 'deferred' => 0];
        $remaining = max(1, $limit);

        while ($remaining > 0) {
            $batch = $this->processBatch(min($remaining, 100), $surface, $targetCollection);

            $stats['claimed'] += $batch['claimed'];
            $stats['completed'] += $batch['completed'];
            $stats['deleted'] += $batch['deleted'];
            $stats['superseded'] += $batch['superseded'];
            $stats['failed'] += $batch['failed'];
            $stats['retried'] += $batch['retried'];
            $stats['deferred'] += $batch['deferred'];

            if ($batch['claimed'] < min($remaining, 100)) {
                break;
            }

            $remaining -= $batch['claimed'];
        }

        return $stats;
    }

    public function tryAcquireSurfaceLock(DiscoverySurface $surface): bool
    {

        if (isset($this->publishing[$surface->value])) {
            return false;
        }

        [$key1, $key2] = $this->surfaceLockKeys($surface);

        $row = DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?), hashtext(?)) AS locked', [$key1, $key2], false);

        if (! $this->lockResult($row->locked ?? null)) {
            return false;
        }

        $this->publishing[$surface->value] = true;

        return true;
    }

    public function releaseSurfaceLock(DiscoverySurface $surface): void
    {

        [$key1, $key2] = $this->surfaceLockKeys($surface);

        DB::selectOne('SELECT pg_advisory_unlock(hashtext(?), hashtext(?)) AS unlocked', [$key1, $key2], false);
        unset($this->publishing[$surface->value]);
    }

    public function replayFailed(?DiscoverySurface $surface = null): int
    {
        $surfaceValue = $surface?->value;

        return (int) DiscoverySearchOutbox::query()
            ->where('status', DiscoverySearchStatus::Failed)
            ->when($surfaceValue !== null, fn ($query) => $query->where('surface', $surfaceValue))
            ->update([
                'status' => DiscoverySearchStatus::Retrying,
                'attempts' => 0,
                'available_at' => now(),
                'lease_token' => null,
                'lease_expires_at' => null,
                'failed_at' => null,
                'last_error' => null,
            ]);
    }

    public function pruneCompleted(): int
    {
        $cutoff = now()->subDays(max(1, (int) config('discovery.typesense.completed_retention_days', 30)));

        return (int) DiscoverySearchOutbox::query()
            ->where('status', DiscoverySearchStatus::Completed)
            ->where('completed_at', '<', $cutoff)
            ->delete();
    }

    /**
     * @return array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int}
     */
    private function processBatch(int $limit, ?DiscoverySurface $surface, ?string $targetCollection): array
    {
        $stats = ['claimed' => 0, 'completed' => 0, 'deleted' => 0, 'superseded' => 0, 'failed' => 0, 'retried' => 0, 'deferred' => 0];

        DB::transaction(function () use ($limit, $surface, $targetCollection, &$stats): void {
            foreach ($surface instanceof DiscoverySurface ? [$surface] : DiscoverySurface::all() as $lockedSurface) {
                if (($targetCollection === null && isset($this->publishing[$lockedSurface->value])) || ! $this->tryXactSurfaceLock($lockedSurface)) {
                    $stats['deferred']++;

                    return;
                }
            }

            $claimed = $this->claim($limit, $surface, $stats);

            if ($claimed === []) {
                return;
            }

            $stats['claimed'] = count($claimed);

            $groups = [];
            foreach ($claimed as $row) {
                $groups[$row->surface][] = $row;
            }

            foreach ($groups as $surfaceValue => $rows) {
                $surfaceEnum = DiscoverySurface::from($surfaceValue);
                $ids = array_map(static fn (DiscoverySearchOutbox $row): string => $row->record_id, $rows);
                $models = OwnerContext::withOwner(null, fn () => $this->provider->publicQuery($surfaceEnum)
                    ->useWritePdo()->whereKey($ids)->get());
                OwnerContext::withOwner(null, fn () => $this->provider->prepareBatch($models));
                $models = $models->keyBy('id');

                $upserts = [];
                foreach ($rows as $row) {
                    $fresh = $models->get($row->record_id);
                    try {
                        $document = $fresh instanceof Model
                            ? OwnerContext::withOwner(null, fn (): ?array => $this->provider->documentFor($fresh))
                            : null;
                    } catch (Throwable $exception) {
                        $this->failRow($row, (string) $row->lease_token, $exception, $stats);

                        continue;
                    }

                    if ($document === null) {
                        $this->deleteDocument($row, $targetCollection, $stats);
                    } else {
                        $upserts[] = ['row' => $row, 'document' => $document];
                    }
                }

                if ($upserts !== []) {
                    $this->importBatch($surfaceEnum, $upserts, $targetCollection, $stats);
                }
            }
        });

        return $stats;
    }

    /**
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int}  $stats
     * @return list<DiscoverySearchOutbox>
     */
    private function claim(int $limit, ?DiscoverySurface $surface, array &$stats): array
    {
        $surfaceValue = $surface?->value;
        $leaseSeconds = max(1, (int) config('discovery.typesense.lease_seconds', 120));
        $maxAttempts = max(1, (int) config('discovery.typesense.max_attempts', 5));
        $now = CarbonImmutable::now();

        $candidates = DiscoverySearchOutbox::query()
            ->where(function ($query) use ($now, $maxAttempts): void {
                $query->where(function ($pending) use ($now, $maxAttempts): void {
                    $pending->whereIn('status', [DiscoverySearchStatus::Pending, DiscoverySearchStatus::Retrying])
                        ->where('attempts', '<', $maxAttempts)
                        ->where(fn ($available) => $available->whereNull('available_at')->orWhere('available_at', '<=', $now));
                })->orWhere(function ($expired) use ($now): void {
                    $expired->where('status', DiscoverySearchStatus::Processing)
                        ->where('lease_expires_at', '<=', $now);
                });
            })
            ->when($surfaceValue !== null, fn ($query) => $query->where('surface', $surfaceValue))
            ->whereNotExists(function ($leased) use ($now): void {
                $leased->selectRaw('1')
                    ->from('discovery_search_outbox as leased')
                    ->whereColumn('leased.surface', 'discovery_search_outbox.surface')
                    ->whereColumn('leased.record_id', 'discovery_search_outbox.record_id')
                    ->where('leased.status', DiscoverySearchStatus::Processing)
                    ->where('leased.lease_expires_at', '>', $now);
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(max($limit * 4, $limit))
            ->lock('for update skip locked')
            ->get();

        $selected = [];
        $seenDocuments = [];

        foreach ($candidates as $candidate) {
            $key = $candidate->surface.'|'.$candidate->record_id;

            if (isset($seenDocuments[$key])) {
                continue;
            }

            if (! $this->tryXactDocumentLock($candidate->surface, $candidate->record_id)) {
                $stats['deferred']++;

                continue;
            }

            $seenDocuments[$key] = true;
            $token = (string) Str::uuid();

            $query = DiscoverySearchOutbox::query()
                ->where('id', $candidate->id)
                ->where('status', $candidate->status)
                ->where('attempts', $candidate->attempts);

            if ($candidate->lease_token === null || $candidate->lease_token === '') {
                $query->whereNull('lease_token');
            } else {
                $query->where('lease_token', (string) $candidate->lease_token);
            }

            $affected = $query->update([
                'status' => DiscoverySearchStatus::Processing,
                'lease_token' => $token,
                'lease_expires_at' => $now->addSeconds($leaseSeconds),
                'attempts' => $candidate->attempts + 1,
                'updated_at' => $now,
            ]);

            if ($affected === 1) {
                $candidate->forceFill([
                    'status' => DiscoverySearchStatus::Processing,
                    'lease_token' => $token,
                    'lease_expires_at' => $now->addSeconds($leaseSeconds),
                    'attempts' => $candidate->attempts + 1,
                ]);
                $selected[] = $candidate;

                if (count($selected) >= $limit) {
                    break;
                }
            }
        }

        return $selected;
    }

    /**
     * @param  list<array{row: DiscoverySearchOutbox, document: array<string, mixed>}>  $items
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int}  $stats
     */
    private function importBatch(DiscoverySurface $surface, array $items, ?string $targetCollection, array &$stats): void
    {
        $collection = $targetCollection ?? $this->provider->physicalCollection($surface);

        foreach (array_chunk($items, 100) as $chunk) {
            $chunk = array_values(array_filter($chunk, function (array $item) use (&$stats): bool {
                if ($this->leaseStillOwned($item['row']->id, (string) $item['row']->lease_token)) {
                    return true;
                }

                $stats['superseded']++;
                $this->requeueAfterLeaseLoss($item['row'], (string) $item['row']->lease_token);

                return false;
            }));

            if ($chunk === []) {
                continue;
            }

            $documents = array_map(
                static fn (array $item): array => $item['document'],
                $chunk,
            );

            try {
                $results = $this->client->importDocuments($collection, $documents);
            } catch (Throwable $exception) {
                foreach ($chunk as $item) {
                    $this->failRow($item['row'], (string) $item['row']->lease_token, $exception, $stats);
                }

                continue;
            }

            foreach ($chunk as $index => $item) {
                $result = $results[$index] ?? ['success' => false, 'error' => 'Missing import result.'];
                $token = (string) $item['row']->lease_token;

                if (! $this->leaseStillOwned($item['row']->id, $token)) {
                    $stats['superseded']++;
                    $this->requeueAfterLeaseLoss($item['row'], $token);

                    continue;
                }

                if ($result['success'] === true) {
                    $revision = $this->provider->revisionOf($item['document']);

                    if ($this->complete($item['row'], $token, $revision)) {
                        $stats['completed']++;
                    } else {
                        $stats['superseded']++;
                    }

                    continue;
                }

                $this->failRow(
                    $item['row'],
                    $token,
                    new \RuntimeException(is_string($result['error'] ?? null) ? $result['error'] : 'Typesense import failed.'),
                    $stats,
                );
            }
        }
    }

    /**
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int}  $stats
     */
    private function deleteDocument(DiscoverySearchOutbox $row, ?string $targetCollection, array &$stats): void
    {
        $token = (string) $row->lease_token;
        $surface = DiscoverySurface::from($row->surface);
        $collection = $targetCollection ?? $this->provider->physicalCollection($surface);

        if (! $this->leaseStillOwned($row->id, $token)) {
            $stats['superseded']++;
            $this->requeueAfterLeaseLoss($row, $token);

            return;
        }

        try {
            $this->client->deleteDocument($collection, $row->record_id);
        } catch (Throwable $exception) {
            $this->failRow($row, $token, $exception, $stats);

            return;
        }

        if ($this->complete($row, $token, $row->document_revision)) {
            $stats['deleted']++;
        } else {
            $this->requeueAfterLeaseLoss($row, $token);
            $stats['superseded']++;
        }
    }

    private function complete(DiscoverySearchOutbox $row, string $token, ?string $revision): bool
    {
        $affected = DiscoverySearchOutbox::query()
            ->where('id', $row->id)
            ->where('status', DiscoverySearchStatus::Processing)
            ->where('lease_token', $token)
            ->where('lease_expires_at', '>', CarbonImmutable::now())
            ->update([
                'status' => DiscoverySearchStatus::Completed,
                'document_revision' => $revision,
                'completed_at' => now(),
                'lease_token' => null,
                'lease_expires_at' => null,
                'last_error' => null,
            ]);

        return $affected === 1;
    }

    /**
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int}  $stats
     */
    private function failRow(DiscoverySearchOutbox $row, string $token, Throwable $exception, array &$stats): void
    {
        if (! $this->leaseStillOwned($row->id, $token)) {
            $stats['superseded']++;
            $this->requeueAfterLeaseLoss($row, $token);

            return;
        }

        $maxAttempts = max(1, (int) config('discovery.typesense.max_attempts', 5));
        $message = $exception::class;

        if ($row->attempts >= $maxAttempts) {
            $affected = DiscoverySearchOutbox::query()
                ->where('id', $row->id)
                ->where('status', DiscoverySearchStatus::Processing)
                ->where('lease_token', $token)
                ->where('lease_expires_at', '>', CarbonImmutable::now())
                ->update([
                    'status' => DiscoverySearchStatus::Failed,
                    'failed_at' => now(),
                    'lease_token' => null,
                    'lease_expires_at' => null,
                    'last_error' => $message,
                ]);

            if ($affected === 1) {
                $stats['failed']++;
            } else {
                $stats['superseded']++;
            }

            return;
        }

        $base = max(1, (int) config('discovery.typesense.backoff_base_seconds', 30));
        $cap = max($base, (int) config('discovery.typesense.backoff_cap_seconds', 1800));
        $delay = min($cap, $base * (2 ** max(0, $row->attempts - 1)));

        $affected = DiscoverySearchOutbox::query()
            ->where('id', $row->id)
            ->where('status', DiscoverySearchStatus::Processing)
            ->where('lease_token', $token)
            ->where('lease_expires_at', '>', CarbonImmutable::now())
            ->update([
                'status' => DiscoverySearchStatus::Retrying,
                'available_at' => now()->addSeconds($delay),
                'lease_token' => null,
                'lease_expires_at' => null,
                'last_error' => $message,
            ]);

        if ($affected === 1) {
            $stats['retried']++;
        } else {
            $stats['superseded']++;
        }
    }

    private function requeueAfterLeaseLoss(DiscoverySearchOutbox $row, string $token): void
    {
        DiscoverySearchOutbox::query()
            ->where('id', $row->id)
            ->where('status', DiscoverySearchStatus::Processing)
            ->where('lease_token', $token)
            ->update([
                'status' => DiscoverySearchStatus::Retrying,
                'attempts' => max(0, (int) $row->attempts - 1),
                'available_at' => now(),
                'lease_token' => null,
                'lease_expires_at' => null,
                'last_error' => 'Lease expired during publication; requeued for recomputation.',
            ]);
    }

    private function leaseStillOwned(string $id, string $token): bool
    {
        return DiscoverySearchOutbox::query()
            ->where('id', $id)
            ->where('status', DiscoverySearchStatus::Processing)
            ->where('lease_token', $token)
            ->where('lease_expires_at', '>', CarbonImmutable::now())
            ->exists();
    }

    private function tryXactSurfaceLock(DiscoverySurface $surface): bool
    {
        [$key1, $key2] = $this->surfaceLockKeys($surface);

        $row = DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtext(?), hashtext(?)) AS locked', [$key1, $key2]);

        return $this->lockResult($row->locked ?? null);
    }

    private function tryXactDocumentLock(string $surface, string $recordId): bool
    {
        $row = DB::selectOne(
            'SELECT pg_try_advisory_xact_lock(hashtext(?), hashtext(?)) AS locked',
            ['discovery_search_document', $surface.'|'.$recordId],
        );

        return $this->lockResult($row->locked ?? null);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function surfaceLockKeys(DiscoverySurface $surface): array
    {
        return ['discovery_search_surface', $surface->value];
    }

    private function lockResult(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }
}
