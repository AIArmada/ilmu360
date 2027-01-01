<?php

declare(strict_types=1);

namespace App\Features\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $announcement_id
 * @property string $event_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $kind
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $available_at
 * @property Carbon|null $dispatched_at
 * @property string|null $last_error
 */
class EventChangeNoticeDelivery extends Model
{
    use HasUuids;

    public const string KIND_ANNOUNCEMENT = 'announcement';

    public const string KIND_SUBMISSION_CANCELLED = 'submission_cancelled';

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_DISPATCHING = 'dispatching';

    public const string STATUS_DELIVERED = 'delivered';

    public const string STATUS_FAILED = 'failed';

    #[\Override]
    protected $table = 'event_change_notice_deliveries';

    #[\Override]
    protected $fillable = [
        'id',
        'announcement_id',
        'event_id',
        'owner_type',
        'owner_id',
        'kind',
        'status',
        'attempts',
        'available_at',
        'dispatched_at',
        'last_error',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
        ];
    }
}
