<?php

declare(strict_types=1);

namespace App\Features\Discovery\Models;

use Illuminate\Database\Eloquent\Model;

class DiscoveryProjectionOutboxEntry extends Model
{
    #[\Override]
    protected $table = 'discovery_projection_outbox';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'id', 'event_id', 'revision', 'status', 'attempts', 'claim_token', 'claimed_at',
        'available_at', 'completed_at', 'last_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'attempts' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'available_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
