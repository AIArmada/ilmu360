<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Owns the free-checkout registration metadata write path.
 *
 * The root checkout transport creates the batch id and performs the redirect;
 * this action records the `event_checkout` batch and agreement evidence on
 * every registration returned by the free-admission writer. The merge is
 * recursive so per-participant checkout metadata (such as a protected identity
 * document) and unrelated registration metadata survive unchanged.
 */
final class RecordFreeCheckoutMetadataAction
{
    use AsAction;

    /**
     * @param  list<string>  $registrationIds
     * @param  array<string, mixed>  $agreement
     */
    public function recordCheckoutMetadata(array $registrationIds, string $batchId, array $agreement): void
    {
        foreach ($registrationIds as $registrationId) {
            if (! Str::isUuid($registrationId)) {
                throw new InvalidArgumentException('Invalid checkout registration identifier.');
            }
        }

        $registrationIds = array_values(array_unique($registrationIds));
        sort($registrationIds);
        $registrationClass = MorphModelResolver::resolve('registration');

        OwnerContext::withOwner(null, static fn () => DB::transaction(static function () use ($agreement, $batchId, $registrationClass, $registrationIds): void {
            foreach ($registrationIds as $registrationId) {
                /** @var EventRegistration $registration */
                $registration = $registrationClass::query()->whereKey($registrationId)->lockForUpdate()->firstOrFail();
                $metadata = is_array($registration->metadata) ? $registration->metadata : [];

                if (! $registration->forceFill([
                    'metadata' => array_replace_recursive($metadata, [
                        'event_checkout' => [
                            'batch_id' => $batchId,
                            'agreement' => $agreement,
                        ],
                    ]),
                ])->save()) {
                    throw new RuntimeException('Free checkout metadata could not be saved.');
                }
            }
        }));
    }
}
