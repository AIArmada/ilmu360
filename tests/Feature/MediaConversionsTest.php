<?php

use AIArmada\Persons\Enums\Gender;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Features\Reports\Models\Report;
use App\Platform\Media\MediaFileNamer;
use App\Platform\Media\MediaPathGenerator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\MediaLibrary\Support\FileRemover\FileBaseFileRemover;

beforeEach(function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
});

// ---------------------------------------------------------------
// Event model
// ---------------------------------------------------------------

it('registers media conversions for Event model', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('cover.png', 1600, 900))
        ->toMediaCollection('cover');

    $event->addMedia(fakeGeneratedImageUpload('poster.png', 1200, 800))
        ->toMediaCollection('poster');

    $coverMedia = $event->getFirstMedia('cover');
    $media = $event->getFirstMedia('poster');

    expect($coverMedia)->not->toBeNull()
        ->and($media)->not->toBeNull()
        ->and($event->hasMedia('cover'))->toBeTrue()
        ->and($event->hasMedia('poster'))->toBeTrue();

    $coverConversions = $coverMedia->getMediaConversionNames();
    expect($coverConversions)
        ->toContain('ai_reference')
        ->toContain('card')
        ->toContain('banner')
        ->toContain('thumb');
    $conversions = $media->getMediaConversionNames();
    expect($conversions)->toContain('poster_thumb', 'ai_reference');
});

it('detects portrait poster orientation', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('poster-portrait.png', 800, 1200))
        ->toMediaCollection('poster');

    expect($event->poster_orientation)->toBe('portrait');
});

it('detects landscape poster orientation', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('poster-landscape.png', 1200, 800))
        ->toMediaCollection('poster');

    expect($event->poster_orientation)->toBe('landscape');
});

it('uses the fixed portrait display ratio for event posters', function () {
    $portraitEvent = Event::factory()->create();
    $portraitEvent->addMedia(fakeGeneratedImageUpload('poster-portrait.png', 800, 1200))
        ->toMediaCollection('poster');

    $standardLandscapeEvent = Event::factory()->create();
    $standardLandscapeEvent->addMedia(fakeGeneratedImageUpload('poster-standard.png', 1200, 800))
        ->toMediaCollection('poster');

    $wideLandscapeEvent = Event::factory()->create();
    $wideLandscapeEvent->addMedia(fakeGeneratedImageUpload('poster-wide.png', 1600, 900))
        ->toMediaCollection('poster');

    $squareEvent = Event::factory()->create();
    $squareEvent->addMedia(fakeGeneratedImageUpload('poster-square.png', 1000, 1000))
        ->toMediaCollection('poster');

    expect($portraitEvent->poster_display_aspect_ratio)->toBe('3:4')
        ->and($standardLandscapeEvent->poster_display_aspect_ratio)->toBe('3:4')
        ->and($wideLandscapeEvent->poster_display_aspect_ratio)->toBe('3:4')
        ->and($squareEvent->poster_display_aspect_ratio)->toBe('3:4');
});

it('defines accepted MIME types for Event cover and poster collections', function () {
    $event = Event::factory()->create();

    expect(fn () => $event->addMedia(UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'))
        ->toMediaCollection('cover'))->toThrow(FileUnacceptableForCollection::class)
        ->and(fn () => $event->addMedia(UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'))
            ->toMediaCollection('poster'))->toThrow(FileUnacceptableForCollection::class);
});

it('returns fallback URL when Event has no poster', function () {
    $event = Event::factory()->create();

    $fallbackUrl = $event->getFirstMediaUrl('poster');

    expect($fallbackUrl)->toContain('images/placeholders/event-square-v1.jpg');
});

it('uses thumb conversion in Event card_image_url accessor', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('poster.png', 1200, 800))
        ->toMediaCollection('poster');

    $cardUrl = $event->card_image_url;

    expect($cardUrl)->toContain('poster');
});

it('prefers Event cover over poster in card_image_url accessor', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('poster.png', 1200, 1500))
        ->toMediaCollection('poster');
    $event->addMedia(fakeGeneratedImageUpload('cover.png', 1600, 900))
        ->toMediaCollection('cover');

    expect($event->card_image_url)->toContain('cover');
});

it('resolves the supported aspect ratio for the image used on event cards', function () {
    $coverEvent = Event::factory()->create();
    $coverEvent->addMedia(fakeGeneratedImageUpload('cover.png', 1600, 900))
        ->toMediaCollection('cover');

    $posterEvent = Event::factory()->create();
    $posterEvent->addMedia(fakeGeneratedImageUpload('poster.png', 800, 1200))
        ->toMediaCollection('poster');

    $squareEvent = Event::factory()->create();
    $squareEvent->addMedia(fakeGeneratedImageUpload('poster-square.png', 1000, 1000))
        ->toMediaCollection('poster');

    expect($coverEvent->card_image_aspect_ratio)->toBe('16:9')
        ->and($posterEvent->card_image_aspect_ratio)->toBe('3:4')
        ->and($squareEvent->card_image_aspect_ratio)->toBe('3:4')
        ->and(Event::factory()->create()->card_image_aspect_ratio)->toBe('16:9');
});

it('uses Event cover in recommendation_image_url accessor', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('cover.png', 1600, 900))
        ->toMediaCollection('cover');

    expect($event->recommendation_image_url)->toContain('cover');
});

it('falls back to placeholder in recommendation_image_url accessor when cover is missing', function () {
    $event = Event::factory()->create();

    $event->addMedia(fakeGeneratedImageUpload('poster.png', 1200, 1500))
        ->toMediaCollection('poster');

    expect($event->recommendation_image_url)->toContain('images/placeholders/event-wide-v1.jpg');
});

it('uses institution logo when Event has no poster', function () {
    $institution = Institution::factory()->create();
    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 400, 400))
        ->toMediaCollection('logo');

    $event = Event::factory()->for($institution)->create();

    expect($event->card_image_url)->toContain('logo');
});

it('falls back to placeholder in Event card_image_url when no media exists', function () {
    $event = Event::factory()->create();

    $cardUrl = $event->card_image_url;

    expect($cardUrl)->toContain('images/placeholders/event-wide-v1.jpg');
});

// ---------------------------------------------------------------
// Institution model
// ---------------------------------------------------------------

it('registers media conversions for Institution model', function () {
    $institution = Institution::factory()->create();

    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 400, 400))
        ->toMediaCollection('logo');

    $media = $institution->getFirstMedia('logo');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('thumb');
});

it('returns fallback URL when Institution has no logo', function () {
    $institution = Institution::factory()->create();

    $fallbackUrl = $institution->getFirstMediaUrl('logo');

    expect($fallbackUrl)->toContain('images/placeholders/institution.png');
});

it('rejects non-image files for Institution logo', function () {
    $institution = Institution::factory()->create();

    expect(fn () => $institution->addMedia(UploadedFile::fake()->create('spreadsheet.xlsx', 100, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'))
        ->toMediaCollection('logo'))->toThrow(FileUnacceptableForCollection::class);
});

it('registers media conversions for Institution gallery collection', function () {
    $institution = Institution::factory()->create();

    $institution->addMedia(fakeGeneratedImageUpload('gallery.png', 1200, 800))
        ->toMediaCollection('gallery');

    $media = $institution->getFirstMedia('gallery');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('gallery_thumb');
});

it('uses the institution logo as the public image when no cover exists', function () {
    $institution = Institution::factory()->create();

    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 400, 400))
        ->toMediaCollection('logo');

    expect($institution->public_cover_url)->toBe('')
        ->and($institution->public_logo_url)->toContain('logo')
        ->and($institution->public_logo_url)->toContain('?v=')
        ->and($institution->public_image_url)->toBe($institution->public_logo_url);
});

it('bumps the institution public image version when logo media is updated', function () {
    Carbon::setTestNow(Carbon::create(2026, 1, 1, 10, 0, 0));

    $institution = Institution::factory()->create();

    $institution->addMedia(fakeGeneratedImageUpload('logo.png', 400, 400))
        ->toMediaCollection('logo');

    $initialUrl = $institution->fresh()->public_image_url;

    Carbon::setTestNow(Carbon::create(2026, 1, 1, 10, 5, 0));

    $institution->getFirstMedia('logo')?->touch();

    $updatedUrl = $institution->fresh()->public_image_url;

    Carbon::setTestNow();

    expect($initialUrl)->toContain('?v=')
        ->and($updatedUrl)->toContain('?v=')
        ->and($updatedUrl)->not->toBe($initialUrl);
});

// ---------------------------------------------------------------
// Person model
// ---------------------------------------------------------------

it('registers media conversions for Person model', function () {
    $person = Person::factory()->create();

    $person->addMedia(fakeGeneratedImageUpload('avatar.png', 500, 500))
        ->toMediaCollection('avatar');

    $avatarMedia = $person->getFirstMedia('avatar');

    expect($avatarMedia)->not->toBeNull()
        ->and($avatarMedia->getMediaConversionNames())->toContain('thumb')
        ->and($avatarMedia->getMediaConversionNames())->not->toContain('profile');
});

it('registers media conversions for Person square, gallery, and profile collections', function () {
    $person = Person::factory()->create();

    $person->addMedia(fakeGeneratedImageUpload('square.png', 100, 100))
        ->toMediaCollection('square');
    $person->addMedia(fakeGeneratedImageUpload('gallery.png', 100, 100))
        ->toMediaCollection('gallery');
    $person->addMedia(fakeGeneratedImageUpload('profile.png', 800, 1200))
        ->toMediaCollection('profile');

    $squareMedia = $person->getFirstMedia('square');
    $galleryMedia = $person->getFirstMedia('gallery');
    $profileMedia = $person->getFirstMedia('profile');

    expect($squareMedia)->not->toBeNull()
        ->and($galleryMedia)->not->toBeNull()
        ->and($profileMedia)->not->toBeNull()
        ->and($squareMedia->getMediaConversionNames())->toContain('thumb')
        ->and($galleryMedia->getMediaConversionNames())->toContain('gallery_thumb')
        ->and($profileMedia->getMediaConversionNames())->toContain('profile_thumb');
});

it('returns fallback URL when Person has no avatar', function () {
    $person = Person::factory()->create();

    $fallbackUrl = $person->getFirstMediaUrl('avatar');

    expect($fallbackUrl)->toContain('images/placeholders/person.png');
});

it('returns avatar_url using thumb conversion when media exists', function () {
    $person = Person::factory()->create();

    $person->addMedia(fakeGeneratedImageUpload('avatar.png', 500, 500))
        ->toMediaCollection('avatar');

    $avatarUrl = $person->avatar_url;

    expect($avatarUrl)->not->toBeNull()
        ->toContain('avatar');
});

it('returns public_avatar_url using the thumb conversion when media exists', function () {
    $person = Person::factory()->create();

    $person->addMedia(fakeGeneratedImageUpload('avatar.png', 500, 500))
        ->toMediaCollection('avatar');

    $publicAvatarUrl = $person->public_avatar_url;

    expect($publicAvatarUrl)->not->toBeNull()
        ->and($publicAvatarUrl)->toContain('conversions')
        ->and($publicAvatarUrl)->toContain('thumb');
});

it('registers profile media collection for Person model', function () {
    $person = Person::factory()->create();

    $person->addMedia(fakeGeneratedImageUpload('profile.png', 600, 800))
        ->toMediaCollection('profile');

    $media = $person->getFirstMedia('profile');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('profile_thumb');
});

it('returns a gender-aware portrait fallback when Person has no profile photo', function (Gender $gender, string $asset) {
    $person = Person::factory()->create(['gender' => $gender]);

    expect($person->public_main_url)->toBe(asset($asset));
})->with([
    [Gender::Male, 'images/placeholders/person-male-portrait.webp'],
    [Gender::Female, 'images/placeholders/person-female-portrait.webp'],
]);

it('ignores the avatar when resolving the public portrait url', function () {
    $person = Person::factory()->create(['gender' => Gender::Male]);

    $person->addMedia(fakeGeneratedImageUpload('avatar.png', 500, 500))
        ->toMediaCollection('avatar');

    expect($person->public_main_url)->toBe(asset('images/placeholders/person-male-portrait.webp'));
});

// ---------------------------------------------------------------
// Venue model
// ---------------------------------------------------------------

it('registers media conversions for Venue model', function () {
    $venue = Venue::factory()->create();

    $venue->addMedia(fakeGeneratedImageUpload('cover.png', 1200, 800))
        ->toMediaCollection('cover');

    $media = $venue->getFirstMedia('cover');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('thumb')
        ->and($media->getMediaConversionNames())->toContain('banner');
});

it('returns fallback URL when Venue has no cover image', function () {
    $venue = Venue::factory()->create();

    $fallbackUrl = $venue->getFirstMediaUrl('cover');

    expect($fallbackUrl)->toContain('images/placeholders/venue.png');
});

it('registers main media collection for Venue model', function () {
    $venue = Venue::factory()->create();

    $venue->addMedia(fakeGeneratedImageUpload('main.png', 1200, 800))
        ->toMediaCollection('main');

    $media = $venue->getFirstMedia('main');

    expect($media)->not->toBeNull()
        ->and($venue->hasMedia('main'))->toBeTrue()
        ->and($media->getMediaConversionNames())->toContain('thumb')
        ->and($media->getMediaConversionNames())->toContain('banner');
});

it('returns public_main_url preferring main over cover for Venue', function () {
    $venue = Venue::factory()->create();

    $venue->addMedia(fakeGeneratedImageUpload('main.png', 1200, 800))
        ->toMediaCollection('main');

    $mainUrl = $venue->public_main_url;

    expect($mainUrl)->not->toBeNull()
        ->and($mainUrl)->toContain('main');
});

// ---------------------------------------------------------------
// Series model
// ---------------------------------------------------------------

it('registers media conversions for Series model', function () {
    $series = Series::factory()->create();

    $series->addMedia(fakeGeneratedImageUpload('cover.png', 800, 500))
        ->toMediaCollection('cover');

    $media = $series->getFirstMedia('cover');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('thumb');
});

// ---------------------------------------------------------------
// Reference model
// ---------------------------------------------------------------

it('registers media conversions for Reference model', function () {
    $reference = Reference::factory()->create();

    $reference->addMedia(fakeGeneratedImageUpload('front-cover.png', 400, 560))
        ->toMediaCollection('front_cover');
    $reference->addMedia(fakeGeneratedImageUpload('back-cover.png', 400, 560))
        ->toMediaCollection('back_cover');
    $reference->addMedia(fakeGeneratedImageUpload('gallery.png', 1200, 800))
        ->toMediaCollection('gallery');

    $frontCoverMedia = $reference->getFirstMedia('front_cover');
    $backCoverMedia = $reference->getFirstMedia('back_cover');
    $galleryMedia = $reference->getFirstMedia('gallery');

    expect($frontCoverMedia)->not->toBeNull()
        ->and($backCoverMedia)->not->toBeNull()
        ->and($galleryMedia)->not->toBeNull()
        ->and($frontCoverMedia->getMediaConversionNames())->toContain('thumb')
        ->and($backCoverMedia->getMediaConversionNames())->toContain('thumb')
        ->and($galleryMedia->getMediaConversionNames())->toContain('gallery_thumb');
});

it('keeps only the latest media in Reference single-file cover collections', function () {
    $reference = Reference::factory()->create();

    $firstFrontCover = $reference->addMedia(fakeGeneratedImageUpload('first-front-cover.png', 400, 560))
        ->toMediaCollection('front_cover');
    $reference->refresh();
    $latestFrontCover = $reference->addMedia(fakeGeneratedImageUpload('latest-front-cover.png', 400, 560))
        ->toMediaCollection('front_cover');

    $reference->refresh();
    $firstBackCover = $reference->addMedia(fakeGeneratedImageUpload('first-back-cover.png', 400, 560))
        ->toMediaCollection('back_cover');
    $reference->refresh();
    $latestBackCover = $reference->addMedia(fakeGeneratedImageUpload('latest-back-cover.png', 400, 560))
        ->toMediaCollection('back_cover');

    $freshReference = $reference->fresh();

    expect($freshReference->getMedia('front_cover'))->toHaveCount(1)
        ->and($freshReference->getFirstMedia('front_cover')?->getKey())->toBe($latestFrontCover->getKey())
        ->and($freshReference->getMedia('back_cover'))->toHaveCount(1)
        ->and($freshReference->getFirstMedia('back_cover')?->getKey())->toBe($latestBackCover->getKey())
        ->and($firstFrontCover->fresh())->toBeNull()
        ->and($firstBackCover->fresh())->toBeNull();
});

it('rejects non-image files for Reference media collections', function () {
    $reference = Reference::factory()->create();

    foreach (['front_cover', 'back_cover', 'gallery'] as $collection) {
        expect(fn () => $reference->addMedia(UploadedFile::fake()->create("document-{$collection}.pdf", 100, 'application/pdf'))
            ->toMediaCollection($collection))->toThrow(FileUnacceptableForCollection::class);
    }
});

// ---------------------------------------------------------------
// Report model
// ---------------------------------------------------------------

it('registers media conversions for Report model', function () {
    $report = Report::factory()->create();

    $report->addMedia(fakeGeneratedImageUpload('evidence.png', 800, 600))
        ->toMediaCollection('evidence');

    $media = $report->getFirstMedia('evidence');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('thumb');
});

it('registers media conversions for MembershipApplication model', function () {
    $claim = MembershipApplication::factory()->create();

    $claim->addMedia(fakeGeneratedImageUpload('claim-evidence.png', 800, 600))
        ->toMediaCollection('evidence');

    $media = $claim->getFirstMedia('evidence');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('thumb');
});

it('accepts PDF files for Report evidence', function () {
    $report = Report::factory()->create();

    // Create a real temporary PDF file so MIME detection works correctly
    $pdfPath = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($pdfPath, '%PDF-1.4 test content');

    $report->addMedia($pdfPath)
        ->usingFileName('document.pdf')
        ->toMediaCollection('evidence');

    expect($report->hasMedia('evidence'))->toBeTrue();
});

// ---------------------------------------------------------------
// DonationChannel model
// ---------------------------------------------------------------

it('registers media conversions for DonationChannel model', function () {
    $channel = DonationChannel::factory()->create();

    $channel->addMedia(fakeGeneratedImageUpload('qr.png', 300, 300))
        ->toMediaCollection('qr');

    $media = $channel->getFirstMedia('qr');

    expect($media)->not->toBeNull()
        ->and($media->getMediaConversionNames())->toContain('thumb');
});

// ---------------------------------------------------------------
// Cross-cutting media library config
// ---------------------------------------------------------------

it('has lazy loading set as default in media library config', function () {
    expect(config('media-library.default_loading_attribute_value'))->toBe('lazy');
});

it('uses custom path generator', function () {
    expect(config('media-library.path_generator'))->toBe(MediaPathGenerator::class);
});

it('keeps morph aliases stable in media paths', function () {
    $institution = Institution::factory()->create();
    $institutionMedia = $institution->addMedia(fakeGeneratedImageUpload('logo.png', 800, 800))
        ->toMediaCollection('logo');

    $event = Event::factory()->create();
    $eventMedia = $event->addMedia(fakeGeneratedImageUpload('cover.png', 1600, 900))
        ->toMediaCollection('cover');

    $pathGenerator = new MediaPathGenerator;
    $institutionShard = substr((string) $institution->getKey(), 0, 4);
    $eventShard = substr((string) $event->getKey(), 0, 4);

    expect($institutionMedia->model_type)->toBe('institution')
        ->and($eventMedia->model_type)->toBe('event')
        ->and($pathGenerator->getPath($institutionMedia))
        ->toBe("institutions/{$institutionShard}/{$institution->getKey()}/logo/")
        ->and($pathGenerator->getPath($eventMedia))
        ->toBe("events/{$eventShard}/{$event->getKey()}/cover/");
});

it('uses custom file namer', function () {
    expect(config('media-library.file_namer'))->toBe(MediaFileNamer::class);
});

it('uses file-based media remover strategy for shared directories', function () {
    expect(config('media-library.file_remover_class'))
        ->toBe(FileBaseFileRemover::class);
});

it('enables media url versioning for cache busting', function () {
    expect(config('media-library.version_urls'))->toBeTrue();
});

it('configures immutable cache control headers for remote s3 media uploads', function () {
    expect(config('media-library.remote.extra_headers.CacheControl'))
        ->toBe('public, max-age=31536000, immutable');
});

it('disables inline RichEditor file attachments globally so uploads cannot bypass Spatie Media Library', function () {
    $editor = Filament\Forms\Components\RichEditor::make('description');
    $livewire = new class extends Livewire\Component implements Filament\Schemas\Contracts\HasSchemas
    {
        use Filament\Schemas\Concerns\InteractsWithSchemas;
    };

    $editor->container(Filament\Schemas\Schema::make($livewire));

    expect($editor->hasToolbarButton('attachFiles'))->toBeFalse()
        ->and($editor->hasFileAttachmentsByDefault())->toBeFalse();
});

it('generates canonical lowercase kebab-case storage filenames with safe fallbacks', function () {
    $event = Event::factory()->create(['slug' => str_repeat('kuliah-maghrib-', 8)]);
    $longFileName = MediaFileNamer::generateStorageFileName($event, 'JPG');

    expect($longFileName)
        ->toMatch('/^[a-z0-9-]+-[0-9a-z]{8}\.jpg$/')
        ->not->toContain('--');

    $basePart = preg_replace('/-[0-9a-z]{8}\.jpg$/', '', $longFileName);
    expect(strlen((string) $basePart))->toBeLessThanOrEqual(80);

    $symbolOnlyChannel = DonationChannel::factory()->make([
        'label' => '🕌✨',
    ]);
    expect(MediaFileNamer::resolveBaseNameFromModel($symbolOnlyChannel))->toBe('donation-channel');

    $report = Report::factory()->make();
    expect(MediaFileNamer::resolveBaseNameFromModel($report))->toBe('report');
});

it('normalizes filenames when syncing media from disk without an explicit filename', function () {
    $event = Event::factory()->create(['slug' => 'kuliah-subuh']);
    Storage::disk('public')->put('tmp/IMG_9999.JPG', (string) fakeGeneratedImageUpload('cover.jpg')->get());

    app(App\Platform\Media\MediaCollectionSync::class)->syncFromDisk(
        $event,
        'tmp/IMG_9999.JPG',
        'public',
        'cover',
    );

    $media = $event->fresh()->getFirstMedia('cover');

    expect($media)->not->toBeNull()
        ->and($media?->file_name)->toMatch('/^kuliah-subuh-[0-9a-z]{8}\.jpg$/')
        ->and($media?->getCustomProperty('original_file_name'))->toBe('IMG_9999.JPG');
});

it('renames staged contribution donation QR media to the target DonationChannel on approval', function () {
    $institution = Institution::factory()->create();
    $channel = DonationChannel::factory()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->getKey(),
        'method' => 'ewallet',
        'ewallet_provider' => 'tng',
        'ewallet_handle' => '0123456789',
        'ewallet_qr_payload' => null,
        'label' => 'Tabung Masjid',
    ]);

    $workflow = app(App\Features\DonationChannels\Api\DonationQrWorkflow::class);
    $fingerprint = $workflow->donationChannelFingerprint([
        'method' => 'ewallet',
        'ewallet_provider' => 'tng',
        'ewallet_handle' => '0123456789',
        'ewallet_qr_payload' => null,
    ]);

    $request = App\Features\Contributions\Models\ContributionRequest::factory()->create([
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->getKey(),
    ]);

    $staged = $request->addMediaFromString((string) fakeGeneratedImageUpload('qr.png')->get())
        ->usingFileName('contribution-request-01jxab3k.png')
        ->withCustomProperties([
            'contribution_field' => 'donation_qr',
            'donation_fingerprint' => $fingerprint,
            'original_file_name' => 'duitnow-qr.png',
        ])
        ->toMediaCollection('pending_media');

    $filesBefore = Storage::disk('public')->allFiles();

    expect(fn () => DB::transaction(function () use ($workflow, $institution, $staged): void {
        $workflow->attachStagedDonationQr(
            $institution->getMorphClass(),
            (string) $institution->getKey(),
            (string) $staged->getKey(),
        );

        throw new RuntimeException('Approval failed after copying the QR.');
    }))->toThrow(RuntimeException::class, 'Approval failed after copying the QR.')
        ->and($channel->fresh()->getFirstMedia('qr'))->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe($filesBefore);

    $workflow->attachStagedDonationQr(
        $institution->getMorphClass(),
        (string) $institution->getKey(),
        (string) $staged->getKey(),
    );

    $qrMedia = $channel->fresh()->getFirstMedia('qr');

    expect($qrMedia)->not->toBeNull()
        ->and($qrMedia?->file_name)->toMatch('/^tabung-masjid-[0-9a-z]{8}\.png$/')
        ->and($qrMedia?->getCustomProperty('original_file_name'))->toBe('duitnow-qr.png')
        ->and($qrMedia?->getCustomProperty('collection'))->toBe('qr');
});

it('attaches staged donation QR media to an iban-only bank channel', function () {
    $institution = Institution::factory()->create();
    $channel = DonationChannel::factory()->bankAccount()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'label' => 'Dana Masjid',
        'currency' => 'MYR',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => null,
        'iban' => 'GB82WEST12345698765432',
    ]);

    $workflow = app(App\Features\DonationChannels\Api\DonationQrWorkflow::class);
    $fingerprint = $workflow->donationChannelFingerprint([
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'account_number' => null,
        'iban' => 'GB82WEST12345698765432',
    ]);

    $request = App\Features\Contributions\Models\ContributionRequest::factory()->create([
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => (string) $institution->getKey(),
    ]);

    $staged = $request->addMediaFromString((string) fakeGeneratedImageUpload('qr.png')->get())
        ->usingFileName('contribution-request-iban.png')
        ->withCustomProperties([
            'contribution_field' => 'donation_qr',
            'donation_fingerprint' => $fingerprint,
            'original_file_name' => 'iban-qr.png',
        ])
        ->toMediaCollection('pending_media');

    $workflow->attachStagedDonationQr(
        $institution->getMorphClass(),
        (string) $institution->getKey(),
        (string) $staged->getKey(),
    );

    expect($fingerprint)->not->toBeNull()
        ->and($channel->fresh()->getFirstMedia('qr'))->not->toBeNull();
});

it('uses direct public CDN URLs for public S3 media when AWS_URL is configured and keeps private S3 media temporary', function () {
    $event = Event::factory()->create(['slug' => 'majlis-ilmu']);
    $media = $event->addMedia(fakeGeneratedImageUpload('cover.png', 1600, 900))
        ->toMediaCollection('cover');

    $media->disk = 's3';

    $generator = new class(config()) extends App\Platform\Media\MediaUrlGenerator
    {
        public function exposeShouldUseTemporaryUrl(): bool
        {
            return $this->shouldUseTemporaryUrl();
        }
    };
    $generator->setMedia($media);

    // 1. Public S3 with AWS_URL configured -> direct CDN URL (no temporary URL)
    config()->set('media-library.s3_use_temporary_urls');
    config()->set('filesystems.disks.s3.visibility');
    config()->set('filesystems.disks.s3.url', 'https://cdn.ilmu360.com');
    expect($generator->exposeShouldUseTemporaryUrl())->toBeFalse();

    // 2. Public S3 without AWS_URL -> falls back to temporary presigned URL
    config()->set('filesystems.disks.s3.url');
    expect($generator->exposeShouldUseTemporaryUrl())->toBeTrue();

    // 3. Explicit override via MEDIA_S3_USE_TEMPORARY_URLS=false -> direct URL even without AWS_URL
    config()->set('media-library.s3_use_temporary_urls', false);
    expect($generator->exposeShouldUseTemporaryUrl())->toBeFalse();

    // 4. Explicit override via MEDIA_S3_USE_TEMPORARY_URLS=true -> temporary URL even with AWS_URL
    config()->set('filesystems.disks.s3.url', 'https://cdn.ilmu360.com');
    config()->set('media-library.s3_use_temporary_urls', true);
    expect($generator->exposeShouldUseTemporaryUrl())->toBeTrue();

    // 5. Private S3 disk -> ALWAYS temporary even when override is false and url is set
    config()->set('media-library.s3_use_temporary_urls', false);
    config()->set('filesystems.disks.s3.visibility', 'private');
    expect($generator->exposeShouldUseTemporaryUrl())->toBeTrue();
});

it('signs and caches private media using the same positive lifetime', function (): void {
    $this->travelTo(Carbon::parse('2026-06-01 00:00:00', 'UTC'));
    config()->set('filesystems.disks.s3.visibility', 'private');
    config()->set('media-library.temporary_url_default_lifetime', 0);

    $media = new Spatie\MediaLibrary\MediaCollections\Models\Media;
    $media->forceFill(['id' => (string) str()->uuid(), 'disk' => 's3']);
    $generator = Mockery::mock(App\Platform\Media\MediaUrlGenerator::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $generator->setMedia($media);
    $generator->shouldReceive('mediaFileIsMissing')->andReturn(false);
    $generator->shouldReceive('getTemporaryUrl')->andReturnUsing(static fn (DateTimeInterface $expires): string => 'https://example.test/media?expires='.$expires->getTimestamp());

    $first = $generator->getUrl();
    expect($first)->toBe('https://example.test/media?expires='.now()->addMinute()->getTimestamp())
        ->and($generator->getUrl())->toBe($first);

    $this->travel(31)->seconds();
    expect($generator->getUrl())->not->toBe($first);

    config()->set('media-library.temporary_url_default_lifetime', 5);
    $longer = $generator->getUrl();
    expect($longer)->toBe('https://example.test/media?expires='.now()->addMinutes(5)->getTimestamp());
    config()->set('media-library.temporary_url_default_lifetime', 2);
    expect($generator->getUrl())->toBe('https://example.test/media?expires='.now()->addMinutes(2)->getTimestamp());
});
