<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Models\AiUsageLog;
use Illuminate\Support\Str;

final readonly class ManageAiUsageAccountLifecycleAction
{
    public function detach(string $accountId): void
    {
        AiUsageLog::query()
            ->where('user_id', $accountId)
            ->toBase()
            ->update(['user_id' => null]);
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(string $accountId, array $snapshot): void
    {
        $ids = $snapshot['ai_usage_log_ids'] ?? [];

        if (! is_array($ids)) {
            return;
        }

        $ids = array_filter($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id));

        foreach (array_chunk(array_unique($ids), 500) as $batch) {
            AiUsageLog::query()
                ->whereKey($batch)
                ->whereNull('user_id')
                ->toBase()
                ->update(['user_id' => $accountId]);
        }
    }
}
