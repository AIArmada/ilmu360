<?php

declare(strict_types=1);

namespace App\Platform\ApiDocumentation\EntryPoints\Http;

use App\Http\Controllers\Controller;
use App\Platform\ApiDocumentation\ApiDocumentationUrlResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocsIndexController extends Controller
{
    public function __invoke(Request $request, ApiDocumentationUrlResolver $urlResolver): JsonResponse
    {
        $sections = [];

        foreach (config('scramble.documentation_sections', []) as $key => $section) {
            $sections[] = [
                'key' => $key,
                'title' => $section['title'],
                'description' => $section['description'],
                'url' => $urlResolver->docsSectionUrl((string) $key),
            ];
        }

        $document = [
            'openapi' => '3.1.0',
            'title' => 'ilmu360° API documentation index',
            'description' => 'Discover focused OpenAPI contracts or load the complete API specification.',
            'self' => $urlResolver->docsIndexUrl(),
            'complete_spec_url' => $urlResolver->docsJsonUrl(),
            'human_docs_url' => $urlResolver->docsUrl(),
            'sections' => $sections,
        ];

        $response = response()->json($document, options: JSON_PRETTY_PRINT);
        $response->setPublic();
        $response->setMaxAge(3600);
        $response->setSharedMaxAge(86400);
        $response->headers->set('Vary', 'Accept, Host');
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
