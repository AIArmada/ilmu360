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
        ->and($response->headers->get('X-Request-ID'))->toBe($id)
        ->and(ApiResponseFactory::requestId(Request::create('/api/v1/example')))->not->toBe($id);
});

it('preserves the supplied request id throughout normalization', function (): void {
    $request = Request::create('/api/v1/example', server: ['HTTP_X_REQUEST_ID' => 'client-request']);
    $response = new JsonResponse(['data' => []]);

    app(ApiJsonResponseNormalizer::class)->normalize($request, $response);

    expect(ApiResponseFactory::requestId($request))->toBe('client-request')
        ->and($response->getData(true)['meta']['request_id'])->toBe('client-request');
});

it('replaces invalid request identifiers without permitting unbounded or unsafe header values', function (string $header): void {
    $request = Request::create('/api/v1/example', server: ['HTTP_X_REQUEST_ID' => $header]);
    $id = ApiResponseFactory::requestId($request);

    expect($id)->not->toBe($header)
        ->and(\Illuminate\Support\Str::isUuid($id))->toBeTrue()
        ->and(ApiResponseFactory::requestId($request))->toBe($id);
})->with(['spaces' => 'invalid id', 'oversized' => str_repeat('a', 129), 'punctuation' => 'invalid,identifier']);

it('prevents shared caching of request-specific response envelopes', function (): void {
    $response = new JsonResponse(['data' => [], 'meta' => ['request_id' => 'stale']]);
    $response->setPublic()->setSharedMaxAge(3600)->setEtag('stale');
    $request = Request::create('/api/v1/example');
    app(ApiJsonResponseNormalizer::class)->normalize($request, $response);

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse()
        ->and($response->headers->has('ETag'))->toBeFalse()
        ->and($response->headers->get('X-Request-ID'))->toBe(ApiResponseFactory::requestId($request));
});

it('leaves public non-envelope documentation representations unchanged', function (): void {
    $response = new JsonResponse(['openapi' => '3.1.0']);
    $response->setPublic()->setEtag('schema');
    app(ApiJsonResponseNormalizer::class)->normalize(Request::create('/api/v1/schema'), $response);

    expect($response->headers->hasCacheControlDirective('public'))->toBeTrue()
        ->and($response->getEtag())->toBe('"schema"');
});
