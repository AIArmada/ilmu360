<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Database\TestBaselineSeeder;
use Tests\Support\RealDriverFixture;

it('serializes complete account restoration against canonical subject deletion in both orders', function (bool $restoreFirst): void {
    $database = RealDriverFixture::createWorkerDatabase('membership_restore');
    $firstName = 'membership_restore_first';
    $secondName = 'membership_restore_second';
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
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->and(Artisan::call('migrate', ['--database' => $firstName, '--force' => true]))->toBe(0);

        app(TestBaselineSeeder::class)->run();

        $user = User::factory()->create();
        $subject = Institution::factory()->create();
        addTestMember($subject, $user, 'viewer');

        $userId = (string) $user->getKey();
        $subjectId = (string) $subject->getKey();
        $user->delete();

        $restore = fn () => User::restoreDeletedUser($userId);
        $delete = fn () => Institution::query()->findOrFail($subjectId)->delete();

        $first->transaction(function () use ($restoreFirst, $restore, $delete, $firstName, $secondName): void {
            ($restoreFirst ? $restore : $delete)();
            DB::setDefaultConnection($secondName);

            try {
                expect($restoreFirst ? $delete : $restore)->toThrow(QueryException::class, '55P03');
            } finally {
                DB::setDefaultConnection($firstName);
            }
        });

        DB::setDefaultConnection($secondName);

        if ($restoreFirst) {
            expect($delete())->toBeTrue();
        } else {
            expect($restore)->toThrow(RuntimeException::class, 'Membership restoration subject no longer exists.');
        }

        expect(Institution::query()->whereKey($subjectId)->exists())->toBeFalse()
            ->and(DB::table('institution_members')->where('institution_id', $subjectId)->exists())->toBeFalse()
            ->and(User::query()->whereKey($userId)->exists())->toBe($restoreFirst);
    } finally {
        DB::purge($secondName);
        RealDriverFixture::restoreDatabase($previous, $firstName);
        Schema::clearResolvedInstance('db.schema');
        RealDriverFixture::dropDatabase($database);
    }
})->with([true, false]);
