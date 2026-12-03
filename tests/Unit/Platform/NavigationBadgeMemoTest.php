<?php

declare(strict_types=1);

use App\Platform\Ui\NavigationBadgeMemo;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('memoizes navigation badge counts only within the current container scope', function (): void {
    $memo = app(NavigationBadgeMemo::class);

    expect($memo->remember('one', static fn (): int => 0))->toBe(0)
        ->and($memo->remember('one', static fn (): int => 8))->toBe(0)
        ->and($memo->remember('two', static fn (): int => 5))->toBe(5);

    $memo->forget('one');

    expect($memo->remember('one', static fn (): int => 8))->toBe(8);

    app()->forgetScopedInstances();

    expect(app(NavigationBadgeMemo::class)->remember('one', static fn (): int => 3))->toBe(3);
});
