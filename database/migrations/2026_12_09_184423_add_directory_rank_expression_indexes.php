<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('institutions') && ! Schema::hasIndex('institutions', 'institutions_md5_rank_idx')) {
            DB::statement('CREATE INDEX institutions_md5_rank_idx ON institutions ((md5(id::text) COLLATE "C"), id)');
        }

        if (Schema::hasTable('persons') && ! Schema::hasIndex('persons', 'persons_md5_rank_idx')) {
            DB::statement('CREATE INDEX persons_md5_rank_idx ON persons ((md5(id::text) COLLATE "C"), id)');
        }
    }
};
