<?php

declare(strict_types=1);

namespace App\Features\Registration\Integrations;

use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionRecordedData;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionRecorder;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final readonly class RecordOfflineAdmissionAttribution implements OfflineAdmissionRecorder
{
    public function __construct(private ParticipationAttribution $attribution) {}

    public function record(OfflineAdmissionRecordedData $record): void
    {
        $userClass = MorphModelResolver::resolve('user');
        $participant = null;

        if ($record->participantType !== null && $record->participantId !== null
            && Str::isUuid($record->participantId)
            && in_array($record->participantType, [(new $userClass)->getMorphClass(), $userClass], true)) {
            $participant = $userClass::query()->whereKey($record->participantId)->first();
        }

        $participantId = $participant instanceof Model ? (string) $participant->getKey() : null;

        $this->attribution->recordFreeRegistration(
            registrationId: $record->registrationId,
            eventId: $record->eventId,
            actorId: $participantId,
            guest: $participantId === null,
            request: new Request,
            businessMetadata: [
                'staff_issued' => true,
                'offline_admission' => true,
                'recorded_by_user_id' => $record->actorId,
            ],
        );
    }
}
