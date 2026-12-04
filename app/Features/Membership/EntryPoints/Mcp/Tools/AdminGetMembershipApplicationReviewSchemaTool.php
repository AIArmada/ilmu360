<?php

declare(strict_types=1);

namespace App\Features\Membership\EntryPoints\Mcp\Tools;

use App\Features\Membership\Api\MembershipApplicationFormRules;
use App\Features\Membership\Api\MembershipApplications;
use App\Models\User;
use App\Platform\Mcp\McpAuthenticatedUserResolver;
use App\Platform\Mcp\Tools\Admin\AbstractAdminTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class AdminGetMembershipApplicationReviewSchemaTool extends AbstractAdminTool
{
    #[\Override]
    protected string $name = 'admin-get-membership-application-review-schema';

    #[\Override]
    protected string $description = 'Use this when you need the review schema for a membership application before submitting an approve or reject decision. Returns available actions, required fields, and conditional rules.';

    public function __construct(private readonly MembershipApplications $membershipApplications) {}

    public function handle(Request $request): ResponseFactory|Response
    {
        return $this->structuredResponse(function () use ($request): array {
            $actor = $this->authorizeAdmin($request);
            abort_unless($actor->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']), 403);

            $validated = $this->validateArguments($request, [
                'record_key' => ['required', 'string'],
            ]);

            $application = $this->membershipApplications->find((string) $validated['record_key']);
            abort_unless($application instanceof \App\Features\Membership\Api\MembershipApplicationDetail, 404);

            return [
                'data' => [
                    'schema' => [
                        'action' => 'review_membership_application',
                        'defaults' => [
                            'action' => 'approve',
                            'granted_role' => null,
                            'reviewer_note' => null,
                        ],
                        'fields' => [
                            [
                                'name' => 'action',
                                'type' => 'string',
                                'required' => true,
                                'default' => 'approve',
                                'allowed_values' => ['approve', 'reject'],
                            ],
                            [
                                'name' => 'granted_role',
                                'type' => 'string',
                                'required' => false,
                                'allowed_values' => array_keys(MembershipApplicationFormRules::roleOptions($application->application->subjectType)),
                            ],
                            [
                                'name' => 'reviewer_note',
                                'type' => 'string',
                                'required' => false,
                                'max_length' => 2000,
                            ],
                        ],
                        'conditional_rules' => [
                            [
                                'field' => 'granted_role',
                                'required_when' => ['action' => ['approve']],
                            ],
                        ],
                    ],
                ],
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
            'record_key' => $schema->string()->required()->min(1),
        ];
    }

    public function shouldRegister(Request $request): bool
    {
        $user = app(McpAuthenticatedUserResolver::class)->resolve($request->user());

        return $user instanceof User && $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }
}
