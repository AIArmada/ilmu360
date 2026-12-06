<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Api\EventVisibilityPolicy;
use App\Features\Ai\Api\AiBudget;
use App\Features\Events\Agents\EventMediaExtractionAgent;
use App\Features\Events\Api\Enums\EventAgeGroup;
use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Api\EventMediaExtraction;
use App\Features\Events\Api\EventMediaExtractionResult;
use App\Features\Events\Api\EventMediaExtractionSource;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Events\Persistence\EventMediaExtractionCacheStore;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Shared\Cache\SelectionCatalog;
use App\Shared\Language\LanguageCatalog;
use ArrayAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use RuntimeException;
use Throwable;

final readonly class EventMediaExtractionService implements EventMediaExtraction
{
    public function __construct(
        private AiBudget $aiBudget,
        private LanguageCatalog $languageCatalog,
        private SelectionCatalog $selectionCatalog,
        private EventMediaExtractionCacheStore $cache,
    ) {}

    public function extract(EventMediaExtractionSource $source): EventMediaExtractionResult
    {
        $this->validateSource($source);

        $provider = config('ai.features.event_media_extraction.provider');
        $model = config('ai.features.event_media_extraction.model');

        $resolvedProvider = is_string($provider) && filled($provider) ? $provider : null;
        $resolvedModel = is_string($model) && filled($model) ? $model : null;

        $taxonomies = [];

        foreach (EventTaxonomyCode::cases() as $code) {
            $taxonomies[$code->value] = $this->selectionCatalog->taxonomyTermRows($code->value);
        }

        $context = $this->buildContext($taxonomies);
        $actorId = Auth::id();
        $owner = OwnerContext::resolve();
        $key = null;

        if ((is_string($actorId) || is_int($actorId)) && $resolvedModel !== null && $resolvedProvider !== null) {
            $key = hash('sha256', serialize([
                'actor' => (string) $actorId,
                'owner_type' => $owner?->getMorphClass(),
                'owner_id' => $owner?->getKey(),
                'explicit_global' => OwnerContext::isExplicitGlobal(),
                'content' => hash('sha256', $source->content),
                'mime' => $source->mimeType,
                'filename' => $source->fileName,
                'provider' => $resolvedProvider,
                'model' => $resolvedModel,
                'prompt_schema' => hash_file('sha256', __DIR__.'/../Agents/EventMediaExtractionAgent.php'),
                'normalizer' => hash_file('sha256', __FILE__),
                'taxonomy_version' => $this->selectionCatalog->taxonomyTermsVersion(),
                'language_version' => $this->selectionCatalog->languagesVersion(),
                'context' => $context,
                'taxonomies' => $taxonomies,
                'locale' => app()->getLocale(),
            ]));
        }

        $resolve = function () use ($source, $resolvedProvider, $resolvedModel, $context): array {
            $maximumCost = config('ai.features.event_media_extraction.maximum_cost_usd');

            if ($resolvedProvider === null || $resolvedModel === null || ! is_numeric($maximumCost)
                || ! is_finite((float) $maximumCost) || (float) $maximumCost <= 0) {
                throw new RuntimeException('AI media extraction requires an explicit provider, model and verified maximum request cost.');
            }

            if ($resolvedProvider !== 'ollama') {
                $providerKey = config("ai.providers.{$resolvedProvider}.key");

                if (! is_string($providerKey) || blank($providerKey)) {
                    throw new RuntimeException('AI provider key is missing for event media extraction.');
                }
            }

            $attachment = $this->resolveAttachment($source);

            $response = $this->aiBudget->execute(
                operation: 'event_media_extraction',
                provider: $resolvedProvider,
                model: $resolvedModel,
                estimatedCostUsd: (float) $maximumCost,
                callback: fn () => EventMediaExtractionAgent::make(context: $context)->prompt(
                    prompt: 'Extract event details from this event poster/image/pdf into structured fields for a submission form.',
                    attachments: [$attachment],
                    provider: $resolvedProvider,
                    model: $resolvedModel,
                    timeout: max(1, min(120, (int) config('ai.features.event_media_extraction.timeout_seconds', 60))),
                ),
            );

            return $this->extractResponsePayload($response);
        };

        $payload = $key === null ? $resolve() : $this->cache->remember($key, $resolve);

        return new EventMediaExtractionResult($this->normalizePayload($payload, $taxonomies));
    }

    private function validateSource(EventMediaExtractionSource $source): void
    {
        $maxBytes = max(1, (int) config('ai.features.event_media_extraction.max_bytes', 10 * 1024 * 1024));

        if ($source->content === '' || strlen($source->content) > $maxBytes) {
            throw new RuntimeException('AI media extraction source exceeds the permitted size or is empty.');
        }

        if (! in_array($source->mimeType, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
            throw new RuntimeException('AI media extraction source has an unsupported media type.');
        }

        if (str_starts_with($source->mimeType, 'image/')) {
            $dimensions = @getimagesizefromstring($source->content);
            $maxPixels = max(1, (int) config('ai.features.event_media_extraction.max_image_pixels', 25_000_000));

            if ($dimensions === false || $dimensions[0] <= 0 || $dimensions[1] <= 0
                || $dimensions[0] > intdiv($maxPixels, $dimensions[1])
                || $dimensions['mime'] !== $source->mimeType) {
                throw new RuntimeException('AI media extraction source has invalid or oversized image dimensions.');
            }
        } elseif (! str_starts_with($source->content, '%PDF-')) {
            throw new RuntimeException('AI media extraction source is not a PDF.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function extractResponsePayload(mixed $response): array
    {
        if (is_array($response)) {
            return $response;
        }

        if (! $response instanceof ArrayAccess) {
            return [];
        }

        $keys = [
            'title',
            'description',
            'event_date',
            'prayer_time',
            'custom_time',
            'end_time',
            'event_category_ids',
            'event_format',
            'visibility',
            'event_url',
            'live_url',
            'gender',
            'age_group',
            'children_allowed',
            'is_muslim_only',
            'language_codes',
            'domain_tag_ids',
            'source_tag_ids',
            'discipline_tags',
            'issue_tags',
        ];

        $payload = [];

        foreach ($keys as $key) {
            $value = $response[$key] ?? null;

            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, list<array{id: string, name: string, code: string}>>  $taxonomies
     * @return array<string, mixed>
     */
    protected function buildContext(array $taxonomies): array
    {
        return [
            'event_category_options' => app(EventCategoryCatalog::class)->options(),
            'prayer_time_values' => array_column(EventPrayerTime::cases(), 'value'),
            'prayer_time_labels' => collect(EventPrayerTime::cases())->mapWithKeys(
                fn (EventPrayerTime $case): array => [$case->value => $case->getLabel()]
            )->all(),
            'event_format_values' => array_column(EventFormat::cases(), 'value'),
            'visibility_values' => array_column(EventVisibilityPolicy::cases(), 'value'),
            'gender_values' => array_column(EventGenderRestriction::cases(), 'value'),
            'age_group_values' => array_column(EventAgeGroup::cases(), 'value'),
            'language_codes' => $this->availableLanguageCodes(),
            'domain_tag_options' => array_column($taxonomies[EventTaxonomyCode::Domain->value] ?? [], 'name', 'id'),
            'source_tag_options' => array_column($taxonomies[EventTaxonomyCode::Source->value] ?? [], 'name', 'id'),
            'discipline_tag_options' => array_column($taxonomies[EventTaxonomyCode::Discipline->value] ?? [], 'name', 'id'),
            'issue_tag_options' => array_column($taxonomies[EventTaxonomyCode::Issue->value] ?? [], 'name', 'id'),
        ];
    }

    protected function resolveAttachment(EventMediaExtractionSource $source): Image|Document
    {
        if (str_starts_with($source->mimeType, 'image/')) {
            return Image::fromBase64(base64_encode($source->content), $source->mimeType)
                ->as($source->fileName);
        }

        return Document::fromString($source->content, $source->mimeType)
            ->as($source->fileName);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, list<array{id: string, name: string, code: string}>>  $taxonomies
     * @return array<string, mixed>
     */
    protected function normalizePayload(array $payload, array $taxonomies): array
    {
        $eventCategoryIds = app(EventCategoryCatalog::class)->validateTermIds(array_values((array) ($payload['event_category_ids'] ?? [])));
        $prayerTime = $this->normalizeEnumValue($payload['prayer_time'] ?? null, EventPrayerTime::class);
        $customTime = $this->normalizeTime($payload['custom_time'] ?? null);

        if (filled($customTime) && blank($prayerTime)) {
            $prayerTime = EventPrayerTime::LainWaktu->value;
        }

        $normalized = [
            'title' => $this->normalizeText($payload['title'] ?? null, 255),
            'description' => $this->normalizeDescription($payload['description'] ?? null),
            'event_date' => $this->normalizeDate($payload['event_date'] ?? null),
            'prayer_time' => $prayerTime,
            'custom_time' => $customTime,
            'end_time' => $this->normalizeTime($payload['end_time'] ?? null),
            'event_category_ids' => $eventCategoryIds[0] ?? null,
            'event_format' => $this->normalizeEnumValue($payload['event_format'] ?? null, EventFormat::class),
            'visibility' => $this->normalizeEnumValue($payload['visibility'] ?? null, EventVisibility::class),
            'event_url' => $this->normalizeUrl($payload['event_url'] ?? null),
            'live_url' => $this->normalizeUrl($payload['live_url'] ?? null),
            'gender' => $this->normalizeEnumValue($payload['gender'] ?? null, EventGenderRestriction::class),
            'age_group' => $this->normalizeEnumArray($payload['age_group'] ?? [], EventAgeGroup::class, limit: 5),
            'children_allowed' => $this->normalizeBoolean($payload['children_allowed'] ?? null),
            'is_muslim_only' => $this->normalizeBoolean($payload['is_muslim_only'] ?? null),
            'languages' => $this->mapLanguageCodesToIds($payload['language_codes'] ?? []),
            'domain_tags' => $this->resolveTagIds($taxonomies[EventTaxonomyCode::Domain->value] ?? [], $payload['domain_tag_ids'] ?? [], limit: 1)[0] ?? null,
            'source_tags' => $this->resolveTagIds($taxonomies[EventTaxonomyCode::Source->value] ?? [], $payload['source_tag_ids'] ?? [], limit: 5),
            'discipline_tags' => $this->resolveTagValues($taxonomies[EventTaxonomyCode::Discipline->value] ?? [], $payload['discipline_tags'] ?? [], limit: 5),
            'issue_tags' => $this->resolveTagValues($taxonomies[EventTaxonomyCode::Issue->value] ?? [], $payload['issue_tags'] ?? [], limit: 5),
        ];

        return array_filter(
            $normalized,
            fn (mixed $value): bool => ! (in_array($value, [null, [], ''], true))
        );
    }

    protected function normalizeText(mixed $value, int $maxLength): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        if ($normalized === '') {
            return null;
        }

        return Str::limit($normalized, $maxLength, '');
    }

    protected function normalizeDescription(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim(strip_tags((string) $value));

        if ($normalized === '') {
            return null;
        }

        return nl2br(e(Str::limit($normalized, 5000, '')));
    }

    protected function normalizeDate(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    protected function normalizeTime(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw) === 1) {
            return $raw;
        }

        try {
            return Carbon::parse($raw)->format('H:i');
        } catch (Throwable) {
            return null;
        }
    }

    protected function normalizeUrl(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        return filter_var($raw, FILTER_VALIDATE_URL) ? $raw : null;
    }

    protected function normalizeBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (bool) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            'true', 'yes', 'ya', '1' => true,
            'false', 'no', 'tidak', '0' => false,
            default => null,
        };
    }

    protected function normalizeEnumValue(mixed $value, string $enumClass): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        $enum = $enumClass::tryFrom($raw);

        return $enum?->value;
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeEnumArray(mixed $value, string $enumClass, int $limit): array
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if (! is_array($value)) {
            $value = [$value];
        }

        return collect($value)
            ->map(fn (mixed $item): ?string => $this->normalizeEnumValue($item, $enumClass))
            ->filter()
            ->unique()
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    protected function mapLanguageCodesToIds(mixed $value): array
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if (! is_array($value)) {
            $value = [$value];
        }

        $codes = collect($value)
            ->map(fn (mixed $code): string => strtolower(trim((string) $code)))
            ->filter(fn (string $code): bool => $code !== '')
            ->unique()
            ->values()
            ->all();

        if ($codes === []) {
            return [];
        }

        return $this->languageCatalog->idsForCodes(array_values($codes));
    }

    /**
     * @param  list<array{id: string, name: string, code: string}>  $terms
     * @return list<string>
     */
    protected function resolveTagIds(array $terms, mixed $value, int $limit): array
    {
        $wanted = array_fill_keys(array_values(array_filter((array) $value, is_string(...))), true);
        $resolved = [];

        foreach ($terms as $term) {
            if (isset($wanted[$term['id']])) {
                $resolved[] = $term['id'];
            }

            if (count($resolved) >= $limit) {
                break;
            }
        }

        return $resolved;
    }

    /**
     * @param  list<array{id: string, name: string, code: string}>  $terms
     * @return list<string>
     */
    protected function resolveTagValues(array $terms, mixed $value, int $limit): array
    {
        $ids = array_fill_keys(array_column($terms, 'id'), true);
        $keywords = [];

        foreach ($terms as $term) {
            foreach ([$term['name'], $term['code']] as $keyword) {
                $keywords[$this->normalizeKeyword($keyword)] ??= $term['id'];
            }
        }

        $resolved = [];

        foreach ((array) $value as $candidate) {
            if (! is_scalar($candidate) || trim((string) $candidate) === '') {
                continue;
            }

            $candidate = trim((string) $candidate);
            $item = isset($ids[$candidate])
                ? $candidate
                : ($keywords[$this->normalizeKeyword($candidate)] ?? Str::limit($candidate, 120, ''));

            if (! in_array($item, $resolved, true)) {
                $resolved[] = $item;
            }

            if (count($resolved) >= $limit) {
                break;
            }
        }

        return $resolved;
    }

    protected function normalizeKeyword(string $value): string
    {
        return Str::of($value)
            ->lower()
            ->ascii()
            ->replaceMatches('/[^a-z0-9 ]+/', ' ')
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->toString();
    }

    /**
     * @return array<int, string>
     */
    protected function availableLanguageCodes(): array
    {
        $preferredCodes = ['ms', 'ar', 'en', 'id', 'zh', 'ta', 'jv', 'ur', 'bn'];

        return $this->languageCatalog->codesIn($preferredCodes);
    }
}
