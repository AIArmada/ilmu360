<?php

use App\Features\DonationChannels\Actions\SaveDonationChannelAction;
use App\Features\DonationChannels\Api\DonationChannelWorkflow;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

it('creates a bank account donation channel', function () {
    $institution = Institution::factory()->create();

    $channel = app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Masjid Al-Hidayah',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '123456789',
    ]);

    expect($channel)->toBeInstanceOf(DonationChannel::class)
        ->and($channel->donatable_type)->toBe($institution->getMorphClass())
        ->and($channel->donatable_id)->toBe((string) $institution->getKey())
        ->and($channel->method)->toBe('bank_account')
        ->and($channel->bank_code)->toBe('MB2U0227')
        ->and($channel->bank_name)->toBe('Malayan Banking Berhad')
        ->and($channel->account_number)->toBe('123456789')
        ->and($channel->duitnow_type)->toBeNull()
        ->and($channel->ewallet_provider)->toBeNull()
        ->and($channel->status)->toBe(DonationChannelStatus::Pending);

    $storedAccountNumber = DB::table('donation_channels')
        ->where('id', $channel->getKey())
        ->value('account_number');
    $reloaded = DonationChannel::query()->findOrFail($channel->getKey());

    expect($storedAccountNumber)->not->toBe('123456789')
        ->and($reloaded->account_number)->toBe('123456789')
        ->and($reloaded->toArray())->not->toHaveKey('account_number')
        ->and($reloaded->toArray())->not->toHaveKey('duitnow_value');
});

it('creates a duitnow donation channel', function () {
    $institution = Institution::factory()->create();

    $channel = app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Masjid Al-Hidayah',
        'method' => 'duitnow',
        'duitnow_type' => 'mobile',
        'duitnow_value' => '+60123456789',
        'status' => 'pending',
    ]);

    expect($channel->method)->toBe('duitnow')
        ->and($channel->duitnow_type)->toBe('mobile')
        ->and($channel->duitnow_value)->toBe('+60123456789')
        ->and($channel->bank_code)->toBeNull()
        ->and($channel->account_number)->toBeNull();
});

it('creates an ewallet donation channel', function () {
    $institution = Institution::factory()->create();

    $channel = app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Masjid Al-Hidayah',
        'method' => 'ewallet',
        'ewallet_provider' => 'tng',
        'ewallet_handle' => '+60123456789',
        'status' => 'pending',
    ]);

    expect($channel->method)->toBe('ewallet')
        ->and($channel->ewallet_provider)->toBe('tng')
        ->and($channel->ewallet_handle)->toBe('+60123456789')
        ->and($channel->bank_code)->toBeNull()
        ->and($channel->duitnow_type)->toBeNull();
});

it('rejects donation options outside the canonical catalog before saving', function (string $method, array $details, string $field) {
    $institution = Institution::factory()->create();

    expect(fn () => app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Masjid Al-Hidayah',
        'method' => $method,
        ...$details,
    ]))->toThrow(ValidationException::class, __('validation.in', ['attribute' => $field]))
        ->and($institution->donationChannels()->exists())->toBeFalse();
})->with([
    'personal identity number' => ['duitnow', ['duitnow_type' => 'nric', 'duitnow_value' => '123456789'], 'duitnow type'],
    'unknown wallet provider' => ['ewallet', ['ewallet_provider' => 'unsupported', 'ewallet_handle' => '0123456789'], 'ewallet provider'],
]);

it('updates an existing donation channel and requires reverification when its bank destination changes', function () {
    $institution = Institution::factory()->create();

    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'status' => DonationChannelStatus::Verified,
    ]);

    $updated = app(SaveDonationChannelAction::class)->handle([
        'recipient' => 'Updated Recipient',
        'method' => 'bank_account',
        'bank_code' => 'BCBB0235',
        'bank_name' => 'CIMB Bank Berhad',
        'account_number' => $channel->account_number,
        'status' => 'verified',
    ], $channel);

    expect($updated->fresh()->recipient)->toBe('Updated Recipient')
        ->and($updated->fresh()->bank_code)->toBe('BCBB0235')
        ->and($updated->fresh()->bank_name)->toBe('CIMB Bank Berhad')
        ->and($updated->fresh()->status)->toBe(DonationChannelStatus::Pending);
});

it('assigns a channel to a person owner', function () {
    $person = Person::factory()->create();

    $channel = app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'person',
        'donatable_id' => (string) $person->getKey(),
        'recipient' => 'Ustaz Ahmad',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '987654321',
        'status' => 'pending',
    ]);

    expect($channel->donatable_type)->toBe($person->getMorphClass())
        ->and($channel->donatable_id)->toBe((string) $person->getKey());
});

it('rejects an invalid donation method', function () {
    $institution = Institution::factory()->create();

    app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Test',
        'method' => 'crypto',
        'status' => 'pending',
    ]);
})->throws(ValidationException::class);

it('rejects an invalid owner type', function () {
    app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'unknown_type',
        'donatable_id' => 'some-id',
        'recipient' => 'Test',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '123456789',
        'status' => 'pending',
    ]);
})->throws(ValidationException::class);

it('rejects empty recipient', function () {
    $institution = Institution::factory()->create();

    app(SaveDonationChannelAction::class)->handle([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => '',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '123456789',
        'status' => 'pending',
    ]);
})->throws(ValidationException::class);

it('does not create a donation channel when the requested update target is missing', function (): void {
    $institution = Institution::factory()->create();

    expect(fn () => app(DonationChannelWorkflow::class)->save([
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Unexpected recipient',
        'method' => 'duitnow',
        'duitnow_type' => 'mobile',
        'duitnow_value' => '+60123456789',
    ], (string) Str::uuid()))->toThrow(ModelNotFoundException::class)
        ->and($institution->donationChannels()->exists())->toBeFalse();
});

it('rejects malformed donation channel synchronization without deleting existing channels', function (): void {
    $institution = Institution::factory()->create();
    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
    ]);

    $workflow = app(DonationChannelWorkflow::class);

    foreach (['invalid', false, 123] as $payload) {
        expect(fn () => $workflow->syncInstitution((string) $institution->getKey(), $payload))
            ->toThrow(ValidationException::class);

        $this->assertModelExists($channel);
    }
});

it('invalidates payout verification when the donation channel owner changes', function (): void {
    $institution = Institution::factory()->create();
    $replacement = Institution::factory()->create();
    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->getKey(),
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'status' => DonationChannelStatus::Verified,
    ]);

    $updated = app(SaveDonationChannelAction::class)->handle([
        'donatable_id' => (string) $replacement->getKey(),
        'status' => 'verified',
    ], $channel);

    expect($updated->donatable_id)->toBe((string) $replacement->getKey())
        ->and($updated->status)->toBe(DonationChannelStatus::Pending)
        ->and($updated->verified_at)->toBeNull()
        ->and($updated->getAttribute('verified_by'))->toBeNull();
});

it('does not restore stale payout details when editing a donation channel', function (): void {
    $institution = Institution::factory()->create();
    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '123456789',
    ]);
    $stale = DonationChannel::query()->findOrFail($channel->getKey());
    app(SaveDonationChannelAction::class)->handle(['account_number' => '987654321'], $channel);

    $saved = app(SaveDonationChannelAction::class)->handle(['label' => 'Updated label'], $stale);

    expect($saved->account_number)->toBe('987654321')
        ->and($saved->label)->toBe('Updated label')
        ->and(fn () => app(SaveDonationChannelAction::class)->handle(['is_default' => 'false'], $saved))
        ->toThrow(ValidationException::class);
});

it('preserves the current verifier when a stale channel snapshot is used for a repeated transition', function (): void {
    $channel = DonationChannel::factory()->create();
    $first = App\Models\User::factory()->create();
    $second = App\Models\User::factory()->create();

    $action = app(App\Features\DonationChannels\Actions\TransitionDonationChannelStatusAction::class);
    $action->handle($channel, DonationChannelStatus::Verified, (string) $first->getKey());
    $verifiedAt = $channel->fresh()->verified_at;
    $action->handle($channel, DonationChannelStatus::Verified, (string) $second->getKey());

    expect($channel->refresh()->verified_by)->toBe($first->getKey())
        ->and($channel->verified_at->equalTo($verifiedAt))->toBeTrue();
});

it('deletes distinct donation channels in bounded batches and ignores malformed identifiers', function (): void {
    $channels = DonationChannel::factory()->count(3)->create();
    $ids = $channels->modelKeys();
    $missing = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));

    expect(app(DonationChannelWorkflow::class)->delete([...$missing, $ids[0], 'invalid', $ids[0], $ids[1]]))->toBe(2)
        ->and(DonationChannel::query()->whereKey($ids[2])->exists())->toBeTrue();
});

it('rejects malformed donation channel directory and report lookups', function (): void {
    $directory = app(App\Features\DonationChannels\Api\DonationChannelDirectory::class);
    $lookup = app(App\Features\DonationChannels\Api\DonationChannelLookup::class);
    $channel = DonationChannel::factory()->create();

    expect($directory->forOwner('institution', 'invalid'))->toBeEmpty()
        ->and($directory->findForOwner('institution', (string) Str::uuid(), 'invalid'))->toBeNull()
        ->and($lookup->findReportSubject('invalid'))->toBeNull()
        ->and(array_keys($lookup->findReportSubjects(['invalid', (string) $channel->getKey()])))->toBe([(string) $channel->getKey()]);
});

it('rejects vetoed donation channel saves and status changes', function (string $operation): void {
    $institution = Institution::factory()->create();
    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'status' => DonationChannelStatus::Pending,
        'bank_code' => 'MB2U0227',
    ]);
    $original = $channel->fresh()->getAttributes();

    DonationChannel::saving(static fn (): bool => false);

    expect(fn () => $operation === 'status'
        ? app(App\Features\DonationChannels\Actions\TransitionDonationChannelStatusAction::class)->handle($channel, DonationChannelStatus::Verified)
        : app(SaveDonationChannelAction::class)->handle(['recipient' => 'Vetoed recipient'], $channel))
        ->toThrow(RuntimeException::class, 'vetoed')
        ->and($channel->fresh()->getAttributes())->toBe($original);
})->with(['save', 'status']);

it('binds owner-scoped donation channel mutations to the current locked owner', function (): void {
    $original = Institution::factory()->create();
    $replacement = Institution::factory()->create();
    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $original->getMorphClass(),
        'donatable_id' => $original->getKey(),
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
    ]);
    $id = (string) $channel->getKey();
    $originalId = (string) $original->getKey();
    $replacementId = (string) $replacement->getKey();
    $workflow = app(DonationChannelWorkflow::class);

    app(SaveDonationChannelAction::class)->handle(['donatable_id' => $replacementId], $channel);
    $attributes = $channel->fresh()->getAttributes();

    expect(fn () => $workflow->saveForOwner('institution', $originalId, ['recipient' => 'Former owner'], $id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $workflow->deleteForOwner('institution', $originalId, $id))->toThrow(ModelNotFoundException::class)
        ->and($channel->fresh()->getAttributes())->toBe($attributes);

    $workflow->saveForOwner('institution', $replacementId, ['label' => 'Current owner', 'donatable_id' => $originalId], $id);

    expect($channel->fresh()->donatable_id)->toBe($replacementId)
        ->and($channel->fresh()->label)->toBe('Current owner');

    $workflow->deleteForOwner('institution', $replacementId, $id);
    $this->assertModelMissing($channel);
});

it('locks the owner before promoting a donation channel', function () {
    $institution = Institution::factory()->create();
    $action = app(SaveDonationChannelAction::class);
    $data = [
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Masjid Al-Hidayah',
        'method' => 'duitnow',
        'duitnow_type' => 'mobile',
        'duitnow_value' => '+60123456789',
    ];

    $first = $action->handle([...$data, 'is_default' => true]);
    $second = $action->handle([...$data, 'is_default' => false]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $action->handle(['is_default' => true], $second);
        $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains(strtolower($query), 'for update')));
    } finally {
        DB::disableQueryLog();
    }

    expect($locks[0])->toContain('institutions')
        ->and($locks[1])->toContain('donation_channels')
        ->and($first->fresh()->is_default)->toBeFalse()
        ->and($second->fresh()->is_default)->toBeTrue();
});
