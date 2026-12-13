<?php

use App\Features\Contributions\Api\ContributionRequestReader;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\FeatureServiceProvider as ContributionsServiceProvider;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Contributions\Queries\EloquentContributionRequestReader;
use App\Features\Contributions\Services\ContributionProjectionResolver;
use App\Features\Contributions\Support\ContributionModel;
use App\Features\Contributions\Support\ContributionSubjectModels;
use App\Features\Events\Api\ContributionProjection as EventContributionProjection;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\ContributionProjection as InstitutionContributionProjection;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Api\ContributionProjection as PersonContributionProjection;
use App\Features\Persons\Models\Person;
use App\Features\References\Api\ContributionProjection as ReferenceContributionProjection;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Facades\Storage;

it('declares the owned table literally on the root model', function (): void {
    $model = new ContributionRequest;
    $property = new ReflectionProperty(ContributionRequest::class, 'table');
    $defaults = $property->getDeclaringClass()->getDefaultProperties();

    expect($model->getTable())->toBe('contribution_requests')
        ->and($defaults['table'] ?? null)->toBe('contribution_requests');
});

it('keeps morph aliases stable for the request and subject types', function (): void {
    expect((new ContributionRequest)->getMorphClass())->toBe('contribution_request')
        ->and(MorphModelResolver::resolve('contribution_request'))->toBe(ContributionRequest::class)
        ->and(ContributionModel::modelClass())->toBe(ContributionRequest::class);

    $expected = [
        ContributionSubjectType::Event->value => Event::class,
        ContributionSubjectType::Institution->value => Institution::class,
        ContributionSubjectType::Person->value => Person::class,
        ContributionSubjectType::Reference->value => Reference::class,
    ];

    foreach ($expected as $alias => $class) {
        expect(MorphModelResolver::resolve($alias))->toBe($class)
            ->and($class)->toBe(ContributionSubjectModels::modelClass(ContributionSubjectType::from($alias)));
    }
});

it('preserves stored enum string values', function (): void {
    expect(array_map(static fn (ContributionRequestStatus $status): string => $status->value, ContributionRequestStatus::cases()))
        ->toBe(['pending', 'approved', 'rejected', 'cancelled'])
        ->and(array_map(static fn (ContributionRequestType $type): string => $type->value, ContributionRequestType::cases()))
        ->toBe(['create', 'update'])
        ->and(array_map(static fn (ContributionSubjectType $type): string => $type->value, ContributionSubjectType::cases()))
        ->toBe(['event', 'institution', 'person', 'reference']);
});

it('binds the reader through the feature Api and resolves ownership', function (): void {
    $reader = app(ContributionRequestReader::class);

    expect($reader)->toBeInstanceOf(EloquentContributionRequestReader::class);

    $user = User::factory()->create();
    $other = User::factory()->create();
    $owned = ContributionRequest::factory()->create(['proposer_id' => $user->id]);
    ContributionRequest::factory()->create(['proposer_id' => $other->id]);

    expect($reader->requestIdsForProposer((string) $user->getKey()))->toBe([(string) $owned->id])
        ->and($reader->findRequestIdForProposer((string) $user->getKey(), (string) $owned->id))->toBe((string) $owned->id)
        ->and($reader->findRequestIdForProposer((string) $other->getKey(), (string) $owned->id))->toBeNull()
        ->and($reader->requestIdsForReviewer((string) $user->getKey()))->toBeEmpty();

    $contractFile = new ReflectionClass(ContributionRequestReader::class)->getFileName();
    $implementationFile = new ReflectionClass(EloquentContributionRequestReader::class)->getFileName();

    expect($contractFile)->toEndWith('app/Features/Contributions/Api/ContributionRequestReader.php')
        ->and($implementationFile)->toEndWith('app/Features/Contributions/Queries/EloquentContributionRequestReader.php')
        ->and((string) file_get_contents((string) $implementationFile))->not->toContain(ContributionRequest::class);
});

it('resolves the exact registered contribution projection for each subject', function (): void {
    $resolver = app(ContributionProjectionResolver::class);

    expect($resolver->resolve(ContributionSubjectType::Event->value))->toBeInstanceOf(EventContributionProjection::class)
        ->and($resolver->resolve(ContributionSubjectType::Institution->value))->toBeInstanceOf(InstitutionContributionProjection::class)
        ->and($resolver->resolve(ContributionSubjectType::Person->value))->toBeInstanceOf(PersonContributionProjection::class)
        ->and($resolver->resolve(ContributionSubjectType::Reference->value))->toBeInstanceOf(ReferenceContributionProjection::class);

    app()->instance(EventContributionProjection::class, app(InstitutionContributionProjection::class));

    expect(fn () => $resolver->resolve(ContributionSubjectType::Event->value))
        ->toThrow(RuntimeException::class, 'Contribution projection contract resolved to an unsupported implementation.');
});

it('declares the Contributions feature ownership', function (): void {
    $manifest = json_decode((string) file_get_contents(app_path('Features/Contributions/feature.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest)->toMatchArray(['schema' => 1, 'name' => 'Contributions'])
        ->and($manifest['owns'])->toBe(['store:verified-institution-maps-selections', 'table:contribution_requests'])
        ->and(app()->getLoadedProviders())->toHaveKey(ContributionsServiceProvider::class);
});

it('copies staged media from disk into the target collection', function (): void {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create(['name' => 'Staged Media Institution']);
    $source = fakeGeneratedImageUpload('staged-logo.png', 128, 128);
    Storage::disk('public')->put('holding/staged-logo.png', (string) $source->get());

    app(MediaCollectionSync::class)->syncFromDisk(
        $institution,
        'holding/staged-logo.png',
        'public',
        'logo',
        customProperties: ['contribution_field' => 'cover', 'is_single' => true],
    );

    $media = $institution->refresh()->getFirstMedia('logo');
    $expectedBaseName = App\Platform\Media\MediaFileNamer::resolveBaseNameFromModel($institution);

    expect($media)->not->toBeNull()
        ->and($media?->file_name)->toMatch('/^'.preg_quote($expectedBaseName, '/').'-[0-9a-z]{8}\.png$/')
        ->and($media?->name)->toStartWith('Logo - ')
        ->and($media?->getCustomProperty('collection'))->toBe('logo')
        ->and($media?->getCustomProperty('original_file_name'))->toBe('staged-logo.png')
        ->and($media?->getCustomProperty('contribution_field'))->toBe('cover')
        ->and($media?->getCustomProperty('is_single'))->toBeTrue()
        ->and(Storage::disk('public')->exists('holding/staged-logo.png'))->toBeTrue();
});

it('rejects malformed contribution identifiers without executing UUID predicates', function (): void {
    $reader = app(ContributionRequestReader::class);
    $user = User::factory()->create();
    $id = (string) $user->getKey();

    expect($reader->requestIdsForProposer('invalid'))->toBeEmpty()
        ->and($reader->requestIdsForReviewer('invalid'))->toBeEmpty()
        ->and($reader->findRequestIdForProposer($id, 'invalid'))->toBeNull()
        ->and($reader->pendingRequestIdForProposerAndEntity('invalid', 'institution', $id))->toBeNull()
        ->and($reader->pendingRequestIdForEntity('institution', 'invalid'))->toBeNull();
});
