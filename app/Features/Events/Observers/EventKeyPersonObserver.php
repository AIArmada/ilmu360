<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use App\Features\Events\Actions\Projection\InvalidateEventKeyPersonCardsAction;

final readonly class EventKeyPersonObserver
{
    public function __construct(
        private InvalidateEventKeyPersonCardsAction $effects,
    ) {}

    public function created(): void
    {
        $this->handle();
    }

    public function updated(): void
    {
        $this->handle();
    }

    public function deleted(): void
    {
        $this->handle();
    }

    private function handle(): void
    {
        $this->effects->handle();
    }
}
