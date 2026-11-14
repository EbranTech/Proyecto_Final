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
        Schema::create('report_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')
                ->constrained('reports')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('actor_id')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->enum('previous_status', [
                'pending',
                'in_progress',
                'resolved',
                'closed',
                'rejected',
            ])->nullable();
            $table->enum('new_status', [
                'pending',
                'in_progress',
                'resolved',
                'closed',
                'rejected',
            ]);
            $table->text('comment')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['report_id', 'created_at'], 'idx_followups_report_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('report_followups');
    }
};
