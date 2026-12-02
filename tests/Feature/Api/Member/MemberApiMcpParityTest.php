<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\ApplicationStatus;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Mcp\Tools\MemberApproveContributionRequestTool;
use App\Features\Contributions\EntryPoints\Mcp\Tools\MemberCancelContributionRequestTool;
use App\Features\Contributions\EntryPoints\Mcp\Tools\MemberListContributionRequestsTool;
use App\Features\Contributions\EntryPoints\Mcp\Tools\MemberRejectContributionRequestTool;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\EntryPoints\Mcp\Tools\MemberCancelMembershipApplicationTool;
use App\Features\Membership\EntryPoints\Mcp\Tools\MemberListMembershipApplicationsTool;
use App\Features\Membership\EntryPoints\Mcp\Tools\MemberSubmitMembershipApplicationTool;
use App\Features\Membership\Models\MembershipApplication;
use App\Models\User;
use App\Platform\Mcp\Servers\MemberServer;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\TestResponse as McpTestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('keeps member api and member mcp contribution request listings aligned', function () {
    [$member, $reviewableInstitution] = memberParityAccessContext('admin');

    $ownInstitution = Institution::factory()->create([
        'name' => 'Member Parity Own Contribution Subject '.Str::ulid(),
        'description' => 'Own request original description.',
        'status' => 'verified',
    ]);

    $reviewer = User::factory()->create();

    $ownRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $ownInstitution->getMorphClass(),
        'entity_id' => $ownInstitution->getKey(),
        'proposer_id' => $member->getKey(),
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'description' => 'Own request proposed description.',
        ],
        'original_data' => [
            'description' => 'Own request original description.',
        ],
    ]);

    $reviewableRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $reviewableInstitution->getMorphClass(),
        'entity_id' => $reviewableInstitution->getKey(),
        'proposer_id' => $reviewer->getKey(),
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'description' => 'Review request proposed description.',
        ],
        'original_data' => [
            'description' => 'Review request original description.',
        ],
    ]);

    Sanctum::actingAs($member);

    $apiResponse = $this->getJson(route('api.client.contributions.index'))
        ->assertOk();

    $mcpResponse = MemberServer::actingAs($member)
        ->tool(MemberListContributionRequestsTool::class)
        ->assertOk();

    expect(memberParityNormalizeContributionRequestListData($apiResponse->json('data') ?? []))
        ->toEqual(memberParityNormalizeContributionRequestListData(memberMcpStructuredContent($mcpResponse)['data'] ?? []))
        ->and(collect($apiResponse->json('data.my_requests') ?? [])->pluck('id')->all())->toContain($ownRequest->getKey())
        ->and(collect($apiResponse->json('data.pending_approvals') ?? [])->pluck('id')->all())->toContain($reviewableRequest->getKey());
});

it('keeps member api and member mcp contribution request actions aligned', function () {
    [$member] = memberParityAccessContext('admin');
    $memberServer = MemberServer::actingAs($member);
    $proposer = User::factory()->create();

    $makeReviewablePair = (fn (string $label, string $originalDescription, string $updatedDescription): array => OwnerContext::withOwner(null, function () use ($label, $originalDescription, $updatedDescription, $member, $proposer): array {
        $apiInstitution = Institution::factory()->create([
            'name' => 'Member Parity '.$label.' Contribution Subject',
            'description' => $originalDescription,
            'status' => 'verified',
        ]);

        $mcpInstitution = Institution::factory()->create([
            'name' => 'Member Parity '.$label.' Contribution Subject',
            'description' => $originalDescription,
            'status' => 'verified',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        addTestMember($apiInstitution, $member, 'admin');
        addTestMember($mcpInstitution, $member, 'admin');

        $apiRequest = ContributionRequest::factory()->create([
            'type' => ContributionRequestType::Update,
            'subject_type' => ContributionSubjectType::Institution,
            'entity_type' => $apiInstitution->getMorphClass(),
            'entity_id' => $apiInstitution->getKey(),
            'proposer_id' => $proposer->getKey(),
            'proposer_note' => 'Member parity proposer note.',
            'status' => ContributionRequestStatus::Pending,
            'proposed_data' => [
                'description' => $updatedDescription,
            ],
            'original_data' => [
                'description' => $originalDescription,
            ],
        ]);

        $mcpRequest = ContributionRequest::factory()->create([
            'type' => ContributionRequestType::Update,
            'subject_type' => ContributionSubjectType::Institution,
            'entity_type' => $mcpInstitution->getMorphClass(),
            'entity_id' => $mcpInstitution->getKey(),
            'proposer_id' => $proposer->getKey(),
            'proposer_note' => 'Member parity proposer note.',
            'status' => ContributionRequestStatus::Pending,
            'proposed_data' => [
                'description' => $updatedDescription,
            ],
            'original_data' => [
                'description' => $originalDescription,
            ],
        ]);

        return [$apiInstitution, $apiRequest, $mcpInstitution, $mcpRequest];
    }));

    [$apiApproveInstitution, $apiApproveRequest, $mcpApproveInstitution, $mcpApproveRequest] = $makeReviewablePair(
        'Approve',
        'Approve request original description.',
        'Approve request proposed description.',
    );

    $apiApproveResponse = $this->postJson(route('api.client.contributions.approve', ['requestId' => $apiApproveRequest->getKey()]), [
        'reviewer_note' => 'Approved through member parity.',
    ])->assertOk();

    $mcpApproveResponse = $memberServer
        ->tool(MemberApproveContributionRequestTool::class, [
            'request_id' => $mcpApproveRequest->getKey(),
            'reviewer_note' => 'Approved through member parity.',
        ])
        ->assertOk();

    expect(memberParityContributionRequestSnapshot($apiApproveResponse->json('data.request') ?? []))
        ->toEqual(memberParityContributionRequestSnapshot(memberMcpStructuredContent($mcpApproveResponse)['data']['request'] ?? []))
        ->and(memberParityPersistedAttribute($apiApproveInstitution, 'description'))->toBe('Approve request proposed description.')
        ->and(memberParityPersistedAttribute($mcpApproveInstitution, 'description'))->toBe('Approve request proposed description.');

    [$apiRejectInstitution, $apiRejectRequest, $mcpRejectInstitution, $mcpRejectRequest] = $makeReviewablePair(
        'Reject',
        'Reject request original description.',
        'Reject request proposed description.',
    );

    $apiRejectResponse = $this->postJson(route('api.client.contributions.reject', ['requestId' => $apiRejectRequest->getKey()]), [
        'reason_code' => 'needs_more_evidence',
        'reviewer_note' => 'Need stronger evidence.',
    ])->assertOk();

    $mcpRejectResponse = $memberServer
        ->tool(MemberRejectContributionRequestTool::class, [
            'request_id' => $mcpRejectRequest->getKey(),
            'reason_code' => 'needs_more_evidence',
            'reviewer_note' => 'Need stronger evidence.',
        ])
        ->assertOk();

    expect(memberParityContributionRequestSnapshot($apiRejectResponse->json('data.request') ?? []))
        ->toEqual(memberParityContributionRequestSnapshot(memberMcpStructuredContent($mcpRejectResponse)['data']['request'] ?? []))
        ->and(memberParityPersistedAttribute($apiRejectInstitution, 'description'))->toBe('Reject request original description.')
        ->and(memberParityPersistedAttribute($mcpRejectInstitution, 'description'))->toBe('Reject request original description.');

    $cancelSubjectName = 'Member Parity Cancel Contribution Subject '.Str::ulid();

    $apiCancelInstitution = Institution::factory()->create([
        'name' => $cancelSubjectName,
        'description' => 'Cancel request original description.',
        'status' => 'verified',
    ]);

    $mcpCancelInstitution = Institution::factory()->create([
        'name' => $cancelSubjectName,
        'description' => 'Cancel request original description.',
        'status' => 'verified',
    ]);

    $apiCancelRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $apiCancelInstitution->getMorphClass(),
        'entity_id' => $apiCancelInstitution->getKey(),
        'proposer_id' => $member->getKey(),
        'proposer_note' => 'Member parity proposer note.',
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'description' => 'Cancel request proposed description.',
        ],
        'original_data' => [
            'description' => 'Cancel request original description.',
        ],
    ]);

    $mcpCancelRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $mcpCancelInstitution->getMorphClass(),
        'entity_id' => $mcpCancelInstitution->getKey(),
        'proposer_id' => $member->getKey(),
        'proposer_note' => 'Member parity proposer note.',
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'description' => 'Cancel request proposed description.',
        ],
        'original_data' => [
            'description' => 'Cancel request original description.',
        ],
    ]);

    $apiCancelResponse = $this->postJson(route('api.client.contributions.cancel', ['requestId' => $apiCancelRequest->getKey()]))
        ->assertOk();

    $mcpCancelResponse = $memberServer
        ->tool(MemberCancelContributionRequestTool::class, [
            'request_id' => $mcpCancelRequest->getKey(),
        ])
        ->assertOk();

    expect(memberParityContributionRequestSnapshot($apiCancelResponse->json('data.request') ?? []))
        ->toEqual(memberParityContributionRequestSnapshot(memberMcpStructuredContent($mcpCancelResponse)['data']['request'] ?? []))
        ->and($apiCancelRequest->fresh()?->status?->value)->toBe('cancelled')
        ->and($mcpCancelRequest->fresh()?->status?->value)->toBe('cancelled');
});

it('keeps member api and member mcp membership claim listings aligned', function () {
    [$member] = memberParityAccessContext('admin');

    $pendingClaimTarget = Institution::factory()->create([
        'name' => 'Member Parity Pending Claim Subject '.Str::ulid(),
        'status' => 'verified',
    ]);

    $cancelledClaimTarget = Institution::factory()->create([
        'name' => 'Member Parity Cancelled Claim Subject '.Str::ulid(),
        'status' => 'verified',
    ]);

    MembershipApplication::factory()
        ->for($pendingClaimTarget, 'subject')
        ->create([
            'applicant_id' => $member->getKey(),
            'status' => ApplicationStatus::Pending,
            'justification' => 'Pending claim justification.',
        ]);

    MembershipApplication::factory()
        ->for($cancelledClaimTarget, 'subject')
        ->create([
            'applicant_id' => $member->getKey(),
            'status' => ApplicationStatus::Cancelled,
            'justification' => 'Cancelled claim justification.',
            'cancelled_at' => now(),
        ]);

    Sanctum::actingAs($member);

    $apiResponse = $this->getJson(route('api.client.membership-applications.index'))
        ->assertOk();

    $mcpResponse = MemberServer::actingAs($member)
        ->tool(MemberListMembershipApplicationsTool::class)
        ->assertOk();

    expect($apiResponse->json('data'))->toEqual(memberMcpStructuredContent($mcpResponse)['data'] ?? []);
});

it('keeps member API and MCP membership application workflows aligned', function () {
    [$member] = memberParityAccessContext('admin');
    $memberServer = MemberServer::actingAs($member);

    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $apiSubmitTarget = Institution::factory()->create([
        'name' => 'Member Parity Claim Submission Subject',
        'status' => 'verified',
    ]);

    $mcpSubmitTarget = Institution::factory()->create([
        'name' => 'Member Parity Claim Submission Subject',
        'status' => 'verified',
    ]);

    $apiSubmitResponse = $this->post(
        route('api.client.membership-applications.store', [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subject' => $apiSubmitTarget->getKey(),
        ]),
        [
            'justification' => 'I help manage this institution.',
            'evidence' => [fakeGeneratedImageUpload('member-parity-claim-evidence.png')],
        ],
        ['Accept' => 'application/json'],
    )->assertCreated();

    $mcpSubmitResponse = $memberServer
        ->tool(MemberSubmitMembershipApplicationTool::class, [
            'subject_type' => MemberSubjectType::Institution->value,
            'subject' => $mcpSubmitTarget->getKey(),
            'justification' => 'I help manage this institution.',
            'evidence' => [memberParityImageDescriptor('member-parity-claim-evidence.png')],
        ])
        ->assertOk();

    [$apiApplication, $mcpApplication] = OwnerContext::withOwner(null, fn (): array => [
        MembershipApplication::query()
            ->where('applicant_id', $member->getKey())
            ->where('subject_id', $apiSubmitTarget->getKey())
            ->latest('created_at')
            ->firstOrFail(),
        MembershipApplication::query()
            ->where('applicant_id', $member->getKey())
            ->where('subject_id', $mcpSubmitTarget->getKey())
            ->latest('created_at')
            ->firstOrFail(),
    ]);

    expect($apiSubmitResponse->json('data.application.status'))
        ->toBe('pending')
        ->and(memberMcpStructuredContent($mcpSubmitResponse)['data']['application']['status'] ?? null)
        ->toBe('pending')
        ->and($apiApplication->getMedia('evidence'))->toHaveCount(1)
        ->and($mcpApplication->getMedia('evidence'))->toHaveCount(1)
        ->and(memberParityPersistedAttribute($apiSubmitTarget, 'status'))->toBe('verified')
        ->and(memberParityPersistedAttribute($mcpSubmitTarget, 'status'))->toBe('verified');

    $apiCancelTarget = Institution::factory()->create([
        'name' => 'Member Parity Claim Cancel Subject',
        'status' => 'verified',
    ]);

    $mcpCancelTarget = Institution::factory()->create([
        'name' => 'Member Parity Claim Cancel Subject',
        'status' => 'verified',
    ]);

    [$apiApplicationToCancel, $mcpApplicationToCancel] = OwnerContext::withOwner(null, fn (): array => [
        MembershipApplication::factory()
            ->for($apiCancelTarget, 'subject')
            ->create([
                'applicant_id' => $member->getKey(),
                'status' => ApplicationStatus::Pending,
                'justification' => 'Cancel membership application justification.',
            ]),
        MembershipApplication::factory()
            ->for($mcpCancelTarget, 'subject')
            ->create([
                'applicant_id' => $member->getKey(),
                'status' => ApplicationStatus::Pending,
                'justification' => 'Cancel membership application justification.',
            ]),
    ]);

    $apiCancelResponse = $this->deleteJson(route('api.client.membership-applications.cancel', ['applicationId' => $apiApplicationToCancel->getKey()]))
        ->assertOk();

    $mcpCancelResponse = $memberServer
        ->tool(MemberCancelMembershipApplicationTool::class, [
            'application_id' => $mcpApplicationToCancel->getKey(),
        ])
        ->assertOk();

    [$apiCancelledApplication, $mcpCancelledApplication] = OwnerContext::withOwner(null, fn (): array => [
        MembershipApplication::query()->findOrFail($apiApplicationToCancel->getKey()),
        MembershipApplication::query()->findOrFail($mcpApplicationToCancel->getKey()),
    ]);

    expect($apiCancelResponse->json('data.application.status'))
        ->toBe('cancelled')
        ->and(memberMcpStructuredContent($mcpCancelResponse)['data']['application']['status'] ?? null)
        ->toBe('cancelled')
        ->and($apiCancelledApplication->status->value)->toBe('cancelled')
        ->and($mcpCancelledApplication->status->value)->toBe('cancelled');
});

function memberParityAccessContext(string $role = 'admin', string $status = 'verified'): array
{
    $institution = Institution::factory()->create([
        'status' => $status,
    ]);

    $member = User::factory()->create([
        'phone' => memberParityPhone(),
        'phone_verified_at' => now(),
    ]);

    addTestMember($institution, $member, $role);

    return [$member, $institution];
}

/**
 * @return array<string, mixed>
 */
function memberMcpStructuredContent(McpTestResponse $response): array
{
    /** @var array<string, mixed> $structuredContent */
    $structuredContent = (fn (): array => $this->response->toArray()['result']['structuredContent'] ?? [])->call($response);

    return $structuredContent;
}

/**
 * @param  array<string, mixed>  $request
 * @return array<string, mixed>
 */
function memberParityContributionRequestSnapshot(array $request): array
{
    return [
        'type' => $request['type'] ?? null,
        'type_label' => $request['type_label'] ?? null,
        'subject_type' => $request['subject_type'] ?? null,
        'subject_label' => $request['subject_label'] ?? null,
        'entity_title' => $request['entity_title'] ?? null,
        'status' => $request['status'] ?? null,
        'status_label' => $request['status_label'] ?? null,
        'reason_code' => memberParityNormalizeOptionalText($request['reason_code'] ?? null),
        'proposer_note' => memberParityNormalizeOptionalText($request['proposer_note'] ?? null),
        'reviewer_note' => memberParityNormalizeOptionalText($request['reviewer_note'] ?? null),
        'changed_fields' => $request['changed_fields'] ?? [],
        'can_cancel' => $request['can_cancel'] ?? null,
        'proposer' => $request['proposer'] ?? null,
        'reviewer' => $request['reviewer'] ?? null,
    ];
}

/**
 * @param  array<string, mixed>  $claim
 * @return array<string, mixed>
 */
function memberParityMembershipApplicationSnapshot(array $claim): array
{
    return [
        'subject_type' => $claim['subject_type'] ?? null,
        'subject_label' => $claim['subject_label'] ?? null,
        'subject_title' => $claim['subject_title'] ?? null,
        'status' => $claim['status'] ?? null,
        'status_label' => $claim['status_label'] ?? null,
        'role_label' => $claim['role_label'] ?? null,
        'justification' => $claim['justification'] ?? null,
        'granted_role' => memberParityNormalizeOptionalText($claim['granted_role'] ?? null),
        'reviewer_note' => memberParityNormalizeOptionalText($claim['reviewer_note'] ?? null),
        'can_cancel' => $claim['can_cancel'] ?? null,
        'reviewer' => $claim['reviewer'] ?? null,
        'evidence_count' => count($claim['evidence'] ?? []),
        'evidence_names' => collect($claim['evidence'] ?? [])->pluck('name')->values()->all(),
    ];
}

/**
 * @param  array<string, mixed>  $subject
 * @return array<string, mixed>
 */
function memberParityMembershipApplicationSubjectSnapshot(array $subject): array
{
    return [
        'subject_label' => $subject['subject_label'] ?? null,
        'subject_title' => $subject['subject_title'] ?? null,
    ];
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function memberParityNormalizeContributionRequestListData(array $data): array
{
    foreach (['my_requests', 'pending_approvals'] as $bucket) {
        if (! isset($data[$bucket]) || ! is_array($data[$bucket])) {
            continue;
        }

        $data[$bucket] = array_map(
            static function (array $request): array {
                unset($request['can_review']);

                $request['reason_code'] = memberParityNormalizeOptionalText($request['reason_code'] ?? null);
                $request['proposer_note'] = memberParityNormalizeOptionalText($request['proposer_note'] ?? null);
                $request['reviewer_note'] = memberParityNormalizeOptionalText($request['reviewer_note'] ?? null);

                return $request;
            },
            $data[$bucket],
        );
    }

    return $data;
}

function memberParityNormalizeOptionalText(mixed $value): ?string
{
    if (! is_string($value)) {
        return null;
    }

    $trimmed = trim($value);

    return $trimmed === '' ? null : $trimmed;
}

function memberParityPersistedAttribute(Model $model, string $column): mixed
{
    return DB::table($model->getTable())
        ->where($model->getKeyName(), $model->getKey())
        ->value($column);
}

/**
 * @return array{filename: string, mime_type: string, content_base64: string}
 */
function memberParityImageDescriptor(string $name): array
{
    $upload = fakeGeneratedImageUpload($name, 640, 480);
    $contents = file_get_contents((string) $upload->getRealPath());

    if (! is_string($contents) || $contents === '') {
        throw new RuntimeException('Unable to create member MCP image descriptor.');
    }

    return [
        'filename' => $name,
        'mime_type' => 'image/png',
        'content_base64' => base64_encode($contents),
    ];
}

function memberParityPhone(): string
{
    return '+6011'.random_int(10000000, 99999999);
}

it('paginates member contribution queues independently and preserves reviewer authorization', function (): void {
    [$member, $institution] = memberParityAccessContext('admin');
    $other = User::factory()->create();
    $unrelated = Institution::factory()->create(['status' => 'verified']);
    $common = [
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'status' => ContributionRequestStatus::Pending,
    ];
    $own = ContributionRequest::factory()->create($common + [
        'entity_id' => $unrelated->getKey(),
        'proposer_id' => $member->getKey(),
    ]);
    $reviewable = ContributionRequest::factory()->create($common + [
        'entity_id' => $institution->getKey(),
        'proposer_id' => $other->getKey(),
    ]);
    ContributionRequest::factory()->create($common + [
        'entity_id' => $unrelated->getKey(),
        'proposer_id' => $other->getKey(),
    ]);
    $server = MemberServer::actingAs($member);

    $first = memberMcpStructuredContent($server->tool(MemberListContributionRequestsTool::class, ['page' => 1, 'per_page' => 1])->assertOk());
    $second = memberMcpStructuredContent($server->tool(MemberListContributionRequestsTool::class, ['page' => 2, 'per_page' => 1])->assertOk());

    expect(array_column($first['data']['my_requests'], 'id'))->toBe([$own->getKey()])
        ->and(array_column($first['data']['pending_approvals'], 'id'))->toBe([$reviewable->getKey()])
        ->and($first['meta']['my_requests']['has_more'])->toBeFalse()
        ->and($first['meta']['pending_approvals']['has_more'])->toBeFalse()
        ->and($second['data']['my_requests'])->toBe([])
        ->and($second['data']['pending_approvals'])->toBe([]);
});

it('paginates membership applications with a stable ordering and account scope', function (): void {
    [$member] = memberParityAccessContext('admin');
    $other = User::factory()->create();
    $applications = collect();

    foreach ([$member, $member, $other] as $applicant) {
        $institution = Institution::factory()->create(['status' => 'verified']);
        $application = OwnerContext::withOwner(null, fn () => MembershipApplication::factory()->create([
            'subject_type' => MemberSubjectType::Institution->value,
            'subject_id' => $institution->getKey(),
            'applicant_id' => $applicant->getKey(),
            'status' => ApplicationStatus::Pending,
            'created_at' => now()->startOfDay(),
        ]));

        if ($applicant->is($member)) {
            $applications->push((string) $application->getKey());
        }
    }

    $expected = $applications->sortDesc()->values()->all();
    $server = MemberServer::actingAs($member);
    $first = memberMcpStructuredContent($server->tool(MemberListMembershipApplicationsTool::class, ['per_page' => 1])->assertOk());
    $second = memberMcpStructuredContent($server->tool(MemberListMembershipApplicationsTool::class, ['page' => 2, 'per_page' => 1])->assertOk());

    expect(array_column($first['data'], 'id'))->toBe([$expected[0]])
        ->and($first['meta']['has_more'])->toBeTrue()
        ->and(array_column($second['data'], 'id'))->toBe([$expected[1]])
        ->and($second['meta']['has_more'])->toBeFalse();
});
