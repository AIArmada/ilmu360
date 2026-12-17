<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use App\Features\Places\Models\Venue;

final readonly class CreateVenueAction
{
    public function __construct(private SaveVenueAction $saveVenue) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data): Venue
    {
        $payload = [
            'name' => $data['name'],
            'type' => $data['type'] ?? null,
            'status' => 'pending',
            'visibility' => 'public',
            'address' => is_array($data['address'] ?? null) ? $data['address'] : $data,
        ];

        if (array_key_exists('social_media', $data)) {
            $payload['social_media'] = $data['social_media'];
        }

        return $this->saveVenue->handle($payload);
    }
}
