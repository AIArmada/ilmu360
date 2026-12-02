<?php

declare(strict_types=1);

use App\Platform\Api\ApiJsonResponseNormalizer;
use App\Platform\Api\ApiResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

it('resolves one request id per request and replaces stale envelope identifiers', function (): void {
    $request = Request::create('/api/v1/example');
    $id = ApiResponseFactory::requestId($request);
    $normalizer = app(ApiJsonResponseNormalizer::class);
    $response = new JsonResponse(['data' => [], 'meta' => ['request_id' => 'stale']]);

    $normalizer->normalize($request, $response);

    expect(ApiResponseFactory::requestId($request))->toBe($id)
        ->and($response->getData(true)['meta']['request_id'])->toBe($id)
        ->and(ApiResponseFactory::requestId(Request::create('/api/v1/example')))->not->toBe($id);
});

it('preserves the supplied request id throughout normalization', function (): void {
    $request = Request::create('/api/v1/example', server: ['HTTP_X_REQUEST_ID' => 'client-request']);
    $response = new JsonResponse(['data' => []]);

    app(ApiJsonResponseNormalizer::class)->normalize($request, $response);

    expect(ApiResponseFactory::requestId($request))->toBe('client-request')
        ->and($response->getData(true)['meta']['request_id'])->toBe('client-request');
});
