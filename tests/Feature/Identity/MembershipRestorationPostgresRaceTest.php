<?php

declare(strict_types=1);

use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\TransferOwnershipAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Models\Event;
use App\Features\Identity\Api\AccountAccess;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Actions\MembershipAccountStateAction;
use App\Features\Membership\Contributors\MembershipAccountLifecycleContributor;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Auth\LockedPasswordBrokerManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Spatie\DeletedModels\Exceptions\CouldNotRestoreModel;
use Tests\Support\Database\TestBaselineSeeder;
use Tests\Support\RealDriverFixture;

function withMembershipRestoreRaceDatabase(Closure $test): void
{
    $firstName = 'membership_restore_first';
    $secondName = 'membership_restore_second';
    $database = RealDriverFixture::createWorkerDatabaseFromTemplate(
        'membership_restore',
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

it('serializes organization member addition against account deletion in both orders', function (bool $addFirst): void {
    withMembershipRestoreRaceDatabase(function (string $firstName, string $secondName) use ($addFirst): void {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Organization Account Race']);
        $memberId = (string) $member->getKey();
        $organizationId = (string) $organization->getKey();

        $add = fn () => AddMemberAction::make()->handle(
            Organization::query()->findOrFail($organizationId),
            User::query()->findOrFail($memberId),
            MemberRole::Viewer,
        );
        $delete = fn () => User::query()->findOrFail($memberId)->delete();

        DB::connection($firstName)->transaction(function () use ($addFirst, $add, $delete, $firstName, $secondName): void {
            ($addFirst ? $add : $delete)();
            DB::setDefaultConnection($secondName);

            try {
                expect($addFirst ? $delete : $add)->toThrow(QueryException::class, '55P03');
            } finally {
                DB::setDefaultConnection($firstName);
            }
        });

        DB::setDefaultConnection($secondName);

        if ($addFirst) {
            expect($delete)->toThrow(AuthorizationException::class, 'Remove organization memberships');
        } else {
            expect($add)->toThrow(ModelNotFoundException::class);
        }

        expect(User::query()->whereKey($memberId)->exists())->toBe($addFirst)
            ->and(Organization::query()->findOrFail($organizationId)->members()->whereKey($memberId)->exists())->toBe($addFirst)
            ->and(Organization::query()->findOrFail($organizationId)->ownerMember()->sole()->getKey())->toBe($owner->getKey());
    });
})->with([true, false]);

it('locks membership subjects before the persisted account during standalone restoration', function (): void {
    withMembershipRestoreRaceDatabase(function (string $firstName, string $secondName): void {
        $user = User::factory()->create();
        $subject = Institution::factory()->create();
        addTestMember($subject, $user, 'viewer');

        $accountId = (string) $user->getKey();
        $state = app(MembershipAccountStateAction::class);
        $snapshot = $state->snapshot($accountId);
        $observing = true;
        $observed = false;

        DB::listen(static function (QueryExecuted $query) use ($firstName, $secondName, $accountId, &$observing, &$observed): void {
            if (! $observing || $observed || $query->connectionName !== $firstName
                || ! str_contains($query->sql, '"institutions"') || ! str_contains($query->sql, 'for update')) {
                return;
            }

            $observed = true;
            $second = DB::connection($secondName);
            $second->transaction(static function () use ($second, $accountId): void {
                expect($second->table('users')->where('id', $accountId)->lock('for update nowait')->first())->not->toBeNull();
            });
        });

        try {
            $state->restore($accountId, $snapshot);
        } finally {
            $observing = false;
        }

        expect($observed)->toBeTrue()
            ->and($subject->members()->whereKey($accountId)->exists())->toBeTrue();
    });
});

it('verifies the password before locking the account and holds the lock through token issuance', function (): void {
    withMembershipRestoreRaceDatabase(function (string $firstName, string $secondName): void {
        $user = User::factory()->create(['email' => 'locked-login@example.test', 'password' => 'password']);
        $accountId = (string) $user->getKey();
        $observing = true;
        $unlockedLookup = false;
        $lockedLookup = false;

        DB::listen(static function (QueryExecuted $query) use ($firstName, $secondName, $accountId, &$observing, &$unlockedLookup, &$lockedLookup): void {
            if (! $observing || $query->connectionName !== $firstName || ! str_contains($query->sql, '"users"')) {
                return;
            }

            $second = DB::connection($secondName);

            if (! $unlockedLookup && str_contains($query->sql, '"email"') && ! str_contains($query->sql, 'for update')) {
                $unlockedLookup = true;
                $second->transaction(static function () use ($second, $accountId): void {
                    expect($second->table('users')->where('id', $accountId)->lock('for update nowait')->first())->not->toBeNull();
                });
            } elseif (! $lockedLookup && str_contains($query->sql, 'for update')) {
                $lockedLookup = true;

                expect(fn () => $second->transaction(fn () => $second->table('users')->where('id', $accountId)->lock('for update nowait')->first()))
                    ->toThrow(QueryException::class, '55P03');
            }
        });

        try {
            $session = app(AccountAccess::class)->authenticate('locked-login@example.test', 'password', 'race-test');
        } finally {
            $observing = false;
        }

        expect($unlockedLookup)->toBeTrue()
            ->and($lockedLookup)->toBeTrue()
            ->and($session->accountId)->toBe($accountId)
            ->and($user->tokens()->count())->toBe(1);
    });
});

it('serializes reset initiation against restoration even while the account row is absent', function (bool $restoreFirst): void {
    withMembershipRestoreRaceDatabase(function (string $firstName, string $secondName) use ($restoreFirst): void {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset-race@example.test']);
        $accountId = (string) $user->getKey();
        $user->delete();

        $restore = fn () => User::restoreDeletedUser($accountId);
        $send = fn () => (new LockedPasswordBrokerManager(app()))->broker()->sendResetLink(['email' => 'RESET-RACE@EXAMPLE.TEST']);

        DB::connection($firstName)->transaction(function () use ($restoreFirst, $restore, $send, $firstName, $secondName): void {
            if ($restoreFirst) {
                $restore();
            } else {
                expect($send())->toBe(Password::INVALID_USER);
            }

            DB::setDefaultConnection($secondName);

            try {
                if ($restoreFirst) {
                    expect($send)->toThrow(QueryException::class, '55P03');
                } else {
                    expect($restore)->toThrow(CouldNotRestoreModel::class, '55P03');
                }
            } finally {
                DB::setDefaultConnection($firstName);
            }
        });

        DB::setDefaultConnection($secondName);

        if (! $restoreFirst) {
            $restore();
        }

        expect($send())->toBe(Password::RESET_LINK_SENT)
            ->and(User::query()->whereKey($accountId)->exists())->toBeTrue()
            ->and(DB::table('password_reset_tokens')->where('email', 'reset-race@example.test')->count())->toBe(1);
    });
})->with([true, false]);
