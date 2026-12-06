<?php

declare(strict_types=1);

namespace App\Features\Organizations\Contributors;

use AIArmada\Organizations\Actions\AssertOrganizationAccountCanBeDeletedAction;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\AccountLifecycleContributor;

final readonly class OrganizationAccountLifecycleContributor implements AccountLifecycleContributor
{
    public function __construct(private AssertOrganizationAccountCanBeDeletedAction $guard) {}

    public function key(): string
    {
        return 'organizations';
    }

    public function priority(): int
    {
        return 310;
    }

    public function snapshot(string $accountId): array
    {
        return [];
    }

    public function detach(string $accountId): void
    {
        $accountClass = MorphModelResolver::resolve('user');
        $this->guard->handle($accountClass::query()->whereKey($accountId)->firstOrFail());
    }

    public function restore(string $accountId, array $snapshot): void {}

    public function afterRestore(string $accountId): void {}
}
