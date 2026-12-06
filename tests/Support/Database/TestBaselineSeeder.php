<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Database\Seeders\DonationBankCatalogSeeder;
use Database\Seeders\TitleCategorySeeder;
use Database\Seeders\TitleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TestBaselineSeeder extends Seeder
{
    public function run(): void
    {
        OwnerContext::withOwner(null, function (): void {
            ensureTestMalaysiaCountry();

            $this->call([
                TitleCategorySeeder::class,
                TitleSeeder::class,
                DonationBankCatalogSeeder::class,
            ]);

            $languages = [
                ['code' => 'ar', 'name' => 'Arabic', 'native' => 'العربية', 'dir' => 'rtl'],
                ['code' => 'zh', 'name' => 'Chinese', 'native' => '中文', 'dir' => 'ltr'],
                ['code' => 'en', 'name' => 'English', 'native' => 'English', 'dir' => 'ltr'],
                ['code' => 'id', 'name' => 'Indonesian', 'native' => 'Bahasa Indonesia', 'dir' => 'ltr'],
                ['code' => 'jv', 'name' => 'Javanese', 'native' => 'ꦧꦱꦗꦮ', 'dir' => 'ltr'],
                ['code' => 'ms', 'name' => 'Malay', 'native' => 'bahasa Melayu', 'dir' => 'ltr'],
                ['code' => 'ta', 'name' => 'Tamil', 'native' => 'தமிழ்', 'dir' => 'ltr'],
            ];

            $now = now()->toIso8601ZuluString();

            DB::table('languages')->insertOrIgnore(array_map(static fn (array $row): array => [
                'id' => (string) Str::uuid(),
                ...$row,
                'created_at' => $now,
                'updated_at' => $now,
            ], $languages));

            TrackedProperty::query()->firstOrCreate(
                ['slug' => 'ilmu360'],
                [
                    'name' => config('app.name').' Website',
                    'write_key' => Str::random(40),
                    'domain' => parse_url((string) config('app.url'), PHP_URL_HOST),
                    'type' => (string) config('signals.defaults.property_type', 'website'),
                    'timezone' => (string) config('signals.defaults.timezone', config('app.timezone', 'UTC')),
                    'currency' => (string) config('signals.defaults.currency', 'MYR'),
                    'is_active' => true,
                ],
            );
        });
    }
}
