<?php

declare(strict_types=1);

namespace App\Platform\ApiDocumentation\EntryPoints\Http;

use App\Http\Controllers\Controller;
use App\Platform\ApiDocumentation\ApiDocumentationDocumentResolver;
use App\Platform\ApiDocumentation\ApiDocumentationUrlResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DocsSectionController extends Controller
{
    public function __invoke(
        Request $request,
        string $sectionKey,
        ApiDocumentationDocumentResolver $documentResolver,
        ApiDocumentationUrlResolver $urlResolver,
    ): JsonResponse {
        $section = config("scramble.documentation_sections.{$sectionKey}");

        abort_unless(is_array($section), 404);

        $cacheKey = $documentResolver->currentArtifactKey();
        $response = new JsonResponse;
        $response->setPublic();
        $response->setMaxAge(300);
        $response->setSharedMaxAge(3600);
        $response->headers->addCacheControlDirective('stale-while-revalidate', '86400');
        $response->headers->set('Vary', 'Accept, Host');
        $sectionEtag = fn (string $etag): string => hash('sha256', serialize([$etag, $sectionKey, $section, $urlResolver->docsJsonUrl()]));
        $publishedEtag = $documentResolver->publishedReleaseEtag($cacheKey);

        if ($publishedEtag !== null) {
            $response->setEtag($sectionEtag($publishedEtag), true);

            if ($response->isNotModified($request)) {
                return $response;
            }
        }

        $artifact = $documentResolver->resolveArtifact($cacheKey);
        $response->setEtag($sectionEtag($artifact['etag']), true);

        if ($response->isNotModified($request)) {
            return $response;
        }

        $document = $artifact['document'];
        $paths = [];

        foreach (($document['paths'] ?? []) as $path => $pathItem) {
            if (! is_string($path) || ! is_array($pathItem) || ! $this->matchesSection($path, $section)) {
                continue;
            }

            $paths[$path] = $pathItem;
        }

        $sectionDocument = $document;
        $sectionDocument['info'] = array_merge(
            is_array($document['info'] ?? null) ? $document['info'] : [],
            ['title' => 'ilmu360° '.$section['title'].' API'],
        );
        $sectionDocument['paths'] = $paths;
        $sectionDocument['x-ilmu360-section'] = $sectionKey;
        $sectionDocument['x-ilmu360-complete-spec'] = $urlResolver->docsJsonUrl();

        $response->setEncodingOptions(JSON_PRETTY_PRINT);
        $response->setData($sectionDocument);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $section
     */
    private function matchesSection(string $path, array $section): bool
    {
        foreach ($section['prefixes'] ?? [] as $prefix) {
            if (! is_string($prefix)) {
                continue;
            }

            if ($path === $prefix || Str::startsWith($path, rtrim($prefix, '/').'/')) {
                return true;
            }
        }

        return false;
    }
}
