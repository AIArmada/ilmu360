<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\UpdateRecipientLocale;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdateNotificationLocaleAction
{
    use AsAction;

    public function __construct(private AccountDirectory $accounts, private UpdateRecipientLocale $updateLocale) {}

    public function handle(string $accountId, string $locale): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        $account = $this->accounts->resolveNotifiable($accountId);
        if ($account instanceof Model) {
            $this->updateLocale->handle($account, $locale);
        }
    }
}
