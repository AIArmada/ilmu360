<?php

declare(strict_types=1);

namespace App\Features\Feedback\Actions;

use App\Features\Feedback\Models\AppFeedback;
use App\Shared\Auth\AccountActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class UpdateAppFeedbackInternalNotesAction
{
    use AsAction;

    public const int MAX_LENGTH = 5000;

    public function handle(AccountActor $actor, AppFeedback $feedback, ?string $internalNotes): AppFeedback
    {
        Gate::forUser($actor)->authorize('updateInternalNotes', $feedback);

        $internalNotes = $internalNotes !== null ? trim($internalNotes) : null;

        if ($internalNotes !== null && mb_strlen($internalNotes) > self::MAX_LENGTH) {
            throw ValidationException::withMessages(['internal_notes' => __('The internal notes may not exceed :max characters.', ['max' => self::MAX_LENGTH])]);
        }

        return DB::transaction(function () use ($actor, $feedback, $internalNotes): AppFeedback {
            $current = AppFeedback::query()->whereKey($feedback->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('updateInternalNotes', $current);

            if (! $current->forceFill(['internal_notes' => filled($internalNotes) ? $internalNotes : null])->save()) {
                throw new RuntimeException('Feedback notes could not be saved.');
            }

            return $current;
        });
    }
}
