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
        Schema::create('service_interruptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sector_id')
                ->constrained('sectors')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('report_id')
                ->nullable()
                ->constrained('reports')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->enum('status', ['reported', 'confirmed', 'in_progress', 'restored', 'closed'])->default('reported');
            $table->dateTime('started_at');
            $table->dateTime('estimated_restoration_at')->nullable();
            $table->dateTime('restored_at')->nullable();
            $table->unsignedInteger('affected_households')->nullable();
            $table->string('cause', 180)->nullable();
            $table->text('description')->nullable();
            $table->foreignId('created_by')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['sector_id', 'started_at'], 'idx_interruptions_sector_start');
            $table->index(['status', 'started_at'], 'idx_interruptions_status_start');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_interruptions');
    }
};
