<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use App\Shared\Auth\AccountDirectory;
use App\Shared\Auth\UserMorphType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class ResolveNotificationRecipientModelAction
{
    public function __construct(private AccountDirectory $accounts, private UserMorphType $userMorphType) {}

    public function handle(string $accountId): Model
    {
        $account = $this->accounts->resolveNotifiable($accountId);
        if (! $account instanceof Model || (string) $account->getKey() !== $accountId || $account->getMorphClass() !== $this->userMorphType->morphClass()) {
            throw (new ModelNotFoundException)->setModel(Model::class, [$accountId]);
        }

        return $account;
    }
}
