<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\CommerceSupport\Features\ReferenceData\Models\Timezone;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Facades\DB;

final class TestBaselineProbe
{
    public static function verifyAndMutate(string $marker, int $transactionLevel): void
    {
        $connection = DB::connection();
        $database = $connection->getDatabaseName();

        expect($connection->getDriverName())->toBe('pgsql')
            ->and($connection->transactionLevel())->toBe($transactionLevel)
            ->and($connection->scalar('select current_database()'))->toBe($database)
            ->and($database)->toMatch('/^ilmu360_test(?:_test_[0-9]+)?$/');

        $expectedWorkerDatabase = $_SERVER['ILMU360_CI_WORKER_DATABASE'] ?? null;

        if ($expectedWorkerDatabase !== null) {
            expect($database)->toBe($expectedWorkerDatabase);
        }

        $country = AddressCountry::query()->where('iso2', 'MY')->sole();
        $timezone = Timezone::query()->where('name', 'Asia/Kuala_Lumpur')->sole();

        expect(DB::table(AddressingTableResolver::resolve('country_timezone_links'))
            ->where('country_id', $country->getKey())
            ->where('timezone_id', $timezone->getKey())->exists())->toBeTrue()
            ->and(Title::query()->where('country_id', $country->getKey())->exists())->toBeTrue()
            ->and(DB::table('donation_banks')->where('country_id', $country->getKey())->where('code', 'MB2U0227')->exists())->toBeTrue()
            ->and(DB::table('languages')->whereIn('code', ['ar', 'zh', 'en', 'id', 'jv', 'ms', 'ta'])->count())->toBe(7)
            ->and(TrackedProperty::query()->where('slug', 'ilmu360')->exists())->toBeTrue();

        $probe = DB::build([...$connection->getConfig(), 'name' => 'baseline_probe']);

        try {
            expect($probe->scalar('select current_database()'))->toBe($database)
                ->and($probe->table('languages')->where('code', 'en')->value('name'))->toBe('English')
                ->and($connection->table('languages')->where('code', 'en')->value('name'))->toBe('English')
                ->and($connection->table('languages')->where('code', 'en')->update(['name' => $marker]))->toBe(1)
                ->and($connection->table('languages')->where('code', 'en')->value('name'))->toBe($marker)
                ->and($probe->table('languages')->where('code', 'en')->value('name'))->toBe($transactionLevel === 0 ? $marker : 'English');
        } finally {
            DB::purge('baseline_probe');
        }
    }
}
