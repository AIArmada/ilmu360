<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Actions;

use App\Features\DonationChannels\Api\Enums\DonationBankStatus;
use App\Features\DonationChannels\Models\DonationBank;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Retire or reactivate a bank catalog entry and record its lifecycle timestamp.
 *
 * Retiring only removes the entry from new selection; stored donation channel
 * references keep resolving, so an existing verified payout is never silently
 * rewritten. Reactivating makes the entry selectable again.
 */
final readonly class TransitionDonationBankStatusAction
{
    public function handle(DonationBank $bank, DonationBankStatus $status): DonationBank
    {
        Gate::authorize('update', $bank);

        return DB::transaction(function () use ($bank, $status): DonationBank {
            $bank = DonationBank::query()->whereKey($bank->getKey())->lockForUpdate()->firstOrFail();

            return $this->transitionLocked($bank, $status);
        });
    }

    private function transitionLocked(DonationBank $bank, DonationBankStatus $status): DonationBank
    {
        if ($bank->status === $status) {
            return $bank;
        }

        $now = CarbonImmutable::now();

        $bank->setAttribute('status', $status);
        $bank->setAttribute('last_state_change_at', $now);

        if ($status === DonationBankStatus::Retired) {
            $bank->setAttribute('retired_at', $now);
        } else {
            $bank->setAttribute('reactivated_at', $now);
        }

        if (! $bank->save()) {
            throw new RuntimeException('Donation bank status update was vetoed.');
        }

        return $bank->refresh();
    }
}
