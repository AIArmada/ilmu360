<?php

declare(strict_types=1);

namespace App\Host\Pango\ShareCards;

use IntlChar;
use Normalizer;

final class ShareCardText
{
    public const int TITLE_MAX_CHARS = 280;

    public const int LABEL_MAX_CHARS = 160;

    public const int BRAND_MAX_CHARS = 80;

    public const string DIRECTION_LTR = 'ltr';

    public const string DIRECTION_RTL = 'rtl';

    private const string ELLIPSIS = '…';

    private const string BIDI_OVERRIDE_PATTERN = '/[\x{202A}-\x{202E}\x{FEFF}]/u';

    private const string NON_CHARACTER_PATTERN = '/[\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}\x{1FFFE}\x{1FFFF}\x{2FFFE}\x{2FFFF}\x{3FFFE}\x{3FFFF}\x{4FFFE}\x{4FFFF}\x{5FFFE}\x{5FFFF}\x{6FFFE}\x{6FFFF}\x{7FFFE}\x{7FFFF}\x{8FFFE}\x{8FFFF}\x{9FFFE}\x{9FFFF}\x{AFFFE}\x{AFFFF}\x{BFFFE}\x{BFFFF}\x{CFFFE}\x{CFFFF}\x{DFFFE}\x{DFFFF}\x{EFFFE}\x{EFFFF}\x{FFFFE}\x{FFFFF}\x{10FFFE}\x{10FFFF}]/u';

    public static function sanitizeRequired(string $text, int $maxChars): ?string
    {
        $clean = self::normalize($text, $maxChars);

        if ($clean === null || $clean === '') {
            return null;
        }

        return $clean;
    }

    public static function sanitizeOptional(?string $text, int $maxChars): string|false|null
    {
        if ($text === null) {
            return null;
        }

        $clean = self::normalize($text, $maxChars);

        if ($clean === null) {
            return false;
        }

        if ($clean === '') {
            return null;
        }

        return $clean;
    }

    public static function baseDirection(string $text): string
    {
        $length = mb_strlen($text, 'UTF-8');

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($text, $i, 1, 'UTF-8');
            if ($char === '' || ! mb_check_encoding($char, 'UTF-8')) {
                continue;
            }

            $code = IntlChar::ord($char);

            $direction = IntlChar::charDirection($code);

            if ($direction === IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT) {
                return self::DIRECTION_LTR;
            }

            if ($direction === IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT
                || $direction === IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC) {
                return self::DIRECTION_RTL;
            }
        }

        return self::DIRECTION_LTR;
    }

    private static function normalize(string $text, int $maxChars): ?string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        if (! is_string($normalized)) {
            return null;
        }

        $normalized = str_replace("\t", ' ', $normalized);
        $normalized = preg_replace('/\R+/u', ' ', $normalized) ?? '';

        $normalized = preg_replace('/\p{Cc}+/u', '', $normalized) ?? '';

        $normalized = preg_replace(self::BIDI_OVERRIDE_PATTERN, '', $normalized) ?? '';

        $normalized = preg_replace(self::NON_CHARACTER_PATTERN, '', $normalized) ?? '';

        $normalized = preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $normalized) ?? '';

        $length = grapheme_strlen($normalized);

        if ($length === false || $length === null) {
            return null;
        }

        if ($length > $maxChars) {
            $normalized = self::truncateWithEllipsis($normalized, $maxChars);
        }

        return $normalized;
    }

    private static function truncateWithEllipsis(string $text, int $maxChars): string
    {
        if ($maxChars < 2) {
            return self::ELLIPSIS;
        }

        $kept = grapheme_substr($text, 0, $maxChars - 1);

        if ($kept === false || $kept === '') {
            return self::ELLIPSIS;
        }

        $kept = preg_replace('/\p{M}+$/u', '', $kept) ?? '';

        if ($kept === '') {
            return self::ELLIPSIS;
        }

        return $kept.self::ELLIPSIS;
    }
}
