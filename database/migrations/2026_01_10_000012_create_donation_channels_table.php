<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donation_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuidMorphs('donatable');

            $table->string('label')->nullable();
            $table->string('recipient');

            $table->string('method');

            $table->string('currency', 3)->nullable();

            $table->string('bank_code')->nullable();
            $table->string('bank_name')->nullable();
            $table->text('account_number')->nullable();
            $table->text('iban')->nullable();
            $table->string('swift_bic', 11)->nullable();
            $table->string('routing_code', 20)->nullable();

            $table->string('duitnow_type')->nullable();
            $table->text('duitnow_value')->nullable();

            $table->string('ewallet_provider')->nullable();
            $table->string('ewallet_handle')->nullable();
            $table->text('ewallet_qr_payload')->nullable();

            $table->string('reference_note')->nullable();

            $table->string('status')->default('pending');
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->timestampTz('inactive_at')->nullable();
            $table->timestampTz('last_state_change_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->index();

            $table->boolean('is_default')->default(false);

            $table->timestamps();

            $table->index(['donatable_type', 'donatable_id', 'method']);
            $table->index(['recipient']);
            $table->index(['status']);
        });

        Schema::create('donation_bank_catalog_initializations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('country_id')->unique();
        });

        Schema::create('donation_banks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('country_id');

            $table->string('code', 32);
            $table->string('name');
            $table->text('source_url');

            $table->string('status', 16)->default('active');
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('reactivated_at')->nullable();
            $table->timestampTz('last_state_change_at')->nullable();

            $table->timestamps();

            $table->unique(['country_id', 'code']);
            $table->index(['country_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donation_banks');
        Schema::dropIfExists('donation_bank_catalog_initializations');
        Schema::dropIfExists('donation_channels');
    }
};
