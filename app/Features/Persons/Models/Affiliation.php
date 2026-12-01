<?php

declare(strict_types=1);

namespace App\Features\Persons\Models;

use AIArmada\Persons\Features\Affiliations\Models\Affiliation as BaseAffiliation;
use Carbon\CarbonImmutable;

/**
 * @property string $id
 * @property string $affiliatable_type
 * @property string $affiliatable_id
 * @property string|null $institution_id
 * @property string $affiliation_type
 * @property string|null $position
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $left_at
 * @property bool $is_primary
 */
class Affiliation extends BaseAffiliation
{
    #[\Override]
    protected $table = 'affiliations';

    /** @var list<string> */
    #[\Override]
    protected $fillable = [
        'affiliatable_type',
        'affiliatable_id',
        'institution_id',
        'affiliation_type',
        'position',
        'joined_at',
        'left_at',
        'is_primary',
    ];

    #[\Override]
    public function getTable(): string
    {
        return $this->table ?? throw new \LogicException('A table must be configured for affiliations.');
    }
}
