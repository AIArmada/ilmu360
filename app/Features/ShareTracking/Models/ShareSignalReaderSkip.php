<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ShareSignalReaderSkip extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'share_signal_reader_skips';

    #[\Override]
    protected $fillable = [
        'reader_name',
        'signal_event_id',
    ];
}
