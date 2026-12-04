<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdateNotificationLocaleAction
{
    use AsAction;

    public function __construct(
        private UserMorphType $userMorphType,
    ) {}

    public function handle(string $accountId, string $locale): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        CommunicationPreference::query()
            ->where('recipient_type', $this->userMorphType->morphClass())
            ->where('recipient_id', $accountId)
            ->whereNull('channel')
            ->whereNull('category')
            ->whereNull('scope_type')
            ->update(['locale' => $locale]);
    }
}
