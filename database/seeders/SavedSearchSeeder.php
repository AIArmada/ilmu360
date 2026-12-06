<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\CreateSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SavedSearchSeeder extends Seeder
{
    public function run(CreateSavedSearch $writer): void
    {
        if (SavedSearch::query()->exists()) {
            return;
        }

        DB::transaction(function () use ($writer): void {
            User::query()->eachById(function (User $user) use ($writer): void {
                for ($i = 0; $i < 2; $i++) {
                    $attributes = SavedSearchFactory::new()->makeOne([
                        'user_id' => $user->getKey(),
                        'user_type' => $user->getMorphClass(),
                    ])->attributesToArray();

                    $writer->execute($user, $attributes);
                }
            });
        });
    }
}
