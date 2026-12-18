<?php

declare(strict_types=1);

namespace App\Platform\Search\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $surface
 * @property string $record_id
 * @property string $operation
 * @property string|null $document_revision
 * @property string $status
 * @property int $attempts
 * @property mixed $available_at
 * @property string|null $lease_token
 * @property mixed $lease_expires_at
 * @property string|null $last_error
 * @property mixed $completed_at
 */
final class DiscoverySearchOutbox extends Model
{
    use HasUuids;

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_PROCESSING = 'processing';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_FAILED = 'failed';

    public const string OPERATION_UPSERT = 'upsert';

    public const string OPERATION_DELETE = 'delete';

    #[\Override]
    protected $table = 'discovery_search_outbox';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'surface',
        'record_id',
        'operation',
        'document_revision',
        'status',
        'attempts',
        'available_at',
        'lease_token',
        'lease_expires_at',
        'last_error',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
