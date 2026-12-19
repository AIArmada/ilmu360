<?php

declare(strict_types=1);

namespace App\Features\Identity\Actions;

use App\Features\Identity\Api\PrayerType;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Replace one prayer preference set for an account.
 *
 * Rows are linked by institution UUID only; no institution model is resolved
 * here, so an account restoration relinks the same pivot rows by key.
 */
final readonly class SyncPrayerInstitutionsAction
{
    private const string USER_PRAYER_INSTITUTIONS_TABLE = 'user_prayer_institutions';

    public function __construct(private AccountDirectory $accounts) {}

    /**
     * @param  list<string>  $institutionIds
     */
    public function handle(string $accountId, PrayerType $prayerType, array $institutionIds): void
    {
        foreach ($institutionIds as $id) {
            if (! Str::isUuid($id)) {
                throw ValidationException::withMessages(['institution_ids' => __('Invalid institution identifier.')]);
            }
        }

        $institutionIds = array_values(array_unique($institutionIds));

        DB::transaction(function () use ($accountId, $prayerType, $institutionIds): void {
            $this->accounts->lockForUpdate($accountId);

            $currentIds = DB::table(self::USER_PRAYER_INSTITUTIONS_TABLE)
                ->where('user_id', $accountId)
                ->where('prayer_type', $prayerType->value)
                ->pluck('institution_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            $detachedIds = array_values(array_diff($currentIds, $institutionIds));

            foreach (array_chunk($detachedIds, 500) as $batch) {
                DB::table(self::USER_PRAYER_INSTITUTIONS_TABLE)
                    ->where('user_id', $accountId)
                    ->where('prayer_type', $prayerType->value)
                    ->whereIn('institution_id', $batch)
                    ->delete();
            }

            $attachedIds = array_values(array_diff($institutionIds, $currentIds));

            if ($attachedIds === []) {
                return;
            }

            $now = now();

            foreach (array_chunk($attachedIds, 100) as $batch) {
                DB::table(self::USER_PRAYER_INSTITUTIONS_TABLE)->insertOrIgnore(array_map(
                    static fn (string $institutionId): array => [
                        'user_id' => $accountId,
                        'institution_id' => $institutionId,
                        'prayer_type' => $prayerType->value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $batch,
                ));
            }
        });
    }
}
