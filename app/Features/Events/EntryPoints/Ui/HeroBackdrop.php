<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Ui;

final class HeroBackdrop
{
    /**
     * @var list<string>
     */
    private const array IMAGES = [
        'images/events/hero-backgrounds/hero-backdrop-v3-01.jpg',
        'images/events/hero-backgrounds/hero-backdrop-v3-02.jpg',
        'images/events/hero-backgrounds/hero-backdrop-v3-03.jpg',
        'images/events/hero-backgrounds/hero-backdrop-v3-04.jpg',
    ];

    /**
     * @return list<string>
     */
    public static function urls(): array
    {
        return array_map(
            static fn (string $path): string => asset($path),
            self::IMAGES,
        );
    }

    public static function randomUrl(): string
    {
        $urls = self::urls();

        return $urls[array_rand($urls)];
    }
}
