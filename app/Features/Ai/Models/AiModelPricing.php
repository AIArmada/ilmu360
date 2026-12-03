<?php

namespace App\Features\Ai\Models;

use App\Platform\Auditing\AuditsModelChanges;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property string $provider
 * @property string $model_pattern
 * @property string $operation
 * @property string|null $tier
 * @property numeric-string|null $input_per_million
 * @property numeric-string|null $output_per_million
 * @property numeric-string|null $cache_write_input_per_million
 * @property numeric-string|null $cache_read_input_per_million
 * @property numeric-string|null $reasoning_per_million
 * @property numeric-string|null $per_request
 * @property numeric-string|null $per_image
 * @property numeric-string|null $per_audio_second
 * @property int $priority
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class AiModelPricing extends Model implements AuditableContract
{
    #[\Override]
    protected $table = 'ai_model_pricings';

    /** @use HasFactory<Factory<self>> */
    use AuditsModelChanges, HasFactory, HasUuids;

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'provider',
        'model_pattern',
        'operation',
        'tier',
        'currency',
        'input_per_million',
        'output_per_million',
        'cache_write_input_per_million',
        'cache_read_input_per_million',
        'reasoning_per_million',
        'per_request',
        'per_image',
        'per_audio_second',
        'status',
        'last_state_change_at',
        'priority',
        'starts_at',
        'ends_at',
        'notes',
        'meta',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'input_per_million' => 'decimal:8',
            'output_per_million' => 'decimal:8',
            'cache_write_input_per_million' => 'decimal:8',
            'cache_read_input_per_million' => 'decimal:8',
            'reasoning_per_million' => 'decimal:8',
            'per_request' => 'decimal:8',
            'per_image' => 'decimal:8',
            'per_audio_second' => 'decimal:8',
            'last_state_change_at' => 'immutable_datetime',
            'priority' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function activeAt(Builder $query, ?\DateTimeInterface $moment = null): void
    {
        $moment ??= now();

        $query
            ->where('status', 'active')
            ->where(fn (Builder $nested): Builder => $nested
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $moment)
            )
            ->where(fn (Builder $nested): Builder => $nested
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>=', $moment)
            );
    }
}
