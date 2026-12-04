<?php

declare(strict_types=1);

use App\Features\ShareTracking\Actions\GuestClaims\ClaimGuestProfileAction;
use App\Features\ShareTracking\Api\GuestClaims;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\ShareGuestClaimResult;
use App\Features\ShareTracking\Contracts\ClaimRecipients;
use App\Features\ShareTracking\Queries\ClaimRecipientLookup;
use App\Features\ShareTracking\Queries\GuestClaimLookup;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

it('binds the feature claim api and the shared recipient seam', function (): void {
    expect(app(GuestShareClaims::class))->toBeInstanceOf(ClaimGuestProfileAction::class)
        ->and(app(ClaimRecipients::class))->toBeInstanceOf(ClaimRecipientLookup::class)
        ->and(app(GuestClaims::class))->toBeInstanceOf(GuestClaimLookup::class);
});

it('passes only scalars through the feature claim api', function (): void {
    $claimant = User::factory()->create();

    $fake = new class implements GuestShareClaims
    {
        /**
         * @var list<array{claimantId: string, claimantMorphType: string, presentedCapability: string, confirmedConsent: bool}>
         */
        public array $calls = [];

        public function claim(
            string $claimantId,
            string $claimantMorphType,
            string $presentedCapability,
            bool $confirmedConsent,
        ): ShareGuestClaimResult {
            $this->calls[] = [
                'claimantId' => $claimantId,
                'claimantMorphType' => $claimantMorphType,
                'presentedCapability' => $presentedCapability,
                'confirmedConsent' => $confirmedConsent,
            ];

            return ShareGuestClaimResult::RecipientIneligible;
        }
    };

    app()->instance(GuestShareClaims::class, $fake);

    $result = app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), 'presented-capability', true);

    expect($result)->toBe(ShareGuestClaimResult::RecipientIneligible)
        ->and($fake->calls)->toBe([[
            'claimantId' => (string) $claimant->getKey(),
            'claimantMorphType' => $claimant->getMorphClass(),
            'presentedCapability' => 'presented-capability',
            'confirmedConsent' => true,
        ]]);
});

it('preserves the explicit consent refusal inside the feature api', function (): void {
    $claimant = User::factory()->create();

    expect(static function () use ($claimant): void {
        app(GuestShareClaims::class)->claim(
            (string) $claimant->getKey(),
            $claimant->getMorphClass(),
            str_repeat('a', 64),
            false,
        );
    })->toThrow(
        InvalidArgumentException::class,
        'Linking past anonymous shares needs your explicit confirmation.',
    );
});

it('neutralizes invalid and other-claimant decisions behind one public code', function (): void {
    expect(ShareGuestClaimResult::ClaimedByOther->publicCode())->toBe('unverified')
        ->and(ShareGuestClaimResult::ExpiredOrInvalid->publicCode())->toBe('unverified')
        ->and(ShareGuestClaimResult::Claimed->publicCode())->toBe('claimed')
        ->and(ShareGuestClaimResult::AlreadyClaimedByYou->publicCode())->toBe('already_claimed_by_you')
        ->and(ShareGuestClaimResult::RecipientIneligible->publicCode())->toBe('recipient_ineligible');
});

it('keeps the guest claim result in the ShareTracking api layer', function (): void {
    $reflection = new ReflectionClass(ShareGuestClaimResult::class);

    expect($reflection->getNamespaceName())->toBe('App\Features\ShareTracking\Api')
        ->and($reflection->getFileName())->toBe(realpath(base_path('app/Features/ShareTracking/Api/ShareGuestClaimResult.php')))
        ->and(class_exists('App\Enums\ShareGuestClaimResult', false))->toBeFalse();
});

it('claims and replays a guest history through the feature api', function (): void {
    $claimant = User::factory()->create();
    $payload = app(AffiliatesShareTrackingService::class)->sharePayload(
        null,
        route('events.index'),
        'Share this page',
        'Shared Page',
        'web',
        ShareRequestContext::fromRequest(Request::create(route('events.index'))),
    );

    $claim = app(GuestShareClaims::class);
    $arguments = [
        (string) $claimant->getKey(),
        $claimant->getMorphClass(),
        (string) $payload['guest_claim_capability'],
        true,
    ];

    expect($claim->claim(
        (string) $claimant->getKey(),
        'institution',
        (string) $payload['guest_claim_capability'],
        true,
    ))->toBe(ShareGuestClaimResult::ExpiredOrInvalid)
        ->and($claim->claim(
            'not-a-uuid',
            $claimant->getMorphClass(),
            (string) $payload['guest_claim_capability'],
            true,
        ))->toBe(ShareGuestClaimResult::ExpiredOrInvalid)
        ->and($claim->claim(...$arguments))->toBe(ShareGuestClaimResult::Claimed)
        ->and($claim->claim(...$arguments))->toBe(ShareGuestClaimResult::AlreadyClaimedByYou);
});

it('rejects malformed claim and account identifiers before issuing SQL', function (): void {
    $claims = app(GuestClaims::class);
    $recipients = app(ClaimRecipients::class);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        expect($claims->activeClaimantId('invalid', true))->toBeNull()
            ->and($claims->lockClaim('invalid'))->toBeNull()
            ->and($claims->lockClaimant('invalid'))->toBeFalse()
            ->and($claims->lockMarkedGuestAffiliate('invalid'))->toBeFalse()
            ->and($claims->claimForAffiliate('invalid', true))->toBeNull()
            ->and(fn () => $recipients->ensureForClaimant('invalid'))->toThrow(InvalidArgumentException::class)
            ->and(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }
});
