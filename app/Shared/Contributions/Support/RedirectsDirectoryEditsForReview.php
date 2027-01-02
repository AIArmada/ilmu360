<?php

declare(strict_types=1);

namespace App\Shared\Contributions\Support;

use App\Features\Events\Models\Event;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;
use Illuminate\Database\Eloquent\Model;

trait RedirectsDirectoryEditsForReview
{
    abstract protected function contributionSubjectRouteSegment(): string;

    protected function requireDirectoryPublishingPermission(): void
    {
        $actor = auth()->user();
        $record = $this->record;

        abort_unless(
            $actor instanceof User
                && $record instanceof Model
                && $this->canDirectlyManageRecord($actor, $record),
            403,
        );
    }

    protected function redirectDirectoryEditForReview(int|string $record): bool
    {
        $this->record = $this->resolveRecord($record);
        $entity = $this->getRecord();
        static::getResource()::authorizeEdit($entity);

        $actor = auth()->user();

        if ($actor instanceof User && $this->canDirectlyManageRecord($actor, $entity)) {
            return false;
        }

        $this->redirectToContribution($entity);

        return true;
    }

    protected function canDirectlyManageRecord(User $actor, Model $record): bool
    {
        if ($actor->canPublishDirectoryUpdates()) {
            return true;
        }

        if (! app(UrusTenantContext::class)->isUrusPanel()) {
            return false;
        }

        if (! $actor->can('update', $record)) {
            return false;
        }

        return ! $record instanceof Event || $actor->can('publishChange', $record);
    }

    protected function redirectToContribution(Model $record): void
    {
        $slug = $record->getAttribute('slug');

        $this->redirectRoute('contributions.suggest-update', [
            'subjectType' => $this->contributionSubjectRouteSegment(),
            'subjectId' => is_string($slug) && trim($slug) !== '' ? $slug : (string) $record->getKey(),
        ]);
    }
}
