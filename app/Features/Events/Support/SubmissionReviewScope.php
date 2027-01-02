<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class SubmissionReviewScope
{
    public static function isInitialEventSubmission(PackageEventSubmission $submission): bool
    {
        return $submission->event_session_id === null
            && self::submissionKind($submission) === 'event';
    }

    public static function isPendingOccurrenceSubmission(PackageEventSubmission $submission): bool
    {
        return $submission->event_session_id === null
            && self::submissionKind($submission) === 'occurrence';
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function constrainToInitialEventSubmissions(Builder $query): Builder
    {
        return $query
            ->whereNull('event_session_id')
            ->where('submission_data->submission_kind', 'event');
    }

    public static function constrainToOccurrenceSubmissions(Builder $query): Builder
    {
        return $query
            ->whereNull('event_session_id')
            ->where('submission_data->submission_kind', 'occurrence');
    }

    public static function submissionKind(PackageEventSubmission $submission): ?string
    {
        $kind = data_get($submission->submission_data, 'submission_kind');

        return is_string($kind) && $kind !== '' ? $kind : null;
    }
}
