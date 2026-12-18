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
    ) {}

    /**
     * @return array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int}
     */
    public function process(int $limit = 100, ?DiscoverySurface $surface = null): array
    {
        $stats = ['claimed' => 0, 'completed' => 0, 'deleted' => 0, 'superseded' => 0, 'failed' => 0, 'retried' => 0];
        $rows = $this->claim(max(1, $limit), $surface);
        $stats['claimed'] = count($rows);

        if ($rows === []) {
            return $stats;
        }

        /** @var array<string, list<array{row: DiscoverySearchOutbox, document: array<string, mixed>, delete: bool}>> $upsertsBySurface */
        $upsertsBySurface = [];

        foreach ($rows as $row) {
            $token = (string) $row->lease_token;

            if (! $this->leaseStillOwned($row->id, $token)) {
                $stats['superseded']++;

                continue;
            }

            $surfaceEnum = DiscoverySurface::from($row->surface);
            $fresh = OwnerContext::withOwner(null, fn (): ?Model => $this->provider->loadModel($surfaceEnum, $row->record_id));
            $document = null;

            if ($row->operation !== DiscoverySearchOutbox::OPERATION_DELETE && $fresh instanceof Model) {
                $document = OwnerContext::withOwner(null, fn (): ?array => $this->provider->documentFor($fresh));
            }

            if ($document === null) {
                $this->deleteDocument($row, $token, $surfaceEnum, $stats);

                continue;
            }

            $upsertsBySurface[$surfaceEnum->value][] = ['row' => $row, 'document' => $document, 'delete' => false];
        }

        foreach ($upsertsBySurface as $surfaceValue => $items) {
            $surfaceEnum = DiscoverySurface::from($surfaceValue);
            $this->importBatch($surfaceEnum, $items, $stats);
        }

        return $stats;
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
     * @return list<DiscoverySearchOutbox>
     */
    private function claim(int $limit, ?DiscoverySurface $surface): array
    {
        $surfaceValue = $surface?->value;
        $leaseSeconds = max(1, (int) config('discovery.typesense.lease_seconds', 120));
        $maxAttempts = max(1, (int) config('discovery.typesense.max_attempts', 5));

        return DB::transaction(function () use ($limit, $surfaceValue, $leaseSeconds, $maxAttempts): array {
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

                $seenDocuments[$key] = true;
                $token = (string) Str::uuid();

                $affected = DiscoverySearchOutbox::query()
                    ->where('id', $candidate->id)
                    ->where('status', $candidate->status)
                    ->update([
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
        });
    }

    /**
     * @param  list<array{row: DiscoverySearchOutbox, document: array<string, mixed>, delete: bool}>  $items
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int}  $stats
     */
    private function importBatch(DiscoverySurface $surface, array $items, array &$stats): void
    {
        $collection = $this->provider->physicalCollection($surface);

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
                    $this->fail($item['row'], (string) $item['row']->lease_token, $exception, $stats);
                }

                continue;
            }

            foreach ($chunk as $index => $item) {
                $result = $results[$index] ?? ['success' => false, 'error' => 'Missing import result.'];

                if (! $this->leaseStillOwned($item['row']->id, (string) $item['row']->lease_token)) {
                    $stats['superseded']++;

                    continue;
                }

                if ($result['success'] === true) {
                    $revision = $this->provider->revisionOf($item['document']);
                    $this->complete($item['row'], (string) $item['row']->lease_token, $revision);
                    $stats['completed']++;

                    continue;
                }

                $this->fail(
                    $item['row'],
                    (string) $item['row']->lease_token,
                    new \RuntimeException(is_string($result['error'] ?? null) ? $result['error'] : 'Typesense import failed.'),
                    $stats,
                );
            }
        }
    }

    /**
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int}  $stats
     */
    private function deleteDocument(DiscoverySearchOutbox $row, string $token, DiscoverySurface $surface, array &$stats): void
    {
        try {
            $this->client->deleteDocument($this->provider->physicalCollection($surface), $row->record_id);
        } catch (Throwable $exception) {
            $this->fail($row, $token, $exception, $stats);

            return;
        }

        if ($this->complete($row, $token, $row->document_revision)) {
            $stats['deleted']++;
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
     * @param  array{claimed: int, completed: int, deleted: int, superseded: int, failed: int, retried: int}  $stats
     */
    private function fail(DiscoverySearchOutbox $row, string $token, Throwable $exception, array &$stats): void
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

    private function leaseStillOwned(string $id, string $token): bool
    {
        return DiscoverySearchOutbox::query()
            ->where('id', $id)
            ->where('status', DiscoverySearchOutbox::STATUS_PROCESSING)
            ->where('lease_token', $token)
            ->exists();
    }
}
