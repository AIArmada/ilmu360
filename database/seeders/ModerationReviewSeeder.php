<?php

namespace Database\Seeders;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Models\Event;
use App\Features\Moderation\Models\ModerationReview;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ModerationReviewSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        OwnerContext::withOwner(null, function (): void {
            $this->seedReviews();
        });
    }

    private function seedReviews(): void
    {
        if (ModerationReview::query()->exists()) {
            return;
        }

        $moderatorIds = User::query()->pluck('id')->toArray();

        if (empty($moderatorIds)) {
            return;
        }

        ModerationReview::unsetEventDispatcher();

        try {
            DB::transaction(function () use ($moderatorIds): void {
                $events = Event::query()
                    ->whereIn('status', ['approved', 'rejected', 'pending'])
                    ->select(['id', 'status'])
                    ->get();

                $reviewsToInsert = [];

                foreach ($events as $event) {
                    $type = match ((string) $event->status) {
                        'approved' => 'approve',
                        'rejected' => 'reject',
                        default => 'changes_requested',
                    };

                    $reviewsToInsert[] = array_merge(
                        ModerationReview::factory()->make([
                            'actionable_type' => Event::class,
                            'actionable_id' => $event->id,
                            'actioned_by_type' => (new User)->getMorphClass(),
                            'actioned_by_id' => $moderatorIds[array_rand($moderatorIds)],
                            'type' => $type,
                            'reason' => $type,
                        ])->toArray(),
                        [
                            'id' => (string) Str::uuid(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    );
                }

                foreach (array_chunk($reviewsToInsert, 200) as $chunk) {
                    ModerationReview::insert($chunk);
                }
            });
        } finally {
            ModerationReview::setEventDispatcher(app('events'));
        }
    }
}
