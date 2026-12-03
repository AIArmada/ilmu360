<?php

declare(strict_types=1);

namespace App\Features\GitHubIssues\EntryPoints\Mcp\Tools;

use App\Features\GitHubIssues\Api\GitHubIssueReportContract;
use App\Features\GitHubIssues\Api\GitHubIssueReporterContract;
use App\Features\GitHubIssues\Api\GitHubIssueSubmissionData;
use App\Features\GitHubIssues\Api\SubmitGitHubIssueReport;
use App\Features\GitHubIssues\Exceptions\GitHubIssueReportingException;
use App\Platform\Mcp\McpAuthenticatedUserResolver;
use App\Platform\Mcp\Tools\Member\AbstractMemberTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsIdempotent(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class MemberCreateGitHubIssueTool extends AbstractMemberTool
{
    #[\Override]
    protected string $name = 'member-create-github-issue';

    #[\Override]
    protected string $description = 'Use this when the authenticated Ahli/member wants to report a bug, request a feature, or submit feedback by creating a GitHub issue in the ilmu360 repository.';

    public function __construct(
        private readonly SubmitGitHubIssueReport $submitGitHubIssueReportAction,
        private readonly GitHubIssueReporterContract $gitHubIssueReporter,
    ) {
        $this->setMeta([
            'openai/toolInvocation/invoking' => 'Creating GitHub issue…',
            'openai/toolInvocation/invoked' => 'GitHub issue created.',
        ]);
    }

    public function handle(Request $request): ResponseFactory|Response
    {
        return $this->safeResponse(function () use ($request): ResponseFactory {
            $actor = $this->authorizeMember($request);

            if (! $actor->canSubmitIntegrationFeedback()) {
                return $this->errorResponse($actor->integrationFeedbackBanMessage(), 'forbidden', ['status' => 403]);
            }

            $validated = $this->validateArguments($request, GitHubIssueReportContract::rules());

            try {
                return Response::structured([
                    'data' => $this->submitGitHubIssueReportAction->handle(
                        actor: $actor->integrationFeedbackIdentity(),
                        submission: GitHubIssueSubmissionData::fromValidated($validated),
                        transport: 'mcp',
                    ),
                ]);
            } catch (GitHubIssueReportingException $exception) {
                return $this->errorResponse($exception->getMessage(), $exception->errorCode, $exception->details);
            }
        });
    }

    /**
     * @return array<string, Type>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()
                ->required()
                ->enum(GitHubIssueReportContract::categories())
                ->default(GitHubIssueReportContract::DEFAULT_CATEGORY)
                ->description(GitHubIssueReportContract::categoryDescription()),
            'title' => $schema->string()->required()->min(3),
            'summary' => $schema->string()->required()->min(10),
            'description' => $schema->string()->nullable(),
            'platform' => $schema->string()->required()->min(1),
            'client_name' => $schema->string()->nullable(),
            'client_version' => $schema->string()->nullable(),
            'current_endpoint' => $schema->string()->nullable(),
            'tool_name' => $schema->string()->nullable(),
            'steps_to_reproduce' => $schema->string()->nullable(),
            'expected_behavior' => $schema->string()->nullable(),
            'actual_behavior' => $schema->string()->nullable(),
            'proposal' => $schema->string()->nullable(),
            'additional_context' => $schema->string()->nullable(),
        ];
    }

    public function shouldRegister(Request $request): bool
    {
        $user = app(McpAuthenticatedUserResolver::class)->resolve($request->user());

        return $user?->hasMemberMcpAccess() === true && $this->gitHubIssueReporter->isConfigured();
    }
}
