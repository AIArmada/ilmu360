<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Contracts\RewardPayoutMethodCatalog;
use AIArmada\Rewards\Drivers\ManualRewardPayoutExecutor;

it('serves the configured manual bank transfer rail', function (): void {
    $catalog = app(RewardPayoutMethodCatalog::class);

    expect(config('rewards.payouts.methods'))->toBe(['bank_transfer'])
        ->and($catalog->registered())->toBe(['bank_transfer'])
        ->and($catalog->isSupported('bank_transfer'))->toBeTrue()
        ->and($catalog->isSupported('manual'))->toBeFalse()
        ->and(app(RewardPayoutExecutor::class))->toBeInstanceOf(ManualRewardPayoutExecutor::class)
        ->and(config('affiliates.payouts.reward_award_settlement.enabled'))->toBeFalse();
});
