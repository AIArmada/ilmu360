<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use App\Features\Events\Api\TicketAffiliateCommissions;
use App\Features\Registration\Models\Registration;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Database\TestBaselineSeeder;
use Tests\Support\RealDriverFixture;
use Tests\Support\TicketAffiliateCommissionFixture;

it('serializes actual ticket commission allocation and registration refund in both orderings', function (bool $allocateFirst): void {
    $firstName = 'ticket_commission_first';
    $secondName = 'ticket_commission_second';
    $database = RealDriverFixture::createWorkerDatabaseFromTemplate(
        'ticket_commission',
        'full_baseline',
        $firstName,
        static function () use ($firstName): void {
            Schema::clearResolvedInstance('db.schema');

            expect(Artisan::call('migrate', ['--database' => $firstName, '--force' => true]))->toBe(0);

            app(TestBaselineSeeder::class)->run();
        },
    );
    $previous = RealDriverFixture::useWorkerDatabase($database, $firstName);

    try {
        config(['database.connections.'.$secondName => RealDriverFixture::connectionConfig($database)]);
        $first = DB::connection($firstName);
        $second = DB::connection($secondName);
        $first->setTransactionManager(new DatabaseTransactionsManager);
        $second->setTransactionManager(new DatabaseTransactionsManager);
        $second->statement("SET lock_timeout = '1s'");
        Schema::clearResolvedInstance('db.schema');

        expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $fixture = TicketAffiliateCommissionFixture::create();
        $sessionId = (string) $fixture['session']->getKey();
        $affiliateId = (string) $fixture['affiliate']->getKey();
        $refundedId = (string) $fixture['registrations'][0]->getKey();
        $survivorId = (string) $fixture['registrations'][1]->getKey();
        $registrationIds = [$refundedId, $survivorId];

        $allocate = fn (): array => app(TicketAffiliateCommissions::class)->recordForCheckout($sessionId, $registrationIds);
        $refund = fn () => app(RegistrationServiceInterface::class)->refund($refundedId, 'Concurrent ticket refund');

        $first->transaction(function () use ($allocateFirst, $allocate, $refund, $firstName, $secondName): void {
            if ($allocateFirst) {
                expect($allocate())->toHaveCount(2);
            } else {
                $refund();
            }

            DB::setDefaultConnection($secondName);

            try {
                expect($allocateFirst ? $refund : $allocate)->toThrow(QueryException::class, '55P03');
            } finally {
                DB::setDefaultConnection($firstName);
            }
        });

        DB::setDefaultConnection($secondName);

        if ($allocateFirst) {
            $refund();
        } else {
            expect($allocate())->toBe([$survivorId]);
        }

        $refund();
        expect($allocate())->toBe([$survivorId]);

        $purchases = AffiliateConversion::query()
            ->where('affiliate_id', $affiliateId)
            ->where('conversion_type', 'purchase')
            ->get()
            ->keyBy('subject_id');
        $survivor = $purchases->get($survivorId);
        $reversals = AffiliateConversion::query()
            ->where('affiliate_id', $affiliateId)
            ->where('conversion_type', 'reversal')
            ->get();

        expect(Registration::query()->findOrFail($refundedId)->status->getValue())->toBe('refunded')
            ->and(Registration::query()->findOrFail($survivorId)->status->getValue())->toBe('confirmed')
            ->and($purchases)->toHaveCount($allocateFirst ? 2 : 1)
            ->and($survivor)->not->toBeNull()
            ->and($survivor->status)->toBeInstanceOf(PendingConversion::class)
            ->and($survivor->subtotal_minor)->toBeIn([4500, 4501])
            ->and($survivor->commission_minor)->toBe(450)
            ->and($reversals)->toHaveCount($allocateFirst ? 1 : 0);

        if ($allocateFirst) {
            $refunded = $purchases->get($refundedId);
            $reversal = $reversals->sole();

            expect($refunded)->not->toBeNull()
                ->and($refunded->status)->toBeInstanceOf(ReversedConversion::class)
                ->and($reversal->parent_conversion_id)->toBe($refunded->getKey())
                ->and($reversal->commission_minor)->toBe(-450);
        }

        $balance = AffiliateBalance::query()->where('affiliate_id', $affiliateId)->where('currency', 'MYR')->sole();

        expect($balance->holding_minor)->toBe(450)
            ->and($balance->available_minor)->toBe(0);
    } finally {
        DB::purge($secondName);
        RealDriverFixture::restoreDatabase($previous, $firstName);
        Schema::clearResolvedInstance('db.schema');
        RealDriverFixture::dropDatabase($database);
    }
})->with([true, false]);
