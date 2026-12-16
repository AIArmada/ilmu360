<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS persons_name_trgm_idx ON persons USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS persons_middle_name_trgm_idx ON persons USING gin (middle_name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS persons_family_name_trgm_idx ON persons USING gin (family_name gin_trgm_ops)');
    }
};
