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
        $artifact = $documentResolver->resolveArtifact();
        $response = new JsonResponse;

        $response->setPublic();
        $response->setMaxAge(300);
        $response->setSharedMaxAge(3600);
        $response->headers->addCacheControlDirective('stale-while-revalidate', '86400');
        $response->headers->set('Vary', 'Accept, Host');
        $response->setEtag($artifact['etag']);

        if (! $response->isNotModified($request)) {
            $response->setEncodingOptions(JSON_PRETTY_PRINT);
            $response->setData($artifact['document']);
        }

        return $response;
    }
}
