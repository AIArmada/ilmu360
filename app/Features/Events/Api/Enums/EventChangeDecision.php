<?php

declare(strict_types=1);

namespace App\Features\Events\Api\Enums;

enum EventChangeDecision: string
{
    case Unchanged = 'unchanged';
    case Silent = 'silent';
    case NotifyInPlace = 'notify_in_place';
    case ClarificationRequired = 'clarification_required';
    case ReplacementRequired = 'replacement_required';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Unchanged => __('No changes'),
            self::Silent => __('Safe to save'),
            self::NotifyInPlace => __('Save and notify'),
            self::ClarificationRequired => __('Clarification required'),
            self::ReplacementRequired => __('Replacement required'),
            self::Blocked => __('Blocked'),
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Unchanged => 0,
            self::Silent => 1,
            self::NotifyInPlace => 2,
            self::ClarificationRequired => 3,
            self::ReplacementRequired => 4,
            self::Blocked => 5,
        };
    }

    public function requiresReview(): bool
    {
        return in_array($this, [self::NotifyInPlace, self::ClarificationRequired, self::ReplacementRequired], true);
    }

    public function blocksInPlace(): bool
    {
        return in_array($this, [self::ReplacementRequired, self::Blocked], true);
    }
}
