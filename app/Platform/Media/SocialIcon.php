<?php

declare(strict_types=1);

namespace App\Platform\Media;

/**
 * Resolves the public URL for a bundled social-media icon.
 *
 * Icons are static assets shipped in `public/images/social-media-icons`
 * and served directly by the web server. They deliberately stay off
 * media disks: the nightly media-library clean deletes top-level
 * directories on media disks that no media row owns, which wiped
 * the copies previously served from S3.
 */
final class SocialIcon
{
    public static function url(string $file): string
    {
        return asset('images/social-media-icons/'.$file);
    }
}
