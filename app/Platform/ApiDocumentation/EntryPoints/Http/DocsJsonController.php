<?php

declare(strict_types=1);

namespace App\Platform\ApiDocumentation\EntryPoints\Http;

use App\Http\Controllers\Controller;
use App\Platform\ApiDocumentation\ApiDocumentationDocumentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocsJsonController extends Controller
{
    public function __invoke(
        Request $request,
        ApiDocumentationDocumentResolver $documentResolver,
    ): JsonResponse {
        $cacheKey = $documentResolver->currentArtifactKey();
        $response = new JsonResponse;

        $response->setPublic();
        $response->setMaxAge(300);
        $response->setSharedMaxAge(3600);
        $response->headers->addCacheControlDirective('stale-while-revalidate', '86400');
        $response->headers->set('Vary', 'Accept, Host');
        $publishedEtag = $documentResolver->publishedReleaseEtag($cacheKey);

        if ($publishedEtag !== null) {
            $response->setEtag($publishedEtag, true);

            if ($response->isNotModified($request)) {
                return $response;
            }
        }

        $artifact = $documentResolver->resolveArtifact($cacheKey);
        $response->setEtag($artifact['etag'], true);

        if (! $response->isNotModified($request)) {
            $response->setEncodingOptions(JSON_PRETTY_PRINT);
            $response->setData($artifact['document']);
        }

        return $response;
    }
}
