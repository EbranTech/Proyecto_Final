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
        Schema::create('shift_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')
                ->unique()
                ->constrained('shifts')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->dateTime('actual_started_at')->nullable();
            $table->dateTime('actual_ended_at')->nullable();
            $table->decimal('delivered_volume', 12, 2)->nullable();
            $table->string('volume_unit', 30)->default('m3')->nullable();
            $table->integer('households_served')->nullable();
            $table->foreignId('recorded_by')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE shift_results ADD CONSTRAINT chk_actual_shift_times CHECK (actual_ended_at IS NULL OR actual_started_at IS NULL OR actual_ended_at > actual_started_at)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shift_results');
    }
};
