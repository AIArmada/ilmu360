<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Integration;

use AIArmada\Communications\Contracts\RecipientSnapshotResolver;
use AIArmada\Communications\Data\RecipientSnapshotData;
use App\Models\User;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use InvalidArgumentException;

final readonly class AppRecipientSnapshotResolver implements RecipientSnapshotResolver
{
    public function resolve(mixed $notifiable): RecipientSnapshotData
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            $mail = $notifiable->routes['mail'] ?? null;
            $email = is_string($mail) && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false ? $mail : null;

            if ($email === null) {
                throw new InvalidArgumentException('Anonymous recipient snapshots require a valid mail address.');
            }

            return new RecipientSnapshotData(
                identifier: hash('sha256', $email),
                email: $email,
            );
        }

        if (! $notifiable instanceof Model) {
            throw new InvalidArgumentException('Recipient snapshots require an Eloquent model.');
        }

        $key = $notifiable->getKey();

        if ((! is_string($key) && ! is_int($key)) || $key === '') {
            throw new InvalidArgumentException('Recipient snapshots require a persisted identifier.');
        }

        return new RecipientSnapshotData(
            identifier: (string) $key,
            displayName: $this->attribute($notifiable, 'name'),
            email: $this->attribute($notifiable, 'email'),
            phone: $this->attribute($notifiable, 'phone'),
            locale: $notifiable instanceof HasLocalePreference
                ? $notifiable->preferredLocale()
                : $this->attribute($notifiable, 'locale'),
            timezone: $notifiable instanceof User
                ? $notifiable->preferredTimezone()
                : $this->attribute($notifiable, 'timezone'),
        );
    }

    private function attribute(Model $model, string $key): ?string
    {
        $value = $model->hasAttribute($key) ? $model->getAttribute($key) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
