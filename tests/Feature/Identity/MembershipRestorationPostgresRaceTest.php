<?php

declare(strict_types=1);

use AIArmada\Membership\Actions\TransferOwnershipAction;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Contributors\MembershipAccountLifecycleContributor;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Database\TestBaselineSeeder;
use Tests\Support\RealDriverFixture;

function withMembershipRestoreRaceDatabase(Closure $test): void
{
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

        $test($firstName, $secondName);
    } finally {
        DB::purge($secondName);
        RealDriverFixture::restoreDatabase($previous, $firstName);
        Schema::clearResolvedInstance('db.schema');
        RealDriverFixture::dropDatabase($database);
    }
}

it('serializes complete account restoration against canonical subject deletion in both orders', function (string $subjectClass, string $table, string $subjectKey, bool $restoreFirst): void {
    withMembershipRestoreRaceDatabase(function (string $firstName, string $secondName) use ($subjectClass, $table, $subjectKey, $restoreFirst): void {
        $user = User::factory()->create();
        $subject = $subjectClass::factory()->create();
        addTestMember($subject, $user, 'viewer');

        $userId = (string) $user->getKey();
        $subjectId = (string) $subject->getKey();
        $user->delete();

        $restore = fn () => User::restoreDeletedUser($userId);
        $delete = fn () => $subjectClass::query()->findOrFail($subjectId)->delete();

        DB::connection($firstName)->transaction(function () use ($restoreFirst, $restore, $delete, $firstName, $secondName): void {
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

        expect($subjectClass::query()->whereKey($subjectId)->exists())->toBeFalse()
            ->and(DB::table($table)->where($subjectKey, $subjectId)->exists())->toBeFalse()
            ->and(User::query()->whereKey($userId)->exists())->toBe($restoreFirst);
    });
})->with([
    'institution' => [Institution::class, 'institution_members', 'institution_id'],
    'person' => [Person::class, 'person_members', 'person_id'],
    'reference' => [Reference::class, 'reference_members', 'reference_id'],
    'event' => [Event::class, 'event_members', 'event_id'],
])->with([true, false]);

it('serializes ownership transfer against a captured membership and scoped authorization restoration', function (bool $restoreFirst): void {
    withMembershipRestoreRaceDatabase(function (string $firstName, string $secondName) use ($restoreFirst): void {
        $user = User::factory()->create();
        $owner = User::factory()->create();
        $subject = Institution::factory()->create();
        addTestMember($subject, $owner, 'owner');
        addTestMember($subject, $user, 'viewer');

        $userId = (string) $user->getKey();
        $ownerId = (string) $owner->getKey();
        $subjectId = (string) $subject->getKey();
        $snapshot = app(MembershipAccountLifecycleContributor::class)->snapshot($userId);

        $restore = fn () => app(MembershipAccountLifecycleContributor::class)->restore($userId, $snapshot);
        $transfer = fn () => TransferOwnershipAction::run(
            Institution::query()->findOrFail($subjectId),
            User::query()->findOrFail($ownerId),
            User::query()->findOrFail($userId),
        );

        DB::connection($firstName)->transaction(function () use ($restoreFirst, $restore, $transfer, $firstName, $secondName): void {
            ($restoreFirst ? $restore : $transfer)();
            DB::setDefaultConnection($secondName);

            try {
                expect($restoreFirst ? $transfer : $restore)->toThrow(QueryException::class, '55P03');
            } finally {
                DB::setDefaultConnection($firstName);
            }
        });

        DB::setDefaultConnection($secondName);

        if ($restoreFirst) {
            $transfer();
        } else {
            expect($restore)->toThrow(RuntimeException::class, 'Membership role changed after the account was deleted.');
        }

        expect(DB::table('institution_members')->where('institution_id', $subjectId)->where('role', 'owner')->sole()->user_id)->toBe($userId)
            ->and(DB::table('institution_members')->where('institution_id', $subjectId)->where('user_id', $ownerId)->value('role'))->toBe('admin');
    });
})->with([true, false]);
