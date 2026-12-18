<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Models\InstitutionName;
use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Models\DiscoverySearchStatus;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Typesense\FakeDiscoveryTypesenseClient;

final class PublicationFakeTypesenseClient extends FakeDiscoveryTypesenseClient
{
    public ?Closure $onImport = null;

    public bool $importHookFired = false;

    public bool $failNextAliasUpsert = false;

    /** @var list<string> */
    public array $deletedCollections = [];

    public function importDocuments(string $collection, array $documents): array
    {
        if ($this->onImport instanceof Closure && ! $this->importHookFired) {
            $this->importHookFired = true;
            ($this->onImport)($collection, $documents);
        }

        return parent::importDocuments($collection, $documents);
    }

    public function upsertAlias(string $alias, string $collection): void
    {
        if ($this->failNextAliasUpsert) {
            $this->failNextAliasUpsert = false;

            throw new RuntimeException('Injected alias swap failure.');
        }

        parent::upsertAlias($alias, $collection);
    }

    public function deleteCollection(string $name): void
    {
        $this->deletedCollections[] = $name;

        parent::deleteCollection($name);
    }
}

beforeEach(function (): void {
    config()->set('discovery.typesense.outbox_enabled', true);
    config()->set('discovery.typesense.enabled', true);
    DB::statement("SELECT set_config('ilmu360.discovery_capture', 'on', true)");
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    Cache::flush();

    $this->publicationFake = new PublicationFakeTypesenseClient;
    app()->instance(DiscoveryTypesenseClient::class, $this->publicationFake);
});

function publicationPendingCount(string $surface, string $recordId): int
{
    return DiscoverySearchOutbox::query()
        ->where('surface', $surface)
        ->where('record_id', $recordId)
        ->where('status', DiscoverySearchStatus::Pending)
        ->count();
}

it('captures direct bulk root updates transactionally and rolls the capture back with the transaction', function (): void {
    $institution = Institution::factory()->create(['name' => 'Bulk Capture Institution']);

    DiscoverySearchOutbox::query()->where('record_id', (string) $institution->getKey())->delete();

    Institution::query()->whereKey($institution->getKey())->update(['name' => 'Bulk Renamed Institution']);

    expect(publicationPendingCount('institutions', (string) $institution->getKey()))->toBe(1)
        ->and(DiscoverySearchOutbox::query()
            ->where('surface', 'institutions')
            ->where('record_id', (string) $institution->getKey())
            ->where('status', DiscoverySearchStatus::Pending)
            ->exists())->toBeTrue();

    DiscoverySearchOutbox::query()->where('record_id', (string) $institution->getKey())->delete();
    expect(fn () => DB::transaction(function () use ($institution): void {
        Institution::query()->whereKey($institution->getKey())->update(['name' => 'Rolled Back Bulk Name']);

        throw new RuntimeException('rollback bulk');
    }))->toThrow(RuntimeException::class)
        ->and(publicationPendingCount('institutions', (string) $institution->getKey()))->toBe(0);
});

it('captures bulk indirect updates for both old and new parents', function (): void {
    $first = Institution::factory()->create(['name' => 'Bulk Parent One']);
    $second = Institution::factory()->create(['name' => 'Bulk Parent Two']);
    $name = InstitutionName::create([
        'institution_id' => $first->getKey(),
        'name_type' => 'nickname',
        'language_code' => 'ms',
        'full_name' => 'Bulk Moved Nickname',
    ]);

    DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->whereIn('record_id', [(string) $first->getKey(), (string) $second->getKey()])
        ->delete();

    DB::table('institution_names')->where('id', $name->getKey())->update(['institution_id' => $second->getKey()]);

    expect(publicationPendingCount('institutions', (string) $first->getKey()))->toBe(1)
        ->and(publicationPendingCount('institutions', (string) $second->getKey()))->toBe(1);
});

it('captures old and new dependencies on eloquent indirect moves without duplicate pending rows', function (): void {
    $first = Institution::factory()->create(['name' => 'Move Parent One']);
    $second = Institution::factory()->create(['name' => 'Move Parent Two']);
    $name = InstitutionName::create([
        'institution_id' => $first->getKey(),
        'name_type' => 'nickname',
        'language_code' => 'ms',
        'full_name' => 'Moved Nickname',
    ]);

    DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->whereIn('record_id', [(string) $first->getKey(), (string) $second->getKey()])
        ->delete();

    $name->update(['institution_id' => $second->getKey()]);

    expect(publicationPendingCount('institutions', (string) $first->getKey()))->toBe(1)
        ->and(publicationPendingCount('institutions', (string) $second->getKey()))->toBe(1);
});

it('captures bulk deletes and removes the document on processing', function (): void {
    $institution = Institution::factory()->create(['name' => 'Bulk Delete Institution']);
    $id = (string) $institution->getKey();

    app(DiscoverySearchOutboxProcessor::class)->process(50, DiscoverySurface::Institutions);

    expect($this->publicationFake->documents['institutions_v1'][$id] ?? null)->not->toBeNull();

    Institution::query()->whereKey($id)->delete();

    expect(DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', $id)
        ->where('operation', DiscoverySearchOutbox::OPERATION_DELETE)
        ->where('status', DiscoverySearchStatus::Pending)
        ->exists())->toBeTrue();

    app(DiscoverySearchOutboxProcessor::class)->process(50, DiscoverySurface::Institutions);

    expect($this->publicationFake->documents['institutions_v1'][$id] ?? null)->toBeNull();
});

it('does not finalize a row whose lease expired during remote publication and recomputes the newest document', function (): void {
    $institution = Institution::factory()->create(['name' => 'Lease Loss Version One']);
    $id = (string) $institution->getKey();

    $this->publicationFake->onImport = static function () use ($institution, $id): void {
        DB::table('institutions')->where('id', $institution->getKey())->update(['name' => 'Lease Loss Version Two']);
        DiscoverySearchOutbox::query()
            ->where('surface', 'institutions')
            ->where('record_id', $id)
            ->update(['lease_expires_at' => now()->subMinute()]);
    };

    $processor = app(DiscoverySearchOutboxProcessor::class);
    $stats = $processor->process(50, DiscoverySurface::Institutions);

    expect($stats['superseded'])->toBeGreaterThan(0)
        ->and($this->publicationFake->documents['institutions_v1'][$id]['name'] ?? null)->toBe('Lease Loss Version One');

    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->publicationFake->documents['institutions_v1'][$id]['name'] ?? null)->toBe('Lease Loss Version Two');
});

it('blocks newer pending rows while an older row holds an active lease and reclaims it after expiry', function (): void {
    $institution = Institution::factory()->create(['name' => 'Fence Held Version One']);
    $id = (string) $institution->getKey();
    $processor = app(DiscoverySearchOutboxProcessor::class);

    $processor->process(50, DiscoverySurface::Institutions);

    $institution->update(['name' => 'Fence Held Version Two']);

    $heldRow = DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', $id)
        ->where('status', DiscoverySearchStatus::Pending)
        ->oldest('created_at')
        ->first();

    expect($heldRow)->not->toBeNull();

    DiscoverySearchOutbox::query()->where('id', $heldRow->id)->update([
        'status' => DiscoverySearchStatus::Processing,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->addSeconds(120),
    ]);

    $institution->update(['name' => 'Fence Held Version Three']);
    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->publicationFake->documents['institutions_v1'][$id]['name'] ?? null)->toBe('Fence Held Version One');

    DiscoverySearchOutbox::query()->where('id', $heldRow->id)->update(['lease_expires_at' => now()->subMinute()]);
    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->publicationFake->documents['institutions_v1'][$id]['name'] ?? null)->toBe('Fence Held Version Three');
});

it('does not capture bulk writes while capture is disabled', function (): void {
    $institution = Institution::factory()->create(['name' => 'Disabled Capture Institution']);
    $id = (string) $institution->getKey();

    DiscoverySearchOutbox::query()->where('record_id', $id)->delete();

    config()->set('discovery.typesense.outbox_enabled', false);
    DB::statement("SELECT set_config('ilmu360.discovery_capture', 'off', true)");

    DB::table('institutions')->where('id', $institution->getKey())->update(['name' => 'Disabled Capture Renamed']);

    expect(DiscoverySearchOutbox::query()->where('record_id', $id)->exists())->toBeFalse();
});

it('replays concurrent mutations into the rebuilt collection before swapping the alias', function (): void {
    $first = Institution::factory()->create(['name' => 'Rebuild Race One']);
    $second = Institution::factory()->create(['name' => 'Rebuild Race Two']);
    $provider = app(DiscoveryDocumentProvider::class);

    $this->publicationFake->createCollection($provider->schemaFor(DiscoverySurface::Institutions, 'institutions_v1_seed'));
    $this->publicationFake->upsertAlias('institutions_v1', 'institutions_v1_seed');

    $this->publicationFake->onImport = function (string $collection) use ($first, $second): void {
        if ($collection === 'institutions_v1_seed') {
            return;
        }

        Institution::factory()->create(['name' => 'Rebuild Race Created']);
        $first->update(['name' => 'Rebuild Race One Updated']);
        $second->delete();

        $nested = app(DiscoverySearchOutboxProcessor::class)->process(50, DiscoverySurface::Institutions);
        expect($nested['claimed'])->toBe(0)->and($nested['deferred'])->toBe(1);
    };

    $this->artisan('discovery:rebuild-search-index', ['--surface' => 'institutions'])->assertSuccessful();

    $alias = $this->publicationFake->aliases['institutions_v1'] ?? null;
    $expectedIds = $provider->publicQuery(DiscoverySurface::Institutions)
        ->get()
        ->map(static fn (Institution $model): string => (string) $model->getKey())
        ->sort()
        ->values()
        ->all();
    $actualIds = array_keys($this->publicationFake->documents[$alias] ?? []);
    sort($actualIds);

    expect($alias)->not->toBeNull()
        ->and($alias)->not->toBe('institutions_v1_seed')
        ->and($actualIds)->toBe($expectedIds)
        ->and($this->publicationFake->documents[$alias][(string) $first->getKey()]['name'] ?? null)->toBe('Rebuild Race One Updated')
        ->and($this->publicationFake->documents[$alias][(string) $second->getKey()] ?? null)->toBeNull()
        ->and($this->publicationFake->collections['institutions_v1_seed'] ?? null)->not->toBeNull();

    $state = DiscoverySearchAliasState::query()->where('surface', 'institutions')->first();

    expect($state?->current_collection)->toBe($alias)
        ->and($state?->previous_collection)->toBe('institutions_v1_seed')
        ->and($this->publicationFake->deletedCollections)->not->toContain($alias);
});

it('leaves the live alias untouched and cleans only the unswapped collection when the swap fails', function (): void {
    Institution::factory()->create(['name' => 'Failed Swap Institution']);
    $provider = app(DiscoveryDocumentProvider::class);

    $this->publicationFake->createCollection($provider->schemaFor(DiscoverySurface::Institutions, 'institutions_v1_seed'));
    $this->publicationFake->upsertAlias('institutions_v1', 'institutions_v1_seed');
    $this->publicationFake->documents['institutions_v1_seed']['seed-doc'] = ['id' => 'seed-doc', 'name' => 'Seed Document'];
    $this->publicationFake->failNextAliasUpsert = true;

    $this->artisan('discovery:rebuild-search-index', ['--surface' => 'institutions'])->assertFailed();

    expect($this->publicationFake->aliases['institutions_v1'] ?? null)->toBe('institutions_v1_seed')
        ->and($this->publicationFake->documents['institutions_v1_seed']['seed-doc']['name'] ?? null)->toBe('Seed Document')
        ->and($this->publicationFake->deletedCollections)->not->toBeEmpty()
        ->and($this->publicationFake->deletedCollections)->not->toContain('institutions_v1_seed');

    foreach ($this->publicationFake->deletedCollections as $deleted) {
        expect($this->publicationFake->documents[$deleted] ?? null)->toBeNull();
    }

    expect(DiscoverySearchAliasState::query()->where('surface', 'institutions')->exists())->toBeFalse();
});

it('refuses rollback when the previous collection does not exist remotely', function (): void {
    Institution::factory()->create(['name' => 'Missing Previous Institution']);
    $provider = app(DiscoveryDocumentProvider::class);

    $this->publicationFake->createCollection($provider->schemaFor(DiscoverySurface::Institutions, 'institutions_v1_live'));
    $this->publicationFake->upsertAlias('institutions_v1', 'institutions_v1_live');
    DiscoverySearchAliasState::create([
        'surface' => 'institutions',
        'current_collection' => 'institutions_v1_live',
        'previous_collection' => 'institutions_v1_missing',
    ]);

    $this->artisan('discovery:rollback-search-index', ['--surface' => 'institutions'])->assertFailed();

    expect($this->publicationFake->aliases['institutions_v1'] ?? null)->toBe('institutions_v1_live');
});
