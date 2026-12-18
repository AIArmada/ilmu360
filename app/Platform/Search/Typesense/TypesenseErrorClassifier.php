<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use Throwable;
use Typesense\Exceptions\ObjectUnprocessable;
use Typesense\Exceptions\RequestMalformed;
use Typesense\Exceptions\TypesenseClientError;

final class TypesenseErrorClassifier
{
    public function isInvalidQuery(Throwable $exception): bool
    {
        if ($exception instanceof RequestMalformed || $exception instanceof ObjectUnprocessable) {
            return true;
        }

        if ($exception instanceof TypesenseClientError) {
            return in_array($exception->getCode(), [400, 422], true);
        }

        return str_contains($exception->getMessage(), 'changed during pagination')
            || str_contains($exception->getMessage(), 'Duplicate Typesense search result');
    }

    public function isTransportFailure(Throwable $exception): bool
    {
        return ! $this->isInvalidQuery($exception);
    }
}
