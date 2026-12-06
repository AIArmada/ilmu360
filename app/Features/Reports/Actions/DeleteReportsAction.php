<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use AIArmada\CommerceSupport\Features\Reporting\Actions\DeleteReports;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteReportsAction
{
    use AsAction;

    public function __construct(private DeleteReports $deleteReports) {}

    /** @param array<int, int|string> $reportIds */
    public function handle(array $reportIds, AccountActor $actor): void
    {
        if (! $actor instanceof User) {
            throw new AuthorizationException;
        }

        $this->deleteReports->execute(array_values(array_filter($reportIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))), $actor);
    }
}
