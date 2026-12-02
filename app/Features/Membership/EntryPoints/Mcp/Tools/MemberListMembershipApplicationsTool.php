<?php

declare(strict_types=1);

namespace App\Features\Membership\EntryPoints\Mcp\Tools;

use App\Features\Membership\Api\MembershipApplicationDetail;
use App\Features\Membership\Api\MembershipApplications;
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
class MemberListMembershipApplicationsTool extends AbstractMemberTool
{
    public function __construct(private readonly MembershipApplications $membershipApplications) {}

    #[\Override]
    protected string $name = 'member-list-membership-applications';

    #[\Override]
    protected string $description = 'Use this when you need to list the authenticated member\'s membership applications. Use meta.has_more to advance page. Do not use for admin-level membership application management.';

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
            $accountId = (string) $actor->getKey();

            $result = $this->membershipApplications->forApplicantPage($accountId, $page, $perPage);

            return [
                'data' => array_map(
                    static fn (MembershipApplicationDetail $application): array => $application->applicantPayload($accountId),
                    $result['items'],
                ),
                'meta' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $result['has_more']],
            ];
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
