<?php

declare(strict_types=1);

namespace App\Features\Events\Api\Data;

use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangeSeverity;

final readonly class EventChangeAssessment
{
    /**
     * @param  list<array{code: string, reason: string, fields: list<string>, decision: string}>  $rules
     * @param  list<string>  $changedFields
     * @param  array<string, array{before: mixed, after: mixed}>  $diff
     * @param  list<string>  $allowedActions
     */
    public function __construct(
        public EventChangeDecision $decision,
        public EventChangeType $changeType,
        public EventChangeSeverity $severity,
        public array $rules,
        public array $changedFields,
        public array $diff,
        public EventChangeAudienceSummary $audience,
        public string $recommendedMessage,
        public array $allowedActions,
        public bool $protected,
    ) {}

    public function requiresReview(): bool
    {
        return $this->decision->requiresReview();
    }

    public function blocksInPlace(): bool
    {
        return $this->decision->blocksInPlace();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'decision' => $this->decision->value,
            'decision_label' => $this->decision->label(),
            'change_type' => $this->changeType->value,
            'change_type_label' => $this->changeType->label(),
            'severity' => $this->severity->value,
            'severity_label' => $this->severity->label(),
            'rules' => $this->rules,
            'changed_fields' => $this->changedFields,
            'diff' => $this->diff,
            'audience' => $this->audience->toArray(),
            'recommended_message' => $this->recommendedMessage,
            'allowed_actions' => $this->allowedActions,
            'protected' => $this->protected,
        ];
    }
}
