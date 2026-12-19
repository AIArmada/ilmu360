<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use RuntimeException;

final class MorphAliasModel
{
    /**
     * @return class-string<Model>
     */
    public static function classFor(string $alias): string
    {
        $class = Relation::getMorphedModel($alias);

        if ($class === null || ! is_subclass_of($class, Model::class)) {
            throw new RuntimeException(sprintf(
                'The [%s] morph alias must resolve to an Eloquent model class.',
                $alias,
            ));
        }

        return $class;
    }
}
