<?php

declare(strict_types=1);

use App\Models\PassportUser;
use App\Models\User;
use App\Platform\Mcp\McpAuthenticatedUserResolver;

it('reuses resolved passport identities only within the current container scope', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $firstActor = PassportUser::query()->findOrFail($first->getKey());
    $secondActor = PassportUser::query()->findOrFail($second->getKey());
    $resolver = app(McpAuthenticatedUserResolver::class);
    $resolved = $resolver->resolve($firstActor);

    expect($resolved)->toBeInstanceOf(User::class)
        ->and(app(McpAuthenticatedUserResolver::class)->resolve($firstActor))->toBe($resolved)
        ->and($resolver->resolve($secondActor)?->getKey())->toBe($second->getKey())
        ->and($resolver->resolve($second))->toBe($second)
        ->and($resolver->resolve(null))->toBeNull();

    app()->forgetScopedInstances();

    expect(app(McpAuthenticatedUserResolver::class)->resolve($firstActor))->not->toBe($resolved);
});
