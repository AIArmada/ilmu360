<?php

declare(strict_types=1);

namespace App\Platform\Api\Member;

use App\Platform\Api\Resources\ResourceDefinitionContext;
use App\Platform\Search\ResourceSearchDispatcher;

final readonly class MemberResourceContext
{
    public function __construct(
        public ResourceDefinitionContext $base,
        public MemberResourceDirectory $directory,
        public MemberResourceHookRegistry $hooks,
        public MemberResourceMetadataBuilder $metadata,
        public ResourceSearchDispatcher $search,
        public MemberResourceWriter $writer,
    ) {}
}
