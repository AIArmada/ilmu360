@php
    $mediaItems = $application->getMedia('evidence');
@endphp

<div class="space-y-4">
    @if ($mediaItems->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">No evidence was uploaded with this application.</p>
    @else
        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($mediaItems as $item)
                @php
                    $isImage = str_starts_with((string) $item->mime_type, 'image/');
                    $isPdf = $item->mime_type === 'application/pdf';
                    $name = $item->name !== '' ? $item->name : $item->file_name;
                    $previewUrl = route('membership-applications.evidence.download', array_filter([
                        'applicationId' => (string) $application->getKey(),
                        'mediaId' => (string) $item->getKey(),
                        'preview' => 1,
                        'full' => $isImage ? 1 : null,
                    ], static fn (mixed $value): bool => $value !== null));
                    $downloadUrl = $item->getUrl();
                @endphp

                <figure class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                    @if ($isImage)
                        <div class="flex max-h-96 min-h-48 items-center justify-center overflow-auto bg-gray-100 dark:bg-white/5">
                            <img
                                src="{{ $previewUrl }}"
                                alt="{{ $name }}"
                                class="max-h-96 w-auto max-w-full object-contain"
                                loading="lazy"
                            />
                        </div>
                    @elseif ($isPdf)
                        <iframe
                            src="{{ $previewUrl }}"
                            title="{{ $name }}"
                            class="h-96 w-full bg-white"
                        ></iframe>
                    @else
                        <div class="flex h-48 items-center justify-center bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-400">
                            <x-filament::icon icon="heroicon-o-document" class="h-10 w-10" />
                        </div>
                    @endif

                    <figcaption class="flex items-center justify-between gap-3 border-t border-gray-200 px-4 py-3 dark:border-white/10">
                        <span class="min-w-0 truncate text-sm font-medium text-gray-950 dark:text-white" title="{{ $name }}">
                            {{ $name }}
                        </span>
                        <a
                            href="{{ $downloadUrl }}"
                            class="shrink-0 text-sm font-semibold text-primary-600 hover:underline dark:text-primary-400"
                        >
                            Download
                        </a>
                    </figcaption>
                </figure>
            @endforeach
        </div>
    @endif
</div>
