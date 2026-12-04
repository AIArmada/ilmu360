<?php

use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Api\EventMedia;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\EventMediaService;
use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
});

/**
 * Stage a file on the pending request exactly like the contribution transport.
 *
 * @param  array<string, mixed>  $customProperties
 */
function stageEventMedia(ContributionRequest $request, string $fileName, array $customProperties): Media
{
    Storage::disk('public')->put('staging/'.$fileName, (string) fakeGeneratedImageUpload($fileName)->get());

    return $request->addMediaFromDisk('staging/'.$fileName, 'public')
        ->usingFileName($fileName)
        ->withCustomProperties($customProperties)
        ->toMediaCollection('pending_media');
}

it('binds the event media seam to its platform-backed service', function (): void {
    expect(app(EventMedia::class))->toBeInstanceOf(EventMediaService::class);
});

it('applies staged single and gallery media with the exact platform chain', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->for($institution)->create();

    $oldCover = $event->addMedia(fakeGeneratedImageUpload('old-cover.jpg'))
        ->toMediaCollection('cover');
    $existingGallery = $event->addMedia(fakeGeneratedImageUpload('existing-gallery.jpg'))
        ->toMediaCollection('gallery');

    $request = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => [],
    ]);

    $cover = stageEventMedia($request, 'new-cover.jpg', [
        'contribution_field' => 'cover',
        'is_single' => true,
    ]);
    $poster = stageEventMedia($request, 'new-poster.jpg', [
        'contribution_field' => 'poster',
        'is_single' => true,
    ]);
    $galleryOne = stageEventMedia($request, 'gallery-one.jpg', [
        'contribution_field' => 'gallery',
        'is_single' => false,
    ]);
    $galleryTwo = stageEventMedia($request, 'gallery-two.jpg', [
        'contribution_field' => 'gallery',
        'is_single' => false,
    ]);

    $expectedHashes = collect([$cover, $poster, $galleryOne, $galleryTwo])->mapWithKeys(fn (Media $media): array => [pathinfo($media->file_name, PATHINFO_FILENAME) => hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot()))]);

    app(EventMedia::class)->applyStagedMedia(
        (string) $event->getKey(),
        $request->getMorphClass(),
        (string) $request->getKey(),
        $request->getMedia('pending_media')->map(fn (Media $media): string => (string) $media->getKey())->all(),
    );

    $event->refresh();
    $appliedCover = $event->getFirstMedia('cover');
    $appliedPoster = $event->getFirstMedia('poster');
    $appliedGallery = $event->getMedia('gallery');

    foreach (collect([$appliedCover, $appliedPoster])->concat($appliedGallery)->filter(fn (?Media $media): bool => $media instanceof Media && $expectedHashes->has($media->name)) as $media) {
        expect(hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot())))->toBe($expectedHashes->get($media->name));
    }

    expect($event->getMedia('cover'))->toHaveCount(1)
        ->and($appliedCover)->not->toBeNull()
        ->and($appliedCover?->file_name)->not->toBe($cover->file_name)
        ->and($appliedCover?->name)->toBe(pathinfo($cover->file_name, PATHINFO_FILENAME))
        ->and($appliedCover?->getCustomProperty('collection'))->toBeNull()
        ->and($appliedCover?->getCustomProperty('original_file_name'))->toBeNull()
        ->and($appliedCover?->getCustomProperty('contribution_field'))->toBeNull()
        ->and($appliedCover?->getCustomProperty('is_single'))->toBeNull()
        ->and(Media::query()->whereKey($oldCover->getKey())->exists())->toBeFalse()
        ->and($appliedPoster?->file_name)->not->toBe($poster->file_name)
        ->and($appliedPoster?->name)->toBe(pathinfo($poster->file_name, PATHINFO_FILENAME))
        ->and($appliedPoster?->getCustomProperty('collection'))->toBeNull()
        ->and($appliedPoster?->getCustomProperty('original_file_name'))->toBeNull()
        ->and($appliedPoster?->getCustomProperty('contribution_field'))->toBeNull()
        ->and($appliedGallery)->toHaveCount(3)
        ->and($appliedGallery->pluck('file_name')->all())->toContain($existingGallery->file_name)
        ->and($appliedGallery->pluck('file_name')->all())->not->toContain($galleryOne->file_name, $galleryTwo->file_name)
        ->and($appliedGallery->pluck('name')->all())->toContain(pathinfo($galleryOne->file_name, PATHINFO_FILENAME), pathinfo($galleryTwo->file_name, PATHINFO_FILENAME))
        ->and(Media::query()->whereKey($existingGallery->getKey())->exists())->toBeTrue()
        ->and($request->fresh()->getMedia('pending_media'))->toBeEmpty();
});

it('rejects staged donation QR media that matches no donation channel instead of discarding it', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->for($institution)->create();

    $request = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => [],
    ]);

    $fingerprint = 'sha256:'.hash('sha256', '["ewallet","tng","0912345678",""]');
    $staged = stageEventMedia($request, 'event-qr.png', [
        'contribution_field' => 'donation_qr',
        'donation_fingerprint' => $fingerprint,
        'is_single' => true,
    ]);

    expect(fn () => app(EventMedia::class)->applyStagedMedia(
        (string) $event->getKey(),
        $request->getMorphClass(),
        (string) $request->getKey(),
        [(string) $staged->getKey()],
    ))->toThrow(ValidationException::class)
        ->and($event->refresh()->getMedia('donation_qr'))->toBeEmpty()
        ->and(Media::query()->whereKey($staged->getKey())->exists())->toBeTrue()
        ->and($request->fresh()->getMedia('pending_media'))->toHaveCount(1);
});

it('rejects media staged by a different contribution request', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->for($institution)->create();
    $first = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => [],
    ]);
    $second = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => [],
    ]);
    $file = stageEventMedia($first, 'foreign-cover.jpg', ['contribution_field' => 'cover']);

    expect(fn () => app(EventMedia::class)->applyStagedMedia(
        (string) $event->getKey(),
        $second->getMorphClass(),
        (string) $second->getKey(),
        [(string) $file->getKey()],
    ))->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and(Media::query()->whereKey($file->getKey())->exists())->toBeTrue();
});

it('rolls back all staged media copies when a later collection is unsupported', function (): void {
    $event = Event::factory()->create();
    $original = $event->addMedia(fakeGeneratedImageUpload('original-cover.jpg'))->toMediaCollection('cover');
    $request = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => [],
    ]);
    $replacement = stageEventMedia($request, 'replacement-cover.jpg', ['contribution_field' => 'cover']);
    $invalid = stageEventMedia($request, 'invalid-target.jpg', ['contribution_field' => 'unsupported_collection']);

    expect(fn () => app(EventMedia::class)->applyStagedMedia(
        (string) $event->getKey(),
        $request->getMorphClass(),
        (string) $request->getKey(),
        [(string) $replacement->getKey(), (string) $invalid->getKey()],
    ))->toThrow(ValidationException::class)
        ->and($event->refresh()->getMedia('cover')->pluck('id')->all())->toBe([$original->getKey()])
        ->and($request->refresh()->getMedia('pending_media'))->toHaveCount(2);

    foreach ([$original, $replacement, $invalid] as $media) {
        expect(Storage::disk($media->disk)->exists($media->getPathRelativeToRoot()))->toBeTrue();
    }
});

it('removes copied staged files when an outer approval transaction rolls back', function (): void {
    $event = Event::factory()->create();
    $request = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => [],
    ]);
    $staged = stageEventMedia($request, 'rollback-cover.jpg', ['contribution_field' => 'cover']);
    $copiedPath = null;
    $copiedDisk = null;

    expect(function () use ($event, $request, $staged, &$copiedPath, &$copiedDisk): void {
        DB::transaction(function () use ($event, $request, $staged, &$copiedPath, &$copiedDisk): void {
            app(EventMedia::class)->applyStagedMedia(
                (string) $event->getKey(),
                $request->getMorphClass(),
                (string) $request->getKey(),
                [(string) $staged->getKey()],
            );
            $copy = $event->refresh()->getFirstMedia('cover');
            expect($copy)->not->toBeNull();
            $copiedPath = $copy->getPathRelativeToRoot();
            $copiedDisk = $copy->disk;
            throw new RuntimeException('Rollback approval.');
        });
    })->toThrow(RuntimeException::class, 'Rollback approval.')
        ->and($event->refresh()->getMedia('cover'))->toBeEmpty()
        ->and($request->refresh()->getMedia('pending_media'))->toHaveCount(1)
        ->and(Storage::disk($staged->disk)->exists($staged->getPathRelativeToRoot()))->toBeTrue()
        ->and($copiedPath)->not->toBeNull()
        ->and(Storage::disk($copiedDisk)->exists($copiedPath))->toBeFalse();
});
