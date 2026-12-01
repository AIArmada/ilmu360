<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table): void {
            $table->string('speaker_status')->nullable()->index()->after('status');
            $table->boolean('allow_public_event_submission')->default(true);
            $table->timestampTz('public_submission_locked_at')->nullable();
            $table->foreignUuid('public_submission_locked_by')->nullable();
        });
    }
};
