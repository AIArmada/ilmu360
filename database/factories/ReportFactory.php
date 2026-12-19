<?php

declare(strict_types=1);

namespace Database\Factories;

use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Events\Models\Event;
use App\Features\Reports\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    #[\Override]
    protected $model = Report::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $status = fake()->randomElement(ReportStatus::cases());

        return [
            'reporter_id' => User::factory(),
            'reporter_type' => fn (array $attributes): ?string => $attributes['reporter_id'] === null ? null : (new User)->getMorphClass(),
            'reviewed_by_id' => $status === ReportStatus::Open ? null : User::factory(),
            'reviewed_by_type' => fn (array $attributes): ?string => $attributes['reviewed_by_id'] === null ? null : (new User)->getMorphClass(),
            'reportable_type' => 'event',
            'reportable_id' => Event::factory(),
            'report_type' => 'wrong_info',
            'message' => fake()->optional()->paragraph(),
            'status' => $status,
            'severity' => 'medium',
            'resolution' => in_array($status, [ReportStatus::Resolved, ReportStatus::Dismissed], true)
                ? fake()->optional()->sentence()
                : null,
        ];
    }
}
