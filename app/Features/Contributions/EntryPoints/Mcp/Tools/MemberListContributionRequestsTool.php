<?php

declare(strict_types=1);

namespace App\Features\Contributions\EntryPoints\Mcp\Tools;

use App\Features\Contributions\EntryPoints\Member\MemberContributionWorkflowService;
use App\Platform\Mcp\Tools\Member\AbstractMemberTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class MemberListContributionRequestsTool extends AbstractMemberTool
{
    #[\Override]
    protected string $name = 'member-list-contribution-requests';

    #[\Override]
    protected string $description = 'Use this when you need to list the authenticated member\'s own contribution requests or view pending approvals available through the Ahli workflow. Each queue is independently paginated; use meta.my_requests.has_more and meta.pending_approvals.has_more to advance page. Do not use for admin-level contribution request management.';

    public function __construct(
        private readonly MemberContributionWorkflowService $workflowService,
    ) {}

    public function handle(Request $request): ResponseFactory|Response
    {
        return $this->structuredResponse(function () use ($request): array {
            $actor = $this->authorizeMember($request);
            $validated = $this->validateArguments($request, [
                'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            ]);
            $page = (int) ($validated['page'] ?? 1);
            $perPage = (int) ($validated['per_page'] ?? 20);

            return $this->workflowService->listPage($actor, $page, $perPage);
        });
    }

    /**
     * @return array<string, Type>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->max(100000)->default(1)->description('Page number, starting at one.'),
            'per_page' => $schema->integer()->min(1)->max(50)->default(20)->description('Maximum records per queue on this page.'),
        ];
    }
}
