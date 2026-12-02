<?php

namespace App\Features\Places\Models;

use AIArmada\Events\Features\Venues\Models\VenueFacility;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Actions\Spaces\GuardSpaceDeletionAction;
use App\Platform\Auditing\AuditsModelChanges;
use Database\Factories\SpaceFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property string|null $slug
 * @property string $name
 * @property int|null $capacity
 * @property string|null $status
 * @property string|null $visibility
 * @property string|null $venue_id
 * @property string|null $space_type
 */
class Space extends VenueSpace implements AuditableContract
{
    use AuditsModelChanges;

    #[\Override]
    protected $table = 'venue_spaces';

    #[\Override]
    public function getTable(): string
    {
        return $this->table ?? throw new \LogicException('A table must be configured for venue_spaces.');
    }

    protected static function booted(): void
    {
        // The app event-reference guard registers BEFORE the parent
        // deleting cleanup, so a rejected Space deletion leaves its
        // facilities intact.
        static::deleting(static function (self $space): void {
            app(GuardSpaceDeletionAction::class)->handle($space);
        });

        parent::booted();

    }

    /**
     * @param  (callable(array<string, mixed>, Model|null): array<string, mixed>)|array<string, mixed>|int|null  $count
     * @param  (callable(array<string, mixed>, Model|null): array<string, mixed>)|array<string, mixed>  $state
     */
    #[\Override]
    public static function factory($count = null, $state = []): SpaceFactory
    {
        $factory = SpaceFactory::new()->count(is_numeric($count) ? $count : null);
        $state = is_int($count) || $count === null ? $state : $count;

        return $factory->state($state);
    }

    /**
     * Space facilities through the canonical venue_space_id column.
     *
     * The inherited relation leaves the foreign key implicit, which resolves
     * from this class basename to a nonexistent space_id; pin the canonical
     * package column explicitly.
     *
     * @return HasMany<VenueFacility, $this>
     */
    #[\Override]
    public function facilities(): HasMany
    {
        return $this->hasMany(VenueFacility::class, 'venue_space_id');
    }

    /**
     * @return BelongsToMany<Institution, $this, Pivot, 'pivot'>
     */
    public function institutions(): BelongsToMany
    {
        return $this->belongsToMany(Institution::class, 'institution_space')
            ->withPivot('capacity')
            ->withTimestamps();
    }

    public function effectiveCapacity(): ?int
    {
        $pivot = $this->getRelationValue('pivot');
        $override = $pivot instanceof Pivot ? $pivot->getAttribute('capacity') : null;

        return $override !== null ? (int) $override : ($this->capacity !== null ? (int) $this->capacity : null);
    }
}
