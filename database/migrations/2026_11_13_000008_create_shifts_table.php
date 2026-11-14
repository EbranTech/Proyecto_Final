<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sector_id')
                ->constrained('sectors')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('responsible_id')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->string('title', 150)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->enum('status', ['planned', 'in_progress', 'completed', 'cancelled'])->default('planned');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->timestamps();

            $table->index(['sector_id', 'starts_at', 'ends_at'], 'idx_shifts_sector_dates');
            $table->index(['status', 'starts_at'], 'idx_shifts_status_start');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE shifts ADD CONSTRAINT chk_shift_times CHECK (ends_at > starts_at)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shifts');
    }
};
