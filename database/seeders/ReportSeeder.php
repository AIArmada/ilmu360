<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Reports\Models\Report;
use App\Models\User;
use Illuminate\Database\Seeder;

class ReportSeeder extends Seeder
{
    public function run(): void
    {
        if (Report::query()->exists()) {
            return;
        }

        $reporters = User::query()->get();

        if ($reporters->isEmpty()) {
            return;
        }

        $categories = [
            'wrong_info',
            'cancelled_not_updated',
            'fake_person',
            'inappropriate_content',
            'donation_scam',
            'other',
        ];

        $events = Event::query()->take(4)->get();
        foreach ($events as $event) {
            Report::factory()->create([
                'reportable_type' => 'event',
                'reportable_id' => $event->id,
                'report_type' => fake()->randomElement($categories),
                'reporter_id' => $reporters->random()->id,
            ]);
        }

        $institutions = Institution::query()->take(2)->get();
        foreach ($institutions as $institution) {
            Report::factory()->create([
                'reportable_type' => 'institution',
                'reportable_id' => $institution->id,
                'report_type' => fake()->randomElement($categories),
                'reporter_id' => $reporters->random()->id,
            ]);
        }

        $persons = Person::query()->take(1)->get();
        foreach ($persons as $person) {
            Report::factory()->create([
                'reportable_type' => 'person',
                'reportable_id' => $person->id,
                'report_type' => fake()->randomElement($categories),
                'reporter_id' => $reporters->random()->id,
            ]);
        }

        $donationChannels = DonationChannel::query()->take(1)->get();
        foreach ($donationChannels as $donationChannel) {
            Report::factory()->create([
                'reportable_type' => 'donation_channel',
                'reportable_id' => $donationChannel->id,
                'report_type' => 'donation_scam',
                'reporter_id' => $reporters->random()->id,
            ]);
        }
    }
}
