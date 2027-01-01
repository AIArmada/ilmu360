<?php

declare(strict_types=1);

namespace App\Features\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $source_event_id
 * @property string $draft_event_id
 * @property string $requested_by_id
 * @property string $idempotency_key
 */
class EventReplacementDraft extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'event_replacement_drafts';

    #[\Override]
    protected $fillable = [
        'id',
        'source_event_id',
        'draft_event_id',
        'requested_by_id',
        'idempotency_key',
    ];
}
