<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Actions;

use App\Features\DonationChannels\Api\Data\DonationChannelCountryProfile;
use App\Features\DonationChannels\Api\DonationChannelCountryProfiles;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Normalization\DonationPayoutNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncInstitutionDonationChannelsAction
{
    public function __construct(
        private SaveDonationChannelAction $saveDonationChannel,
        private DonationChannelCountryProfiles $countryProfiles,
    ) {}

    public function handle(string $institutionId, mixed $donationChannelsPayload): void
    {
        DB::transaction(fn () => $this->syncLocked($institutionId, $donationChannelsPayload));
    }

    private function syncLocked(string $institutionId, mixed $donationChannelsPayload): void
    {
        $institution = $this->institution($institutionId);
        $profile = $this->countryProfiles->forOwner($institution);

        $existing = DonationChannel::query()
            ->where('donatable_type', 'institution')
            ->where('donatable_id', $institutionId)
            ->get();

        if ($donationChannelsPayload === null) {
            $this->assertExistingChannelsAllowedForProfile(
                $existing,
                $profile,
                __('Remove the donation channels that the institution\'s country does not support before changing the country.'),
            );

            return;
        }

        if (! is_array($donationChannelsPayload)) {
            throw ValidationException::withMessages([
                'data.donation_channels' => __('Every donation channel must be complete before submitting.'),
            ]);
        }

        $submittedRows = collect($donationChannelsPayload)->values();

        $rows = $submittedRows
            ->filter(fn (mixed $value): bool => is_array($value))
            ->values()
            ->map(fn (array $row): ?array => $this->normalizeRow($row))
            ->filter()
            ->values();

        if ($submittedRows->count() !== $rows->count()) {
            throw ValidationException::withMessages([
                'data.donation_channels' => __('Every donation channel must be complete before submitting.'),
            ]);
        }

        $this->assertSubmittedChannelsAllowedForProfile($rows, $existing, $profile);

        DB::transaction(function () use ($rows, $existing, $institutionId): void {
            $matchedIds = [];
            $byFingerprint = $existing->groupBy(fn (Model $channel): string => DonationPayoutNormalizer::identityFingerprint($this->storedRow($channel)) ?? '');

            foreach ($rows as $row) {
                $fingerprint = DonationPayoutNormalizer::identityFingerprint($row);
                $match = $fingerprint !== null ? $byFingerprint->get($fingerprint)?->shift() : null;

                if (! $match instanceof Model) {
                    $created = $this->saveDonationChannel->handle(array_merge($row, [
                        'donatable_type' => 'institution',
                        'donatable_id' => $institutionId,
                    ]));
                    $matchedIds[(string) $created->getKey()] = true;

                    continue;
                }

                if ($row['currency'] === null) {
                    unset($row['currency']);
                }

                $this->saveDonationChannel->handle($row, $match);
                $matchedIds[(string) $match->getKey()] = true;
            }

            foreach ($existing as $channel) {
                if (! isset($matchedIds[(string) $channel->getKey()])) {
                    if (! $channel->delete()) {
                        throw new RuntimeException('Donation channel deletion was vetoed.');
                    }
                }
            }
        });
    }

    /**
     * @param  Collection<int, DonationChannel>  $existing
     */
    private function assertExistingChannelsAllowedForProfile(Collection $existing, DonationChannelCountryProfile $profile, string $message): void
    {
        foreach ($existing as $channel) {
            $method = is_string($channel->getAttribute('method')) ? mb_strtolower($channel->getAttribute('method')) : null;
            $bankCode = $channel->getAttribute('bank_code');

            $bankAllowed = $method !== 'bank_account'
                || (is_string($bankCode) && $profile->banks->retains($bankCode));

            if ($method === null || ! $profile->supports($method) || ! $bankAllowed) {
                throw ValidationException::withMessages([
                    'data.donation_channels' => $message,
                ]);
            }
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @param  Collection<int, DonationChannel>  $existing
     */
    private function assertSubmittedChannelsAllowedForProfile(iterable $rows, Collection $existing, DonationChannelCountryProfile $profile): void
    {
        $retained = [];

        foreach ($existing as $channel) {
            $fingerprint = DonationPayoutNormalizer::identityFingerprint($this->storedRow($channel));

            if ($fingerprint !== null) {
                $retained[$fingerprint] = true;
            }
        }

        foreach ($rows as $row) {
            $method = is_string($row['method'] ?? null) ? mb_strtolower($row['method']) : null;
            $bankCode = is_string($row['bank_code'] ?? null) ? $row['bank_code'] : null;
            $fingerprint = DonationPayoutNormalizer::identityFingerprint($row);
            $retainedReference = is_string($fingerprint) && isset($retained[$fingerprint]);

            $bankAllowed = $method !== 'bank_account'
                || ($bankCode !== null && ($profile->banks->has($bankCode)
                    || ($retainedReference && $profile->banks->retains($bankCode))));

            if ($method === null || ! $profile->supports($method) || ! $bankAllowed) {
                throw ValidationException::withMessages([
                    'data.donation_channels' => __('One or more donation channels are not available for the institution\'s country.'),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalizeRow(array $row): ?array
    {
        $canonical = DonationPayoutNormalizer::canonicalRow($row);

        if (! in_array($canonical['method'], ['bank_account', 'duitnow', 'ewallet'], true) || $canonical['recipient'] === null) {
            return null;
        }

        $accountPresent = match ($canonical['method']) {
            'bank_account' => $canonical['account_number'] !== null || $canonical['iban'] !== null,
            'duitnow' => $canonical['duitnow_value'] !== null,
            default => $canonical['ewallet_provider'] !== null
                && ($canonical['ewallet_handle'] !== null || $canonical['ewallet_qr_payload'] !== null),
        };

        return $accountPresent ? $canonical : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedRow(Model $channel): array
    {
        return [
            'method' => $channel->getAttribute('method'),
            'bank_code' => $channel->getAttribute('bank_code'),
            'bank_name' => $channel->getAttribute('bank_name'),
            'account_number' => $channel->getAttribute('account_number'),
            'iban' => $channel->getAttribute('iban'),
            'swift_bic' => $channel->getAttribute('swift_bic'),
            'routing_code' => $channel->getAttribute('routing_code'),
            'duitnow_type' => $channel->getAttribute('duitnow_type'),
            'duitnow_value' => $channel->getAttribute('duitnow_value'),
            'ewallet_provider' => $channel->getAttribute('ewallet_provider'),
            'ewallet_handle' => $channel->getAttribute('ewallet_handle'),
            'ewallet_qr_payload' => $channel->getAttribute('ewallet_qr_payload'),
        ];
    }

    private function institution(string $institutionId): Model
    {
        $modelClass = MorphModelResolver::resolve('institution');

        $institution = Str::isUuid($institutionId) ? $modelClass::query()->whereKey($institutionId)->lockForUpdate()->first() : null;

        if (! $institution instanceof Model) {
            throw ValidationException::withMessages([
                'donatable_id' => __('The selected donation channel owner is invalid.'),
            ]);
        }

        return $institution;
    }
}
