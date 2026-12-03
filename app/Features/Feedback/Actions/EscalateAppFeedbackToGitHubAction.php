<?php

declare(strict_types=1);

namespace App\Features\Feedback\Actions;

use App\Features\Feedback\Enums\AppFeedbackGitHubStatus;
use App\Features\Feedback\Models\AppFeedback;
use App\Features\GitHubIssues\Api\GitHubIssueReporterContract;
use App\Shared\Auth\AccountActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use Throwable;

class EscalateAppFeedbackToGitHubAction
{
    use AsAction;

    public function __construct(
        private readonly GitHubIssueReporterContract $gitHubIssueReporter,
    ) {}

    public function handle(AccountActor $actor, AppFeedback $feedback, string $title, string $summary): AppFeedback
    {
        Gate::forUser($actor)->authorize('escalateToGitHub', $feedback);

        /** @var array{title: string, summary: string} $validated */
        $validated = Validator::make([
            'title' => $title,
            'summary' => $summary,
        ], [
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'summary' => ['required', 'string', 'min:10', 'max:4000'],
        ])->validate();

        if (! $this->gitHubIssueReporter->isConfigured()) {
            throw ValidationException::withMessages([
                'github' => __('app-feedback.validation.github_not_configured'),
            ]);
        }

        $feedback = DB::transaction(function () use ($actor, $feedback): AppFeedback {
            $feedback = AppFeedback::query()
                ->lockForUpdate()
                ->whereKey($feedback->getKey())
                ->firstOrFail();

            Gate::forUser($actor)->authorize('escalateToGitHub', $feedback);

            if ($feedback->github_escalation_status !== AppFeedbackGitHubStatus::NotRequested) {
                throw ValidationException::withMessages([
                    'github' => __('app-feedback.validation.github_already_escalated'),
                ]);
            }

            if (! $feedback->forceFill([
                'github_escalation_status' => AppFeedbackGitHubStatus::Pending,
                'github_escalation_token' => (string) str()->uuid(),
                'github_requested_at' => now(),
                'github_unknown_at' => null,
                'github_created_at' => null,
                'github_issue_number' => null,
                'github_issue_url' => null,
            ])->save()) {
                throw new RuntimeException('Feedback escalation could not be reserved.');
            }

            return $feedback;
        });

        $body = $this->issueBody($feedback, trim($validated['summary']));

        try {
            $response = $this->gitHubIssueReporter->createPlainIssue(trim($validated['title']), $body);
            $issue = $response['issue'];

            $feedback = $this->updatePendingEscalation($feedback, [
                'github_escalation_status' => AppFeedbackGitHubStatus::Created,
                'github_issue_number' => (int) $issue['number'],
                'github_issue_url' => (string) $issue['html_url'],
                'github_created_at' => now(),
                'github_unknown_at' => null,
            ]);
        } catch (Throwable $exception) {
            $feedback = $this->updatePendingEscalation($feedback, [
                'github_escalation_status' => AppFeedbackGitHubStatus::Unknown,
                'github_unknown_at' => now(),
            ]);

            Log::warning('Unable to create a GitHub issue for app feedback.', [
                'feedback_id' => (string) $feedback->getKey(),
                'exception' => $exception::class,
            ]);

            throw ValidationException::withMessages([
                'github' => __('app-feedback.validation.github_escalation_failed'),
            ]);
        }

        return $feedback->fresh(['reporter', 'handler']) ?? $feedback;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updatePendingEscalation(AppFeedback $feedback, array $attributes): AppFeedback
    {
        return DB::transaction(function () use ($feedback, $attributes): AppFeedback {
            $current = AppFeedback::query()
                ->lockForUpdate()
                ->whereKey($feedback->getKey())
                ->firstOrFail();

            if ($current->github_escalation_status === AppFeedbackGitHubStatus::Pending
                && $current->github_escalation_token === $feedback->github_escalation_token) {
                if (! $current->forceFill($attributes)->save()) {
                    throw new RuntimeException('Feedback escalation result could not be saved.');
                }
            }

            return $current;
        });
    }

    private function issueBody(AppFeedback $feedback, string $summary): string
    {
        return implode("\n", [
            '# ilmu360° application feedback',
            '',
            '## Category',
            $feedback->category->value,
            '',
            '## Maintainer-reviewed summary',
            $summary,
            '',
            '<!-- ilmu360-app-feedback:'.$feedback->github_escalation_token.' -->',
        ]);
    }
}
