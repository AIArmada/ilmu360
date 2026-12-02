<?php

namespace App\Features\Discovery\EntryPoints\Http;

use App\Features\Discovery\Services\CatalogDispatcher;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Http\FrontendController;
use App\Shared\Cache\SelectionCatalog;
use Closure;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Catalog', 'Public lookup catalogs for geography, tags, languages, references, venues, and write-flow selectors.')]
class CatalogController extends FrontendController
{
    public function __construct(
        private readonly CatalogDispatcher $catalogs,
        private readonly SelectionCatalog $selectionCatalog,
    ) {}

    #[Endpoint(
        title: 'List public countries catalog',
        description: 'Returns the public countries catalog used by client and public write-flow selectors.',
    )]
    public function countries(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->geographyVersion(),
            fn (): array => [
                'data' => $this->catalogs->countries(),
            ],
        );
    }

    #[QueryParameter('country_id', 'Package country UUID required for state options.', required: true, type: 'string', infer: false)]
    #[Endpoint(
        title: 'List public states catalog',
        description: 'Returns package addressing `states` rows for an explicit `country_id` (addresses.state_id).',
    )]
    public function states(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->geographyVersion(),
            fn (): array => [
                'data' => $this->catalogs->states(
                    $request->filled('country_id') ? $request->string('country_id')->toString() : null,
                ),
            ],
        );
    }

    #[QueryParameter('state_id', 'Package state UUID (preferred).', required: false, type: 'string', infer: false)]
    #[QueryParameter('country_id', 'Optional country UUID when listing cities without a state filter.', required: false, type: 'string', infer: false)]
    #[Endpoint(
        title: 'List public cities catalog',
        description: 'Returns package addressing `cities` rows for a selected `state_id` or `country_id` (addresses.city_id).',
    )]
    public function cities(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->geographyVersion(),
            fn (): array => [
                'data' => $this->catalogs->cities(
                    $request->filled('state_id') ? $request->string('state_id')->toString() : null,
                    $request->filled('country_id') ? $request->string('country_id')->toString() : null,
                ),
            ],
        );
    }

    #[QueryParameter('country_id', 'Address country UUID for country-scoped administrative-area listing.', required: false, type: 'string', infer: false)]
    #[QueryParameter('state_id', 'Optional package State UUID or country-profile parent for the first administrative-area level.', required: false, type: 'string', infer: false)]
    #[Endpoint(
        title: 'List public districts catalog',
        description: 'Returns the district (administrative level-1) options for product location filtering.',
    )]
    public function administrativeDistricts(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->geographyVersion(),
            fn (): array => [
                'data' => $this->catalogs->administrativeDistricts(
                    $request->filled('country_id') ? $request->string('country_id')->toString() : null,
                    $request->filled('state_id') ? $request->string('state_id')->toString() : null,
                ),
            ],
        );
    }

    #[QueryParameter('administrative_district', 'Optional administrative district UUID used as the parent.', required: false, type: 'string', infer: false)]
    #[QueryParameter('state_id', 'Optional package State UUID or country-profile parent when the previous area is not selected.', required: false, type: 'string', infer: false)]
    #[QueryParameter('country_id', 'Optional address country UUID when listing without a parent.', required: false, type: 'string', infer: false)]
    #[Endpoint(
        title: 'List public subdistricts catalog',
        description: 'Returns the subdistrict (administrative level-2) options for product location filtering.',
    )]
    public function administrativeSubdivisions(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->geographyVersion(),
            fn (): array => [
                'data' => $this->catalogs->administrativeSubdivisions(
                    $request->filled('administrative_district') ? $request->string('administrative_district')->toString() : null,
                    $request->filled('country_id') ? $request->string('country_id')->toString() : null,
                    $request->filled('state_id') ? $request->string('state_id')->toString() : null,
                ),
            ],
        );
    }

    #[Endpoint(
        title: 'List languages catalog',
        description: 'Returns selectable language options for public and client-facing write flows.',
    )]
    public function languages(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->languagesVersion(),
            fn (): array => [
                'data' => $this->catalogs->languages(),
            ],
        );
    }

    #[QueryParameter('country_id', 'Address country UUID whose bank catalog should be returned.', required: false, type: 'string', infer: false)]
    #[Endpoint(
        title: 'List donation banks catalog',
        description: 'Returns the trusted bank catalog for the given country UUID. An empty list means the country has no bank catalog coverage, so bank-account donation channels are unavailable there.',
    )]
    public function donationBanks(Request $request): JsonResponse
    {
        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->donationBanksVersion(),
            function () use ($request): array {
                $countryId = $request->filled('country_id') ? $request->string('country_id')->toString() : null;

                return [
                    'data' => $this->catalogs->donationBanks($countryId),
                    'meta' => $this->catalogs->donationBanksMeta($countryId),
                ];
            },
        );
    }

    #[Endpoint(
        title: 'List taxonomy terms catalog',
        description: 'Returns package EventTerm options for a taxonomy code (domain, discipline, source, issue).',
    )]
    public function taxonomyTerms(string $type, Request $request): JsonResponse
    {
        $taxonomyCode = EventTaxonomyCode::tryFrom($type);
        abort_unless($taxonomyCode instanceof EventTaxonomyCode, 404);

        return $this->cachedCatalogResponse(
            $request,
            $this->selectionCatalog->taxonomyTermsVersion(),
            fn (): array => [
                'data' => $this->catalogs->taxonomyTerms($taxonomyCode->value, $request->string('q')->toString()),
            ],
        );
    }

    #[Endpoint(
        title: 'List references catalog',
        description: 'Returns reference options for public search and write flows, optionally filtered by the `q` query parameter.',
    )]
    public function references(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->references($request->string('q')->toString()),
        ]);
    }

    #[Endpoint(
        title: 'List institution submit selectors',
        description: 'Returns institution options available to the current client context for event submission flows.',
    )]
    public function submitInstitutions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->submitInstitutions(
                $this->currentUser($request),
                $request->string('q')->toString(),
            ),
        ]);
    }

    #[Endpoint(
        title: 'List person submit selectors',
        description: 'Returns person options available to the current client context for event submission flows.',
    )]
    public function submitPersons(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->submitPersons(
                $this->currentUser($request),
                $request->string('q')->toString(),
            ),
        ]);
    }

    #[Endpoint(
        title: 'List reference authors catalog',
        description: 'Returns pending/verified person options selectable as reference authors, without speaker-only scoping.',
    )]
    public function referenceAuthors(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->referenceAuthors(
                $request->string('q')->toString(),
            ),
        ]);
    }

    #[Endpoint(
        title: 'List venues catalog',
        description: 'Returns venue options for public search and write flows, optionally filtered by the `q` query parameter.',
    )]
    public function venues(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->venues($request->string('q')->toString()),
        ]);
    }

    #[Endpoint(
        title: 'List spaces catalog',
        description: 'Returns global space options when no `institution_id` is selected, and returns global plus institution-linked spaces when an `institution_id` is provided for event flows.',
    )]
    public function spaces(Request $request): JsonResponse
    {
        $institutionId = $request->string('institution_id')->toString();

        return response()->json([
            'data' => $this->catalogs->spaces($institutionId !== '' ? $institutionId : null),
        ]);
    }

    #[Endpoint(
        title: 'List membership-application subjects',
        description: 'Returns public subjects that support membership applications for the requested subject type, optionally filtered by `q`.',
    )]
    public function membershipApplicationSubjects(string $subjectType, Request $request): JsonResponse
    {
        $resolvedSubjectType = MemberSubjectType::fromPublicRouteSegment($subjectType);
        abort_unless($resolvedSubjectType instanceof MemberSubjectType && $resolvedSubjectType->supportsMembershipApplication(), 404);

        return response()->json([
            'data' => $this->catalogs->membershipApplicationSubjects(
                $resolvedSubjectType,
                $request->string('q')->toString(),
            ),
        ]);
    }

    #[Endpoint(
        title: 'List prayer institutions catalog',
        description: 'Returns selectable verified institutions for daily and Friday prayer preference fields.',
    )]
    public function prayerInstitutions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->prayerInstitutions($request->string('q')->toString()),
        ]);
    }

    #[Endpoint(
        title: 'List institution role options',
        description: 'Returns the institution role options available for institution workspace member-management flows.',
    )]
    public function institutionRoles(): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogs->institutionRoleOptions(),
        ]);
    }

    /**
     * @param  Closure(): array<string, mixed>  $resolvePayload
     */
    private function cachedCatalogResponse(Request $request, string $version, Closure $resolvePayload): JsonResponse
    {
        $maxAge = (int) config('discovery.cache.ttls.http_catalog_max_age', 300);
        $staleWhileRevalidate = (int) config('discovery.cache.ttls.http_catalog_stale_while_revalidate', 600);
        $etagToken = sprintf('%s:%s', $version, sha1($request->fullUrl()));

        $probe = new JsonResponse;
        $probe->headers->set('Cache-Control', sprintf(
            'public, max-age=%d, stale-while-revalidate=%d',
            $maxAge,
            $staleWhileRevalidate,
        ));
        $probe->setEtag($etagToken, weak: true);

        if ($probe->isNotModified($request)) {
            return $probe;
        }

        $response = response()->json($resolvePayload());
        $response->headers->set('Cache-Control', sprintf(
            'public, max-age=%d, stale-while-revalidate=%d',
            $maxAge,
            $staleWhileRevalidate,
        ));
        $response->setEtag($etagToken, weak: true);

        return $response;
    }
}
