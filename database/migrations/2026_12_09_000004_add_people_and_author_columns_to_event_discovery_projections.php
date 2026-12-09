<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_discovery_projections', function (Blueprint $table): void {
            if (! Schema::hasColumn('event_discovery_projections', 'key_people_names')) {
                $table->text('key_people_names')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'person_in_charge_names')) {
                $table->text('person_in_charge_names')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'reference_author_names')) {
                $table->text('reference_author_names')->nullable();
            }

            if (! Schema::hasColumn('event_discovery_projections', 'key_people_roles')) {
                $table->jsonb('key_people_roles')->nullable();
            }
        });
    }
};
