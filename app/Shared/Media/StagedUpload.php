<?php

declare(strict_types=1);

namespace App\Shared\Media;

final readonly class StagedUpload
{
    public function __construct(
        public string $path,
        public string $originalFileName,
        public string $mimeType,
        public int $sizeBytes,
    ) {}
}
