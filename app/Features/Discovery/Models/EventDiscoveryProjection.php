<?php

declare(strict_types=1);

namespace App\Features\Discovery\Models;

use Illuminate\Database\Eloquent\Model;

class EventDiscoveryProjection extends Model
{
    #[\Override]
    protected $table = 'event_discovery_projections';

    #[\Override]
    protected $primaryKey = 'event_id';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'event_id', 'status', 'visibility', 'published_at', 'effective_title', 'search_text',
        'title_search_text', 'institution_search_text', 'reference_search_text',
        'institution_id', 'default_venue_id', 'venue_id', 'country_id', 'state_id', 'city_id', 'area_assignments',
        'location_point', 'delivery_mode', 'domain_term_ids', 'discipline_term_ids', 'source_term_ids',
        'issue_term_ids', 'category_term_ids', 'language_codes', 'speaker_person_ids', 'reference_ids',
        'genders', 'age_groups', 'is_muslim_only', 'children_flags', 'has_event_url', 'has_live_url',
        'person_in_charge_ids', 'moderator_ids', 'imam_ids', 'khatib_ids', 'bilal_ids',
        'key_people_names', 'person_in_charge_names', 'reference_author_names', 'key_people_roles',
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
            'genders' => 'array',
            'age_groups' => 'array',
            'is_muslim_only' => 'boolean',
            'children_flags' => 'array',
            'has_event_url' => 'boolean',
            'has_live_url' => 'boolean',
            'person_in_charge_ids' => 'array',
            'moderator_ids' => 'array',
            'imam_ids' => 'array',
            'khatib_ids' => 'array',
            'bilal_ids' => 'array',
            'key_people_roles' => 'array',
            'saves_count' => 'integer',
            'revision' => 'integer',
        ];
    }
}
