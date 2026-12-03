<?php

use App\Features\Ai\Services\AiCostResolver;
use App\Features\Events\Api\EventMediaExtractionSource;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Persistence\EventMediaExtractionCacheStore;
use App\Features\Events\Services\EventMediaExtractionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    config()->set('ai.providers.openai.key', 'test-key');
    config()->set('ai.features.event_media_extraction.model', 'gpt-6.1-sol');
    config()->set('ai.features.event_media_extraction.maximum_cost_usd', 0.5);
});

function sourceForEventMediaExtraction(UploadedFile $file): EventMediaExtractionSource
{
    $content = $file->get();

    if (! is_string($content)) {
        throw new RuntimeException('The uploaded event media could not be read.');
    }

    return new EventMediaExtractionSource(
        content: $content,
        mimeType: (string) $file->getMimeType(),
        fileName: $file->getClientOriginalName(),
    );
}

/**
 * @return array<string, mixed>
 */
function fakeOpenAiExtractionResponse(): array
{
    return [
        'id' => 'resp_test',
        'model' => 'gpt-6.1-sol',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'status' => 'completed',
                'content' => [
                    [
                        'type' => 'output_text',
                        'text' => json_encode([
                            'title' => 'Majlis Ilmu',
                            'event_date' => '2026-11-10',
                        ]),
                    ],
                ],
            ],
        ],
        'usage' => [
            'input_tokens' => 100,
            'output_tokens' => 50,
        ],
    ];
}

it('sends livewire image uploads with the detected mime type', function () {
    Http::fake([
        'api.openai.com/*' => function () {
            expect(DB::transactionLevel())->toBe(0)
                ->and(DB::table('ai_budget_reservations')->sole()->invocation_id)->not->toBeNull();

            return Http::response(fakeOpenAiExtractionResponse());
        },
    ]);

    $component = Livewire::test(Create::class)
        ->set('event_source_attachment', UploadedFile::fake()->image('poster.jpg', 1200, 1600));

    /** @var UploadedFile $file */
    $file = $component->get('event_source_attachment');

    // Livewire temporary uploads report a generic client mime type even for
    // real images; the AI SDK must use the sniffed mime type instead.
    expect($file->getClientMimeType())->toBe('application/octet-stream')
        ->and($file->getMimeType())->toBe('image/jpeg');

    $payload = app(EventMediaExtractionService::class)
        ->extract(sourceForEventMediaExtraction($file))
        ->toArray();

    expect($payload['title'])->toBe('Majlis Ilmu')
        ->and(DB::table('ai_budget_reservations')->sole()->provider_request_id)->toBe('resp_test');

    $request = Http::recorded()[0][0] ?? null;

    expect($request)->not->toBeNull()
        ->and($request->data()['max_output_tokens'])->toBe(4096);

    $content = $request->data()['input'][1]['content'] ?? [];

    expect($content[1]['type'] ?? null)->toBe('input_image')
        ->and($content[1]['image_url'] ?? '')->toStartWith('data:image/jpeg;base64,');
});

it('sends livewire pdf uploads with the detected mime type', function () {
    Http::fake([
        'api.openai.com/*' => Http::response(fakeOpenAiExtractionResponse()),
    ]);

    $component = Livewire::test(Create::class)
        ->set('event_source_attachment', UploadedFile::fake()->createWithContent(
            'poster.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF",
        ));

    /** @var UploadedFile $file */
    $file = $component->get('event_source_attachment');

    expect($file->getMimeType())->toBe('application/pdf');

    app(EventMediaExtractionService::class)->extract(sourceForEventMediaExtraction($file));

    $request = Http::recorded()[0][0] ?? null;

    expect($request)->not->toBeNull();

    $content = $request->data()['input'][1]['content'] ?? [];

    expect($content[1]['type'] ?? null)->toBe('input_file')
        ->and($content[1]['file_data'] ?? '')->toStartWith('data:application/pdf;base64,');
});

it('rejects oversized extraction sources before invoking the provider', function (): void {
    Http::fake();
    config()->set('ai.features.event_media_extraction.max_bytes', 16);

    expect(fn () => app(EventMediaExtractionService::class)->extract(
        new EventMediaExtractionSource('%PDF-'.str_repeat('x', 100), 'application/pdf', 'large.pdf'),
    ))->toThrow(RuntimeException::class, 'AI media extraction source exceeds the permitted size or is empty.');

    Http::assertNothingSent();
});

it('reuses an extraction only for the same authenticated account and model', function (): void {
    config()->set('ai.features.event_media_extraction.model', 'gpt-6.1-sol');
    Http::fake(['api.openai.com/*' => fn () => Http::response(array_replace(fakeOpenAiExtractionResponse(), ['id' => 'resp_'.Str::uuid()]))]);
    $source = sourceForEventMediaExtraction(UploadedFile::fake()->image('poster.jpg', 120, 160));
    $this->actingAs(App\Models\User::factory()->create());

    $service = app(EventMediaExtractionService::class);
    expect($service->extract($source)->toArray())->toBe($service->extract($source)->toArray());
    Http::assertSentCount(1);

    $this->actingAs(App\Models\User::factory()->create());
    $service->extract($source);
    Http::assertSentCount(2);
});

it('does not call an AI provider without a configured maximum exposure', function (): void {
    Http::fake();
    config()->set('ai.features.event_media_extraction.maximum_cost_usd');

    expect(fn () => app(EventMediaExtractionService::class)->extract(
        sourceForEventMediaExtraction(UploadedFile::fake()->image('poster.jpg', 120, 160)),
    ))->toThrow(RuntimeException::class, 'AI media extraction requires an explicit provider, model and verified maximum request cost.');

    Http::assertNothingSent();
});

it('reserves the configured maximum exposure rather than the expected cost', function (): void {
    Http::fake();
    config()->set('ai.budget.monthly_limit_usd', 0.2);

    expect(fn () => app(EventMediaExtractionService::class)->extract(
        sourceForEventMediaExtraction(UploadedFile::fake()->image('poster.jpg', 120, 160)),
    ))->toThrow(RuntimeException::class, 'monthly_budget_exceeded');

    Http::assertNothingSent();
});

it('prevents duplicate paid extractions while an identical cache fill is active', function (): void {
    config()->set('cache.default', 'array');
    $cache = app(EventMediaExtractionCacheStore::class);
    $identity = 'concurrent-extraction';
    $lock = Cache::lock('event-media-extraction:'.$identity.':fill', 600);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => $cache->remember($identity, fn (): never => throw new LogicException('Duplicate paid extraction')))
            ->toThrow(RuntimeException::class, 'AI media extraction is already in progress.');
    } finally {
        $lock->release();
    }

    expect($cache->remember($identity, fn (): array => ['title' => 'Cached event']))
        ->toBe(['title' => 'Cached event'])
        ->and($cache->remember($identity, fn (): never => throw new LogicException('Unnecessary paid extraction')))
        ->toBe(['title' => 'Cached event']);
});

it('releases the extraction fill lock when a provider call fails', function (): void {
    config()->set('cache.default', 'array');
    $cache = app(EventMediaExtractionCacheStore::class);
    $identity = 'failed-extraction';

    expect(fn () => $cache->remember($identity, fn (): never => throw new RuntimeException('Provider failed')))
        ->toThrow(RuntimeException::class, 'Provider failed')
        ->and($cache->remember($identity, fn (): array => ['title' => 'Recovered']))
        ->toBe(['title' => 'Recovered']);
});

it('retains the provider receipt if local pricing resolution fails after a paid response', function (): void {
    Http::fake(['api.openai.com/*' => Http::response(fakeOpenAiExtractionResponse())]);
    $this->mock(AiCostResolver::class, function (Mockery\MockInterface $mock): void {
        $mock->shouldReceive('resolve')->once()->andThrow(new RuntimeException('Pricing unavailable.'));
    });

    expect(fn () => app(EventMediaExtractionService::class)->extract(
        sourceForEventMediaExtraction(UploadedFile::fake()->image('poster.jpg', 120, 160)),
    ))->toThrow(RuntimeException::class, 'Pricing unavailable.');

    $reservation = DB::table('ai_budget_reservations')->sole();

    expect($reservation->invocation_id)->not->toBeNull()
        ->and($reservation->provider_request_id)->toBe('resp_test')
        ->and($reservation->settled_at)->toBeNull()
        ->and(DB::table('ai_usage_logs')->count())->toBe(0);
});
