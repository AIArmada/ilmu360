<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use AIArmada\Events\Data\EventVisibility;
use App\Features\Contributions\Actions\ApproveContributionRequestAction;
use App\Features\Contributions\Actions\CancelContributionRequestAction;
use App\Features\Contributions\Actions\RejectContributionRequestAction;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Events\States\EventStatus\Approved;
use App\Features\Events\States\EventStatus\Cancelled;
use App\Features\Events\States\EventStatus\Pending;
use App\Features\Events\States\EventStatus\Transitions\CancelEvent;
use App\Features\GitHubIssues\Api\GitHubIssueReporterContract;
use App\Features\GitHubIssues\Persistence\GitHubIssueReporter;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Reports\Actions\SaveReportAction;
use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use App\Shared\Captcha\CaptchaVerifier;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

it('sets cancelled_at when cancelling an event', function () {
    $moderator = User::factory()->create();
    $moderator->assignRole(Role::findOrCreate('admin', 'web'));
    $event = Event::factory()->create([
        'status' => Pending::class,
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
    ]);

    $cancelled = new CancelEvent($event, $moderator, 'Test cancel')->handle();

    expect($cancelled->status)->toBeInstanceOf(Cancelled::class)
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->last_state_change_at)->not->toBeNull();
});

it('records distinct contribution request timestamps', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('admin', 'web'));

    $person = Person::factory()->create(['status' => 'verified', 'name' => 'Original']);

    $approveRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => $person->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['name' => 'Updated'],
        'original_data' => ['name' => 'Original'],
    ]);

    $approved = app(ApproveContributionRequestAction::class)->handle($approveRequest, $reviewer);

    expect($approved->status)->toBe(ContributionRequestStatus::Approved)
        ->and($approved->approved_at)->not->toBeNull()
        ->and($approved->rejected_at)->toBeNull()
        ->and($approved->last_state_change_at)->not->toBeNull();

    $rejectRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => $person->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['name' => 'Nope'],
        'original_data' => ['name' => 'Original'],
    ]);

    $rejected = app(RejectContributionRequestAction::class)->handle(
        $rejectRequest,
        $reviewer,
        'incomplete_info',
        'Missing details',
    );

    expect($rejected->status)->toBe(ContributionRequestStatus::Rejected)
        ->and($rejected->rejected_at)->not->toBeNull()
        ->and($rejected->approved_at)->toBeNull()
        ->and($rejected->last_state_change_at)->not->toBeNull();

    $cancelRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Person,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $cancelled = app(CancelContributionRequestAction::class)->handle($cancelRequest, $proposer);

    expect($cancelled->status)->toBe(ContributionRequestStatus::Cancelled)
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->last_state_change_at)->not->toBeNull();
});

it('uses status for person listing instead of is_active column', function () {
    expect(Schema::hasColumn('persons', 'is_active'))->toBeFalse()
        ->and(Schema::hasColumn('persons', 'verified_at'))->toBeTrue()
        ->and(Schema::hasColumn('persons', 'published_at'))->toBeTrue();

    $verified = Person::factory()->create(['status' => 'verified']);
    $inactive = Person::factory()->create(['status' => 'inactive']);

    $activeIds = Person::query()->active()->pluck('id')->all();

    expect($activeIds)->toContain($verified->id)
        ->and($activeIds)->not->toContain($inactive->id);
});

it('uses status for inspirations and venues without is_active', function () {
    expect(Schema::hasColumn('inspirations', 'is_active'))->toBeFalse()
        ->and(Schema::hasColumn('venues', 'is_active'))->toBeFalse();

    $active = Inspiration::factory()->create(['status' => 'active']);
    $inactive = Inspiration::factory()->create(['status' => 'inactive']);

    $ids = Inspiration::query()->active()->pluck('id')->all();

    expect($ids)->toContain($active->id)
        ->and($ids)->not->toContain($inactive->id);

    $venue = Venue::factory()->create(['status' => 'verified']);

    expect(Venue::query()->active()->whereKey($venue->id)->exists())->toBeTrue();
});

it('does not expose is_active on event searchable payload', function () {
    $event = Event::factory()->create([
        'status' => Approved::class,
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
    ]);

    $payload = $event->toSearchableArray();

    expect($payload)->not->toHaveKey('is_active')
        ->and($payload)->toHaveKey('status');
});

it('centralises report status timestamps on transition', function () {
    $person = Person::factory()->create(['status' => 'verified']);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
    $actorId = (string) $actor->getKey();
    $action = app(SaveReportAction::class);
    $data = [
        'reportable_type' => 'person',
        'reportable_id' => (string) $person->getKey(),
        'report_type' => 'wrong_info',
        'message' => 'Test report',
    ];

    $report = $action->handle([...$data, 'status' => ReportStatus::Open], $actorId);

    expect($report->status)->toBe(ReportStatus::Open)
        ->and($report->reported_at)->not->toBeNull()
        ->and($report->resolved_at)->toBeNull();

    $resolved = $action->handle([...$data, 'status' => ReportStatus::Resolved], $actorId, $report);

    expect($resolved->status)->toBe(ReportStatus::Resolved)
        ->and($resolved->resolved_at)->not->toBeNull()
        ->and(fn () => $action->handle([...$data, 'status' => ReportStatus::Dismissed], $actorId, $resolved))->toThrow(ValidationException::class);

    $reopened = $action->handle([...$data, 'status' => ReportStatus::Open], $actorId, $resolved);
    $dismissed = $action->handle([...$data, 'status' => ReportStatus::Dismissed], $actorId, $reopened);

    expect($dismissed->status)->toBe(ReportStatus::Dismissed)
        ->and($dismissed->dismissed_at)->not->toBeNull();
});

it('binds optional integration contracts without conditional call-site checks', function () {
    $captcha = app(CaptchaVerifier::class);
    $github = app(GitHubIssueReporterContract::class);
    $shareTracking = app(ShareTrackingContract::class);

    expect($captcha)->toBeInstanceOf(CaptchaVerifier::class)
        ->and($github)->toBeInstanceOf(GitHubIssueReporterContract::class)
        ->and($shareTracking)->toBeInstanceOf(AffiliatesShareTrackingService::class)
        ->and($github->isConfigured())->toBeFalse()
        ->and($github)->toBeInstanceOf(GitHubIssueReporter::class)
        ->and($captcha->verify('token'))->toBeBool();
});
