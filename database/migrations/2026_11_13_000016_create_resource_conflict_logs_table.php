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
        Schema::create('resource_conflict_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempted_by')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('resource_id')
                ->nullable()
                ->constrained('resources')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('sector_id')
                ->nullable()
                ->constrained('sectors')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->dateTime('requested_starts_at');
            $table->dateTime('requested_ends_at');
            $table->text('conflict_description');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['resource_id', 'created_at'], 'idx_conflict_logs_resource_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('resource_conflict_logs');
    }
};
