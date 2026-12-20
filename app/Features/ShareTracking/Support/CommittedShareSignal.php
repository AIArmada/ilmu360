<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Support;

final class CommittedShareSignal
{
    public const string READER_NAME = 'committed-share-cohort';

    public const string EVENT_NAME = 'share.committed_share';

    public const string TOUCHPOINT_TYPE = 'outbound_share';

    /**
     * @var list<string>
     */
    public const array VALID_CONVERSION_STATUSES = ['qualified', 'approved', 'paid'];

    public const string STAGE_OBSERVED = 'observed';

    public const string STAGE_PARTICIPATED = 'participated';
}
