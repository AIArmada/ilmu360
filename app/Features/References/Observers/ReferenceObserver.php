<?php

declare(strict_types=1);

namespace App\Features\References\Observers;

use App\Features\References\Actions\Projection\InvalidateReferenceDiscoveryAction;
use App\Features\References\Actions\Projection\SyncReferenceDirectoryEffectsAction;
use App\Features\References\Models\Reference;

final readonly class ReferenceObserver
{
    public function __construct(
        private SyncReferenceDirectoryEffectsAction $effects,
        private InvalidateReferenceDiscoveryAction $discovery,
    ) {}

    public function saved(Reference $record): void
    {
        $this->effects->saved($record);
    }

    public function updated(Reference $record): void
    {
        $snapshot = clone $record;
        $record->getConnection()->afterCommit(fn () => $this->effects->updated($snapshot));
    }

    public function deleting(Reference $record): void
    {
        $this->discovery->handle();
    }

    public function deleted(Reference $record): void
    {
        $snapshot = clone $record;
        $record->getConnection()->afterCommit(fn () => $this->effects->deleted($snapshot));
    }
}
