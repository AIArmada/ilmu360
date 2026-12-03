<?php

declare(strict_types=1);

namespace App\Features\Inspirations\Actions;

use App\Features\Inspirations\Enums\InspirationCategory;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Inspirations\Support\InspirationLocales;
use App\Platform\Media\MediaCollectionSync;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class SaveInspirationAction
{
    use AsAction;

    public function __construct(
        private MediaCollectionSync $mediaCollectionSync,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Inspiration $inspiration = null): Inspiration
    {
        $creating = ! $inspiration instanceof Inspiration;
        $inspiration ??= new Inspiration;

        return $inspiration->getConnection()->transaction(function () use ($data, $inspiration, $creating): Inspiration {
            if (! $creating) {
                $inspiration = Inspiration::query()->whereKey($inspiration->getKey())->lockForUpdate()->firstOrFail();
            }

            $title = $this->normalizeRequiredString(array_key_exists('title', $data) ? $data['title'] : $inspiration->title, 'title');
            $source = array_key_exists('source', $data) ? $this->normalizeOptionalString($data['source']) : $inspiration->source;
            $status = array_key_exists('status', $data) ? $data['status'] : ($creating ? 'active' : $inspiration->status);

            validator([
                'title' => $title,
                'source' => $source,
                'status' => $status,
            ], [
                'title' => ['required', 'string', 'max:255'],
                'source' => ['nullable', 'string', 'max:255'],
                'status' => ['required', 'string', Rule::in(['active', 'inactive'])],
            ])->validate();

            $inspiration->fill([
                'category' => array_key_exists('category', $data)
                    ? $this->normalizeCategory($data['category'])
                    : $this->normalizeCategory($inspiration->category ?? ($creating ? InspirationCategory::QuranQuote->value : null)),
                'locale' => array_key_exists('locale', $data)
                    ? $this->normalizeLocale($data['locale'])
                    : $this->normalizeLocale($inspiration->locale ?? ($creating ? $this->defaultLocale() : null)),
                'title' => $title,
                'content' => array_key_exists('content', $data)
                    ? Inspiration::normalizeRichContent($data['content'])
                    : Inspiration::normalizeRichContent($inspiration->content ?? ''),
                'source' => $source,
                'status' => $status,
            ]);

            if (! $inspiration->save()) {
                throw new RuntimeException('Inspiration was not persisted.');
            }

            $main = $data['main'] ?? null;

            if ($main instanceof UploadedFile) {
                $this->mediaCollectionSync->syncSingle($inspiration, $main, 'main');
            } elseif (($data['clear_main'] ?? false) === true) {
                $this->mediaCollectionSync->clearCollection($inspiration, 'main');
            }

            return $inspiration->fresh(['media']) ?? $inspiration;
        });
    }

    private function normalizeCategory(mixed $value): string
    {
        $category = $value instanceof InspirationCategory ? $value : (is_string($value) ? InspirationCategory::tryFrom($value) : null);

        if (! $category instanceof InspirationCategory) {
            throw ValidationException::withMessages([
                'category' => __('The selected inspiration category is invalid.'),
            ]);
        }

        return $category->value;
    }

    private function normalizeLocale(mixed $value): string
    {
        $locale = $this->normalizeRequiredString($value, 'locale');

        validator(['locale' => $locale], [
            'locale' => ['required', 'string', Rule::in(InspirationLocales::supported())],
        ])->validate();

        return $locale;
    }

    private function defaultLocale(): string
    {
        $supportedLocales = InspirationLocales::supported();
        $appLocale = app()->getLocale();

        if (in_array($appLocale, $supportedLocales, true)) {
            return $appLocale;
        }

        return $supportedLocales[0] ?? 'ms';
    }

    private function normalizeRequiredString(mixed $value, string $field): string
    {
        $normalized = $this->normalizeOptionalString($value);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                $field => __('This field is required.'),
            ]);
        }

        return $normalized;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }
}
