<?php

declare(strict_types=1);

namespace App\Features\Discovery\Models;

use Illuminate\Database\Eloquent\Model;

class EventDiscoveryProjection extends Model
{
    protected $table = 'event_discovery_projections';

    protected $primaryKey = 'event_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_id', 'status', 'visibility', 'published_at', 'effective_title', 'search_text',
        'institution_id', 'default_venue_id', 'country_id', 'state_id', 'city_id', 'area_assignments',
        'location_point', 'delivery_mode', 'domain_term_ids', 'discipline_term_ids', 'source_term_ids',
        'issue_term_ids', 'category_term_ids', 'language_codes', 'speaker_person_ids', 'reference_ids',
        'saves_count', 'revision',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'area_assignments' => 'array',
            'domain_term_ids' => 'array',
            'discipline_term_ids' => 'array',
            'source_term_ids' => 'array',
            'issue_term_ids' => 'array',
            'category_term_ids' => 'array',
            'language_codes' => 'array',
            'speaker_person_ids' => 'array',
            'reference_ids' => 'array',
            'saves_count' => 'integer',
            'revision' => 'integer',
        ];
    }
}
