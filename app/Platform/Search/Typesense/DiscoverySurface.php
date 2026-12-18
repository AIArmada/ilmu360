<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

enum DiscoverySurface: string
{
    case Events = 'events';
    case Institutions = 'institutions';
    case Persons = 'persons';
    case References = 'references';
    case Venues = 'venues';

    public function alias(): string
    {
        $alias = config('discovery.typesense.aliases.'.$this->value);

        return (string) config('scout.prefix', '').(is_string($alias) && trim($alias) !== '' ? trim($alias) : $this->value.'_v1');
    }

    /** @return class-string<Model> */
    public function modelClass(): string
    {
        $class = config('discovery.typesense.surface_models.'.$this->value);

        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw new InvalidArgumentException('No Eloquent model configured for discovery surface '.$this->value.'.');
        }

        /** @var class-string<Model> $class */
        return $class;
    }

    public static function forModel(Model $model): ?self
    {
        foreach (self::cases() as $surface) {
            $class = $surface->modelClass();

            if ($model instanceof $class) {
                return $surface;
            }
        }

        return null;
    }

    /** @return list<self> */
    public static function all(): array
    {
        return self::cases();
    }
}
