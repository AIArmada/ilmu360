<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Api\Data;

final readonly class DonationQrUploadData
{
    public function __construct(
        public ?string $contents,
        public string $guessedExtension,
        public string $originalFileName,
    ) {}
}
