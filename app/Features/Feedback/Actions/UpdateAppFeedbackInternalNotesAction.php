<?php

declare(strict_types=1);

namespace App\Features\Feedback\Actions;

use App\Features\Feedback\Models\AppFeedback;
use App\Shared\Auth\AccountActor;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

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

        $feedback->forceFill([
            'internal_notes' => filled($internalNotes) ? $internalNotes : null,
        ]);
        $feedback->save();

        return $feedback;
    }
}
