<?php

declare(strict_types=1);

use App\Features\DonationChannels\Actions\SaveDonationChannelAction;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Institutions\Models\Institution;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Database\TestBaselineSeeder;
use Tests\Support\RealDriverFixture;

it('serializes competing default donation channel promotions through the owner', function (): void {
    $firstName = 'donation_default_first';
    $secondName = 'donation_default_second';
    $database = RealDriverFixture::createWorkerDatabaseFromTemplate(
        'donation_default',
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

        $institution = Institution::factory()->create();
        $ownerId = (string) $institution->getKey();
        $action = app(SaveDonationChannelAction::class);
        $data = [
            'donatable_type' => 'institution',
            'donatable_id' => $ownerId,
            'recipient' => 'Masjid',
            'method' => 'duitnow',
            'duitnow_type' => 'mobile',
            'duitnow_value' => '+60123456789',
        ];
        $a = $action->handle([...$data, 'is_default' => false]);
        $b = $action->handle([...$data, 'is_default' => false]);
        $promote = fn (string $id) => $action->handle(['is_default' => true], DonationChannel::query()->findOrFail($id));

        $first->transaction(function () use ($firstName, $secondName, $promote, $a, $b): void {
            $promote((string) $a->getKey());
            DB::setDefaultConnection($secondName);

            try {
                expect(fn () => $promote((string) $b->getKey()))->toThrow(QueryException::class, '55P03');
            } finally {
                DB::setDefaultConnection($firstName);
            }
        });

        DB::setDefaultConnection($secondName);
        $promote((string) $b->getKey());

        expect(DonationChannel::query()->where('donatable_type', 'institution')->where('donatable_id', $ownerId)->where('is_default', true)->sole()->getKey())->toBe($b->getKey());
    } finally {
        DB::purge($secondName);
        RealDriverFixture::restoreDatabase($previous, $firstName);
        Schema::clearResolvedInstance('db.schema');
        RealDriverFixture::dropDatabase($database);
    }
});
