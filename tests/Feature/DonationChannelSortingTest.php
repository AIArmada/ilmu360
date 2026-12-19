<?php

use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Institutions\Models\Institution;

it('orders donation channels with the default one first', function () {
    $institution = Institution::factory()->create();

    $firstChannel = DonationChannel::factory()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->getKey(),
        'is_default' => false,
    ]);

    $secondChannel = DonationChannel::factory()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->getKey(),
        'is_default' => false,
    ]);

    $secondChannel->update(['is_default' => true]);

    expect($institution->donationChannels->first()->id)->toBe($secondChannel->id)
        ->and($institution->donationChannels->first()->is_default)->toBeTrue();

    $institution->unsetRelation('donationChannels');
    expect($institution->load('donationChannels')->donationChannels->first()->id)->toBe($secondChannel->id)
        ->and($institution->load('donationChannels')->donationChannels->first()->is_default)->toBeTrue();
});
