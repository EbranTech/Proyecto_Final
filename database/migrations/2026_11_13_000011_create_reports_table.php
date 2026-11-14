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
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('report_number', 30)->unique();
            $table->foreignId('sector_id')
                ->constrained('sectors')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('reporter_id')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('related_shift_id')
                ->nullable()
                ->constrained('shifts')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->enum('category', [
                'interruption',
                'low_supply',
                'no_supply',
                'schedule_problem',
                'infrastructure',
                'other',
            ]);
            $table->enum('priority', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->enum('status', ['pending', 'in_progress', 'resolved', 'closed', 'rejected'])->default('pending');
            $table->string('title', 180)->nullable();
            $table->text('description');
            $table->string('location_description', 255)->nullable();
            $table->dateTime('reported_at')->useCurrent();
            $table->foreignId('assigned_to')
                ->nullable()
                ->constrained('people')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'sector_id', 'reported_at'], 'idx_reports_status_sector_date');
            $table->index(['category', 'reported_at'], 'idx_reports_category_date');
            $table->index(['priority', 'reported_at'], 'idx_reports_priority_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
