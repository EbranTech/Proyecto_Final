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
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('person_id')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('report_id')
                ->nullable()
                ->constrained('reports')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('shift_id')
                ->nullable()
                ->constrained('shifts')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->enum('channel', ['in_app', 'email']);
            $table->text('message');
            $table->enum('status', ['pending', 'sent', 'failed'])->default('pending');
            $table->dateTime('sent_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['person_id', 'status', 'created_at'], 'idx_notifications_person_status_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
