<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament;

use App\Features\Membership\Api\MemberSubjectType;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

#[\Illuminate\Database\Eloquent\Attributes\Unguarded]
#[\Illuminate\Database\Eloquent\Attributes\WithoutTimestamps]
final class UrusTenant extends Model implements HasName
{
    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    public static function forSubject(MemberSubjectType $type, string $subjectId, string $label): self
    {
        return new self([
            'id' => self::routeKey($type, $subjectId),
            'subject_type' => $type->value,
            'subject_id' => $subjectId,
            'name' => $type->label().': '.$label,
        ]);
    }

    public static function routeKey(MemberSubjectType $type, string $subjectId): string
    {
        return $type->value.'-'.$subjectId;
    }

    /**
     * @return array{type: MemberSubjectType, id: string}|null
     */
    public static function parseRouteKey(string $key): ?array
    {
        $separator = strpos($key, '-');

        if ($separator === false) {
            return null;
        }

        $type = MemberSubjectType::tryFrom(substr($key, 0, $separator));
        $subjectId = substr($key, $separator + 1);

        if (! $type instanceof MemberSubjectType || ! Str::isUuid($subjectId)) {
            return null;
        }

        return ['type' => $type, 'id' => $subjectId];
    }

    public function subjectType(): MemberSubjectType
    {
        return MemberSubjectType::from((string) $this->getAttribute('subject_type'));
    }

    public function subjectId(): string
    {
        return (string) $this->getAttribute('subject_id');
    }

    #[\Override]
    public function getFilamentName(): string
    {
        return (string) $this->getAttribute('name');
    }

    #[\Override]
    public function getRouteKey(): string
    {
        return (string) $this->getKey();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[\Override]
    public function save(array $options = []): bool
    {
        throw new LogicException('Urus workspace tenants are read-only projections.');
    }

    #[\Override]
    public function delete(): ?bool
    {
        throw new LogicException('Urus workspace tenants are read-only projections.');
    }
}
