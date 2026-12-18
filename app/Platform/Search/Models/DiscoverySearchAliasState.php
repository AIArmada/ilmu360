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
 */
final class DiscoverySearchAliasState extends Model
{
    use HasUuids;

    protected $table = 'discovery_search_alias_states';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'surface',
        'current_collection',
        'previous_collection',
    ];
}
