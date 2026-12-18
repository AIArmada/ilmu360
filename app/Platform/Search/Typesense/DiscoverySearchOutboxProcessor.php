<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class DiscoverySearchOutboxProcessor
{
    public function __construct(
        private readonly DiscoveryTypesenseClient $client,
        private readonly DiscoveryDocumentProvider $provider,
        private readonly DiscoverySearchEnqueuer $enqueuer,
    ) {}

    /**
     * @param  array{created_at: string, id: string}|null  $boundary
     * @return array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int, affected: list<array{surface: string, record_id: string, outcome: string}>}
     */
    public function process(int $limit = 100, ?DiscoverySurface $surface = null, ?string $targetCollection = null, ?array $boundary = null): array
    {
        $this->enqueuer->enabled();

        $stats = ['claimed' => 0, 'completed' => 0, 'deleted' => 0, 'superseded' => 0, 'failed' => 0, 'retried' => 0, 'deferred' => 0, 'affected' => []];
        $remaining = max(1, $limit);

        while ($remaining > 0) {
            $batch = $this->processBatch(min($remaining, 100), $surface, $targetCollection, $boundary);

            $stats['claimed'] += $batch['claimed'];
            $stats['completed'] += $batch['completed'];
            $stats['deleted'] += $batch['deleted'];
            $stats['superseded'] += $batch['superseded'];
            $stats['failed'] += $batch['failed'];
            $stats['retried'] += $batch['retried'];
            $stats['deferred'] += $batch['deferred'];
            $stats['affected'] = [...$stats['affected'], ...$batch['affected']];

            if ($batch['claimed'] === 0) {
                break;
            }

            $remaining -= $batch['claimed'];
        }

        return $stats;
    }

    public function tryAcquireSurfaceLock(DiscoverySurface $surface): bool
    {
        if (! $this->isPostgres()) {
            return true;
        }

        [$key1, $key2] = $this->surfaceLockKeys($surface);

        $row = DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?), hashtext(?)) AS locked', [$key1, $key2]);

        return $this->lockResult($row->locked ?? null);
    }

    public function releaseSurfaceLock(DiscoverySurface $surface): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        [$key1, $key2] = $this->surfaceLockKeys($surface);

        DB::selectOne('SELECT pg_advisory_unlock(hashtext(?), hashtext(?)) AS unlocked', [$key1, $key2]);
    }

    public function replayFailed(?DiscoverySurface $surface = null): int
    {
        $surfaceValue = $surface?->value;

        return (int) DiscoverySearchOutbox::query()
            ->where('status', DiscoverySearchOutbox::STATUS_FAILED)
            ->when($surfaceValue !== null, fn ($query) => $query->where('surface', $surfaceValue))
            ->update([
                'status' => DiscoverySearchOutbox::STATUS_PENDING,
                'attempts' => 0,
                'available_at' => now(),
                'lease_token' => null,
                'lease_expires_at' => null,
                'last_error' => null,
            ]);
    }

    public function pruneCompleted(): int
    {
        $cutoff = now()->subDays(max(1, (int) config('discovery.typesense.completed_retention_days', 30)));

        return (int) DiscoverySearchOutbox::query()
            ->where('status', DiscoverySearchOutbox::STATUS_COMPLETED)
            ->where('completed_at', '<', $cutoff)
            ->delete();
    }

    /**
     * @param  array{created_at: string, id: string}|null  $boundary
     * @return array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int, affected: list<array{surface: string, record_id: string, outcome: string}>}
     */
    private function processBatch(int $limit, ?DiscoverySurface $surface, ?string $targetCollection, ?array $boundary): array
    {
        $stats = ['claimed' => 0, 'completed' => 0, 'deleted' => 0, 'superseded' => 0, 'failed' => 0, 'retried' => 0, 'deferred' => 0, 'affected' => []];

        $result = DB::transaction(function () use ($limit, $surface, $targetCollection, $boundary, &$stats): array {
            if ($this->isPostgres()) {
                foreach ($surface !== null ? [$surface] : DiscoverySurface::all() as $lockedSurface) {
                    if (! $this->tryXactSurfaceLock($lockedSurface)) {
                        $stats['deferred']++;

                        return $stats;
                    }
                }
            }

            $claimed = $this->claim($limit, $surface, $boundary, $stats);

            if ($claimed === []) {
                return $stats;
            }

            $stats['claimed'] = count($claimed);

            /** @var array<string, list<array{row: DiscoverySearchOutbox, document: array<string, mixed>}>> $upsertsBySurface */
            $upsertsBySurface = [];
            /** @var list<DiscoverySearchOutbox> $deletions */
            $deletions = [];
            /** @var array<string, Throwable> $computeFailures */
            $computeFailures = [];

            foreach ($claimed as $row) {
                $surfaceEnum = DiscoverySurface::from($row->surface);

                try {
                    $fresh = OwnerContext::withOwner(null, fn (): ?Model => $this->provider->loadModel($surfaceEnum, $row->record_id));
                    $document = $fresh instanceof Model
                        ? OwnerContext::withOwner(null, fn (): ?array => $this->provider->documentFor($fresh))
                        : null;
                } catch (Throwable $exception) {
                    $computeFailures[$row->id] = $exception;

                    continue;
                }

                if ($document === null) {
                    $deletions[] = $row;

                    continue;
                }

                $upsertsBySurface[$surfaceEnum->value][] = ['row' => $row, 'document' => $document];
            }

            foreach ($computeFailures as $rowId => $exception) {
                foreach ($claimed as $row) {
                    if ($row->id === $rowId) {
                        $this->failRow($row, (string) $row->lease_token, $exception, $stats);
                    }
                }
            }

            foreach ($deletions as $row) {
                $this->deleteDocument($row, $targetCollection, $stats);
            }

            foreach ($upsertsBySurface as $surfaceValue => $items) {
                $this->importBatch(DiscoverySurface::from($surfaceValue), $items, $targetCollection, $stats);
            }

            return $stats;
        });

        return $result;
    }

    /**
     * @param  array{created_at: string, id: string}|null  $boundary
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int, affected: list<array{surface: string, record_id: string, outcome: string}>}  $stats
     * @return list<DiscoverySearchOutbox>
     */
    private function claim(int $limit, ?DiscoverySurface $surface, ?array $boundary, array &$stats): array
    {
        $surfaceValue = $surface?->value;
        $leaseSeconds = max(1, (int) config('discovery.typesense.lease_seconds', 120));
        $maxAttempts = max(1, (int) config('discovery.typesense.max_attempts', 5));
        $now = CarbonImmutable::now();

        $candidates = DiscoverySearchOutbox::query()
            ->where('attempts', '<', $maxAttempts)
            ->where(function ($query) use ($now): void {
                $query->where(function ($pending) use ($now): void {
                    $pending->where('status', DiscoverySearchOutbox::STATUS_PENDING)
                        ->where(fn ($available) => $available->whereNull('available_at')->orWhere('available_at', '<=', $now));
                })->orWhere(function ($expired) use ($now): void {
                    $expired->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
                        ->where('lease_expires_at', '<=', $now);
                });
            })
            ->when($surfaceValue !== null, fn ($query) => $query->where('surface', $surfaceValue))
            ->when($boundary !== null, fn ($query) => $query->where(
                fn ($after) => $after->where('created_at', '>', $boundary['created_at'])
                    ->orWhere(fn ($tie) => $tie->where('created_at', $boundary['created_at'])->where('id', '>', $boundary['id'])),
            ))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(max($limit * 4, $limit))
            ->lock('for update skip locked')
            ->get();

        /** @var array<string, true> $activeLeases */
        $activeLeases = DiscoverySearchOutbox::query()
            ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
            ->where('lease_expires_at', '>', $now)
            ->get(['surface', 'record_id'])
            ->mapWithKeys(static fn (DiscoverySearchOutbox $row): array => [$row->surface.'|'.$row->record_id => true])
            ->all();

        $selected = [];
        $seenDocuments = [];

        foreach ($candidates as $candidate) {
            $key = $candidate->surface.'|'.$candidate->record_id;

            if (isset($activeLeases[$key]) || isset($seenDocuments[$key])) {
                continue;
            }

            if ($this->isPostgres() && ! $this->tryXactDocumentLock($candidate->surface, $candidate->record_id)) {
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
                'status' => DiscoverySearchOutbox::STATUS_PROCESSING,
                'lease_token' => $token,
                'lease_expires_at' => $now->addSeconds($leaseSeconds),
                'attempts' => $candidate->attempts + 1,
                'updated_at' => $now,
            ]);

            if ($affected === 1) {
                $candidate->forceFill([
                    'status' => DiscoverySearchOutbox::STATUS_PROCESSING,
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
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int, affected: list<array{surface: string, record_id: string, outcome: string}>}  $stats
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
                        $stats['affected'][] = ['surface' => $surface->value, 'record_id' => $item['row']->record_id, 'outcome' => 'upserted'];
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
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int, affected: list<array{surface: string, record_id: string, outcome: string}>}  $stats
     */
    private function deleteDocument(DiscoverySearchOutbox $row, ?string $targetCollection, array &$stats): void
    {
        $token = (string) $row->lease_token;
        $surface = DiscoverySurface::from($row->surface);
        $collection = $targetCollection ?? $this->provider->physicalCollection($surface);

        if (! $this->leaseStillOwned($row->id, $token)) {
            $stats['superseded']++;

            return;
        }

        try {
            $this->client->deleteDocument($collection, $row->record_id);
        } catch (Throwable $exception) {
            $this->failRow($row, $token, $exception, $stats);

            return;
        }

        if (! $this->leaseStillOwned($row->id, $token)) {
            $stats['superseded']++;
            $this->requeueAfterLeaseLoss($row, $token);

            return;
        }

        if ($this->complete($row, $token, $row->document_revision)) {
            $stats['deleted']++;
            $stats['affected'][] = ['surface' => $surface->value, 'record_id' => $row->record_id, 'outcome' => 'deleted'];
        } else {
            $stats['superseded']++;
        }
    }

    private function complete(DiscoverySearchOutbox $row, string $token, ?string $revision): bool
    {
        $affected = DiscoverySearchOutbox::query()
            ->where('id', $row->id)
            ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
            ->where('lease_token', $token)
            ->where('lease_expires_at', '>', CarbonImmutable::now())
            ->update([
                'status' => DiscoverySearchOutbox::STATUS_COMPLETED,
                'document_revision' => $revision,
                'completed_at' => now(),
                'lease_token' => null,
                'lease_expires_at' => null,
                'last_error' => null,
            ]);

        return $affected === 1;
    }

    /**
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int, deferred: int, affected: list<array{surface: string, record_id: string, outcome: string}>}  $stats
     */
    private function failRow(DiscoverySearchOutbox $row, string $token, Throwable $exception, array &$stats): void
    {
        if (! $this->leaseStillOwned($row->id, $token)) {
            $stats['superseded']++;

            return;
        }

        $maxAttempts = max(1, (int) config('discovery.typesense.max_attempts', 5));
        $message = $exception::class.': '.mb_substr($exception->getMessage(), 0, 400);

        if ($row->attempts >= $maxAttempts) {
            $affected = DiscoverySearchOutbox::query()
                ->where('id', $row->id)
                ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
                ->where('lease_token', $token)
                ->where('lease_expires_at', '>', CarbonImmutable::now())
                ->update([
                    'status' => DiscoverySearchOutbox::STATUS_FAILED,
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
            ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
            ->where('lease_token', $token)
            ->where('lease_expires_at', '>', CarbonImmutable::now())
            ->update([
                'status' => DiscoverySearchOutbox::STATUS_PENDING,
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
            ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
            ->where('lease_token', $token)
            ->update([
                'status' => DiscoverySearchOutbox::STATUS_PENDING,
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
            ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
            ->where('lease_token', $token)
            ->where('lease_expires_at', '>', CarbonImmutable::now())
            ->exists();
    }

    private function isPostgres(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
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
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
