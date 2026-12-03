<?php

declare(strict_types=1);

use App\Features\Identity\Actions\SyncPrayerInstitutionsAction;
use App\Features\Identity\Api\PrayerType;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('preserves prayer preferences on malformed replacements and isolates prayer types', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $replacement = Institution::factory()->create();
    $action = app(SyncPrayerInstitutionsAction::class);
    $userId = (string) $user->getKey();
    $institutionId = (string) $institution->getKey();
    $replacementId = (string) $replacement->getKey();

    $action->handle($userId, PrayerType::Daily, [$institutionId]);
    $action->handle($userId, PrayerType::Friday, [$institutionId]);

    expect(fn () => $action->handle($userId, PrayerType::Daily, ['invalid-uuid']))
        ->toThrow(ValidationException::class)
        ->and(DB::table('user_prayer_institutions')->where('user_id', $userId)->where('prayer_type', 'daily')->pluck('institution_id')->all())->toBe([$institutionId]);

    $action->handle($userId, PrayerType::Daily, [$replacementId, $replacementId]);

    expect(DB::table('user_prayer_institutions')->where('user_id', $userId)->where('prayer_type', 'daily')->pluck('institution_id')->all())->toBe([$replacementId])
        ->and(DB::table('user_prayer_institutions')->where('user_id', $userId)->where('prayer_type', 'friday')->pluck('institution_id')->all())->toBe([$institutionId]);
});
