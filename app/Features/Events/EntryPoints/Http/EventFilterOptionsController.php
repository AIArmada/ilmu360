<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Http;

use App\Features\Events\Services\EventFilterOptions;
use App\Features\Events\Support\EventListingFilterState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EventFilterOptionsController
{
    public function __invoke(Request $request, EventFilterOptions $options): JsonResponse
    {
        $request->validate([
            'field' => ['required', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
            'country_id' => ['nullable', 'uuid'],
            'state_id' => ['nullable', 'uuid'],
            'area_assignments' => ['nullable', 'array', 'max:8'],
            'area_assignments.*' => ['nullable', 'uuid'],
        ]);

        $items = $options->search(
            $request->string('field')->toString(),
            $request->string('q')->toString(),
            EventListingFilterState::normalizeNullableString($request->input('country_id')),
            EventListingFilterState::normalizeNullableString($request->input('state_id')),
            EventListingFilterState::normalizeAreaAssignments($request->input('area_assignments')),
        );

        return response()->json(['data' => (object) $items])->header('Cache-Control', 'private, no-store');
    }
}
