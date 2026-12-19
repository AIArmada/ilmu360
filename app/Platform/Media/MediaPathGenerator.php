<?php

namespace App\Platform\Media;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGenerator;

class MediaPathGenerator implements PathGenerator
{
    public function getPath(Media $media): string
    {
        return $this->getBasePath($media).'/';
    }

    public function getPathForConversions(Media $media): string
    {
        return $this->getBasePath($media).'/conversions/';
    }

    public function getPathForResponsiveImages(Media $media): string
    {
        return $this->getBasePath($media).'/responsive-images/';
    }

    protected function getBasePath(Media $media): string
    {
        $modelType = $this->getModelTypeDirectory($media);
        $modelId = $media->model_id;
        $shard = substr((string) $modelId, 0, 4);
        $collection = $media->collection_name ?: 'default';

        return "{$modelType}/{$shard}/{$modelId}/{$collection}";
    }

    protected function getModelTypeDirectory(Media $media): string
    {
        // str('person')->plural() returns 'people' — override to 'persons'
        return match ($media->model_type) {
            'person' => 'persons',
            default => str($media->model_type)->plural()->slug()->toString(),
        };
    }
}
