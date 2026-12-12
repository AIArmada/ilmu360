<?php

declare(strict_types=1);

namespace App\Features\Discovery\Models;

use Illuminate\Database\Eloquent\Model;

class EventOccurrenceDiscovery extends Model
{
    #[\Override]
    protected $table = 'event_occurrence_discovery';

    #[\Override]
    protected $primaryKey = 'occurrence_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'occurrence_id', 'event_id', 'status', 'visibility', 'starts_at', 'ends_at', 'effective_end_at',
        'effective_title', 'is_featured', 'delivery_mode', 'timing_mode', 'prayer_expressions',
        'venue_id', 'country_id', 'state_id', 'city_id', 'area_assignments', 'location_point', 'revision',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'effective_end_at' => 'immutable_datetime',
            'is_featured' => 'boolean',
            'prayer_expressions' => 'array',
            'area_assignments' => 'array',
            'revision' => 'integer',
        ];
    }
}
