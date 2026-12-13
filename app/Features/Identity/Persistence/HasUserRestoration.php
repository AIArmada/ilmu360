<?php

namespace App\Features\Identity\Persistence;

use AIArmada\Authz\Features\Authorization\Actions\ManageGlobalRoleLifecycleAction;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Identity\Api\AccountLifecycle;
use App\Features\Identity\Api\AccountSettingsStore;
use App\Models\User;
use App\Platform\Auth\LockedPasswordBroker;
use App\Shared\Auth\AccountEmailLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use LogicException;
use RuntimeException;
use Spatie\DeletedModels\Models\DeletedModel;

trait HasUserRestoration
{
    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $deletedRelationsSnapshot = [];

    public static function bootHasUserRestoration(): void
    {
        static::deleting(function (User $user): void {
            OwnerContext::withOwner(null, function () use ($user): void {
                if ($user->deletedRelationsSnapshot === []) {
                    $user->captureDeletedRelationsSnapshot();
                }

                // Contributors are ordered by priority. They cover social
                // accounts (300), reports (200), saved searches (100),
                // membership pivots and scoped roles (90), Directory verifier
                // links (80), event ownership/submission/attendance links (70),
                // contribution attribution (60), moderation attribution (50),
                // engagement (40), AI usage (30), and communications (20).
                // Authentication and global authorization remain in Identity.
                // Feature-specific cleanup is delegated to lifecycle contributors.
                app(AccountLifecycle::class)->detach((string) $user->getKey());
                app(ManageGlobalRoleLifecycleAction::class)->detach(new RecordReference($user->getMorphClass(), (string) $user->getKey()));
                $user->deleteAuthenticationState();
            });
        });
    }

    #[\Override]
    public function delete()
    {
        $connection = $this->getConnection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $result = OwnerContext::withOwner(null, function (): mixed {
                if (! $this->exists) {
                    return parent::delete();
                }

                $snapshot = $this->newQuery()->whereKey($this->getKeyForSaveQuery())->first(['email']);

                if ($snapshot === null) {
                    $this->exists = false;

                    return null;
                }

                $email = AccountEmailLock::normalize($snapshot->getAttribute('email'));
                AccountEmailLock::acquire($this->getConnection(), $email);

                $current = $this->newQuery()->whereKey($this->getKeyForSaveQuery())->lockForUpdate()->first();

                if ($current === null) {
                    $this->exists = false;

                    return null;
                }

                if (AccountEmailLock::normalize($current->getAttribute('email')) !== $email) {
                    throw new RuntimeException('Account email changed during deletion. Retry the operation.');
                }

                $this->setRawAttributes($current->getAttributes(), true);
                $this->unsetRelations();
                $this->captureDeletedRelationsSnapshot();

                return parent::delete();
            });

            if ($result === false) {
                $connection->rollBack($level);
            } else {
                $connection->commit();
            }

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->transactionLevel() > $level) {
                $connection->rollBack($level);
            }

            throw $exception;
        } finally {
            $this->deletedRelationsSnapshot = [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function attributesToKeep(): array
    {
        $attributes = $this->deletedModelsAttributesToKeep();

        unset($attributes['password'], $attributes['remember_token']);

        return array_merge($attributes, [
            'deleted_relations_snapshot' => $this->deletedRelationsSnapshot,
        ]);
    }

    public static function restoreDeletedUser(mixed $key): self
    {
        return DB::transaction(static function () use ($key): self {
            /** @var self $restoredUser */
            $restoredUser = self::restore($key, static function (Model $restoredModel, DeletedModel $deletedModel): void {
                AccountEmailLock::acquire($restoredModel->getConnection(), AccountEmailLock::normalize($deletedModel->value('email')));

                unset($restoredModel->deleted_relations_snapshot);
            });

            $restoredUser->deleteAuthenticationState();

            return $restoredUser;
        });
    }

    public static function afterRestoringModel(Model $restoredModel, DeletedModel $deletedModel): void
    {
        if (! $restoredModel instanceof self) {
            return;
        }

        $snapshot = $deletedModel->value('deleted_relations_snapshot');

        if (! is_array($snapshot)) {
            return;
        }

        $authorization = $snapshot['authorization'] ?? null;

        if (! is_array($authorization)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Invalid authorization snapshot.');
        }
        $contributorSnapshot = array_filter($snapshot, is_array(...));
        $accountId = (string) $restoredModel->getKey();

        OwnerContext::withOwner(null, function () use ($restoredModel, $contributorSnapshot, $authorization, $accountId): void {
            app(AccountLifecycle::class)->restore($accountId, $contributorSnapshot);
            app(ManageGlobalRoleLifecycleAction::class)->restore(new RecordReference($restoredModel->getMorphClass(), $accountId), $authorization);
            app(AccountLifecycle::class)->afterRestore($accountId);
        });
    }

    protected function captureDeletedRelationsSnapshot(): void
    {
        $authorization = app(ManageGlobalRoleLifecycleAction::class)->snapshot(new RecordReference($this->getMorphClass(), (string) $this->getKey()));

        $this->deletedRelationsSnapshot = app(AccountLifecycle::class)->snapshot((string) $this->getKey()) + [
            'authorization' => $authorization,
        ];
    }

    protected function deleteAuthenticationState(): void
    {
        app(AccountSettingsStore::class)->revokeAllTokens((string) $this->getKey());

        DB::table('sessions')->where('user_id', $this->id)->delete();
        if (AccountEmailLock::normalize($this->email) !== null) {
            $broker = Password::broker();

            if (! $broker instanceof LockedPasswordBroker) {
                throw new LogicException('The account password broker is not locked.');
            }

            $broker->deleteToken($this);
        }
        DB::table('oauth_auth_codes')->where('user_id', $this->id)->delete();
        DB::table('oauth_device_codes')->where('user_id', $this->id)->delete();

        DB::table('oauth_refresh_tokens')
            ->whereIn('access_token_id', DB::table('oauth_access_tokens')->where('user_id', $this->id)->select('id'))
            ->delete();

        DB::table('oauth_access_tokens')->where('user_id', $this->id)->delete();
    }
}
