<?php

declare(strict_types=1);

namespace App\Platform\Search\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $surface
 * @property string $current_collection
 * @property string|null $previous_collection
 * @property \Carbon\CarbonImmutable|null $rolled_back_at
 */
final class DiscoverySearchAliasState extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'discovery_search_alias_states';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'surface',
        'current_collection',
        'previous_collection',
        'rolled_back_at',
    ];

    protected function casts(): array
    {
        return ['rolled_back_at' => 'immutable_datetime'];
    }
}
