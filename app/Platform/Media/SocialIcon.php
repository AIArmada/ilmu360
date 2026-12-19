<?php

declare(strict_types=1);

namespace App\Platform\Media;

/**
 * Icons must not live on media disks. Spatie's nightly clean deletes
 * unmanaged top-level directories on media disks.
 */
final class SocialIcon
{
    public static function url(string $file): string
    {
        return asset('images/social-media-icons/'.$file);
    }
}
