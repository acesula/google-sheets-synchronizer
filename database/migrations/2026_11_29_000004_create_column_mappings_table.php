<?php

use App\Enums\DataType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sheet header -> DB column, matched by header text (not position),
     * so column order in the sheet doesn't matter.
     */
    public function up(): void
    {
        Schema::create('column_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_mapping_id')->constrained()->cascadeOnDelete();
            $table->string('source_column');
            $table->string('target_column', 64);
            $table->string('data_type', 16)->default(DataType::String->value);
            $table->boolean('is_nullable')->default(true);
            $table->timestamps();

            $table->unique(['table_mapping_id', 'target_column']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('column_mappings');
    }
};
