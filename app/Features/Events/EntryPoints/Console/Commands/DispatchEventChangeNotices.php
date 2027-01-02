<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Console\Commands;

use App\Features\Events\EntryPoints\Jobs\DispatchEventChangeNoticeJob;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Features\Events\Services\EventChangeNoticeOutbox;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Description('Dispatch due and retryable event change notice deliveries from the durable outbox')]
#[Signature('events:dispatch-change-notices {--limit=100 : Maximum number of deliveries to dispatch}')]
class DispatchEventChangeNotices extends Command
{
    public function handle(EventChangeNoticeOutbox $outbox): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = now();
        $staleBefore = $now->copy()->subMinutes(DispatchEventChangeNoticeJob::staleMinutes());
        $maxAttempts = DispatchEventChangeNoticeJob::maxAttempts();

        $ids = EventChangeNoticeDelivery::query()
            ->where('status', '!=', EventChangeNoticeDelivery::STATUS_DELIVERED)
            ->where(static function (Builder $query) use ($now, $staleBefore, $maxAttempts): void {
                $query->where(static function (Builder $retryable) use ($now, $staleBefore, $maxAttempts): void {
                    $retryable->where('attempts', '<', $maxAttempts)
                        ->where(static function (Builder $available) use ($now): void {
                            $available->whereNull('available_at')->orWhere('available_at', '<=', $now);
                        })
                        ->where(static function (Builder $dispatching) use ($staleBefore): void {
                            $dispatching->where('status', '!=', EventChangeNoticeDelivery::STATUS_DISPATCHING)
                                ->orWhereNull('dispatched_at')
                                ->orWhere('dispatched_at', '<=', $staleBefore);
                        });
                })->orWhere(static function (Builder $stale) use ($staleBefore): void {
                    $stale->where('status', EventChangeNoticeDelivery::STATUS_DISPATCHING)
                        ->whereNotNull('dispatched_at')
                        ->where('dispatched_at', '<=', $staleBefore);
                });
            })
            ->orderBy('available_at')
            ->orderBy('created_at')
            ->limit($limit)
            ->pluck('id');

        $dispatched = 0;

        foreach ($ids as $id) {
            $outbox->dispatch((string) $id);
            $dispatched++;
        }

        $this->info("Dispatched {$dispatched} event change notice delivery(s).");

        return self::SUCCESS;
    }
}
