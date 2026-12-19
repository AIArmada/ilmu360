<?php

declare(strict_types=1);

namespace App\Features\Institutions\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class InstitutionImportExclusion extends Model
{
    use HasUuids;

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    protected $table = 'institution_import_exclusions';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'source',
        'external_ref',
        'institution_id',
        'deleted_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'deleted_at' => 'immutable_datetime',
        ];
    }

    #[\Override]
    public function getTable(): string
    {
        return $this->table ?? throw new \LogicException('A table must be configured for institution_import_exclusions.');
    }

    public static function forIdentity(string $source, string $externalRef): ?static
    {
        return static::query()
            ->where('source', $source)
            ->where('external_ref', $externalRef)
            ->first();
    }
}
