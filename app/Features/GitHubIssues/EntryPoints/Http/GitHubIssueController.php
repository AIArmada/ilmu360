<?php

declare(strict_types=1);

namespace App\Features\GitHubIssues\EntryPoints\Http;

use App\Features\GitHubIssues\Actions\SubmitGitHubIssueReportAction;
use App\Features\GitHubIssues\Exceptions\GitHubIssueReportingException;
use App\Platform\Api\ApiResponseFactory;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

#[Group('GitHub Issue Reporting', 'Authenticated feedback endpoints that create GitHub issues in the ilmu360 repository for maintainers to triage. Use the paired form-contract endpoint first.')]
class GitHubIssueController extends Controller
{
    #[Endpoint(
        title: 'Create a GitHub issue report',
        description: 'Creates a GitHub issue in the configured ilmu360 repository. Non-admin users create a plain issue. Admin users create the issue and automatically assign Copilot when the GitHub integration is configured for it.',
    )]
    public function store(
        StoreGitHubIssueReportRequest $request,
        SubmitGitHubIssueReportAction $submitGitHubIssueReportAction,
    ): JsonResponse {
        $requestId = ApiResponseFactory::requestId($request);

        try {
            $result = $submitGitHubIssueReportAction->handle(
                actor: $request->actor(),
                submission: $request->submissionData(),
                transport: 'api',
                requestId: $requestId,
            );
        } catch (GitHubIssueReportingException $exception) {
            $response = response()->json([
                'error' => [
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'details' => $exception->details,
                ],
                'meta' => [
                    'request_id' => $requestId,
                ],
            ], $exception->status);

            if ($exception->status === 429 && is_int($exception->details['retry_after'] ?? null)) {
                $response->header('Retry-After', (string) $exception->details['retry_after']);
            }

            return $response;
        }

        return response()->json([
            'message' => 'GitHub issue created successfully.',
            'data' => $result,
            'meta' => [
                'request_id' => $requestId,
            ],
        ], 201);
    }
}
