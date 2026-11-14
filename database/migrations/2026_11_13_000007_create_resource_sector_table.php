<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('resource_sector', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resource_id')
                ->constrained('resources')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('sector_id')
                ->constrained('sectors')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->timestamp('assigned_at')->useCurrent();

            $table->unique(['resource_id', 'sector_id'], 'uq_resource_sector');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('resource_sector');
    }
};
