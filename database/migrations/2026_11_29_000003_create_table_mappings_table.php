<?php

use App\Enums\SyncMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which DB table a tab is imported into. One tab can have several mappings
     * (requirement 5: the same tab feeds multiple tables).
     *
     * target_table is stored WITHOUT the prefix (e.g. "sales"); the schema
     * synchronizer adds the prefix (e.g. "sheet_sales") when it creates the table.
     */
    public function up(): void
    {
        Schema::create('table_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sheet_tab_id')->constrained()->cascadeOnDelete();
            $table->string('target_table', 64);
            $table->json('unique_keys')->nullable();
            $table->string('sync_mode', 16)->default(SyncMode::Upsert->value);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['sheet_tab_id', 'target_table']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_mappings');
    }
};
