<?php

declare(strict_types=1);

namespace App\Features\Discovery\Actions;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Models\DiscoveryProjectionOutboxEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class ProcessDiscoveryProjectionOutboxAction
{
    private const int LEASE_SECONDS = 60;

    private const int MAX_ATTEMPTS = 5;

    public function __construct(
        private SyncDiscoveryProjectionsAction $sync,
        private DiscoveryProjectionSync $projections,
    ) {}

    public function handle(int $limit = 100): int
    {
        $processed = 0;

        for ($index = 0; $index < $limit; $index++) {
            $claim = $this->claimNext();

            if ($claim === null) {
                break;
            }

            $this->processClaim($claim);
            $processed++;
        }

        return $processed;
    }

    /**
     * @return array{id: string, event_id: string, revision: int, attempts: int, token: string}|null
     */
    private function claimNext(): ?array
    {
        return DB::transaction(function (): ?array {
            $now = Carbon::now();
            $leaseExpiredBefore = $now->copy()->subSeconds(self::LEASE_SECONDS);

            $row = DB::table('discovery_projection_outbox')
                ->where(function ($query) use ($now, $leaseExpiredBefore): void {
                    $query->where(function ($pending) use ($now): void {
                        $pending->where('status', 'pending')
                            ->where(function ($available) use ($now): void {
                                $available->whereNull('available_at')
                                    ->orWhere('available_at', '<=', $now);
                            });
                    })->orWhere(function ($processing) use ($leaseExpiredBefore): void {
                        $processing->where('status', 'processing')
                            ->where('claimed_at', '<', $leaseExpiredBefore);
                    });
                })
                ->orderBy('created_at')
                ->orderBy('id')
                ->lock('for update skip locked')
                ->first();

            if ($row === null) {
                return null;
            }

            $token = (string) Str::uuid();
            $attempts = ((int) $row->attempts) + 1;

            DB::table('discovery_projection_outbox')
                ->where('id', $row->id)
                ->update([
                    'status' => 'processing',
                    'attempts' => $attempts,
                    'claim_token' => $token,
                    'claimed_at' => $now,
                ]);

            return [
                'id' => (string) $row->id,
                'event_id' => (string) $row->event_id,
                'revision' => (int) $row->revision,
                'attempts' => $attempts,
                'token' => $token,
            ];
        });
    }

    /**
     * @param  array{id: string, event_id: string, revision: int, attempts: int, token: string}  $claim
     */
    private function processClaim(array $claim): void
    {
        try {
            if ($claim['revision'] < $this->sync->sourceRevision($claim['event_id'])) {
                $this->complete($claim);

                return;
            }

            $this->projections->syncEvent($claim['event_id']);
            $this->complete($claim);
        } catch (Throwable $exception) {
            $this->fail($claim, $exception);
        }
    }

    /**
     * @param  array{id: string, event_id: string, revision: int, attempts: int, token: string}  $claim
     */
    private function complete(array $claim): void
    {
        DiscoveryProjectionOutboxEntry::query()
            ->whereKey($claim['id'])
            ->where('claim_token', $claim['token'])
            ->where('status', 'processing')
            ->update([
                'status' => 'completed',
                'completed_at' => CarbonImmutable::now(),
                'claim_token' => null,
                'claimed_at' => null,
                'last_error' => null,
            ]);
    }

    /**
     * @param  array{id: string, event_id: string, revision: int, attempts: int, token: string}  $claim
     */
    private function fail(array $claim, Throwable $exception): void
    {
        $exhausted = $claim['attempts'] >= self::MAX_ATTEMPTS;
        $backoffSeconds = min(900, 30 * (2 ** max(0, $claim['attempts'] - 1)));

        DiscoveryProjectionOutboxEntry::query()
            ->whereKey($claim['id'])
            ->where('claim_token', $claim['token'])
            ->where('status', 'processing')
            ->update([
                'status' => $exhausted ? 'failed' : 'pending',
                'available_at' => $exhausted ? null : Carbon::now()->addSeconds($backoffSeconds),
                'claim_token' => null,
                'claimed_at' => null,
                'last_error' => Str::limit($exception->getMessage(), 1000),
            ]);
    }
}
