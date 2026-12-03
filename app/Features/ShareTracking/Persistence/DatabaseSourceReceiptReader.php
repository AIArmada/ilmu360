<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Persistence;

use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\SourceAttributionReceiptSnapshot;
use App\Features\ShareTracking\Api\SourceReceiptReader;
use App\Features\ShareTracking\Support\ShareTrackingModel;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

final class DatabaseSourceReceiptReader implements SourceReceiptReader
{
    /**
     * @return Generator<int, string>
     */
    public function keysBetween(DateTimeImmutable $from, DateTimeImmutable $to): iterable
    {
        $query = ShareTrackingModel::query('share_source_attribution_receipt')
            ->where('namespace', ShareOutcomeBusinessKey::NAMESPACE)
            ->whereBetween('occurred_at', [$from, $to])
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->toBase()
            ->select(['id', 'occurred_at', 'business_key']);

        $last = null;

        do {
            $page = clone $query;

            if ($last !== null) {
                $page->where(function (Builder $cursor) use ($last): void {
                    $cursor->where('occurred_at', '>', $last->occurred_at)
                        ->orWhere(fn (Builder $tie) => $tie
                            ->where('occurred_at', $last->occurred_at)
                            ->where('id', '>', $last->id));
                });
            }

            $receipts = $page->limit(500)->get();

            foreach ($receipts as $receipt) {
                $last = $receipt;
                $businessKey = $receipt->business_key;

                if (is_string($businessKey) && $businessKey !== '') {
                    yield $businessKey;
                }
            }
        } while ($receipts->count() === 500);
    }

    public function findByBusinessKey(string $businessKey): ?SourceAttributionReceiptSnapshot
    {
        $receipt = ShareTrackingModel::query('share_source_attribution_receipt')
            ->where('business_key', $businessKey)
            ->first();

        if (! $receipt instanceof Model) {
            return null;
        }

        $attributionId = $receipt->getAttribute('attribution_id');

        return new SourceAttributionReceiptSnapshot(
            id: (string) $receipt->getKey(),
            businessKey: (string) $receipt->getAttribute('business_key'),
            attributionId: is_string($attributionId) ? $attributionId : null,
            outcomeType: (string) $receipt->getAttribute('outcome_type'),
            sourceTransitionId: (string) $receipt->getAttribute('source_transition_id'),
            provenance: (string) $receipt->getAttribute('provenance'),
            definitionVersion: (string) $receipt->getAttribute('definition_version'),
            occurredAt: $this->timestamp($receipt->getAttribute('occurred_at')),
        );
    }

    public function hasForSourceTransitions(string $outcomeType, array $sourceTransitionIds): bool
    {
        if ($sourceTransitionIds === []) {
            return false;
        }

        foreach (array_chunk(array_values(array_unique($sourceTransitionIds)), 500) as $ids) {
            if (ShareTrackingModel::query('share_source_attribution_receipt')
                ->where('namespace', ShareOutcomeBusinessKey::NAMESPACE)
                ->where('outcome_type', $outcomeType)
                ->whereIn('source_transition_id', $ids)
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    private function timestamp(mixed $value): string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : (string) $value;
    }
}
