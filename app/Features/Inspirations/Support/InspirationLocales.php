<?php

declare(strict_types=1);

namespace App\Features\Inspirations\Support;

final class InspirationLocales
{
    /** @return list<string> */
    public static function supported(): array
    {
        $locales = config('app.supported_locales', []);

        if (! is_array($locales) || $locales === []) {
            return ['ms'];
        }

        $values = array_is_list($locales) ? $locales : array_keys($locales);

        return array_values(array_filter($values, static fn (mixed $locale): bool => is_string($locale) && $locale !== ''));
    }

    public static function supports(string $locale): bool
    {
        return in_array($locale, self::supported(), true);
    }
}
