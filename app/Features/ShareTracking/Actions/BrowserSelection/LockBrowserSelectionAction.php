<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\BrowserSelection;

use App\Features\ShareTracking\Api\BrowserSelectionWriter;
use App\Features\ShareTracking\Support\ShareTrackingModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class LockBrowserSelectionAction implements BrowserSelectionWriter
{
    public function lockOrCreate(string $browserKey): string
    {
        return (string) $this->lockOrCreateSelection($browserKey)->getKey();
    }

    public function lockExisting(string $browserKey): ?string
    {
        $selection = $this->lockExistingSelection($browserKey);

        return $selection instanceof Model ? (string) $selection->getKey() : null;
    }

    public function currentAttributionId(string $selectionId): ?string
    {
        $attributionId = $this->selectionById($selectionId, lock: false)?->getAttribute('current_attribution_id');

        return is_string($attributionId) && $attributionId !== '' ? $attributionId : null;
    }

    public function accept(string $selectionId, string $attributionId, CarbonImmutable $acceptedAt): void
    {
        $selection = $this->selectionById($selectionId, lock: true);

        if (! $selection instanceof Model) {
            return;
        }

        ShareTrackingModel::query('share_browser_selection')->whereKey($selection->getKey())->update([
            'current_attribution_id' => $attributionId,
            'accepted_at' => $acceptedAt,
        ]);
    }

    public function clear(?string $selectionId = null, ?string $browserKey = null): void
    {
        $selection = $selectionId !== null ? $this->selectionById($selectionId, lock: false) : null;

        if (! $selection instanceof Model && is_string($browserKey) && $browserKey !== '') {
            $selection = ShareTrackingModel::query('share_browser_selection')
                ->where('browser_key', $browserKey)
                ->first();
        }

        if ($selection instanceof Model) {
            ShareTrackingModel::query('share_browser_selection')->whereKey($selection->getKey())->update([
                'current_attribution_id' => null,
                'accepted_at' => null,
            ]);
        }
    }

    private function lockOrCreateSelection(string $browserKey): Model
    {
        $selection = $this->lockExistingSelection($browserKey);

        if ($selection instanceof Model) {
            return $selection;
        }

        $now = now();

        ShareTrackingModel::query('share_browser_selection')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'browser_key' => $browserKey,
            'current_attribution_id' => null,
            'accepted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ShareTrackingModel::query('share_browser_selection')
            ->where('browser_key', $browserKey)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockExistingSelection(string $browserKey): ?Model
    {
        return ShareTrackingModel::query('share_browser_selection')
            ->where('browser_key', $browserKey)
            ->lockForUpdate()
            ->first();
    }

    private function selectionById(string $selectionId, bool $lock): ?Model
    {
        $query = ShareTrackingModel::query('share_browser_selection')->whereKey($selectionId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }
}
