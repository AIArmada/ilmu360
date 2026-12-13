<?php

use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Institutions\Models\Institution;
use Database\Seeders\DonationChannelSeeder;

it('seeds verified donation channels through the native lifecycle', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $this->seed(DonationChannelSeeder::class);

    $channel = DonationChannel::query()
        ->where('donatable_id', $institution->getKey())
        ->where('is_default', true)
        ->sole();

    expect($channel->status)->toBe(DonationChannelStatus::Verified)
        ->and($channel->verified_at)->not->toBeNull();
});
