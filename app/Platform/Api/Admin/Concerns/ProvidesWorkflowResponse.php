<?php

namespace App\Platform\Api\Admin\Concerns;

use Illuminate\Database\Eloquent\Model;

trait ProvidesWorkflowResponse
{
    /**
     * @param  class-string<\Filament\Resources\Resource>  $resourceClass
     * @return array{data: array{resource: array<string, mixed>, record: array<string, mixed>}}
     */
    protected function workflowResponse(string $resourceClass, Model $record): array
    {
        return [
            'data' => [
                'resource' => $this->registry->metadata($resourceClass),
                'record' => $this->registry->serializeRecordDetail($resourceClass, $record),
            ],
        ];
    }
}
