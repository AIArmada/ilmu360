<?php

namespace Database\Seeders;

use AIArmada\Events\Features\Catalog\Models\EventRole;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use Database\Seeders\Concerns\SeedsEventLocations;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

final class SpeakerEventSeeder extends Seeder
{
    use SeedsEventLocations;

    public function run(): void
    {
        $this->seedEventSpaces();

        $institution = Institution::query()->where('status', InstitutionStatus::Verified->value)->orderBy('id')->first();

        if (! $institution instanceof Institution) {
            return;
        }

        $speakerNames = [
            'Wadi Annuar',
            'Rozaimi Ramle',
        ];

        foreach ($speakerNames as $speakerName) {
            $speaker = Person::query()
                ->where('name', $speakerName)
                ->where('status', 'verified')
                ->first();

            if (! $speaker instanceof Person) {
                continue;
            }

            foreach (range(1, 4) as $sequence) {
                $startsAt = Carbon::now()
                    ->subMonths($sequence + 1)
                    ->setTime(20, 0);
                $slug = 'sejarah-'.$speaker->slug.'-'.$sequence;

                $event = Event::query()->where('slug', $slug)->first();

                if (! $event instanceof Event) {
                    $event = Event::factory()->createOne([
                        'institution_id' => $institution->getKey(),
                        'default_venue_id' => null,
                        'title' => 'Kuliah Sejarah Bersama '.$speaker->name.' '.$sequence,
                        'description' => 'Acara sejarah seeded untuk menguji senarai majlis terdahulu penceramah.',
                        'starts_at' => $startsAt,
                        'ends_at' => $startsAt->copy()->addHours(2),
                        'timezone' => 'Asia/Kuala_Lumpur',
                        'delivery_mode' => EventFormat::Physical->value,
                        'visibility' => EventVisibility::Public->value,
                        'status' => 'approved',
                        'published_at' => $startsAt->copy()->subDays(7),
                        'slug' => $slug,
                    ]);
                }

                $event = Event::query()->whereKey($event->getKey())->firstOrFail();

                $this->syncSeededEventLocation($event, institution: $institution);

                EventKeyPerson::query()->updateOrCreate(
                    [
                        'event_id' => $event->getKey(),
                        'involveable_type' => $speaker->getMorphClass(),
                        'involveable_id' => $speaker->getKey(),
                        'role_code' => EventKeyPersonRole::Speaker->value,
                    ],
                    [
                        'event_role_id' => EventRole::query()->where('code', EventKeyPersonRole::Speaker->value)->value('id'),
                        'status' => 'active',
                        'visibility' => 'public',
                        'prominence' => '0',
                        'is_featured' => false,
                        'is_primary' => true,
                        'sort_order' => 1,
                    ],
                );
            }
        }
    }
}
