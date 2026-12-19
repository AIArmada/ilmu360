<?php

declare(strict_types=1);

namespace App\Features\Rewards\Support;

use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Features\Programs\Models\RewardProgramVersion;
use App\Features\Rewards\Api\PublishedProgramVersions;
use App\Features\Rewards\Api\PublishedProgramVersionSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shared-boundary adapter over Rewards' published-version timeline resolver.
 *
 * External composition receives only the version id and eligibility rules.
 */
final readonly class PublishedProgramVersionsAdapter implements PublishedProgramVersions
{
    public function publishedVersion(string $programId): ?PublishedProgramVersionSnapshot
    {
        return $this->publishedVersions([$programId])[$programId] ?? null;
    }

    public function publishedVersions(array $programIds): array
    {
        $result = [];
        $now = now('UTC');
        $programIds = array_values(array_unique(array_filter($programIds, Str::isUuid(...))));

        foreach (array_chunk($programIds, 100) as $ids) {
            $eligiblePrograms = RewardProgram::query()->whereKey($ids)->select('id');
            $ranked = RewardProgramVersion::query()
                ->whereIn('program_id', $eligiblePrograms)
                ->where('effective_from', '<=', $now)
                ->select('id')
                ->selectRaw('row_number() over (partition by program_id order by effective_from desc, version desc, id desc) as version_rank');

            $versions = RewardProgramVersion::query()
                ->whereIn('id', DB::query()->fromSub($ranked, 'ranked_versions')->where('version_rank', 1)->select('id'))
                ->get();

            foreach ($versions as $version) {
                $eligibility = $version->rules['eligibility'] ?? null;
                $result[(string) $version->program_id] = new PublishedProgramVersionSnapshot(
                    (string) $version->getKey(),
                    is_array($eligibility) ? $eligibility : null,
                );
            }
        }

        return $result;
    }
}
