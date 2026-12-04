<?php

use App\Features\Institutions\Models\Institution;
use App\Platform\Media\MediaCollectionSync;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
});

it('clears one collection without touching other collections', function (): void {
    $institution = Institution::factory()->create(['name' => 'Clear Media Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 800, 800))->toMediaCollection('logo');
    $institution->addMedia(fakeGeneratedImageUpload('gallery.png', 1200, 800))->toMediaCollection('gallery');

    app(MediaCollectionSync::class)->clearCollection($institution, 'gallery');

    expect($institution->refresh()->getMedia('gallery'))->toBeEmpty()
        ->and($institution->getMedia('logo'))->toHaveCount(1);
});

it('keeps existing media when a single sync receives no upload', function (): void {
    $institution = Institution::factory()->create(['name' => 'No Upload Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 800, 800))->toMediaCollection('logo');

    app(MediaCollectionSync::class)->syncSingle($institution, null, 'logo');

    expect($institution->refresh()->getMedia('logo'))->toHaveCount(1);
});

it('replaces a single collection file with slug naming and custom properties', function (): void {
    $institution = Institution::factory()->create(['name' => 'Single Media Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('old-logo.png', 800, 800))->toMediaCollection('logo');

    app(MediaCollectionSync::class)->syncSingle(
        $institution,
        fakeGeneratedImageUpload('new-logo.png', 900, 900),
        'logo',
    );

    $media = $institution->refresh()->getFirstMedia('logo');

    expect($institution->getMedia('logo'))->toHaveCount(1)
        ->and($media)->not->toBeNull()
        ->and($media?->file_name)->toStartWith($institution->slug.'-')
        ->and($media?->file_name)->toMatch('/-[a-z0-9]{8}\.png$/')
        ->and($media?->name)->toStartWith('Logo - ')
        ->and($media?->getCustomProperty('collection'))->toBe('logo')
        ->and($media?->getCustomProperty('original_file_name'))->toBe('new-logo.png');
});

it('appends multiple files by default', function (): void {
    $institution = Institution::factory()->create(['name' => 'Append Media Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('one.png', 1200, 800))->toMediaCollection('gallery');

    app(MediaCollectionSync::class)->syncMultiple($institution, [
        fakeGeneratedImageUpload('two.png', 1200, 800),
        fakeGeneratedImageUpload('three.png', 1200, 800),
    ], 'gallery');

    expect($institution->refresh()->getMedia('gallery'))->toHaveCount(3);
});

it('replaces multiple files when requested', function (): void {
    $institution = Institution::factory()->create(['name' => 'Replace Media Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('one.png', 1200, 800))->toMediaCollection('gallery');
    $institution->addMedia(fakeGeneratedImageUpload('two.png', 1200, 800))->toMediaCollection('gallery');

    app(MediaCollectionSync::class)->syncMultiple($institution, [
        fakeGeneratedImageUpload('three.png', 1200, 800),
    ], 'gallery', replace: true);

    expect($institution->refresh()->getMedia('gallery'))->toHaveCount(1);
});

it('keeps the existing single file when a rejected replacement fails', function (): void {
    $institution = Institution::factory()->create(['name' => 'Failed Single Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 800, 800))->toMediaCollection('logo');

    expect(fn () => app(MediaCollectionSync::class)->syncSingle(
        $institution,
        UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
        'logo',
    ))->toThrow(FileUnacceptableForCollection::class)
        ->and($institution->refresh()->getMedia('logo'))->toHaveCount(1);
});

it('keeps the existing gallery when a later replacement file fails', function (): void {
    $institution = Institution::factory()->create(['name' => 'Partial Multiple Institution']);
    $institution->addMedia(fakeGeneratedImageUpload('existing.png', 1200, 800))->toMediaCollection('gallery');

    expect(fn () => app(MediaCollectionSync::class)->syncMultiple($institution, [
        fakeGeneratedImageUpload('accepted.png', 1200, 800),
        UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
    ], 'gallery', replace: true))->toThrow(FileUnacceptableForCollection::class)
        ->and($institution->refresh()->getMedia('gallery'))->toHaveCount(1);
});

it('keeps media files when a rolled-back transaction restores the media row', function (): void {
    $institution = Institution::factory()->create(['name' => 'Deferred Removal Institution']);
    $media = $institution->addMedia(fakeGeneratedImageUpload('deferred.png', 800, 800))->toMediaCollection('logo');
    $path = $media->getPathRelativeToRoot();

    try {
        DB::transaction(function () use ($media): void {
            $media->delete();

            throw new RuntimeException('Rollback after media delete.');
        });
    } catch (RuntimeException) {
        // Expected: the transaction rolls back and restores the media row.
    }

    expect(Storage::disk($media->disk)->exists($path))->toBeTrue()
        ->and(Media::query()->whereKey($media->getKey())->exists())->toBeTrue();
});

it('removes newly synchronized files when their surrounding transaction rolls back', function (): void {
    $institution = Institution::factory()->create(['name' => 'Rollback New Gallery']);
    $sync = app(MediaCollectionSync::class);
    $path = null;
    expect(function () use ($institution, $sync, &$path): void {
        DB::transaction(function () use ($institution, $sync, &$path): void {
            $sync->syncMultiple($institution, [fakeGeneratedImageUpload('new.png', 800, 800)], 'gallery');
            $media = $institution->fresh()->getFirstMedia('gallery');
            $path = $media->getPathRelativeToRoot();

            expect(Storage::disk($media->disk)->exists($path))->toBeTrue();

            throw new RuntimeException('Rollback gallery sync.');
        });
    })->toThrow(RuntimeException::class, 'Rollback gallery sync.')
        ->and($path)->not->toBeNull()
        ->and(Storage::disk('public')->exists($path))->toBeFalse()
        ->and($institution->fresh()->getMedia('gallery'))->toBeEmpty();
});

it('removes a directly stored single file when its transaction rolls back', function (): void {
    $institution = Institution::factory()->create();
    $sync = app(MediaCollectionSync::class);
    $path = null;

    expect(function () use ($institution, $sync, &$path): void {
        DB::transaction(function () use ($institution, $sync, &$path): void {
            $media = $sync->storeSingle($institution, fakeGeneratedImageUpload('rollback.png', 800, 800), 'logo');
            $path = $media->getPathRelativeToRoot();
            expect(Storage::disk($media->disk)->exists($path))->toBeTrue();

            throw new RuntimeException('Rollback single store.');
        });
    })->toThrow(RuntimeException::class, 'Rollback single store.')
        ->and($path)->not->toBeNull()
        ->and(Storage::disk('public')->exists($path))->toBeFalse()
        ->and($institution->fresh()->getMedia('logo'))->toBeEmpty();
});

it('cleans only the actual new media after a failed write and keeps committed files', function (): void {
    $institution = Institution::factory()->create();
    $existing = $institution->addMedia(fakeGeneratedImageUpload('old.png', 800, 800))->toMediaCollection('gallery');
    $existingPath = $existing->getPathRelativeToRoot();
    $newPath = null;

    expect(function () use ($institution, &$newPath): void {
        app(MediaCollectionSync::class)->cleanUpFailedWrites($institution, function () use ($institution, &$newPath): void {
            $new = $institution->addMedia(fakeGeneratedImageUpload('new.png', 800, 800))->toMediaCollection('gallery');
            $newPath = $new->getPathRelativeToRoot();
            throw new RuntimeException('failed media write');
        });
    })->toThrow(RuntimeException::class, 'failed media write')
        ->and($newPath)->not->toBeNull()
        ->and(Storage::disk('public')->exists($newPath))->toBeFalse()
        ->and(Storage::disk('public')->exists($existingPath))->toBeTrue()
        ->and($institution->fresh()->getMedia('gallery'))->toHaveCount(1);
});

it('keeps the last staged single replacement when several target the same collection', function (): void {
    $holding = Institution::factory()->create();
    $target = Institution::factory()->create();
    $target->addMedia(fakeGeneratedImageUpload('old.png', 800, 800))->toMediaCollection('logo');
    $first = $holding->addMedia(fakeGeneratedImageUpload('first.png', 800, 800))
        ->withCustomProperties(['contribution_field' => 'logo', 'is_single' => true])
        ->toMediaCollection('gallery');
    $second = $holding->addMedia(fakeGeneratedImageUpload('second.png', 1000, 1000))
        ->withCustomProperties(['contribution_field' => 'logo', 'is_single' => true])
        ->toMediaCollection('gallery');
    $expected = Storage::disk($second->disk)->get($second->getPathRelativeToRoot());

    app(MediaCollectionSync::class)->applyStagedMedia($target, [$first, $second]);

    $remaining = $target->fresh()->getMedia('logo');
    expect($remaining)->toHaveCount(1)
        ->and($holding->fresh()->getMedia('gallery'))->toBeEmpty();
    $media = $remaining->first();
    expect(Storage::disk($media->disk)->get($media->getPathRelativeToRoot()))->toBe($expected);
});

it('rolls back an applied staged replacement when a later collection is unsupported', function (): void {
    $holding = Institution::factory()->create();
    $target = Institution::factory()->create();
    $original = $target->addMedia(fakeGeneratedImageUpload('old.png', 800, 800))->toMediaCollection('logo');
    $first = $holding->addMedia(fakeGeneratedImageUpload('first.png', 800, 800))
        ->withCustomProperties(['contribution_field' => 'logo', 'is_single' => true])
        ->toMediaCollection('gallery');
    $second = $holding->addMedia(fakeGeneratedImageUpload('second.png', 800, 800))
        ->withCustomProperties(['contribution_field' => 'not-a-collection', 'is_single' => true])
        ->toMediaCollection('gallery');

    expect(fn () => app(MediaCollectionSync::class)->applyStagedMedia($target, [$first, $second]))
        ->toThrow(ValidationException::class)
        ->and($target->fresh()->getMedia('logo')->pluck('id')->all())->toBe([$original->getKey()])
        ->and($holding->fresh()->getMedia('gallery'))->toHaveCount(2);
    Storage::disk($original->disk)->assertExists($original->getPathRelativeToRoot());
    Storage::disk($first->disk)->assertExists($first->getPathRelativeToRoot());
    Storage::disk($second->disk)->assertExists($second->getPathRelativeToRoot());
});

it('rejects non-upload gallery replacement entries without deleting committed media', function (): void {
    $institution = Institution::factory()->create();
    $media = $institution->addMedia(fakeGeneratedImageUpload('existing.png', 800, 800))->toMediaCollection('gallery');

    foreach ([['invalid'], [null], [fakeGeneratedImageUpload('new.png', 800, 800), 'invalid']] as $files) {
        expect(fn () => app(MediaCollectionSync::class)->syncMultiple($institution, $files, 'gallery', replace: true))
            ->toThrow(ValidationException::class)
            ->and($institution->fresh()->getMedia('gallery')->pluck('id')->all())->toBe([$media->getKey()]);
    }

    Storage::disk($media->disk)->assertExists($media->getPathRelativeToRoot());
});
