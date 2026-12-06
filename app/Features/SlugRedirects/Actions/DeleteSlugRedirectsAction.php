<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

final readonly class DeleteSlugRedirectsAction
{
    use AsAction;

    public function __construct(
        private DeleteSlugRedirectAction $deleteSlugRedirectAction,
    ) {}

    /** @param list<string> $redirectIds */
    public function handle(array $redirectIds): int
    {
        $deleted = 0;
        $exceptionReported = false;

        $redirectIds = array_values(array_unique(array_filter($redirectIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));

        foreach (array_chunk($redirectIds, 100) as $batch) {
            try {
                $records = SlugRedirect::query()->whereKey($batch)->get()->keyBy('id');
            } catch (Throwable $exception) {
                if (! $exceptionReported) {
                    report($exception);
                    $exceptionReported = true;
                }

                continue;
            }

            foreach ($batch as $redirectId) {
                try {
                    $record = $records->get($redirectId);

                    if (! $record instanceof SlugRedirect) {
                        throw (new ModelNotFoundException)->setModel(SlugRedirect::class, [$redirectId]);
                    }

                    if ($this->deleteSlugRedirectAction->deleteRecord($record)) {
                        $deleted++;
                    }
                } catch (Throwable $exception) {
                    if (! $exceptionReported) {
                        report($exception);
                        $exceptionReported = true;
                    }
                }
            }
        }

        return $deleted;
    }
}
