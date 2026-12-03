<?php

declare(strict_types=1);

namespace App\Platform\Api\Http\Middleware;

use App\Platform\Api\ApiJsonResponseNormalizer;
use App\Platform\Api\ApiResponseFactory;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

class NormalizeApiJsonResponse
{
    public function __construct(
        private readonly ApiJsonResponseNormalizer $normalizer,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        Context::add('request_id', ApiResponseFactory::requestId($request));

        try {
            return $this->normalizer->normalize($request, $next($request));
        } finally {
            Context::forget('request_id');
        }
    }
}
