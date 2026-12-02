<?php

declare(strict_types=1);

namespace App\Features\Persons\Api\Data;

final readonly class PersonDetailMediaData
{
    public function __construct(
        public string $avatar_url,
        public string $main_url,
        public string $share_image_url,
    ) {}

    /**
     * @return array{avatar_url: string, main_url: string, share_image_url: string}
     */
    public function toArray(): array
    {
        return [
            'avatar_url' => $this->avatar_url,
            'main_url' => $this->main_url,
            'share_image_url' => $this->share_image_url,
        ];
    }
}
